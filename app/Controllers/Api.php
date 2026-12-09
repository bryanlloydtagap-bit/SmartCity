<?php

namespace App\Controllers;

use App\Services\NotificationService;
use App\Services\FarmProductService;
use App\Services\SimulationService;
use App\Services\StateEvents;
use App\Services\UserService;
use App\Services\WasteManagementService;

final class Api extends BaseController
{
    private function json(array $data, int $status = 200)
    {
        return $this->response->setStatusCode($status)->setJSON($data + ['csrf' => csrf_hash()]);
    }

    private function stateForCurrentRole(): array
    {
        $state = (new SimulationService())->state();
        if (session('role') === 'personnel') {
            $userId = (string) session('userId');
            $state['waste']['bins'] = array_filter($state['waste']['bins'], static fn ($bin): bool => $bin['assigned_to'] === $userId);
            $state['notifications'] = array_values(array_filter($state['notifications'], static fn ($item): bool => in_array($item['category'], ['Farm Waste', 'Waste'], true)));
            $state['activity'] = array_values(array_filter($state['activity'], static fn ($item): bool => $item['category'] === 'waste'));
            unset($state['users'], $state['parking'], $state['flood'], $state['traffic'], $state['streetlights'], $state['irrigation']);
        } elseif (session('role') === 'resident') {
            unset($state['users']);
            $userId = (string) session('userId');
            $state['orders'] = array_values(array_filter($state['orders'], static fn ($order): bool => $order['customer_id'] === $userId));
            $state['subscriptions'] = [$userId => $state['subscriptions'][$userId] ?? []];
            $state['notifications'] = (new NotificationService())->forCustomer($userId);
        } else {
            unset($state['users']);
        }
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

    public function scanCrops()
    {
        return $this->json((new FarmProductService())->simulateCameraScan());
    }

    public function recordHarvest()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['product_id' => 'required|alpha_dash|max_length[40]', 'quantity' => 'required|is_natural_no_zero|less_than_equal_to[500]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new FarmProductService())->harvest($data['product_id'], (int) $data['quantity'], (string) session('userId'));
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function updateInventory(string $productId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['stock' => 'required|is_natural', 'price' => 'required|decimal'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        if (! is_bool($data['active'])) return $this->json(['error' => 'Product status must be true or false.'], 422);
        $result = (new FarmProductService())->updateInventory($productId, (int) $data['stock'], (float) $data['price'], $data['active']);
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function placeOrder()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['product_id' => 'required|alpha_dash|max_length[40]', 'quantity' => 'required|is_natural_no_zero|less_than_equal_to[500]', 'type' => 'required|in_list[order,reservation]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new FarmProductService())->placeOrder($data['product_id'], (int) $data['quantity'], $data['type'], (string) session('userId'));
        return $this->json($result, $result['ok'] ? 201 : 422);
    }

    public function orderStatus(string $orderId)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['status' => 'required|max_length[30]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new FarmProductService())->updateOrder($orderId, $data['status']);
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

    public function wasteStatus(string $binId)
    {
        $data = $this->request->getJSON(true) ?? [];
        $status = (string) ($data['status'] ?? '');
        if (! in_array($status, ['Pending', 'Assigned', 'In Progress', 'Collected'], true)) return $this->json(['error' => 'Choose a valid collection status.'], 422);
        $result = (new WasteManagementService())->updateStatus($binId, $status, (string) session('userId'), (string) session('role'));
        return $this->json($result, $result['ok'] ? 200 : 403);
    }

    public function assignWasteTask(string $binId)
    {
        $data = $this->request->getJSON(true) ?? [];
        $userId = ($data['user_id'] ?? '') === '' ? null : (string) $data['user_id'];
        $result = (new WasteManagementService())->assign($binId, $userId);
        return $this->json($result, $result['ok'] ? 200 : 422);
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
        foreach (['flood', 'waste', 'traffic', 'streetlights', 'irrigation'] as $module) {
            if (! isset($data[$module])) continue;
            $value = $data[$module];
            $action = match ($module) { 'flood' => 'thresholds', 'waste' => 'threshold', 'traffic' => 'timing', 'streetlights' => 'threshold', 'irrigation' => 'thresholds' };
            $value = $module === 'waste' ? ($value['threshold'] ?? null) : ($module === 'streetlights' ? ($value['dark_threshold'] ?? null) : $value);
            $result = $simulation->command($module, $action, $value);
            if (! $result['ok']) return $this->json($result, 422);
        }
        if (isset($data['simulation_enabled']) && ! is_bool($data['simulation_enabled'])) return $this->json(['error' => 'Simulation status must be true or false.'], 422);
        if (isset($data['tick_seconds']) && (! is_int($data['tick_seconds']) || $data['tick_seconds'] < 2 || $data['tick_seconds'] > 30)) return $this->json(['error' => 'Simulation interval must be between 2 and 30 seconds.'], 422);
        (new \App\Services\Storage\JsonStateStore())->transact(static function (array &$state) use ($data): void {
            foreach (['simulation_enabled', 'tick_seconds'] as $key) if (array_key_exists($key, $data)) $state['settings'][$key] = $data[$key];
            StateEvents::activity($state, 'System settings updated.', 'settings');
        });
        return $this->json(['ok' => true, 'state' => $this->stateForCurrentRole()]);
    }

    public function createUser()
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['name' => 'required|min_length[2]|max_length[80]', 'username' => 'required|alpha_numeric|min_length[3]|max_length[30]', 'password' => 'required|min_length[8]|max_length[100]', 'role' => 'required|in_list[admin,personnel,resident]', 'department' => 'required|max_length[50]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new UserService())->create(trim($data['username']), trim($data['name']), $data['password'], $data['role'], trim($data['department']));
        return $this->json($result, $result['ok'] ? 201 : 409);
    }

    public function userStatus(string $id)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! is_bool($data['active'] ?? null)) return $this->json(['error' => 'Account status must be true or false.'], 422);
        $result = (new UserService())->setActive($id, $data['active']);
        return $this->json($result, $result['ok'] ? 200 : 422);
    }

    public function userRole(string $id)
    {
        $data = $this->request->getJSON(true) ?? [];
        if (! $this->validateData($data, ['role' => 'required|in_list[admin,personnel,resident]', 'department' => 'required|max_length[50]'])) return $this->json(['error' => implode(' ', $this->validator->getErrors())], 422);
        $result = (new UserService())->setRole($id, $data['role'], trim($data['department']));
        return $this->json($result, $result['ok'] ? 200 : 422);
    }
}
