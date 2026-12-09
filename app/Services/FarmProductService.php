<?php

namespace App\Services;

use App\Services\Storage\JsonStateStore;

final class FarmProductService
{
    public function __construct(private ?JsonStateStore $store = null) { $this->store ??= new JsonStateStore(); }

    public function all(): array { return array_values($this->store->read()['products']); }

    public function watched(string $userId): array { return $this->store->read()['subscriptions'][$userId] ?? []; }

    public function simulateCameraScan(): array
    {
        return $this->store->transact(static function (array &$state): array {
            foreach ($state['crop_harvest']['readiness'] as &$estimate) {
                $estimate['ready'] = max(0, min(40, $estimate['ready'] + random_int(-2, 2)));
                $estimate['almost'] = max(0, min(40, $estimate['almost'] + random_int(-2, 2)));
                $estimate['not_ready'] = max(0, min(40, $estimate['not_ready'] + random_int(-2, 2)));
            }
            unset($estimate);
            $state['crop_harvest']['last_scan'] = date(DATE_ATOM);
            StateEvents::activity($state, 'A simulated crop camera scan updated harvest-readiness estimates.', 'crop-harvest');
            return ['ok' => true, 'crop_harvest' => $state['crop_harvest']];
        });
    }

    public function watch(string $userId, string $productId, bool $enabled): array
    {
        return $this->store->transact(static function (array &$state) use ($userId, $productId, $enabled): array {
            if (! isset($state['products'][$productId])) return ['ok' => false, 'error' => 'Vegetable not found.'];
            $watchlist = $state['subscriptions'][$userId] ?? [];
            $watchlist = array_values(array_unique(array_filter($watchlist, static fn ($id): bool => $id !== $productId)));
            if ($enabled) $watchlist[] = $productId;
            $state['subscriptions'][$userId] = $watchlist;
            return ['ok' => true, 'watched' => $enabled];
        });
    }

    public function harvest(string $productId, int $quantity, string $userId): array
    {
        return $this->store->transact(static function (array &$state) use ($productId, $quantity, $userId): array {
            if (! isset($state['products'][$productId])) return ['ok' => false, 'error' => 'Vegetable not found.'];
            if ($quantity < 1) return ['ok' => false, 'error' => 'Harvest quantity must be at least one.'];
            $ready = (int) ($state['crop_harvest']['readiness'][$productId]['ready'] ?? 0);
            if ($quantity > $ready) return ['ok' => false, 'error' => 'Confirm a quantity no greater than the camera estimate marked ready.'];

            $state['crop_harvest']['readiness'][$productId]['ready'] -= $quantity;
            $product = &$state['products'][$productId];
            $wasAvailable = ($product['stock'] - $product['reserved']) > 0;
            $product['stock'] += $quantity;
            $user = $state['users'][$userId] ?? ['name' => 'Farm staff'];
            $record = ['id' => 'harvest-' . bin2hex(random_bytes(5)), 'product_id' => $productId, 'product_name' => $product['name'], 'quantity' => $quantity, 'staff_id' => $userId, 'staff_name' => $user['name'], 'harvested_at' => date(DATE_ATOM)];
            array_unshift($state['harvests'], $record);
            $state['harvests'] = array_slice($state['harvests'], 0, 2000);
            StateEvents::activity($state, $user['name'] . ' harvested ' . $quantity . ' ' . $product['unit'] . ' of ' . $product['name'] . '.', 'harvest');
            StateEvents::notify($state, 'Harvest', $product['name'] . ' harvest recorded. Inventory increased by ' . $quantity . ' ' . $product['unit'] . '.', 'success');
            if (! $wasAvailable && ($product['stock'] - $product['reserved']) > 0) self::notifyWatchers($state, $productId);
            unset($product);
            return ['ok' => true, 'harvest' => $record];
        });
    }

    public function updateInventory(string $productId, int $stock, float $price, bool $active): array
    {
        return $this->store->transact(static function (array &$state) use ($productId, $stock, $price, $active): array {
            if (! isset($state['products'][$productId])) return ['ok' => false, 'error' => 'Vegetable not found.'];
            if ($stock < $state['products'][$productId]['reserved'] || $price < 0) return ['ok' => false, 'error' => 'Stock cannot be lower than quantities reserved for customers, and price cannot be negative.'];
            $wasAvailable = ($state['products'][$productId]['stock'] - $state['products'][$productId]['reserved']) > 0;
            $state['products'][$productId]['stock'] = $stock;
            $state['products'][$productId]['price'] = round($price, 2);
            $state['products'][$productId]['active'] = $active;
            StateEvents::activity($state, 'Inventory updated for ' . $state['products'][$productId]['name'] . '.', 'inventory');
            if (! $wasAvailable && ($stock - $state['products'][$productId]['reserved']) > 0) self::notifyWatchers($state, $productId);
            return ['ok' => true];
        });
    }

