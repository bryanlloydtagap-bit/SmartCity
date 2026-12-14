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
            unset($state['users'], $state['flood'], $state['irrigation']);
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
        $image = $data['image'] ?? null;
        if ($image !== null) {
            $image = trim((string) $image);
            if ($image !== '' && ! filter_var($image, FILTER_VALIDATE_URL) && ! preg_match('#^/[\w\-./]+\.(?:png|jpe?g|gif|webp|svg)$#i', $image)) return $this->json(['error' => 'Image must be a URL or a local image path.'], 422);
        }
        if ($image === '') $image = null;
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
        $image = $data['image'] ?? null;
        if ($image !== null) {
            $image = trim((string) $image);
            if ($image !== '' && ! filter_var($image, FILTER_VALIDATE_URL) && ! preg_match('#^/[\w\-./]+\.(?:png|jpe?g|gif|webp|svg)$#i', $image)) return $this->json(['error' => 'Image must be a URL or a local image path.'], 422);
        }
        if ($image === '') $image = null;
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
        foreach (['flood', 'waste', 'irrigation'] as $module) {
            if (! isset($data[$module])) continue;
            $value = $data[$module];
            $action = match ($module) { 'flood' => 'thresholds', 'waste' => 'threshold', 'irrigation' => 'thresholds' };
            $value = $module === 'waste' ? ($value['threshold'] ?? null) : $value;
            $result = $simulation->command($module, $action, $value);
            if (! $result['ok']) return $this->json($result, 422);
        }
        if (isset($data['simulation_enabled']) && ! is_bool($data['simulation_enabled'])) return $this->json(['error' => 'Simulation status must be true or false.'], 422);
        if (isset($data['tick_seconds']) && (! is_int($data['tick_seconds']) || $data['tick_seconds'] < 2 || $data['tick_seconds'] > 30)) return $this->json(['error' => 'Simulation interval must be between 2 and 30 seconds.'], 422);
        (new \App\Services\Storage\DatabaseStateStore())->transact(static function (array &$state) use ($data): void {
            foreach (['simulation_enabled', 'tick_seconds'] as $key) if (array_key_exists($key, $data)) $state['settings'][$key] = $data[$key];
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
}
