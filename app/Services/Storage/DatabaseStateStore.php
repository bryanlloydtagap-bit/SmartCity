<?php

namespace App\Services\Storage;

use App\Services\Contracts\StateStore;
use Config\Database;
use RuntimeException;
use Throwable;

/**
 * MySQL-backed implementation of the shared application state.
 *
 * Replaces the JSON file store: the same state array shape is hydrated from
 * the smartcity_db tables on every read, the same `transact(array &$state)`
 * closures run against it, and database-backed state is persisted inside a
 * transaction. The visible activity feed is stored in an application file.
 *
 * On the very first request after the schema import (the `state` marker row
 * not yet flagged), the previous JSON state file is migrated into MySQL, so
 * every account, order, reservation and reading the app was showing keeps
 * working.
 */
final class DatabaseStateStore implements StateStore
{
    private const MODULE_KEYS = ['flood', 'irrigation', 'environment'];

    /**
     * Authoritative schema tables. Legacy waste and crop-readiness tables
     * have been fully removed; the schema now contains only the 11 active tables.
     * The IoT tables (devices, sensor_readings, device_commands) are
     * additive and created by the schema bootstrap if missing.
     */
    private const REQUIRED_TABLES = [
        'harvests', 'orders', 'order_payments', 'products',
        'product_price_history', 'product_subscriptions', 'system_settings', 'users',
        'devices', 'sensor_readings', 'device_commands',
    ];

    private ?\mysqli $conn = null;

    public function read(): array
    {
        return $this->transact(static fn (array &$state): array => $state);
    }

    public function transact(callable $operation): mixed
    {
        $conn = $this->connection();

        // Make sure the lock row exists, then take the same exclusive lock the
        // JSON store used to hold with flock - now via SELECT ... FOR UPDATE.
        $conn->query("INSERT INTO system_settings (key_name, key_value) VALUES ('state', 'fresh') ON DUPLICATE KEY UPDATE key_name = key_name");
        $conn->begin_transaction();

        try {
            $row = $conn->query("SELECT key_value FROM system_settings WHERE key_name = 'state' FOR UPDATE")->fetch_assoc();
            $state = $this->hydrate($conn, is_array($row) && $row['key_value'] === 'migrated');

            $result = $operation($state);
            $this->persist($conn, $state);
            $conn->commit();
        } catch (Throwable $error) {
            $conn->rollback();
            throw $error;
        }

        $this->saveActivityLog($state['activity'] ?? []);
        $this->saveNotifications($state['notifications'] ?? []);

        return $result;
    }

    // ------------------------------------------------------------------
    // Connection + schema bootstrap
    // ------------------------------------------------------------------

    private function getConnection(): \mysqli
    {
        if ($this->conn instanceof \mysqli) {
            return $this->conn;
        }

        try {
            $db = Database::connect();
            $db->initialize();
        } catch (Throwable $error) {
            // Most likely the smartcity_db database itself does not exist yet.
            $this->createDatabase();
            $db = Database::connect();
            $db->initialize();
        }

        $mysqli = $db->connID;
        if (! $mysqli instanceof \mysqli) {
            throw new RuntimeException('The Smart City state store requires the MySQLi database driver.');
        }

        $this->ensureSchema($mysqli);
        $this->conn = $mysqli;

        return $this->conn;
    }

    public function connection(): ?\mysqli
    {
        return $this->conn ?? $this->getConnection();
    }

