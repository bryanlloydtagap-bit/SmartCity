<?php

declare(strict_types=1);

/**
 * Permanent end-to-end HTTP smoke test for the FarmConnect IoT device layer.
 *
 * What it does:
 *  - creates a throwaway MySQL database (never touches smartcity_db)
 *  - starts `php -S` with the CodeIgniter rewrite router, passing the test
 *    DB/app settings through the child process environment (no repo .env)
 *  - uses an isolated temp writable path so the live app's writable/ state
 *    and logs are untouched while the dev server keeps running
 *  - drives the app over real HTTP (login/CSRF, admin APIs, device APIs)
 *  - verifies persistence, token lifecycle, validation, retention, pruning,
 *    staleness/sweep while simulation is paused, and role restrictions
 *  - always stops the server, drops the temp database and removes temp files
 *    in `finally`
 *
 * Run from the project root:
 *   php tests\smoke\device_http_smoke.php
 *
 * Optional environment overrides for a non-default local MySQL setup:
 *   SMOKE_DB_HOST, SMOKE_DB_PORT, SMOKE_DB_USER, SMOKE_DB_PASS
 */

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('UTC'); // Match Config\App::$appTimezone so fixture timestamps compare correctly.

$root = dirname(__DIR__, 2);
chdir($root);

$passed = 0;

function smokePass(string $message): void
{
    global $passed;
    $passed++;
    echo "PASS  {$message}\n";
}

function smokeFail(string $message): never
{
    throw new RuntimeException($message);
}

function smokeAssert(bool $condition, string $message): void
{
    if (! $condition) {
        smokeFail($message);
    }
    smokePass($message);
}

function smokeContains(string $haystack, string $needle, string $message): void
{
    smokeAssert(str_contains($haystack, $needle), $message . " (missing: {$needle})");
}

/**
 * @return array{status: int, headers: string, body: string, error: string}
 */
function smokeHttp(string $method, string $url, ?string $body, array $headers, string $cookieFile): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'headers' => '', 'body' => '', 'error' => $error];
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return [
        'status' => $status,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
        'error' => '',
    ];
}

