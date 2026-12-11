<?php

namespace App\Services\Storage;

use App\Services\Contracts\StateStore;
use RuntimeException;

final class JsonStateStore implements StateStore
{
    private string $path;
    private string $lockPath;

    public function __construct(?string $path = null)
    {
        $directory = WRITEPATH . 'state';
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the Smart City state folder.');
        }

        $this->path = $path ?? $directory . DIRECTORY_SEPARATOR . 'city-state.json';
        $this->lockPath = $this->path . '.lock';
    }

    public function read(): array
    {
        return $this->transact(static fn (array &$state): array => $state);
    }

    public function transact(callable $operation): mixed
    {
        $lock = fopen($this->lockPath, 'c+');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Unable to lock Smart City state.');
        }

        try {
            $state = $this->load();
            $result = $operation($state);
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($this->path, $json, LOCK_EX) === false) {
                throw new RuntimeException('Unable to save Smart City state.');
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function load(): array
    {
        if (is_file($this->path)) {
            $contents = file_get_contents($this->path);
            $state = is_string($contents) ? json_decode($contents, true) : null;
            if (is_array($state) && isset($state['users'], $state['parking'])) {
                $state['environment'] ??= ['temperature' => 26.4, 'humidity' => 68, 'history' => []];
                $state['greenhouse'] ??= ['temperature' => 27.1, 'humidity' => 72, 'light' => 64, 'fan' => false, 'history' => []];
                $state['products'] ??= self::defaultProducts();
                $state['crop_harvest'] ??= self::defaultCropReadiness();
                $state['harvests'] ??= [];
                $state['orders'] ??= [];
                $state['subscriptions'] ??= [];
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
                    if (($user['department'] ?? '') === 'Waste Management') $user['department'] = 'Farm Waste';
                    if (($user['department'] ?? '') === 'Public') $user['department'] = 'Community';
                    if (in_array(($user['department'] ?? ''), ['Flood Control', 'Traffic Management', 'Streetlight Management'], true)) $user['department'] = 'Farm Monitoring';
                    if (($user['department'] ?? '') === 'Greenhouse Management') $user['department'] = 'Greenhouse';
                }
                unset($user);
                return $state;
            }
        }

        return $this->seed();
    }

    private function seed(): array
    {
        $users = [
            'admin-1' => ['id' => 'admin-1', 'username' => 'admin', 'name' => 'Farm Manager', 'role' => 'admin', 'department' => 'Administration', 'active' => true, 'password' => password_hash('admin123', PASSWORD_DEFAULT)],
            'staff-1' => ['id' => 'staff-1', 'username' => 'staff', 'name' => 'Farmer/Staff', 'role' => 'personnel', 'department' => 'Farm Waste', 'active' => true, 'password' => password_hash('staff123', PASSWORD_DEFAULT)],
            'resident-1' => ['id' => 'resident-1', 'username' => 'resident', 'name' => 'Customer', 'role' => 'resident', 'department' => 'Community', 'active' => true, 'password' => password_hash('resident123', PASSWORD_DEFAULT)],
        ];
        $slots = [];
        for ($i = 1; $i <= 16; $i++) {
            $slots[(string) $i] = ['number' => $i, 'status' => $i % 5 === 0 ? 'occupied' : 'available', 'reservation_id' => null];
        }
        $bins = [];
        $fillLevels = [88, 57, 92, 45, 76, 86];
        foreach (['North Crop Plot', 'Greenhouse Lane', 'Community Garden', 'Water Station', 'South Crop Plot', 'Farm Storage'] as $index => $name) {
            $id = 'bin-' . ($index + 1);
            $status = match ($index) { 0 => 'Pending', 2 => 'Assigned', 5 => 'In Progress', default => 'Clear' };
            $bins[$id] = ['id' => $id, 'name' => $name, 'fill' => $fillLevels[$index], 'status' => $status, 'assigned_to' => in_array($index, [2, 5], true) ? 'staff-1' : null, 'updated_at' => date(DATE_ATOM)];
        }
        $lights = [];
        for ($i = 1; $i <= 8; $i++) {
            $lights['light-' . $i] = ['id' => 'light-' . $i, 'name' => 'Streetlight ' . $i, 'on' => false, 'dimmed' => false];
        }

        return [
            'version' => 1,
            'users' => $users,
            'settings' => ['simulation_enabled' => true, 'tick_seconds' => 5],
            'parking' => ['slots' => $slots, 'barrier' => 'closed', 'reservations' => [], 'history' => []],
            'flood' => ['level' => 34, 'warn' => 60, 'critical' => 82, 'safe' => 40, 'pump' => false, 'auto' => true, 'alarm' => false, 'history' => [['time' => date(DATE_ATOM), 'level' => 34]]],
            'waste' => ['threshold' => 80, 'bins' => $bins, 'history' => []],
            'traffic' => ['phase' => 'NS_G', 'timer' => 7, 'base_seconds' => 7, 'north_south' => 2, 'east_west' => 1, 'auto' => true, 'pedestrian_waiting' => false, 'history' => []],
            'streetlights' => ['ambient' => 62, 'dark_threshold' => 35, 'motion' => false, 'auto' => true, 'schedule' => 'sunset-to-sunrise', 'energy_kwh' => 0.0, 'lights' => $lights, 'history' => []],
            'irrigation' => ['moisture' => 56, 'minimum' => 30, 'stop_at' => 62, 'pump' => false, 'auto' => true, 'water_litres' => 0, 'history' => []],
            'environment' => ['temperature' => 26.4, 'humidity' => 68, 'history' => []],
            'greenhouse' => ['temperature' => 27.1, 'humidity' => 72, 'light' => 64, 'fan' => false, 'history' => []],
            'products' => self::defaultProducts(),
            'crop_harvest' => self::defaultCropReadiness(),
            'harvests' => [],
            'orders' => [],
            'subscriptions' => [],
            'notifications' => [],
            'activity' => [],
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

    private static function defaultCropReadiness(): array
    {
        return ['camera_connected' => false, 'last_scan' => date(DATE_ATOM), 'readiness' => [
            'tomato' => ['ready' => 8, 'almost' => 5, 'not_ready' => 3],
            'pechay' => ['ready' => 6, 'almost' => 4, 'not_ready' => 2],
            'eggplant' => ['ready' => 3, 'almost' => 5, 'not_ready' => 4],
            'cucumber' => ['ready' => 0, 'almost' => 4, 'not_ready' => 6],
            'lettuce' => ['ready' => 2, 'almost' => 3, 'not_ready' => 5],
        ]];
    }
}