    private function createDatabase(): void
    {
        $config = config('Database')->default;
        $mysqli = new \mysqli((string) $config->hostname, (string) $config->username, (string) $config->password, '', (int) ($config->port ?? 3306));
        $mysqli->query('CREATE DATABASE IF NOT EXISTS smartcity_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $mysqli->close();
    }

    /**
     * If the tables are missing (fresh XAMPP), build them from the schema file
     * that ships with the project, so a plain "import + visit" flow works.
     */
    private function ensureSchema(\mysqli $mysqli): void
    {
        $result = $mysqli->query('SHOW TABLES');
        if ($result === false) {
            throw new RuntimeException('Unable to inspect the smartcity_db tables: ' . $mysqli->error);
        }
        $existingTables = array_map(static fn (array $row): string => (string) reset($row), $result->fetch_all(MYSQLI_NUM));
        $missingTables = array_values(array_diff(self::REQUIRED_TABLES, $existingTables));
        if ($missingTables === []) {
            return;
        }

        if ($existingTables !== []) {
            throw new RuntimeException('The smartcity_db schema is incomplete. Missing tables: ' . implode(', ', $missingTables) . '. No automatic schema upgrade was attempted.');
        }

        $sqlFile = ROOTPATH . 'app' . DIRECTORY_SEPARATOR . 'Database' . DIRECTORY_SEPARATOR . 'Schema' . DIRECTORY_SEPARATOR . 'smartcity_db.sql';
        if (! is_file($sqlFile)) {
            throw new RuntimeException('The smartcity_db tables are missing. The authoritative schema app/Database/Schema/smartcity_db.sql was not found.');
        }

        $lines = [];
        foreach (preg_split('/\R/', (string) file_get_contents($sqlFile)) as $line) {
            $line = ltrim((string) $line);
            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }
            $lines[] = $line;
        }

        foreach (explode(';', implode("\n", $lines)) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                if (! $mysqli->query($statement)) {
                    throw new RuntimeException('Unable to create Smart City database schema: ' . $mysqli->error);
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Read path: MySQL rows -> the exact state array the services expect
    // ------------------------------------------------------------------

    private function hydrate(\mysqli $conn, bool $migrated): array
    {
        if (! $migrated) {
            $legacy = $this->loadLegacyState();
            if ($legacy !== null) {
                // First run: carry over the previous JSON file state. The
                // persist() call after the closure writes it into MySQL.
                $this->markMigrated($conn);
                return $legacy;
            }

            $row = $conn->query('SELECT COUNT(*) AS total FROM users')->fetch_assoc();
            if (is_array($row) && (int) $row['total'] > 0) {
                // No JSON file but the tables already hold data: adopt them.
                $this->markMigrated($conn);
                $migrated = true;
            }
        }

        if (! $migrated) {
            return $this->seedState();
        }

        return $this->loadFromTables($conn);
    }

    private function markMigrated(\mysqli $conn): void
    {
        $stmt = $conn->prepare("INSERT INTO system_settings (key_name, key_value) VALUES ('state', 'migrated') ON DUPLICATE KEY UPDATE key_value = 'migrated'");
        $stmt->execute();
    }

    /**
     * Previous storage engine: writable/state/city-state.json (if present),
     * normalised exactly the way JsonStateStore::load() normalised it.
     */
    private function loadLegacyState(): ?array
    {
        $path = WRITEPATH . 'state' . DIRECTORY_SEPARATOR . 'city-state.json';
        if (! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        $state = is_string($contents) ? json_decode($contents, true) : null;
        if (! is_array($state) || ! isset($state['users'])) {
            return null;
        }

        unset($state['parking'], $state['traffic'], $state['streetlights'], $state['waste'], $state['greenhouse'], $state['crop_harvest']);

        $state['environment'] ??= ['temperature' => 26.4, 'humidity' => 68, 'history' => []];
        $state['products'] ??= self::defaultProducts();
        $state['robot'] = self::defaultRobot();
        $state['harvests'] ??= [];
        $state['orders'] ??= [];
        $state['subscriptions'] ??= [];
        $state['notifications'] = $this->mergeNotifications($this->loadNotifications(), is_array($state['notifications'] ?? null) ? $state['notifications'] : []);

        foreach ($state['products'] as &$product) {
            $product['image'] ??= null;
            $product['description'] ??= '';
            if (! isset($product['price_history']) || ! is_array($product['price_history']) || $product['price_history'] === []) {
                $product['price_history'] = [['price' => (float) ($product['price'] ?? 0), 'date' => date('Y-m-d')]];
            }
            $product['archived_at'] ??= null;
        }
        unset($product);
        foreach ($state['orders'] as &$order) {
            $order['payments'] ??= [];
            $order['cancelled_by'] ??= null;
            $order['cancelled_by_name'] ??= null;
            $order['cancelled_role'] ??= null;
            $order['cancelled_at'] ??= null;
        }
        unset($order);
        foreach ($state['users'] as &$user) {
            if (($user['username'] === 'admin') && ($user['name'] === 'City Administrator')) $user['name'] = 'Farm Manager';
            if (($user['username'] === 'staff') && ($user['name'] === 'Sanitation Officer')) $user['name'] = 'Farmer/Staff';
            if (($user['username'] === 'staff') && ($user['name'] === 'Agricultural Personnel')) $user['name'] = 'Farmer/Staff';
            if (($user['username'] === 'resident') && ($user['name'] === 'Demo Resident')) $user['name'] = 'Customer';
            if (($user['username'] === 'resident') && ($user['name'] === 'Community Member')) $user['name'] = 'Customer';
            if (($user['department'] ?? '') === 'Waste Management') $user['department'] = 'Farm Operations';
            if (($user['department'] ?? '') === 'Farm Waste') $user['department'] = 'Farm Operations';
            if (($user['department'] ?? '') === 'Greenhouse Management') $user['department'] = 'Farm Operations';
            if (($user['department'] ?? '') === 'Greenhouse') $user['department'] = 'Farm Operations';
            if (($user['department'] ?? '') === 'Public') $user['department'] = 'Community';
            if (in_array(($user['department'] ?? ''), ['Flood Control', 'Traffic Management', 'Streetlight Management'], true)) $user['department'] = 'Farm Monitoring';
        }
        unset($user);

        return $state;
    }

    private function loadFromTables(\mysqli $conn): array
    {
        $state = [
            'version' => 1,
            'users' => [],
            'settings' => ['simulation_enabled' => true, 'tick_seconds' => 5],
            'flood' => ['level' => 34, 'warn' => 60, 'critical' => 82, 'safe' => 40, 'pump' => false, 'auto' => true, 'alarm' => false, 'history' => []],
            'irrigation' => ['moisture' => 56, 'minimum' => 30, 'stop_at' => 62, 'pump' => false, 'auto' => true, 'water_litres' => 0, 'history' => []],
            'environment' => ['temperature' => 26.4, 'humidity' => 68, 'history' => []],
            'products' => [],
            'robot' => self::defaultRobot(),
            'harvests' => [],
            'orders' => [],
            'subscriptions' => [],
            'devices' => [],
            'device_commands' => [],
            'notifications' => $this->loadNotifications(),
            'activity' => $this->loadActivityLog(),
        ];

        // ---- JSON documents: settings, module scalars, flags --------------
        $result = $conn->query('SELECT key_name, key_value FROM system_settings');
        while ($row = $result->fetch_assoc()) {
            if ($row['key_name'] === 'state') {
                continue;
            }

            $decoded = json_decode($row['key_value'], true);
            if (! is_array($decoded)) {
                continue;
            }

            switch ($row['key_name']) {
                case 'settings':
                    $state['settings'] = $decoded;
                    break;
                case 'last_tick':
                    $state['last_tick'] = $decoded['last_tick'] ?? null;
                    break;
                case 'robot':
                    $state['robot'] = array_merge(self::defaultRobot(), $decoded);
                    break;
                default:
                    if (in_array($row['key_name'], self::MODULE_KEYS, true) && is_array($state[$row['key_name']] ?? null)) {
                        // Trust the history from the JSON document (capped at 40 entries)
                        $decoded['history'] = array_slice(
                            is_array($decoded['history'] ?? null) ? $decoded['history'] : [],
                            0,
                            40
                        );
                        $state[$row['key_name']] = $decoded;
                    }
            }
        }

        $state['settings'] = array_merge(['simulation_enabled' => true, 'tick_seconds' => 5], is_array($state['settings'] ?? null) ? $state['settings'] : []);
        $state['settings']['simulation_enabled'] = (bool) $state['settings']['simulation_enabled'];
        $state['settings']['tick_seconds'] = (int) $state['settings']['tick_seconds'];

        // ---- users ---------------------------------------------------------
        $result = $conn->query('SELECT id, username, name, role, department, active, password FROM users ORDER BY display_order, id');
        while ($row = $result->fetch_assoc()) {
            $state['users'][$row['id']] = [
                'id' => $row['id'],
                'username' => $row['username'],
                'name' => $row['name'],
                'role' => $row['role'],
                'department' => $row['department'],
                'active' => (bool) $row['active'],
                'password' => $row['password'],
            ];
        }

        // ---- products (+ price history, chronological) ----------------------
        $result = $conn->query('SELECT id, name, unit, price, stock, reserved, active, image, description, archived_at FROM products ORDER BY display_order, id');
        while ($row = $result->fetch_assoc()) {
            $state['products'][$row['id']] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'unit' => $row['unit'],
                'price' => (float) $row['price'],
                'stock' => (int) $row['stock'],
                'reserved' => (int) $row['reserved'],
                'active' => (bool) $row['active'],
                'image' => $row['image'],
                'description' => (string) $row['description'],
                'archived_at' => $row['archived_at'],
            ];
        }

        $result = $conn->query('SELECT product_id, price, price_date FROM product_price_history ORDER BY product_id, id');
        while ($row = $result->fetch_assoc()) {
            if (isset($state['products'][$row['product_id']])) {
                $state['products'][$row['product_id']]['price_history'][] = ['price' => (float) $row['price'], 'date' => $row['price_date']];
            }
        }
        foreach ($state['products'] as &$product) {
            if (($product['price_history'] ?? []) === []) {
                $product['price_history'] = [['price' => (float) $product['price'], 'date' => date('Y-m-d')]];
            }
        }
        unset($product);

        // ---- orders (+ payments), newest first -------------------------------
        $result = $conn->query('SELECT o.id, o.reference, o.product_id, p.name AS product_name, o.quantity, o.unit, o.unit_price, o.total, o.type, o.customer_id, u.name AS customer_name, o.status, o.placed_at, o.updated_by, o.updated_at, o.cancelled_by, o.cancelled_at FROM orders o LEFT JOIN products p ON p.id = o.product_id LEFT JOIN users u ON u.id = o.customer_id ORDER BY o.display_order, o.id');
        while ($row = $result->fetch_assoc()) {
            $order = [
                'id' => $row['id'],
                'reference' => $row['reference'],
                'product_id' => $row['product_id'],
                'product_name' => $row['product_name'] ?? 'Unknown produce',
                'quantity' => (int) $row['quantity'],
                'unit' => $row['unit'],
                'unit_price' => (float) $row['unit_price'],
                'total' => (float) $row['total'],
                'type' => $row['type'],
                'customer_id' => $row['customer_id'],
                'customer_name' => $row['customer_name'] ?? 'Unknown customer',
                'status' => $row['status'],
                'placed_at' => $row['placed_at'],
                'payments' => [],
                'cancelled_by' => $row['cancelled_by'],
                'cancelled_at' => $row['cancelled_at'],
            ];
            if ($row['updated_by'] !== null) {
                $order['updated_by'] = $row['updated_by'];
            }
            if ($row['updated_at'] !== null) {
                $order['updated_at'] = $row['updated_at'];
            }
            $state['orders'][] = $order;
        }

        $result = $conn->query('SELECT order_id, method, reference, amount, paid_at, proof, account, recorded_by FROM order_payments ORDER BY id');
        while ($row = $result->fetch_assoc()) {
            foreach ($state['orders'] as $index => $order) {
                if ($order['id'] === $row['order_id']) {
                    $payment = [
                        'method' => $row['method'],
                        'reference' => $row['reference'],
                        'amount' => (float) $row['amount'],
                        'paid_at' => $row['paid_at'],
                        'proof' => $row['proof'],
                    ];
                    if ($row['account'] !== null) {
                        $payment['account'] = $row['account'];
                    }
                    if ($row['recorded_by'] !== null) {
                        $payment['recorded_by'] = $row['recorded_by'];
                    }
                    $state['orders'][$index]['payments'][] = $payment;
                    break;
                }
            }
        }

        // ---- subscriptions (user id -> list of product ids) -------------------
        $result = $conn->query('SELECT user_id, product_id FROM product_subscriptions ORDER BY user_id, display_order');
        while ($row = $result->fetch_assoc()) {
            $state['subscriptions'][$row['user_id']] ??= [];
            $state['subscriptions'][$row['user_id']][] = $row['product_id'];
        }

        // ---- harvests (+ joined product/staff labels), newest first -----------
        $result = $conn->query('SELECT h.id, h.product_id, p.name AS product_name, p.unit, h.quantity, h.staff_id, u.name AS staff_name, h.harvested_at FROM harvests h LEFT JOIN products p ON p.id = h.product_id LEFT JOIN users u ON u.id = h.staff_id ORDER BY h.display_order, h.id');
        while ($row = $result->fetch_assoc()) {
            $state['harvests'][] = [
                'id' => $row['id'],
                'product_id' => $row['product_id'],
                'product_name' => $row['product_name'] ?? $row['product_id'],
                'unit' => $row['unit'] ?? 'kg',
                'quantity' => (int) $row['quantity'],
                'staff_id' => $row['staff_id'],
                'staff_name' => $row['staff_name'] ?? 'Farm staff',
                'harvested_at' => $row['harvested_at'],
            ];
        }

        // ---- devices -----------------------------------------------------------
        $result = $conn->query('SELECT id, name, type, module, location, token_hash, active, last_seen_at, last_ip, firmware, metadata, display_order FROM devices ORDER BY display_order, id');
        while ($row = $result->fetch_assoc()) {
            $state['devices'][$row['id']] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'type' => $row['type'],
                'module' => $row['module'],
                'location' => $row['location'],
                'token_hash' => $row['token_hash'],
                'active' => (bool) $row['active'],
                'last_seen_at' => $row['last_seen_at'],
                'last_ip' => $row['last_ip'],
                'firmware' => $row['firmware'],
                'metadata' => $row['metadata'],
                'display_order' => (int) $row['display_order'],
            ];
        }

        // ---- device commands (outbox, chronological) ---------------------------
        $result = $conn->query('SELECT id, device_id, module, action, payload, status, created_at, delivered_at, acked_at, expires_at, result FROM device_commands ORDER BY created_at, id');
        while ($row = $result->fetch_assoc()) {
            $state['device_commands'][$row['id']] = [
                'id' => $row['id'],
                'device_id' => $row['device_id'],
                'module' => $row['module'],
                'action' => $row['action'],
                'payload' => $row['payload'],
                'status' => $row['status'],
                'created_at' => $row['created_at'],
                'delivered_at' => $row['delivered_at'],
                'acked_at' => $row['acked_at'],
                'expires_at' => $row['expires_at'],
                'result' => $row['result'],
            ];
        }

        return $state;
    }

    // ------------------------------------------------------------------
    // Write path: the state array -> MySQL rows
    // ------------------------------------------------------------------

    private function persist(\mysqli $conn, array $state): void
    {
        // Keep at most the newest 200 finalized (acked/failed/expired) commands
        // per device; pending/delivered commands are always retained. Silent.
        \App\Services\DeviceCommandService::pruneFinalizedCommands($state);

        // ---- users ---------------------------------------------------------
        $upsert = $conn->prepare('INSERT INTO users (id, username, name, role, department, active, password, display_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE username = VALUES(username), name = VALUES(name), role = VALUES(role), department = VALUES(department), active = VALUES(active), password = VALUES(password), display_order = VALUES(display_order)');
        $position = 0;
        foreach (($state['users'] ?? []) as $user) {
            $this->execute($upsert, [
                $user['id'], $user['username'], $user['name'], $user['role'], $user['department'] ?? 'Community',
                (int) (bool) ($user['active'] ?? true), $user['password'], $position++,
            ]);
        }
        $this->deleteMissing($conn, 'users', array_keys($state['users'] ?? []));

        // ---- products --------------------------------------------------------
        $upsert = $conn->prepare('INSERT INTO products (id, name, unit, price, stock, reserved, active, image, description, archived_at, display_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), unit = VALUES(unit), price = VALUES(price), stock = VALUES(stock), reserved = VALUES(reserved), active = VALUES(active), image = VALUES(image), description = VALUES(description), archived_at = VALUES(archived_at), display_order = VALUES(display_order)');
        $position = 0;
        foreach (($state['products'] ?? []) as $product) {
            $this->execute($upsert, [
                $product['id'], $product['name'], $product['unit'] ?? 'kg', (float) ($product['price'] ?? 0), (int) ($product['stock'] ?? 0),
                (int) ($product['reserved'] ?? 0), (int) (bool) ($product['active'] ?? true), $product['image'] ?? null,
                (string) ($product['description'] ?? ''), $product['archived_at'] ?? null, $position++,
            ]);
        }
        $this->deleteMissing($conn, 'products', array_keys($state['products'] ?? []));

        $clear = $conn->prepare('DELETE FROM product_price_history WHERE product_id = ?');
        $insert = $conn->prepare('INSERT INTO product_price_history (product_id, price, price_date) VALUES (?, ?, ?)');
        foreach (($state['products'] ?? []) as $product) {
            $this->execute($clear, [$product['id']]);
            foreach (($product['price_history'] ?? []) as $entry) {
                $this->execute($insert, [$product['id'], (float) ($entry['price'] ?? 0), (string) ($entry['date'] ?? date('Y-m-d'))]);
            }
        }

        // Legacy waste/readiness tables have been removed from the schema.

        // ---- orders + payments --------------------------------------------------------
        // Note: denormalized columns (product_name, customer_name, updated_by_name, updated_by_role, cancelled_by_name, cancelled_role) removed in v2
        $upsert = $conn->prepare('INSERT INTO orders (id, reference, product_id, quantity, unit, unit_price, total, type, customer_id, status, placed_at, updated_by, updated_at, cancelled_by, cancelled_at, display_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE reference = VALUES(reference), product_id = VALUES(product_id), quantity = VALUES(quantity), unit = VALUES(unit), unit_price = VALUES(unit_price), total = VALUES(total), type = VALUES(type), customer_id = VALUES(customer_id), status = VALUES(status), placed_at = VALUES(placed_at), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at), cancelled_by = VALUES(cancelled_by), cancelled_at = VALUES(cancelled_at), display_order = VALUES(display_order)');
        $position = 0;
        foreach (($state['orders'] ?? []) as $order) {
            $this->execute($upsert, [
                $order['id'], $order['reference'], $order['product_id'], (int) $order['quantity'],
                $order['unit'] ?? 'kg', (float) $order['unit_price'], (float) $order['total'], $order['type'],
                $order['customer_id'], $order['status'], $order['placed_at'],
                $order['updated_by'] ?? null, $order['updated_at'] ?? null,
                $order['cancelled_by'] ?? null, $order['cancelled_at'] ?? null,
                $position++,
            ]);
        }
        $this->deleteMissing($conn, 'orders', array_column($state['orders'] ?? [], 'id'));

        $conn->query('DELETE FROM order_payments');
        $insert = $conn->prepare('INSERT INTO order_payments (order_id, method, reference, amount, paid_at, proof, account, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (($state['orders'] ?? []) as $order) {
            foreach (($order['payments'] ?? []) as $payment) {
                $this->execute($insert, [
                    $order['id'], $payment['method'], $payment['reference'] ?? null, (float) ($payment['amount'] ?? 0),
                    $payment['paid_at'], $payment['proof'] ?? null, $payment['account'] ?? null, $payment['recorded_by'] ?? null,
                ]);
            }
        }

        // ---- subscriptions ----------------------------------------------------------
        $conn->query('DELETE FROM product_subscriptions');
        // Note: position renamed to display_order in v2 schema
        $insert = $conn->prepare('INSERT INTO product_subscriptions (user_id, product_id, display_order) VALUES (?, ?, ?)');
        foreach (($state['subscriptions'] ?? []) as $userId => $productIds) {
            if (! is_array($productIds)) {
                continue;
            }
            foreach (array_values($productIds) as $index => $productId) {
                $this->execute($insert, [(string) $userId, (string) $productId, $index]);
            }
        }

        // ---- harvests -------------------------------------------------------------------
        // Note: denormalized columns (product_name, staff_name) removed in v2 schema
        $upsert = $conn->prepare('INSERT INTO harvests (id, product_id, quantity, staff_id, harvested_at, display_order) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), quantity = VALUES(quantity), staff_id = VALUES(staff_id), harvested_at = VALUES(harvested_at), display_order = VALUES(display_order)');
        $position = 0;
        foreach (($state['harvests'] ?? []) as $harvest) {
            $this->execute($upsert, [
                $harvest['id'], $harvest['product_id'], (int) $harvest['quantity'],
                $harvest['staff_id'] ?? null, $harvest['harvested_at'], $position++,
            ]);
        }
        $this->deleteMissing($conn, 'harvests', array_column($state['harvests'] ?? [], 'id'));

        // ---- devices --------------------------------------------------------------------------
        $upsert = $conn->prepare('INSERT INTO devices (id, name, type, module, location, token_hash, active, last_seen_at, last_ip, firmware, metadata, display_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), type = VALUES(type), module = VALUES(module), location = VALUES(location), token_hash = VALUES(token_hash), active = VALUES(active), last_seen_at = VALUES(last_seen_at), last_ip = VALUES(last_ip), firmware = VALUES(firmware), metadata = VALUES(metadata), display_order = VALUES(display_order)');
        $position = 0;
        foreach (($state['devices'] ?? []) as $device) {
            $this->execute($upsert, [
                $device['id'], $device['name'], $device['type'], $device['module'] ?? null,
                $device['location'] ?? null, $device['token_hash'],
                (int) ($device['active'] ?? true), $device['last_seen_at'] ?? null,
                $device['last_ip'] ?? null, $device['firmware'] ?? null,
                $device['metadata'] ?? null, $position++,
            ]);
        }
        $this->deleteMissing($conn, 'devices', array_keys($state['devices'] ?? []));

        // ---- device commands (outbox) ------------------------------------------------------
        $upsert = $conn->prepare('INSERT INTO device_commands (id, device_id, module, action, payload, status, created_at, delivered_at, acked_at, expires_at, result) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE device_id = VALUES(device_id), module = VALUES(module), action = VALUES(action), payload = VALUES(payload), status = VALUES(status), created_at = VALUES(created_at), delivered_at = VALUES(delivered_at), acked_at = VALUES(acked_at), expires_at = VALUES(expires_at), result = VALUES(result)');
        foreach (($state['device_commands'] ?? []) as $command) {
            $payload = $command['payload'] ?? null;
            if (is_array($payload)) {
                $payload = json_encode($payload, JSON_UNESCAPED_SLASHES);
            }
            $resultValue = $command['result'] ?? null;
            if (is_array($resultValue)) {
                $resultValue = json_encode($resultValue, JSON_UNESCAPED_SLASHES);
            }
            $this->execute($upsert, [
                $command['id'],
                $command['device_id'],
                $command['module'],
                $command['action'],
                $payload,
                $command['status'] ?? 'pending',
                $command['created_at'],
                $command['delivered_at'] ?? null,
                $command['acked_at'] ?? null,
                $command['expires_at'] ?? null,
                $resultValue,
            ]);
        }
        $this->deleteMissing($conn, 'device_commands', array_keys($state['device_commands'] ?? []));

        // ---- settings & module JSON documents ------------------------------------------------
        $conn->query("DELETE FROM system_settings WHERE key_name IN ('parking_barrier', 'traffic', 'streetlights', 'waste', 'greenhouse', 'crop_camera')");
        $upsertSetting = $conn->prepare('INSERT INTO system_settings (key_name, key_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)');
        $this->execute($upsertSetting, ['state', 'migrated']);
        $this->execute($upsertSetting, ['settings', json_encode($state['settings'] ?? [], JSON_UNESCAPED_SLASHES)]);
        $this->execute($upsertSetting, ['robot', json_encode($state['robot'] ?? self::defaultRobot(), JSON_UNESCAPED_SLASHES)]);

        foreach (self::MODULE_KEYS as $module) {
            if (! isset($state[$module]) || ! is_array($state[$module])) {
                continue;
            }
            $snapshot = $state[$module];
            // Include history (capped at 40) in the module JSON document
            $snapshot['history'] = array_slice($snapshot['history'] ?? [], 0, 40);
            $this->execute($upsertSetting, [$module, json_encode($snapshot, JSON_UNESCAPED_SLASHES)]);
        }

        if (array_key_exists('last_tick', $state)) {
            $this->execute($upsertSetting, ['last_tick', json_encode(['last_tick' => $state['last_tick']], JSON_UNESCAPED_SLASHES)]);
        }
    }

    /** Load the user-facing activity feed from application storage, not MySQL. */
    private function loadActivityLog(): array
    {
        $path = WRITEPATH . 'state' . DIRECTORY_SEPARATOR . 'activity.json';
        if (! is_file($path)) {
            return [];
        }

        $entries = json_decode((string) file_get_contents($path), true);

        return is_array($entries) ? array_slice($entries, 0, 80) : [];
    }

    private function saveActivityLog(array $entries): void
    {
        $directory = WRITEPATH . 'state';
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the application activity log directory.');
        }

        $path = $directory . DIRECTORY_SEPARATOR . 'activity.json';
        $json = json_encode(array_slice($entries, 0, 80), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            throw new RuntimeException('Unable to save the application activity log.');
        }
        $this->writeJsonFile($path, $json, 'Unable to save the application activity log.');
    }

    private function loadNotifications(): array
    {
        $path = WRITEPATH . 'state' . DIRECTORY_SEPARATOR . 'notifications.json';
        if (! is_file($path)) {
            return [];
        }

        $entries = json_decode((string) file_get_contents($path), true);

        return is_array($entries) ? array_slice($entries, 0, 100) : [];
    }

    private function mergeNotifications(array $primary, array $secondary): array
    {
        $unique = [];
        foreach (array_merge($primary, $secondary) as $notification) {
            if (is_array($notification) && isset($notification['id'])) {
                $unique[(string) $notification['id']] ??= $notification;
            }
        }

        return array_slice(array_values($unique), 0, 100);
    }

    private function saveNotifications(array $entries): void
    {
        $directory = WRITEPATH . 'state';
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the application notifications directory.');
        }

        $path = $directory . DIRECTORY_SEPARATOR . 'notifications.json';
        $json = json_encode(array_slice($entries, 0, 100), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            throw new RuntimeException('Unable to save application notifications.');
        }
        $this->writeJsonFile($path, $json, 'Unable to save application notifications.');
    }