    public function placeOrder(string $productId, int $quantity, string $type, string $userId): array
    {
        return $this->store->transact(static function (array &$state) use ($productId, $quantity, $type, $userId): array {
            if (! isset($state['products'][$productId]) || ! $state['products'][$productId]['active']) return ['ok' => false, 'error' => 'This vegetable is not available for ordering.'];
            if (! in_array($type, ['order', 'reservation'], true) || $quantity < 1 || $quantity > 500) return ['ok' => false, 'error' => 'Choose a valid order or reservation quantity.'];
            $product = &$state['products'][$productId];
            if ($quantity > $product['stock'] - $product['reserved']) return ['ok' => false, 'error' => 'There is not enough available stock for that quantity.'];
            $product['reserved'] += $quantity;
            $customer = $state['users'][$userId] ?? ['name' => 'Customer'];
            $order = ['id' => 'order-' . bin2hex(random_bytes(5)), 'reference' => strtoupper(bin2hex(random_bytes(4))), 'product_id' => $productId, 'product_name' => $product['name'], 'quantity' => $quantity, 'unit' => $product['unit'], 'unit_price' => $product['price'], 'total' => round($product['price'] * $quantity, 2), 'type' => $type, 'customer_id' => $userId, 'customer_name' => $customer['name'], 'status' => 'Pending', 'placed_at' => date(DATE_ATOM)];
            array_unshift($state['orders'], $order);
            StateEvents::activity($state, $customer['name'] . ' placed a ' . $type . ' for ' . $product['name'] . '.', 'orders');
            StateEvents::notify($state, 'Orders', 'Your ' . $type . ' for ' . $product['name'] . ' is pending confirmation.', 'info', $userId);
            unset($product);
            return ['ok' => true, 'order' => $order];
        });
    }

    public function orders(?string $customerId = null): array
    {
        $orders = $this->store->read()['orders'];
        if ($customerId !== null) $orders = array_values(array_filter($orders, static fn ($order): bool => $order['customer_id'] === $customerId));
        return $orders;
    }

    public function updateOrder(string $orderId, string $status): array
    {
        $allowed = ['Confirmed', 'Ready for Pickup', 'Completed', 'Cancelled'];
        if (! in_array($status, $allowed, true)) return ['ok' => false, 'error' => 'Choose a valid order status.'];
        return $this->store->transact(static function (array &$state) use ($orderId, $status): array {
            foreach ($state['orders'] as &$order) {
                if ($order['id'] !== $orderId) continue;
                $current = $order['status'];
                if ($current === 'Pending' && ! in_array($status, ['Confirmed', 'Cancelled'], true)) return ['ok' => false, 'error' => 'Confirm or cancel a pending request first.'];
                if ($current === 'Confirmed' && ! in_array($status, ['Ready for Pickup', 'Cancelled'], true)) return ['ok' => false, 'error' => 'A confirmed request can be marked ready or cancelled.'];
                if ($current === 'Ready for Pickup' && ! in_array($status, ['Completed', 'Cancelled'], true)) return ['ok' => false, 'error' => 'A ready request can be completed or cancelled.'];
                if (in_array($current, ['Completed', 'Cancelled'], true)) return ['ok' => false, 'error' => 'This request is already closed.'];
                $product = &$state['products'][$order['product_id']];
                $wasAvailable = ($product['stock'] - $product['reserved']) > 0;
                $product['reserved'] = max(0, $product['reserved'] - $order['quantity']);
                if ($status === 'Completed') $product['stock'] = max(0, $product['stock'] - $order['quantity']);
                $order['status'] = $status;
                $order['updated_at'] = date(DATE_ATOM);
                StateEvents::notify($state, 'Orders', 'Your ' . $order['type'] . ' for ' . $order['product_name'] . ' is ' . strtolower($status) . '.', $status === 'Cancelled' ? 'warning' : 'success', $order['customer_id']);
                StateEvents::activity($state, $order['reference'] . ' ' . strtolower($status) . '.', 'orders');
                if ($status === 'Cancelled' && ! $wasAvailable && ($product['stock'] - $product['reserved']) > 0) self::notifyWatchers($state, $order['product_id']);
                unset($product, $order);
                return ['ok' => true];
            }
            unset($order);
            return ['ok' => false, 'error' => 'Order or reservation not found.'];
        });
    }

    public function monthlyReport(string $month): array
    {
        $harvests = $this->store->read()['harvests'];
        $harvests = array_values(array_filter($harvests, static fn ($item): bool => substr($item['harvested_at'], 0, 7) === $month));
        $summary = [];
        foreach ($harvests as $item) {
            $key = $item['staff_id'] . '|' . $item['product_id'];
            $summary[$key] ??= ['staff_id' => $item['staff_id'], 'staff_name' => $item['staff_name'], 'product_name' => $item['product_name'], 'quantity' => 0, 'unit' => 'kg'];
            $summary[$key]['quantity'] += $item['quantity'];
        }
        return ['records' => $harvests, 'summary' => array_values($summary)];
    }

    private static function notifyWatchers(array &$state, string $productId): void
    {
        foreach ($state['subscriptions'] as $customerId => $watchlist) {
            if (in_array($productId, $watchlist, true) && ($state['users'][$customerId]['role'] ?? null) === 'resident') {
                StateEvents::notify($state, 'Product Availability', $state['products'][$productId]['name'] . ' is available now. You can order or reserve it.', 'success', (string) $customerId);
            }
        }
    }
}