function smokeCsrfFromHtml(string $html): string
{
    if (preg_match('/name="csrf"\s+content="([^"]+)"/', $html, $match) === 1) {
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if (preg_match('/name="csrf_test_name"\s+value="([^"]+)"/', $html, $match) === 1) {
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

function smokeQuote(mysqli $db, string $value): string
{
    return "'" . $db->real_escape_string($value) . "'";
}
function smokeDbRows(mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    return $result->fetch_all(MYSQLI_ASSOC);
}

function smokeDbValue(mysqli $db, string $sql): mixed
{
    $rows = smokeDbRows($db, $sql);
    if ($rows === []) {
        return null;
    }
    return reset($rows[0]);
}

function smokeDbExec(mysqli $db, string $sql): int
{
    $db->query($sql);
    return $db->affected_rows;
}

function smokeInsertCommand(mysqli $db, string $id, string $deviceId, string $status, string $createdAt, ?string $expiresAt = null): void
{
    $stmt = $db->prepare('INSERT INTO device_commands (id, device_id, module, action, payload, status, created_at, delivered_at, acked_at, expires_at, result) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $module = 'irrigation';
    $action = 'pump_off';
    $payload = null;
    $deliveredAt = null;
    $ackedAt = $status === 'acked' ? $createdAt : null;
    $result = $status === 'acked' ? '{"seeded":true}' : null;
    $stmt->bind_param('sssssssssss', $id, $deviceId, $module, $action, $payload, $status, $createdAt, $deliveredAt, $ackedAt, $expiresAt, $result);
    $stmt->execute();
    $stmt->close();
}

function smokeReadJsonSetting(mysqli $db, string $key): array
{
    $raw = smokeDbValue($db, "SELECT key_value FROM system_settings WHERE key_name = '" . $db->real_escape_string($key) . "'");
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function smokeWriteJsonSetting(mysqli $db, string $key, array $value): void
{
    $stmt = $db->prepare('UPDATE system_settings SET key_value = ? WHERE key_name = ?');
    $json = json_encode($value, JSON_UNESCAPED_SLASHES);
    $stmt->bind_param('ss', $json, $key);
    $stmt->execute();
    $stmt->close();
}

function smokeRemoveTree(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            smokeRemoveTree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$dbHost = (string) (getenv('SMOKE_DB_HOST') ?: '127.0.0.1');
$dbPort = (int) (getenv('SMOKE_DB_PORT') ?: '3306');
$dbUser = (string) (getenv('SMOKE_DB_USER') ?: 'root');
$dbPass = getenv('SMOKE_DB_PASS');
$dbPass = $dbPass === false ? '' : (string) $dbPass;
$dbName = 'smartcity_smoke_' . bin2hex(random_bytes(5));
$robotToken = 'smoke-robot-' . bin2hex(random_bytes(16));
$serverToken = 'smoke-server-' . bin2hex(random_bytes(16));

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'farmconnect_smoke_' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0775, true);
$serverLog = $tmpDir . DIRECTORY_SEPARATOR . 'server.log';
$cookieFile = $tmpDir . DIRECTORY_SEPARATOR . 'admin.cookies';
$staffCookieFile = $tmpDir . DIRECTORY_SEPARATOR . 'staff.cookies';
$residentCookieFile = $tmpDir . DIRECTORY_SEPARATOR . 'resident.cookies';

$master = null;
$db = null;
$serverProcess = null;
$baseUrl = '';
$tempCreated = false;

try {
    $master = new mysqli($dbHost, $dbUser, $dbPass, '', $dbPort);
    $master->query("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $tempCreated = true;

    $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($listener === false) {
        smokeFail("Unable to reserve a local test port: {$errstr}");
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $port = (int) substr((string) $address, strrpos((string) $address, ':') + 1);
    if ($port < 1) {
        smokeFail('Unable to determine test server port.');
    }
    $baseUrl = "http://127.0.0.1:{$port}";

    $serverEnv = getenv();
    if (! is_array($serverEnv)) {
        $serverEnv = [];
    }
    $serverEnv['CI_ENVIRONMENT'] = 'development';
    $serverEnv['app.baseURL'] = $baseUrl . '/';
    $serverEnv['database.default.hostname'] = $dbHost;
    $serverEnv['database.default.database'] = $dbName;
    $serverEnv['database.default.username'] = $dbUser;
    $serverEnv['database.default.password'] = $dbPass;
    $serverEnv['database.default.DBDriver'] = 'MySQLi';
    $serverEnv['database.default.port'] = (string) $dbPort;
    $serverEnv['robot.deviceToken'] = $robotToken;
    $serverEnv['devices.readingRetentionDays'] = '14';
    $serverWritable = $tmpDir . DIRECTORY_SEPARATOR . 'writable';
    mkdir($serverWritable, 0775, true);
    $serverEnv['SMARTCITY_WRITABLE_PATH'] = $serverWritable;

    $publicDir = $root . DIRECTORY_SEPARATOR . 'public';
    $router = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'codeigniter4' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR . 'rewrite.php';
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $serverLog, 'a'],
        2 => ['file', $serverLog, 'a'],
    ];
    $serverProcess = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $publicDir, $router],
        $descriptors,
        $pipes,
        $root,
        $serverEnv,
    );
    if (! is_resource($serverProcess)) {
        smokeFail('Unable to start PHP development server.');
    }
    fclose($pipes[0]);

    // Wait for the server to accept requests.
    $ready = false;
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $probe = smokeHttp('GET', $baseUrl . '/', null, [], $cookieFile);
        if ($probe['status'] === 200) {
            $ready = true;
            break;
        }
        usleep(150_000);
    }
    if (! $ready) {
        smokeFail('PHP development server did not become ready. Log: ' . (is_file($serverLog) ? (string) file_get_contents($serverLog) : ''));
    }
    smokePass('temporary HTTP server started and home page rendered');

    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $tableNames = array_map(static fn (array $row): string => (string) reset($row), smokeDbRows($db, 'SHOW TABLES'));
    foreach (['users', 'devices', 'sensor_readings', 'device_commands', 'system_settings'] as $table) {
        smokeAssert(in_array($table, $tableNames, true), "schema bootstrap created table {$table}");
    }
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM users') === 3, 'fresh temp database seeded three demo users');

    // ------------------------------------------------------------------
    // Admin login + CSRF
    // ------------------------------------------------------------------
    $loginPage = smokeHttp('GET', $baseUrl . '/login', null, [], $cookieFile);
    smokeAssert($loginPage['status'] === 200, 'GET /login returns 200');
    $loginCsrf = smokeCsrfFromHtml($loginPage['body']);
    smokeAssert($loginCsrf !== '', 'login page exposes CSRF field');
    $loginPost = smokeHttp(
        'POST',
        $baseUrl . '/login',
        http_build_query(['csrf_test_name' => $loginCsrf, 'username' => 'admin', 'password' => 'admin123']),
        ['Content-Type: application/x-www-form-urlencoded'],
        $cookieFile,
    );
    smokeAssert(in_array($loginPost['status'], [302, 303], true), 'admin login POST redirects after CSRF check (got ' . $loginPost['status'] . ')');
    $dashboard = smokeHttp('GET', $baseUrl . '/dashboard', null, [], $cookieFile);
    smokeAssert($dashboard['status'] === 200, 'admin dashboard loads after login');
    smokeContains($dashboard['body'], 'DEVICES ONLINE', 'dashboard shell includes DEVICES ONLINE metric');
    smokeContains($dashboard['body'], 'deviceHealth', 'dashboard state includes deviceHealth');
    smokeAssert(! str_contains($dashboard['body'], 'token_hash'), 'dashboard state does not expose token_hash');
    $csrf = smokeCsrfFromHtml($dashboard['body']);
    smokeAssert($csrf !== '', 'dashboard exposes current CSRF token');

    $apiRequest = static function (string $method, string $path, ?array $payload = null, ?string $rawBody = null) use ($baseUrl, &$csrf, $cookieFile): array {
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Requested-With: XMLHttpRequest',
            'X-CSRF-TOKEN: ' . $csrf,
        ];
        $body = $rawBody ?? ($payload !== null ? json_encode($payload) : null);
        $response = smokeHttp($method, $baseUrl . $path, $body, $headers, $cookieFile);
        $json = json_decode($response['body'], true);
        if (is_array($json) && isset($json['csrf']) && is_string($json['csrf'])) {
            $csrf = $json['csrf'];
        }
        return [$response['status'], is_array($json) ? $json : null, $response['body']];
    };

    $deviceRequest = static function (string $method, string $path, string $token, ?array $payload = null) use ($baseUrl): array {
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Device-Token: ' . $token,
        ];
        $body = $payload !== null ? json_encode($payload) : null;
        $response = smokeHttp($method, $baseUrl . $path, $body, $headers, '');
        $json = json_decode($response['body'], true);
        return [$response['status'], is_array($json) ? $json : null, $response['body']];
    };

    // ------------------------------------------------------------------
    // Initial state / health payload
    // ------------------------------------------------------------------
    [$status, $stateJson, $stateBody] = $apiRequest('GET', '/api/state');
    smokeAssert($status === 200 && ($stateJson['ok'] ?? null) !== false, 'GET /api/state as admin succeeds');
    $state = $stateJson['state'] ?? [];
    smokeAssert(isset($state['deviceHealth']['modules']['flood'], $state['deviceHealth']['modules']['irrigation'], $state['deviceHealth']['modules']['environment']), 'state exposes compact deviceHealth modules');
    smokeAssert(($state['deviceHealth']['modules']['irrigation']['mode'] ?? null) === 'simulation', 'new modules default to simulation mode');
    smokeAssert(! str_contains($stateBody, 'token_hash'), 'API state never exposes token_hash');

    // ------------------------------------------------------------------
    // Provision devices (token shown once, hash stored)
    // ------------------------------------------------------------------
    [$status, $provSensor, $body] = $apiRequest('POST', '/api/devices', [
        'name' => 'Smoke Soil Sensor',
        'type' => 'sensor_node',
        'module' => 'irrigation',
        'location' => 'Smoke Zone',
        'display_order' => 1,
    ]);
    smokeAssert($status === 201 && ($provSensor['ok'] ?? false) === true, 'admin provisions sensor_node (201)');
    smokeAssert(! str_contains($body, '"token_hash"'), 'provision response omits token_hash');
    $sensorId = (string) ($provSensor['device']['id'] ?? '');
    $sensorToken = (string) ($provSensor['token'] ?? '');
    smokeAssert(strlen($sensorId) === 40 && strlen($sensorToken) === 64, 'sensor device id and token have expected lengths');
    $storedHash = (string) smokeDbValue($db, "SELECT token_hash FROM devices WHERE id = '" . $db->real_escape_string($sensorId) . "'");
    smokeAssert($storedHash === hash('sha256', $sensorToken) && $storedHash !== $sensorToken, 'device token is stored as SHA-256 hash only');

    [$status, $provActuator] = $apiRequest('POST', '/api/devices', [
        'name' => 'Smoke Pump Actuator',
        'type' => 'actuator',
        'module' => 'irrigation',
        'location' => 'Smoke Pump',
        'display_order' => 2,
    ]);
    smokeAssert($status === 201 && ($provActuator['ok'] ?? false) === true, 'admin provisions actuator (201)');
    $actuatorId = (string) ($provActuator['device']['id'] ?? '');
    $actuatorToken = (string) ($provActuator['token'] ?? '');

    [$status, $provTemp] = $apiRequest('POST', '/api/devices', [
        'name' => 'Smoke Rotation Device',
        'type' => 'sensor_node',
        'module' => 'flood',
        'location' => 'Smoke Rotation',
        'display_order' => 3,
    ]);
    smokeAssert($status === 201, 'admin provisions temporary device for token rotation');
    $tempId = (string) ($provTemp['device']['id'] ?? '');
    $tempToken = (string) ($provTemp['token'] ?? '');

    // ------------------------------------------------------------------
    // Authentication / token lifecycle
    // ------------------------------------------------------------------
    [$status, $noTokenJson] = $deviceRequest('POST', '/api/device/telemetry', '', ['readings' => []]);
    smokeAssert($status === 401, 'telemetry without token is rejected with 401 (got ' . $status . ' ' . substr(json_encode($noTokenJson), 0, 160) . ')');

    $bogus = smokeHttp('POST', $baseUrl . '/api/device/telemetry', json_encode(['readings' => []]), [
        'Content-Type: application/json',
        'X-Device-Token: not-a-real-token',
    ], '');
    smokeAssert($bogus['status'] === 401, 'unknown device token is rejected with 401');

    if (function_exists('curl_init')) {
        $legacy = smokeHttp('POST', $baseUrl . '/api/device/telemetry', json_encode(['readings' => []]), [
            'Content-Type: application/json',
            'X-Robot-Token: ' . $robotToken,
        ], '');
        smokeAssert($legacy['status'] === 401, 'legacy robot token is not accepted on telemetry endpoint (401)');
    }

    [$status, $deactivateJson] = $apiRequest('POST', '/api/devices/' . rawurlencode($sensorId) . '/status', ['active' => false]);
    smokeAssert($status === 200, 'admin deactivates sensor (got ' . $status . ' ' . substr(json_encode($deactivateJson), 0, 180) . ')');
    [$status] = $deviceRequest('GET', '/api/device/commands', $sensorToken);
    smokeAssert($status === 401, 'inactive device token is rejected with 401');
    [$status] = $apiRequest('POST', '/api/devices/' . rawurlencode($sensorId) . '/status', ['active' => true]);
    smokeAssert($status === 200, 'admin reactivates sensor');
    [$status] = $deviceRequest('GET', '/api/device/commands', $sensorToken);
    smokeAssert($status === 200, 'reactivated device token works again');

    [$status, $rotated] = $apiRequest('POST', '/api/devices/' . rawurlencode($tempId) . '/rotate-token', []);
    smokeAssert($status === 200 && ($rotated['ok'] ?? false) === true, 'admin rotates temporary device token');
    $newTempToken = (string) ($rotated['token'] ?? '');
    smokeAssert($newTempToken !== '' && $newTempToken !== $tempToken, 'rotated token differs from old token');
    [$status] = $deviceRequest('GET', '/api/device/commands', $tempToken);
    smokeAssert($status === 401, 'old token is rejected immediately after rotation');
    [$status] = $deviceRequest('GET', '/api/device/commands', $newTempToken);
    smokeAssert($status === 200, 'new token is accepted after rotation');
    [$status, $deactivateTempJson] = $apiRequest('POST', '/api/devices/' . rawurlencode($tempId) . '/status', ['active' => false]);
    smokeAssert($status === 200, 'temporary device deactivated at end of token lifecycle check (got ' . $status . ' ' . substr(json_encode($deactivateTempJson), 0, 180) . ')');
    [$status] = $deviceRequest('GET', '/api/device/commands', $newTempToken);
    smokeAssert($status === 401, 'deactivated rotated token is rejected with 401');

    // ------------------------------------------------------------------
    // Readings retention setup + numeric validation
    // ------------------------------------------------------------------
    $stmt = $db->prepare('INSERT INTO sensor_readings (device_id, module, metric, value, recorded_at) VALUES (?, ?, ?, ?, ?)');
    $module = 'irrigation';
    $metric = 'moisture';
    $oldValue = 1.1;
    $oldAt = date('Y-m-d H:i:s', time() - 20 * 86400);
    $stmt->bind_param('sssds', $sensorId, $module, $metric, $oldValue, $oldAt);
    $stmt->execute();
    $keptValue = 2.2;
    $keptAt = date('Y-m-d H:i:s', time() - 10 * 86400);
    $stmt->bind_param('sssds', $sensorId, $module, $metric, $keptValue, $keptAt);
    $stmt->execute();
    $stmt->close();
    smokeAssert((int) smokeDbValue($db, "SELECT COUNT(*) FROM sensor_readings WHERE device_id = '{$sensorId}'") === 2, 'seeded old and within-retention readings directly in temp DB');

    [$status, $reject] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'readings' => [['module' => 'irrigation', 'metric' => 'moisture', 'value' => 'not-a-number']],
    ]);
    smokeAssert($status === 422 && ($reject['accepted'] ?? null) === 0, 'non-numeric reading rejected with 422');
    smokeContains((string) ($reject['rejected'][0]['reason'] ?? ''), 'numeric', 'non-numeric rejection reason mentions numeric');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value = 1.1') === 0, 'retention prune removed 20-day-old reading (override=14 days)');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value = 2.2') === 1, 'retention prune kept 10-day-old reading');

    [$status, $reject] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'readings' => [['module' => 'irrigation', 'metric' => 'moisture', 'value' => 150]],
    ]);
    smokeAssert($status === 422, 'out-of-range reading rejected with 422');
    smokeContains((string) ($reject['rejected'][0]['reason'] ?? ''), 'outside allowed range', 'out-of-range reason reports bounds');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value >= 100') === 0, 'out-of-range value is rejected, never clamped/stored');

    [$status, $reject] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'readings' => [['module' => 'flood', 'metric' => 'level', 'value' => 50]],
    ]);
    smokeAssert($status === 422, 'telemetry for another module rejected with 422');
    smokeContains((string) ($reject['rejected'][0]['reason'] ?? ''), 'not bound', 'module binding rejection is explicit');

    [$status, $reject] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'readings' => [['module' => 'irrigation', 'metric' => 'bogus_metric', 'value' => 1]],
    ]);
    smokeAssert($status === 422, 'unknown metric rejected with 422');
    smokeContains((string) ($reject['rejected'][0]['reason'] ?? ''), 'Invalid module/metric', 'invalid module/metric rejection is explicit');

    [$status, $reject] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'device_time' => '2020-01-01T00:00:00Z',
        'readings' => [['module' => 'irrigation', 'metric' => 'moisture', 'value' => 41]],
    ]);
    smokeAssert($status === 422, 'excessive clock skew rejected with 422');
    smokeContains((string) ($reject['rejected'][0]['reason'] ?? ''), 'clock skew', 'clock skew rejection is explicit');

    // Hourly retention throttle: a stale old row must survive an ingest within the hour.
    $stmt = $db->prepare('INSERT INTO sensor_readings (device_id, module, metric, value, recorded_at) VALUES (?, ?, ?, ?, ?)');
    $old2Value = 3.3;
    $old2At = date('Y-m-d H:i:s', time() - 30 * 86400);
    $stmt->bind_param('sssds', $sensorId, $module, $metric, $old2Value, $old2At);
    $stmt->execute();
    $stmt->close();
    [$status] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'readings' => [['module' => 'irrigation', 'metric' => 'moisture', 'value' => 101]],
    ]);
    smokeAssert($status === 422, 'second invalid reading rejected');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value = 3.3') === 1, 'retention prune is throttled (old2 remains within the same hour)');

    $settingsJson = smokeReadJsonSetting($db, 'settings');
    $settingsJson['last_readings_prune_at'] = date(DATE_ATOM, time() - 7200);
    smokeWriteJsonSetting($db, 'settings', $settingsJson);
    $stmt = $db->prepare('INSERT INTO sensor_readings (device_id, module, metric, value, recorded_at) VALUES (?, ?, ?, ?, ?)');
    $old3Value = 4.4;
    $old3At = date('Y-m-d H:i:s', time() - 25 * 86400);
    $stmt->bind_param('sssds', $sensorId, $module, $metric, $old3Value, $old3At);
    $stmt->execute();
    $stmt->close();

    [$status, $ingest] = $deviceRequest('POST', '/api/device/telemetry', $sensorToken, [
        'readings' => [
            ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 42.5],
            ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 150],
            ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 43],
        ],
        'meta' => ['firmware' => 'smoke-fw-sensor', 'metadata' => ['zone' => 'smoke']],
    ]);
    smokeAssert($status === 202 && ($ingest['accepted'] ?? null) === 2 && count($ingest['rejected'] ?? []) === 1, 'partial valid telemetry returns 202 (2 accepted, 1 rejected)');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value IN (3.3, 4.4)') === 0, 'next retention window prunes all remaining expired rows');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value = 2.2') === 1, 'within-retention row survives pruning');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM sensor_readings WHERE device_id = ' . smokeQuote($db, $sensorId) . ' AND value IN (42.5, 43)') === 2, 'new valid readings persisted to sensor_readings');
    $lastSeen = (string) smokeDbValue($db, 'SELECT last_seen_at FROM devices WHERE id = ' . smokeQuote($db, $sensorId));
    smokeAssert($lastSeen !== '', 'telemetry updates device last_seen_at');
    smokeAssert((string) smokeDbValue($db, 'SELECT firmware FROM devices WHERE id = ' . smokeQuote($db, $sensorId)) === 'smoke-fw-sensor', 'telemetry meta firmware updates device row');

    [$status, $stateJson] = $apiRequest('GET', '/api/state');
    $state = $stateJson['state'] ?? [];
    smokeAssert($status === 200 && (float) ($state['irrigation']['moisture'] ?? -1) === 43.0, 'valid telemetry updates module state moisture');
    smokeAssert(! empty($state['irrigation']['last_reading_at']), 'valid telemetry updates module last_reading_at');
    smokeAssert(($state['deviceHealth']['modules']['irrigation']['stale'] ?? null) === false, 'deviceHealth reports module not stale after recent reading');
    $sensorHealth = null;
    foreach (($state['deviceHealth']['devices'] ?? []) as $healthDevice) {
        if (($healthDevice['id'] ?? null) === $sensorId) {
            $sensorHealth = $healthDevice;
            break;
        }
    }
    smokeAssert(is_array($sensorHealth) && $sensorHealth['online'] === true, 'deviceHealth marks recently seen device online');

    // ------------------------------------------------------------------
    // Command persistence across requests, poll/deliver/ack lifecycle
    // ------------------------------------------------------------------
    [$status, $enqueue] = $apiRequest('POST', '/api/devices/' . rawurlencode($actuatorId) . '/command', [
        'action' => 'pump_on',
        'payload' => ['reason' => 'smoke'],
    ]);
    smokeAssert($status === 200 && ($enqueue['ok'] ?? false) === true, 'admin enqueues pump_on command');
    $commandId = (string) ($enqueue['command_id'] ?? '');
    smokeAssert(strlen($commandId) === 40, 'enqueue returns command id');
    $dbRow = smokeDbRows($db, 'SELECT status, action, payload, module FROM device_commands WHERE id = ' . smokeQuote($db, $commandId));
    smokeAssert(count($dbRow) === 1 && $dbRow[0]['status'] === 'pending' && $dbRow[0]['action'] === 'pump_on' && $dbRow[0]['module'] === 'irrigation', 'command row persisted to device_commands table in a separate request');

    [$status, $poll] = $deviceRequest('GET', '/api/device/commands', $actuatorToken);
    smokeAssert($status === 200 && count($poll['commands'] ?? []) === 1 && ($poll['commands'][0]['id'] ?? '') === $commandId, 'separate device poll request sees persisted pending command');
    smokeAssert(($poll['commands'][0]['action'] ?? '') === 'pump_on', 'polled command carries action');

    [$status, $hist] = $apiRequest('GET', '/api/devices/' . rawurlencode($actuatorId) . '/readings');
    smokeAssert($status === 200 && ($hist['ok'] ?? false) === true, 'admin device readings endpoint succeeds');
    smokeAssert(isset($hist['device']['id']) && ! array_key_exists('token_hash', $hist['device']), 'device readings response returns device without token_hash');
    $histCommands = $hist['commands'] ?? [];
    smokeAssert(count($histCommands) === 1 && ($histCommands[0]['id'] ?? '') === $commandId, 'admin command history shows persisted command across requests');

    [$status, $emptyTelemetry] = $deviceRequest('POST', '/api/device/telemetry', $actuatorToken, [
        'readings' => [],
        'meta' => ['firmware' => 'smoke-fw-actuator'],
    ]);
    smokeAssert($status === 422 && ($emptyTelemetry['ok'] ?? true) === false, 'telemetry without readings is rejected with 422');

    [$status, $deliver] = $deviceRequest('POST', '/api/device/telemetry', $actuatorToken, [
        'readings' => [
            ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 44],
        ],
        'meta' => ['firmware' => 'smoke-fw-actuator'],
    ]);
    smokeAssert($status === 202 && count($deliver['commands'] ?? []) === 1 && ($deliver['commands'][0]['id'] ?? '') === $commandId, 'telemetry response piggybacks pending command');
    smokeAssert((string) smokeDbValue($db, 'SELECT status FROM device_commands WHERE id = ' . smokeQuote($db, $commandId)) === 'delivered', 'delivered command status persisted');
    smokeAssert(smokeDbValue($db, 'SELECT delivered_at FROM device_commands WHERE id = ' . smokeQuote($db, $commandId)) !== null, 'delivered command stores delivered_at');
    [$status, $pollAfter] = $deviceRequest('GET', '/api/device/commands', $actuatorToken);
    smokeAssert($status === 200 && count($pollAfter['commands'] ?? []) === 0, 'delivered command is no longer returned as pending');

    [$status, $ack] = $deviceRequest('POST', '/api/device/commands/' . rawurlencode($commandId) . '/ack', $actuatorToken, [
        'status' => 'acked',
        'result' => ['relay' => 'on'],
    ]);
    smokeAssert($status === 200 && ($ack['ok'] ?? false) === true, 'device acknowledges command');
    $ackedRow = smokeDbRows($db, 'SELECT status, acked_at, result FROM device_commands WHERE id = ' . smokeQuote($db, $commandId));
    smokeAssert(($ackedRow[0]['status'] ?? '') === 'acked' && $ackedRow[0]['acked_at'] !== null && str_contains((string) $ackedRow[0]['result'], 'relay'), 'ack status, timestamp and result persisted');

    [$status, $stateJson] = $apiRequest('GET', '/api/state');
    smokeAssert($status === 200 && ($stateJson['state']['irrigation']['pump'] ?? null) === true && ($stateJson['state']['irrigation']['auto'] ?? null) === false, 'acked pump_on applies physical effect to module state');
    smokeAssert(($stateJson['state']['device_commands'] ?? null) === null || isset($stateJson['state']['device_commands']), 'state request succeeds after ack');

    [$status, $dupAck] = $deviceRequest('POST', '/api/device/commands/' . rawurlencode($commandId) . '/ack', $actuatorToken, ['status' => 'acked']);
    smokeAssert($status === 422 && str_contains((string) ($dupAck['error'] ?? ''), 'already finalized'), 'duplicate ack is rejected with 422');

    [$status, $wrongAck] = $deviceRequest('POST', '/api/device/commands/' . rawurlencode($commandId) . '/ack', $sensorToken, ['status' => 'acked']);
    smokeAssert($status === 422, 'ack from a different device is rejected');

    // ------------------------------------------------------------------
    // Finalized command pruning: keep newest 200 per device + all pending/delivered
    // ------------------------------------------------------------------
    $notificationsBefore = count(($apiRequest('GET', '/api/state')[1]['state']['notifications'] ?? []));
    for ($i = 0; $i < 205; $i++) {
        $id = sprintf('smokefin%03d', $i);
        $created = date('Y-m-d H:i:s', strtotime('2020-01-01 00:00:00 UTC') + $i);
        smokeInsertCommand($db, $id, $actuatorId, 'acked', $created);
    }
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM device_commands WHERE device_id = ' . smokeQuote($db, $actuatorId) . " AND status IN ('acked','failed','expired')") === 206, 'temp DB seeded 206 finalized commands for actuator');
    [$status, $pendingEnqueue] = $apiRequest('POST', '/api/devices/' . rawurlencode($actuatorId) . '/command', [
        'action' => 'pump_off',
        'payload' => [],
    ]);
    $pendingCommandId = (string) ($pendingEnqueue['command_id'] ?? '');
    smokeAssert($status === 200 && $pendingCommandId !== '', 'admin enqueues pending command before pruning');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM device_commands WHERE device_id = ' . smokeQuote($db, $actuatorId) . " AND status IN ('acked','failed','expired')") === 200, 'finalized command history capped at newest 200 per device');
    smokeAssert((int) smokeDbValue($db, 'SELECT COUNT(*) FROM device_commands WHERE id = ' . smokeQuote($db, 'smokefin000')) === 0 && (int) smokeDbValue($db, 'SELECT COUNT(*) FROM device_commands WHERE id = ' . smokeQuote($db, 'smokefin204')) === 1, 'oldest finalized commands dropped, newest retained');
    smokeAssert((string) smokeDbValue($db, 'SELECT status FROM device_commands WHERE id = ' . smokeQuote($db, $pendingCommandId)) === 'pending', 'pending command is retained even though finalized history is full');
    smokeAssert((string) smokeDbValue($db, 'SELECT status FROM device_commands WHERE id = ' . smokeQuote($db, $commandId)) === 'acked', 'recent acked command retained');
    [$status, $stateJson] = $apiRequest('GET', '/api/state');
    smokeAssert($status === 200, 'state read after pruning succeeds');
    $notificationsAfter = count(($apiRequest('GET', '/api/state')[1]['state']['notifications'] ?? []));
    smokeAssert($notificationsAfter === $notificationsBefore, 'pruning finalized commands emits no notifications (' . $notificationsBefore . ' -> ' . $notificationsAfter . ')');

    // ------------------------------------------------------------------
    // Paused simulation: staleness, expiry sweep, autopilot still run
    // ------------------------------------------------------------------
    [$status, $saved] = $apiRequest('POST', '/api/settings', [
        'simulation_enabled' => false,
        'module_modes' => ['flood' => 'hardware', 'irrigation' => 'hardware', 'environment' => 'simulation'],
        'max_silence_seconds' => 30,
    ]);
    smokeAssert($status === 200 && ($saved['ok'] ?? false) === true, 'admin pauses simulation and switches flood/irrigation to hardware mode');
    [$status, $stateJson] = $apiRequest('GET', '/api/state');
    $envTempBefore = (float) ($stateJson['state']['environment']['temperature'] ?? 0);
    $envHumidityBefore = (int) ($stateJson['state']['environment']['humidity'] ?? 0);

    $irrigationJson = smokeReadJsonSetting($db, 'irrigation');
    $irrigationJson['last_reading_at'] = date(DATE_ATOM, time() - 600);
    $irrigationJson['was_stale'] = false;
    smokeWriteJsonSetting($db, 'irrigation', $irrigationJson);

    [$status, $tickJson] = $apiRequest('POST', '/api/tick', []);
    smokeAssert($status === 200, 'tick while simulation paused succeeds (got ' . $status . ' ' . substr(json_encode($tickJson), 0, 200) . ')');
    [$status, $ticked1] = $apiRequest('GET', '/api/state');
    $stateAfterTick1 = $ticked1['state'] ?? [];
    smokeAssert(($stateAfterTick1['deviceHealth']['modules']['irrigation']['stale'] ?? null) === true, 'hardware module becomes stale while simulation is paused');
    $silentNotifications = array_values(array_filter(
        $stateAfterTick1['notifications'] ?? [],
        static fn (array $item): bool => str_contains((string) ($item['message'] ?? ''), 'device silent'),
    ));
    smokeAssert(count($silentNotifications) === 1, 'staleness emits exactly one notification on transition');
    $totalNotificationsAfterTick1 = count($stateAfterTick1['notifications'] ?? []);
    smokeAssert((float) ($stateAfterTick1['environment']['temperature'] ?? 0) === $envTempBefore && (int) ($stateAfterTick1['environment']['humidity'] ?? 0) === $envHumidityBefore, 'simulation-mode environment readings do not advance while simulation is paused');

    [$status] = $apiRequest('POST', '/api/tick', []);
    smokeAssert($status === 200, 'second paused tick succeeds');
    [$status, $ticked2] = $apiRequest('GET', '/api/state');
    $silentAgain = array_values(array_filter(
        $ticked2['state']['notifications'] ?? [],
        static fn (array $item): bool => str_contains((string) ($item['message'] ?? ''), 'device silent'),
    ));
    smokeAssert(count($silentAgain) === 1, 'repeated stale tick does not emit a duplicate staleness notification');
    smokeAssert(count($ticked2['state']['notifications'] ?? []) === $totalNotificationsAfterTick1, 'repeated paused tick emits no new staleness notifications');

    // Expiry sweep while simulation is paused.
    $expiredAt = date('Y-m-d H:i:s', time() - 300);
    smokeDbExec($db, 'UPDATE device_commands SET expires_at = ' . smokeQuote($db, $expiredAt) . ' WHERE id = ' . smokeQuote($db, $pendingCommandId));
    [$status] = $apiRequest('POST', '/api/tick', []);
    smokeAssert($status === 200, 'paused tick runs expired-command sweep');
    smokeAssert((string) smokeDbValue($db, 'SELECT status FROM device_commands WHERE id = ' . smokeQuote($db, $pendingCommandId)) === 'expired', 'expired pending command marked expired while simulation paused');
    [$status, $ticked3] = $apiRequest('GET', '/api/state');
    $expiredNotifications = array_filter(
        $ticked3['state']['notifications'] ?? [],
        static fn (array $item): bool => str_contains((string) ($item['message'] ?? ''), 'expired without ack'),
    );
    smokeAssert(count($expiredNotifications) >= 1, 'command expiry records a notification');
    [$status, $pollExpired] = $deviceRequest('GET', '/api/device/commands', $actuatorToken);
    smokeAssert($status === 200 && count($pollExpired['commands'] ?? []) === 0, 'expired command is no longer offered to device');

    // Autopilot while simulation is paused: low moisture + auto should enqueue pump_on.
    $irrigationJson = smokeReadJsonSetting($db, 'irrigation');
    $irrigationJson['moisture'] = 10;
    $irrigationJson['minimum'] = 30;
    $irrigationJson['stop_at'] = 62;
    $irrigationJson['pump'] = false;
    $irrigationJson['auto'] = true;
    $irrigationJson['was_stale'] = false;
    $irrigationJson['last_reading_at'] = date(DATE_ATOM);
    smokeWriteJsonSetting($db, 'irrigation', $irrigationJson);
    [$status] = $apiRequest('POST', '/api/tick', []);
    smokeAssert($status === 200, 'paused tick runs hardware auto-pilot');
    $autoCommands = smokeDbRows($db, 'SELECT id, action, status FROM device_commands WHERE device_id = ' . smokeQuote($db, $actuatorId) . " AND action = 'pump_on' AND status = 'pending'");
    smokeAssert(count($autoCommands) >= 1, 'hardware auto-pilot enqueues pump_on command while simulation paused');

    // ------------------------------------------------------------------
    // Admin pages, detail endpoint and role restrictions
    // ------------------------------------------------------------------
    [$status, $sensorReadings] = $apiRequest('GET', '/api/devices/' . rawurlencode($sensorId) . '/readings?metric=moisture');
    smokeAssert($status === 200 && ! array_key_exists('token_hash', $sensorReadings['device'] ?? ['token_hash' => true]), 'device readings endpoint omits token_hash');
    smokeAssert(count($sensorReadings['readings'] ?? []) === 3, 'device readings endpoint returns retained + new readings for sensor');
    $readingMetrics = array_unique(array_column($sensorReadings['readings'] ?? [], 'metric'));
    smokeAssert($readingMetrics === ['moisture'], 'metric filter returns only requested metric');

    [$status, $actReadings] = $apiRequest('GET', '/api/devices/' . rawurlencode($actuatorId) . '/readings');
    $actCommandIds = array_column($actReadings['commands'] ?? [], 'id');
    smokeAssert($status === 200 && in_array($commandId, $actCommandIds, true), 'device readings endpoint returns recent command history');
    smokeAssert(count($actReadings['commands'] ?? []) <= 10, 'command history is limited to 10 recent commands');

    $devicesPage = smokeHttp('GET', $baseUrl . '/devices', null, [], $cookieFile);
    smokeAssert($devicesPage['status'] === 200, 'admin /devices page loads');
    smokeContains($devicesPage['body'], 'Smoke Soil Sensor', 'devices page lists provisioned sensor');
    smokeContains($devicesPage['body'], 'Smoke Pump Actuator', 'devices page lists provisioned actuator');
    smokeContains($devicesPage['body'], 'Last Seen', 'devices page includes Last Seen column');
    smokeContains($devicesPage['body'], 'badge bg-success', 'devices page renders server-side health badge');
    smokeContains($devicesPage['body'], 'detail-readings-chart', 'devices page includes detail readings chart markup');
    smokeContains($devicesPage['body'], 'Command history', 'devices page includes command history markup');
    smokeAssert(! str_contains($devicesPage['body'], 'token_hash'), 'devices page never exposes token_hash');

    $dashboardAfter = smokeHttp('GET', $baseUrl . '/dashboard', null, [], $cookieFile);
    smokeAssert($dashboardAfter['status'] === 200 && ! str_contains($dashboardAfter['body'], 'token_hash'), 'dashboard reload works and still hides token_hash');

    $unauth = smokeHttp('GET', $baseUrl . '/devices', null, [], '');
    smokeAssert($unauth['status'] === 302 && str_contains($unauth['headers'], '/login'), 'unauthenticated /devices redirects to login');

    // Staff login: cannot access admin device management/API.
    $staffLoginPage = smokeHttp('GET', $baseUrl . '/login', null, [], $staffCookieFile);
    $staffCsrf = smokeCsrfFromHtml($staffLoginPage['body']);
    $staffLogin = smokeHttp(
        'POST',
        $baseUrl . '/login',
        http_build_query(['csrf_test_name' => $staffCsrf, 'username' => 'staff', 'password' => 'staff123']),
        ['Content-Type: application/x-www-form-urlencoded'],
        $staffCookieFile,
    );
    smokeAssert(in_array($staffLogin['status'], [302, 303], true), 'staff login succeeds (got ' . $staffLogin['status'] . ')');
    $staffDashboard = smokeHttp('GET', $baseUrl . '/dashboard', null, [], $staffCookieFile);
    smokeAssert($staffDashboard['status'] === 200, 'staff dashboard loads');
    smokeContains($staffDashboard['body'], 'DEVICES ONLINE', 'staff dashboard includes DEVICES ONLINE metric');
    $staffCsrf = smokeCsrfFromHtml($staffDashboard['body']);
    $staffPost = smokeHttp('POST', $baseUrl . '/api/devices', json_encode(['name' => 'Blocked', 'type' => 'sensor_node']), [
        'Accept: application/json',
        'Content-Type: application/json',
        'X-Requested-With: XMLHttpRequest',
        'X-CSRF-TOKEN: ' . $staffCsrf,
    ], $staffCookieFile);
    smokeAssert($staffPost['status'] === 403, 'staff cannot provision devices (403)');
    $staffDevicesPage = smokeHttp('GET', $baseUrl . '/devices', null, [], $staffCookieFile);
    smokeAssert($staffDevicesPage['status'] === 403, 'staff cannot open admin /devices page (403)');

    // Resident login: cannot open admin devices page.
    $residentLoginPage = smokeHttp('GET', $baseUrl . '/login', null, [], $residentCookieFile);
    $residentCsrf = smokeCsrfFromHtml($residentLoginPage['body']);
    $residentLogin = smokeHttp(
        'POST',
        $baseUrl . '/login',
        http_build_query(['csrf_test_name' => $residentCsrf, 'username' => 'resident', 'password' => 'resident123']),
        ['Content-Type: application/x-www-form-urlencoded'],
        $residentCookieFile,
    );
    smokeAssert(in_array($residentLogin['status'], [302, 303], true), 'resident login succeeds (got ' . $residentLogin['status'] . ')');
    $residentDevicesPage = smokeHttp('GET', $baseUrl . '/devices', null, [], $residentCookieFile);
    smokeAssert($residentDevicesPage['status'] === 403, 'resident cannot open admin /devices page (403)');

    echo "\nSMOKE OK â€” {$passed} assertions passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "\nSMOKE FAIL â€” " . $error->getMessage() . "\n");
    if (is_file($serverLog)) {
        $logTail = trim((string) file_get_contents($serverLog));
        if ($logTail !== '') {
            fwrite(STDERR, "--- server log (tail) ---\n" . implode("\n", array_slice(preg_split('/\R/', $logTail) ?: [], -40)) . "\n");
        }
    }
    $exitCode = 1;
} finally {
    if (is_resource($serverProcess)) {
        proc_terminate($serverProcess);
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($serverProcess);
            if (! $status['running']) {
                break;
            }
            usleep(50_000);
        }
        if (proc_get_status($serverProcess)['running']) {
            // proc_terminate on Windows should have ended the process; close is best-effort.
            @proc_terminate($serverProcess, 9);
        }
        @proc_close($serverProcess);
    }
    if ($db instanceof mysqli) {
        @$db->close();
    }
    if ($master instanceof mysqli) {
        if ($tempCreated) {
            try {
                $master->query("DROP DATABASE IF EXISTS `{$dbName}`");
            } catch (Throwable) {
                // cleanup best-effort
            }
        }
        @$master->close();
    }
    smokeRemoveTree($tmpDir);
}

exit($exitCode ?? 0);