    /**
     * Write a JSON file atomically without failing on brief Windows file locks
     * (antivirus scanners / concurrent readers can deny rename intermittently).
     */
    private function writeJsonFile(string $path, string $json, string $errorMessage): void
    {
        $existing = is_file($path) ? @file_get_contents($path) : false;
        if ($existing === $json) {
            return;
        }

        $temporary = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $json, LOCK_EX) === false) {
            @unlink($temporary);
            throw new RuntimeException($errorMessage);
        }

        for ($attempt = 0; $attempt < 8; $attempt++) {
            if (@rename($temporary, $path)) {
                return;
            }
            usleep(10_000 * ($attempt + 1));
        }

        $written = @file_put_contents($path, $json, LOCK_EX);
        @unlink($temporary);
        if ($written === false) {
            throw new RuntimeException($errorMessage);
        }
    }

    // ------------------------------------------------------------------
    // Seed defaults (same shape as JsonStateStore::seed())
    // ------------------------------------------------------------------

    private function seedState(): array
    {
        $users = [
            'admin-1' => ['id' => 'admin-1', 'username' => 'admin', 'name' => 'Farm Manager', 'role' => 'admin', 'department' => 'Administration', 'active' => true, 'password' => password_hash('admin123', PASSWORD_DEFAULT)],
            'staff-1' => ['id' => 'staff-1', 'username' => 'staff', 'name' => 'Farmer/Staff', 'role' => 'personnel', 'department' => 'Farm Operations', 'active' => true, 'password' => password_hash('staff123', PASSWORD_DEFAULT)],
            'resident-1' => ['id' => 'resident-1', 'username' => 'resident', 'name' => 'Customer', 'role' => 'resident', 'department' => 'Community', 'active' => true, 'password' => password_hash('resident123', PASSWORD_DEFAULT)],
        ];
        return [
            'version' => 1,
            'users' => $users,
            'settings' => ['simulation_enabled' => true, 'tick_seconds' => 5],
            'flood' => ['level' => 34, 'warn' => 60, 'critical' => 82, 'safe' => 40, 'pump' => false, 'auto' => true, 'alarm' => false, 'history' => [['time' => date(DATE_ATOM), 'level' => 34]]],
            'irrigation' => ['moisture' => 56, 'minimum' => 30, 'stop_at' => 62, 'pump' => false, 'auto' => true, 'water_litres' => 0, 'history' => []],
            'environment' => ['temperature' => 26.4, 'humidity' => 68, 'history' => []],
            'products' => self::defaultProducts(),
            'robot' => self::defaultRobot(),
            'harvests' => [],
            'orders' => [],
            'subscriptions' => [],
            'devices' => [],
            'notifications' => $this->loadNotifications(),
            'activity' => $this->loadActivityLog(),
        ];
    }

    private static function defaultProducts(): array
    {
        $items = [
            ['id' => 'tomato', 'name' => 'Tomato', 'unit' => 'kg', 'price' => 4.50, 'stock' => 12],
            ['id' => 'pechay', 'name' => 'Pechay', 'unit' => 'kg', 'price' => 3.00, 'stock' => 8],
            ['id' => 'eggplant', 'name' => 'Eggplant', 'unit' => 'kg', 'price' => 5.00, 'stock' => 5],
            ['id' => 'cucumber', 'name' => 'Cucumber', 'unit' => 'kg', 'price' => 4.00, 'stock' => 0],
            ['id' => 'lettuce', 'name' => 'Lettuce', 'unit' => 'kg', 'price' => 6.00, 'stock' => 4],
        ];
        $products = [];
        foreach ($items as $item) {
            $products[$item['id']] = $item + [
                'reserved' => 0,
                'active' => true,
                'image' => null,
                'description' => 'Freshly harvested ' . strtolower($item['name']) . ' from the city farm.',
                'price_history' => [['price' => $item['price'], 'date' => date('Y-m-d')]],
                'archived_at' => null,
            ];
        }
        return $products;
    }

    private static function defaultRobot(): array
    {
        return [
            'emergency_stop' => false,
            'arm_state' => 'idle',
            'camera_connected' => false,
            'last_camera_seen' => null,
            'last_decision' => null,
            'decisions' => [],
            'processed_ids' => [],
            'last_pick_at' => null,
            'last_stop_at' => null,
            'stop_generation' => 0,
            'updated_at' => null,
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function execute(\mysqli_stmt $stmt, array $params): void
    {
        if ($params !== []) {
            $types = '';
            $bound = [];
            foreach ($params as $param) {
                $types .= is_int($param) ? 'i' : (is_float($param) ? 'd' : 's');
                $bound[] = $param;
            }
            $refs = [];
            foreach ($bound as $key => $value) {
                $refs[$key] = &$bound[$key];
            }
            $stmt->bind_param($types, ...$refs);
        }
        $stmt->execute();
    }

    private function deleteMissing(\mysqli $conn, string $table, array $keepIds): void
    {
        $existing = [];
        $result = $conn->query('SELECT id FROM ' . $table);
        if ($result === false) {
            return;
        }
        while ($row = $result->fetch_assoc()) {
            $existing[] = $row['id'];
        }

        $stale = array_diff($existing, $keepIds);
        if ($stale === []) {
            return;
        }

        $stmt = $conn->prepare('DELETE FROM ' . $table . ' WHERE id = ?');
        foreach ($stale as $id) {
            $this->execute($stmt, [(string) $id]);
        }
    }
}
