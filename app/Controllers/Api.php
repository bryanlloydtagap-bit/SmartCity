<?php

namespace App\Controllers;

use App\Services\DeviceAuthService;
use App\Services\DeviceCommandService;
use App\Services\DeviceHealthService;
use App\Services\DeviceTelemetryService;
use App\Services\NotificationService;
use App\Services\FarmProductService;
use App\Services\SimulationService;
use App\Services\StateEvents;
use App\Services\UserService;
use App\Services\RobotArmService;

final class Api extends BaseController
{
    private function json(array $data, int $status = 200)
    {
        return $this->response->setStatusCode($status)->setJSON($data + ['csrf' => csrf_hash()]);
    }

    /**
     * Normalise an optional product image (URL or local asset path).
     *
     * @return string|null|false Normalised value, null when omitted, false when invalid.
     */
    private function normalizeImage(mixed $image): string|null|false
    {
        if ($image === null) {
            return null;
        }
        $image = trim((string) $image);
        if ($image === '') {
            return null;
        }
        if (filter_var($image, FILTER_VALIDATE_URL) || preg_match('#^/[\w\-./]+\.(?:png|jpe?g|gif|webp|svg)$#i', $image)) {
            return $image;
        }

        return false;
    }

    private function stateForCurrentRole(): array
    {
        $state = (new SimulationService())->state();
        $state['robot'] = (new RobotArmService())->stateWithConfig();
        unset($state['users']);
        if (session('role') === 'resident') {
            $userId = (string) session('userId');
            $state['orders'] = array_values(array_filter($state['orders'], static fn ($order): bool => $order['customer_id'] === $userId));
            $state['subscriptions'] = [$userId => $state['subscriptions'][$userId] ?? []];
            $state['notifications'] = (new NotificationService())->forCustomer($userId);
        }
        foreach ($state['devices'] ?? [] as $deviceId => $device) {
            unset($state['devices'][$deviceId]['token_hash']);
        }
        $state['deviceHealth'] = (new DeviceHealthService())->summary($state);
        return $state;
    }

    public function state() { return $this->json(['state' => $this->stateForCurrentRole()]); }

    public function tick()
    {
        (new SimulationService())->tick();
        return $this->json(['state' => $this->stateForCurrentRole()]);
    }

    public function command(string $module)
    {
        $data = $this->request->getJSON(true) ?? [];
        $result = (new SimulationService())->command($module, (string) ($data['action'] ?? ''), $data['value'] ?? null);
        if (! $result['ok']) return $this->json($result, 422);
        return $this->json(['ok' => true, 'state' => $this->stateForCurrentRole()]);
    }

    public function recordHarvest()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['product_id' => 'required|alpha_dash|max_length[40]', 'quantity' => 'required|is_natural_no_zero|less_than_equal_to[500]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $source = (string) ($data['source'] ?? 'manual');
        if (! in_array($source, ['manual', 'robot_pick'], true)) return $this->json(['error' => 'Choose manual or robot_pick as the harvest source.'], 422);
        $decisionId = isset($data['decision_id']) && is_string($data['decision_id']) ? trim($data['decision_id']) : null;
        if ($decisionId !== null && $decisionId !== '' && ! preg_match('/^[A-Za-z0-9._:-]{4,80}$/', $decisionId)) {
            return $this->json(['error' => 'Decision id must be 4-80 characters (letters, numbers, . _ : -).'], 422);
        }
        if ($decisionId === '') $decisionId = null;
        $result = (new FarmProductService())->harvest($data['product_id'], (int) $data['quantity'], (string) session('userId'), $source, $decisionId);
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function updateInventory(string $productId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (isset($data['stock']) && ! is_int($data['stock'])) return $this->json(['error' => 'Stock must be a whole number.'], 422);
        if (isset($data['price']) && (! is_numeric($data['price']) || (float) $data['price'] < 0)) return $this->json(['error' => 'Price cannot be negative.'], 422);
        $result = (new FarmProductService())->updateInventory(
            $productId,
            isset($data['stock']) ? (int) $data['stock'] : null,
            isset($data['price']) ? (float) $data['price'] : null,
        );
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function updateProductDetails(string $productId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['description' => 'required|max_length[500]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $image = $this->normalizeImage($data['image'] ?? null);
        if ($image === false) return $this->json(['error' => 'Image must be a URL or a local image path.'], 422);
        $result = (new FarmProductService())->updateDetails($productId, (string) $data['description'], $image);
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function archiveProduct(string $productId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! is_bool($data['archived'] ?? null)) return $this->json(['error' => 'Archive status must be true or false.'], 422);
        $result = (new FarmProductService())->archive($productId, $data['archived']);
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function createProduct()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['name' => 'required|min_length[2]|max_length[80]', 'price' => 'required|is_numeric|greater_than_equal_to[0]', 'stock' => 'required|is_natural', 'description' => 'max_length[500]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $image = $this->normalizeImage($data['image'] ?? null);
        if ($image === false) return $this->json(['error' => 'Image must be a URL or a local image path.'], 422);
        $result = (new FarmProductService())->createProduct(
            trim((string) $data['name']),
            (float) $data['price'],
            (int) $data['stock'],
            (string) ($data['description'] ?? ''),
            $image
        );
        return $this->json($result, $result['ok'] ? 201 : 409);
    }

    public function placeOrder()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['product_id' => 'required|alpha_dash|max_length[40]', 'quantity' => 'required|is_natural_no_zero|less_than_equal_to[500]', 'type' => 'required|in_list[order,reservation]', 'payment_method' => 'required|in_list[GCash,Maya,Cash]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $reference = trim((string) ($data['payment_reference'] ?? ''));
        $method = $data['payment_method'];
        if ($method !== 'Cash' && $reference === '') return $this->json(['error' => 'Enter the payment reference number from your ' . $method . ' payment.'], 422);
        $account = trim((string) ($data['payment_account'] ?? ''));
        $result = (new FarmProductService())->placeOrder($data['product_id'], (int) $data['quantity'], $data['type'], (string) session('userId'), $method, $reference !== '' ? $reference : null, ($data['payment_proof'] ?? null) !== null ? (string) $data['payment_proof'] : null, $account !== '' ? $account : null);
        return $this->json($result, $result['ok'] ? 201 : 422);
    }

    public function orderPayment(string $orderId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['method' => 'required|in_list[GCash,Maya,Cash]', 'reference' => 'required|max_length[60]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new FarmProductService())->addPayment($orderId, $data['method'], trim((string) $data['reference']), isset($data['proof']) ? (string) $data['proof'] : null, (string) session('userId'), session('role') !== 'resident');
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function orderStatus(string $orderId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['status' => 'required|max_length[30]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new FarmProductService())->updateOrder($orderId, $data['status'], (string) session('userId'), session('role') !== 'resident');
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function subscription()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['product_id' => 'required|alpha_dash|max_length[40]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        if (! is_bool($data['enabled'] ?? null)) return $this->json(['error' => 'Choose whether to enable the availability alert.'], 422);
        $result = (new FarmProductService())->watch((string) session('userId'), $data['product_id'], $data['enabled']);
        return $this->json($result, $result['ok'] ? 200 : 404);
    }

    public function robotEmergencyStop()
    {
        $actor = (string) (session('user') ?? 'Operator');
        $result = (new RobotArmService())->emergencyStop($actor);
        return $this->json([
            'ok' => true,
            'arm_notified' => (bool) ($result['arm_notified'] ?? false),
            'state' => $this->stateForCurrentRole(),
        ]);
    }

    public function robotResetStop()
    {
        $actor = (string) (session('user') ?? 'Administrator');
        $result = (new RobotArmService())->resetStop($actor);
        if (! $result['ok']) return $this->json($result, 422);
        return $this->json([
            'ok' => true,
            'already_clear' => (bool) ($result['already_clear'] ?? false),
            'arm_notified' => (bool) ($result['arm_notified'] ?? false),
            'state' => $this->stateForCurrentRole(),
        ]);
    }

    public function robotSimulate()
    {
        $actor = (string) (session('user') ?? 'Operator');
        $result = (new RobotArmService())->simulateDetection($actor);
        if (! $result['ok']) return $this->json($result, (int) ($result['status'] ?? 422));
        return $this->json([
            'ok' => true,
            'simulated' => (bool) ($result['simulated'] ?? false),
            'decision' => $result['decision'] ?? null,
            'state' => $this->stateForCurrentRole(),
        ]);
    }

    public function readNotification(string $id)
    {
        $result = (new NotificationService())->markRead($id, (string) session('role'), (string) session('userId'));
        return $this->json($result, $result['ok'] ? 200 : 404);
    }

    public function saveSettings()
    {
        $data = $this->request->getJSON(true) ?? [];
        $simulation = new SimulationService();
        foreach (['flood', 'irrigation'] as $module) {
            if (! isset($data[$module])) continue;
            $result = $simulation->command($module, 'thresholds', $data[$module]);
            if (! $result['ok']) return $this->json($result, 422);
        }
        if (isset($data['simulation_enabled']) && ! is_bool($data['simulation_enabled'])) return $this->json(['error' => 'Simulation status must be true or false.'], 422);
        if (isset($data['tick_seconds']) && (! is_int($data['tick_seconds']) || $data['tick_seconds'] < 2 || $data['tick_seconds'] > 30)) return $this->json(['error' => 'Simulation interval must be between 2 and 30 seconds.'], 422);
        if (isset($data['module_modes']) && is_array($data['module_modes'])) {
            foreach ($data['module_modes'] as $module => $mode) {
                if (! in_array($module, ['flood', 'irrigation', 'environment'], true)) {
                    return $this->json(['error' => "Invalid module: {$module}."], 422);
                }
                if (! in_array($mode, ['simulation', 'hardware'], true)) {
                    return $this->json(['error' => "Invalid mode for {$module}: must be 'simulation' or 'hardware'."], 422);
                }
            }
        }
        if (isset($data['max_silence_seconds']) && (! is_int($data['max_silence_seconds']) || $data['max_silence_seconds'] < 30 || $data['max_silence_seconds'] > 3600)) {
            return $this->json(['error' => 'Staleness threshold must be between 30 and 3600 seconds.'], 422);
        }
        (new \App\Services\Storage\DatabaseStateStore())->transact(static function (array &$state) use ($data): void {
            foreach (['simulation_enabled', 'tick_seconds', 'max_silence_seconds'] as $key) {
                if (array_key_exists($key, $data)) $state['settings'][$key] = $data[$key];
            }
            if (isset($data['module_modes']) && is_array($data['module_modes'])) {
                $state['settings']['module_modes'] = array_merge($state['settings']['module_modes'] ?? [], $data['module_modes']);
            }
            StateEvents::activity($state, 'System settings updated.', 'settings');
        });
        return $this->json(['ok' => true, 'state' => $this->stateForCurrentRole()]);
    }

    public function createUser()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['name' => 'required|min_length[2]|max_length[80]', 'username' => 'required|alpha_numeric|min_length[3]|max_length[30]', 'password' => 'required|min_length[8]|max_length[100]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $role = 'personnel';
        $result = (new UserService())->create(trim($data['username']), trim($data['name']), $data['password'], $role);
        return $this->json($result, $result['ok'] ? 201 : 409);
    }

    public function userStatus(string $id)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! is_bool($data['active'] ?? null)) return $this->json(['error' => 'Account status must be true or false.'], 422);
        $result = (new UserService())->setActive($id, $data['active']);
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    // ------------------------------------------------------------------
    // Device management (admin only)
    // ------------------------------------------------------------------

    public function createDevice()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['name' => 'required|min_length[2]|max_length[80]', 'type' => 'required|in_list[sensor_node,actuator,camera,vision_bridge,arm]', 'module' => 'permit_empty|in_list[flood,irrigation,environment,robot]', 'location' => 'permit_empty|max_length[120]', 'display_order' => 'permit_empty|is_natural'])) {
            return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        }

        $auth = new DeviceAuthService();
        $result = $auth->provisionDevice($data);

        if (! $result['ok']) {
            return $this->json(['error' => $result['error']], 422);
        }

        // Return device info + token (token shown ONCE)
        return $this->json([
            'ok' => true,
            'device' => $result['device'],
            'token' => $result['token'],
            'state' => $this->stateForCurrentRole(),
        ], 201);
    }

    public function deviceStatus(string $id)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! is_bool($data['active'] ?? null)) return $this->json(['error' => 'Status must be true or false.'], 422);

        $auth = new DeviceAuthService();
        $result = $auth->setDeviceStatus($id, $data['active']);

        return $this->json($result + ['state' => $this->stateForCurrentRole()], $result['ok'] ? 200 : 422);
    }

    public function rotateDeviceToken(string $id)
    {
        $auth = new DeviceAuthService();
        $result = $auth->rotateToken($id);

        if (! $result['ok']) {
            return $this->json(['error' => $result['error']], 422);
        }

        return $this->json([
            'ok' => true,
            'token' => $result['token'],
            'state' => $this->stateForCurrentRole(),
        ]);
    }

    public function deviceCommand(string $id)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['action' => 'required|max_length[40]', 'payload' => 'permit_empty'])) {
            return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        }

        $device = (new DeviceAuthService())->getDevice($id);
        if ($device === null) {
            return $this->json(['error' => 'Device not found.'], 404);
        }
        if (! $device['active']) {
            return $this->json(['error' => 'Device is inactive.'], 422);
        }
        $module = $device['module'] ?? null;
        if ($module === null) {
            return $this->json(['error' => 'Device is not bound to a module.'], 422);
        }

        $cmd = new DeviceCommandService();
        $result = $cmd->enqueueCommand($id, $module, [
            'action' => $data['action'],
            'payload' => $data['payload'] ?? [],
            'expires_seconds' => 60,
        ]);

        return $this->json($result + ['state' => $this->stateForCurrentRole()], $result['ok'] ? 200 : 422);
    }

    public function deviceReadings(string $id)
    {
        $from = $this->request->getGet('from');
        $to = $this->request->getGet('to');
        $metric = $this->request->getGet('metric');

        $device = (new DeviceAuthService())->getDevice($id);
        if ($device === null) {
            return $this->json(['error' => 'Device not found.'], 404);
        }

        $cmd = new DeviceCommandService();
        $readings = $cmd->getDeviceReadings($id, $from, $to, $metric);
        $commands = $cmd->getCommandHistory($id, 10);

        return $this->json([
            'ok' => true,
            'device' => $device,
            'readings' => $readings,
            'commands' => $commands,
        ]);
    }
}
