<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class FarmProductService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }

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

    public function updateInventory(string $productId, ?int $stock = null, ?float $price = null): array
    {
        return $this->store->transact(static function (array &$state) use ($productId, $stock, $price): array {
            if (! isset($state['products'][$productId])) return ['ok' => false, 'error' => 'Vegetable not found.'];
            $product = &$state['products'][$productId];
            if ($stock !== null) {
                if ($stock < (int) $product['reserved']) return ['ok' => false, 'error' => 'Stock cannot be lower than quantities reserved for customers.'];
                $wasAvailable = ((int) $product['stock'] - (int) $product['reserved']) > 0;
                $product['stock'] = $stock;
                if (! $wasAvailable && ($stock - (int) $product['reserved']) > 0) self::notifyWatchers($state, $productId);
            }
            if ($price !== null) {
                if ($price < 0) return ['ok' => false, 'error' => 'Price cannot be negative.'];
                $newPrice = round($price, 2);
                if ((float) $product['price'] !== $newPrice) {
                    $product['price'] = $newPrice;
                    $product['price_history'][] = ['price' => $newPrice, 'date' => date('Y-m-d')];
                }
            }
            StateEvents::activity($state, 'Inventory updated for ' . $product['name'] . '.', 'inventory');
            return ['ok' => true];
        });
    }

    public function updateDetails(string $productId, string $description, $image): array
    {
        return $this->store->transact(static function (array &$state) use ($productId, $description, $image): array {
            if (! isset($state['products'][$productId])) return ['ok' => false, 'error' => 'Vegetable not found.'];
            $state['products'][$productId]['description'] = trim($description);
            $state['products'][$productId]['image'] = $image;
            StateEvents::activity($state, 'Details updated for ' . $state['products'][$productId]['name'] . '.', 'inventory');
            return ['ok' => true, 'product' => $state['products'][$productId]];
        });
    }

    public function archive(string $productId, bool $archived): array
    {
        return $this->store->transact(static function (array &$state) use ($productId, $archived): array {
            if (! isset($state['products'][$productId])) return ['ok' => false, 'error' => 'Vegetable not found.'];
            if ($archived && (int) $state['products'][$productId]['reserved'] > 0) return ['ok' => false, 'error' => 'This item has customer reservations and cannot be archived.'];
            $state['products'][$productId]['active'] = ! $archived;
            $state['products'][$productId]['archived_at'] = $archived ? date(DATE_ATOM) : null;
            StateEvents::activity($state, $state['products'][$productId]['name'] . ($archived ? ' archived.' : ' restored to the active list.'), 'inventory');
            return ['ok' => true];
        });
    }

    public function createProduct(string $name, float $price, int $stock, string $description = '', ?string $image = null): array
    {
        return $this->store->transact(static function (array &$state) use ($name, $price, $stock, $description, $image): array {
            // Check for duplicate name (case-insensitive)
            foreach ($state['products'] as $existing) {
                if (strtolower($existing['name']) === strtolower($name)) return ['ok' => false, 'error' => 'A vegetable with this name already exists.'];
            }
            // Generate slug from name: lowercase, replace non-alphanumeric with hyphens
            $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));
            $slug = trim($slug, '-');
            // Ensure unique slug
            $baseSlug = $slug;
            $counter = 1;
            while (isset($state['products'][$slug])) {
                $slug = $baseSlug . '-' . $counter++;
            }
            // Initialize price_history with the initial price entry
            $priceHistory = [['price' => round($price, 2), 'date' => date('Y-m-d')]];
            // Add new product
            $state['products'][$slug] = [
                'id' => $slug,
                'name' => $name,
                'unit' => 'kg',
                'price' => round($price, 2),
                'stock' => $stock,
                'reserved' => 0,
                'active' => true,
                'image' => $image,
                'description' => $description,
                'price_history' => $priceHistory,
                'archived_at' => null,
            ];
            // Add crop harvest readiness entry
            if (! isset($state['crop_harvest']['readiness'][$slug])) {
                $state['crop_harvest']['readiness'][$slug] = ['ready' => 0, 'almost' => 0, 'not_ready' => 0];
            }
            StateEvents::activity($state, 'New product added: ' . $name . '.', 'inventory');
            return ['ok' => true, 'product' => $state['products'][$slug]];
        });
    }

    public function placeOrder(string $productId, int $quantity, string $type, string $userId, ?string $paymentMethod = null, ?string $paymentReference = null, ?string $paymentProof = null, ?string $paymentAccount = null): array
    {
        $methods = ['GCash', 'Maya', 'Cash'];
        if (! in_array($paymentMethod, $methods, true)) return ['ok' => false, 'error' => 'Choose a valid payment method.'];
        if ($type === 'reservation' && $paymentMethod === 'Cash') return ['ok' => false, 'error' => 'Cash is not accepted for reservations. Use GCash or Maya with a payment reference.'];
        if ($paymentMethod !== 'Cash' && trim((string) $paymentReference) === '') return ['ok' => false, 'error' => 'Enter the payment reference number from your ' . $paymentMethod . ' payment.'];

        return $this->store->transact(static function (array &$state) use ($productId, $quantity, $type, $userId, $paymentMethod, $paymentReference, $paymentProof, $paymentAccount): array {
            if (! isset($state['products'][$productId]) || ! $state['products'][$productId]['active'] || ($state['products'][$productId]['archived_at'] ?? null) !== null) return ['ok' => false, 'error' => 'This vegetable is not available for ordering.'];
            if (! in_array($type, ['order', 'reservation'], true) || $quantity < 1 || $quantity > 500) return ['ok' => false, 'error' => 'Choose a valid order or reservation quantity.'];
            $product = &$state['products'][$productId];
            if ($quantity > $product['stock'] - $product['reserved']) return ['ok' => false, 'error' => 'There is not enough available stock for that quantity.'];
            $product['reserved'] += $quantity;
            $customer = $state['users'][$userId] ?? ['name' => 'Customer'];
            $total = round($product['price'] * $quantity, 2);
            $payment = [
                'method' => $paymentMethod,
                'reference' => $paymentMethod === 'Cash' ? null : trim((string) $paymentReference),
                'amount' => $type === 'reservation' ? round($total / 2, 2) : $total,
                'paid_at' => date(DATE_ATOM),
                'proof' => $paymentProof,
                'account' => $paymentAccount,
            ];
            $order = ['id' => 'order-' . bin2hex(random_bytes(5)), 'reference' => strtoupper(bin2hex(random_bytes(4))), 'product_id' => $productId, 'product_name' => $product['name'], 'quantity' => $quantity, 'unit' => $product['unit'], 'unit_price' => $product['price'], 'total' => $total, 'type' => $type, 'customer_id' => $userId, 'customer_name' => $customer['name'], 'status' => 'Pending', 'placed_at' => date(DATE_ATOM), 'payments' => [$payment], 'cancelled_by' => null, 'cancelled_by_name' => null, 'cancelled_role' => null, 'cancelled_at' => null];
            array_unshift($state['orders'], $order);
            StateEvents::activity($state, $customer['name'] . ' placed a ' . $type . ' for ' . $product['name'] . '.', 'orders');
            StateEvents::notify($state, 'Orders', 'Your ' . $type . ' for ' . $product['name'] . ' is pending confirmation.', 'info', $userId);
            unset($product);
            return ['ok' => true, 'order' => $order];
        });
    }

    public function addPayment(string $orderId, string $method, string $reference, ?string $proof, string $userId, bool $asStaff): array
    {
        $methods = ['GCash', 'Maya', 'Cash'];
        if (! in_array($method, $methods, true)) return ['ok' => false, 'error' => 'Choose a valid payment method.'];
        if (trim($reference) === '') return ['ok' => false, 'error' => 'Enter the payment reference number.'];
        return $this->store->transact(static function (array &$state) use ($orderId, $method, $reference, $proof, $userId, $asStaff): array {
            foreach ($state['orders'] as &$order) {
                if ($order['id'] !== $orderId) continue;
                if (($order['customer_id'] ?? null) !== $userId) return ['ok' => false, 'error' => 'You can only add payments to your own orders.'];
                if (in_array($order['status'], ['Cancelled', 'Completed'], true)) return ['ok' => false, 'error' => 'This request is already closed.'];
                $paid = 0.0;
                foreach ($order['payments'] ?? [] as $payment) $paid += (float) ($payment['amount'] ?? 0);
                $due = round((float) $order['total'] - $paid, 2);
                if ($due <= 0.009) return ['ok' => false, 'error' => 'This order is already fully paid.'];
                $order['payments'][] = ['method' => $method, 'reference' => trim($reference), 'amount' => $due, 'paid_at' => date(DATE_ATOM), 'proof' => $proof, 'recorded_by' => $asStaff ? 'staff' : 'customer'];
                StateEvents::notify($state, 'Orders', 'Payment of ' . number_format($due, 2) . ' recorded for ' . $order['reference'] . '.', 'success', $order['customer_id']);
                StateEvents::activity($state, 'Payment recorded for ' . $order['reference'] . '.', 'orders');
                return ['ok' => true, 'order' => $order];
            }
            unset($order);
            return ['ok' => false, 'error' => 'Order or reservation not found.'];
        });
    }

    public function orders(?string $customerId = null): array
    {
        $orders = $this->store->read()['orders'];
        if ($customerId !== null) $orders = array_values(array_filter($orders, static fn ($order): bool => $order['customer_id'] === $customerId));
        return $orders;
    }

    public function updateOrder(string $orderId, string $status, string $userId = '', bool $asStaff = false): array
    {
        $allowed = ['Confirmed', 'Ready for Pickup', 'Completed', 'Cancelled'];
        if (! in_array($status, $allowed, true)) return ['ok' => false, 'error' => 'Choose a valid order status.'];
        return $this->store->transact(static function (array &$state) use ($orderId, $status, $userId, $asStaff): array {
            foreach ($state['orders'] as &$order) {
                if ($order['id'] !== $orderId) continue;
                $current = $order['status'];
                if ($current === 'Pending' && ! in_array($status, ['Confirmed', 'Cancelled'], true)) return ['ok' => false, 'error' => 'Confirm or cancel a pending request first.'];
                if ($current === 'Confirmed' && ! in_array($status, ['Ready for Pickup', 'Cancelled'], true)) return ['ok' => false, 'error' => 'A confirmed request can be marked ready or cancelled.'];
                if ($current === 'Ready for Pickup' && ! in_array($status, ['Completed', 'Cancelled'], true)) return ['ok' => false, 'error' => 'A ready request can be completed or cancelled.'];
                if (in_array($current, ['Completed', 'Cancelled'], true)) return ['ok' => false, 'error' => 'This request is already closed.'];
                if ($status === 'Completed' && $order['type'] === 'reservation') {
                    $paid = 0.0;
                    foreach ($order['payments'] ?? [] as $payment) $paid += (float) ($payment['amount'] ?? 0);
                    if ($paid + 0.009 < (float) $order['total']) return ['ok' => false, 'error' => 'The balance for this reservation must be settled before it can be completed.'];
                }
                $actor = $state['users'][$userId] ?? null;
                $order['updated_by'] = $userId !== '' ? $userId : null;
                $order['updated_by_name'] = $actor['name'] ?? ($asStaff ? 'Farm staff' : 'Customer');
                $order['updated_by_role'] = $asStaff ? 'staff' : 'customer';
                $product = &$state['products'][$order['product_id']];
                $wasAvailable = ($product['stock'] - $product['reserved']) > 0;
                $product['reserved'] = max(0, $product['reserved'] - $order['quantity']);
                if ($status === 'Completed') $product['stock'] = max(0, $product['stock'] - $order['quantity']);
                $order['status'] = $status;
                $order['updated_at'] = date(DATE_ATOM);
                if ($status === 'Cancelled') {
                    $order['cancelled_by'] = $userId !== '' ? $userId : null;
                    $order['cancelled_by_name'] = $actor['name'] ?? ($asStaff ? 'Farm staff' : 'Customer');
                    $order['cancelled_role'] = $asStaff ? 'staff' : 'customer';
                    $order['cancelled_at'] = date(DATE_ATOM);
                }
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
        $state = $this->store->read();
        $monthPrefix = $month;

        $harvests = array_values(array_filter($state['harvests'], static fn ($item): bool => substr($item['harvested_at'], 0, 7) === $monthPrefix));
        $harvestSummary = [];
        foreach ($harvests as $item) {
            $key = $item['staff_id'] . '|' . $item['product_id'];
            $harvestSummary[$key] ??= ['staff_id' => $item['staff_id'], 'staff_name' => $item['staff_name'], 'product_name' => $item['product_name'], 'quantity' => 0, 'unit' => $item['unit'] ?? 'kg'];
            $harvestSummary[$key]['quantity'] += (int) $item['quantity'];
        }

        $orders = array_values(array_filter($state['orders'] ?? [], static fn ($order): bool => substr($order['placed_at'], 0, 7) === $monthPrefix));
        $sold = [];
        $unsold = [];
        $paymentsByMethod = ['GCash' => ['count' => 0, 'amount' => 0.0], 'Maya' => ['count' => 0, 'amount' => 0.0], 'Cash' => ['count' => 0, 'amount' => 0.0]];
        $totalSales = 0.0;
        $totalPayments = 0.0;
        foreach ($orders as $order) {
            $paid = 0.0;
            foreach ($order['payments'] ?? [] as $payment) {
                $paid += (float) ($payment['amount'] ?? 0);
                $method = $payment['method'] ?? 'Cash';
                if (! isset($paymentsByMethod[$method])) $paymentsByMethod[$method] = ['count' => 0, 'amount' => 0.0];
                $paymentsByMethod[$method]['count']++;
                $paymentsByMethod[$method]['amount'] += (float) ($payment['amount'] ?? 0);
            }
            if ($order['status'] === 'Cancelled') {
                $unsold[] = $order;
                continue;
            }
            if ($order['status'] === 'Completed') {
                $totalSales += (float) $order['total'];
                $key = $order['product_id'] . '|' . $order['unit_price'];
                $sold[$key] ??= ['product_id' => $order['product_id'], 'product_name' => $order['product_name'], 'unit' => $order['unit'], 'unit_price' => $order['unit_price'], 'quantity' => 0, 'total' => 0.0, 'references' => []];
                $sold[$key]['quantity'] += (int) $order['quantity'];
                $sold[$key]['total'] += (float) $order['total'];
                $sold[$key]['references'] = array_values(array_unique(array_merge($sold[$key]['references'], array_filter(array_map(static fn ($payment) => $payment['reference'] ?? null, $order['payments'] ?? [])))));
                continue;
            }
        }
        $totalPayments = array_sum(array_column($paymentsByMethod, 'amount'));

        $cancelled = array_values(array_filter($orders, static fn ($order): bool => ($order['status'] ?? '') === 'Cancelled'));

        return [
            'month' => $monthPrefix,
            'harvest' => ['records' => $harvests, 'summary' => array_values($harvestSummary)],
            'sold' => ['summary' => array_values($sold)],
            'unsold' => ['records' => $unsold],
            'total_sales' => ['total' => round($totalSales, 2), 'payments' => $paymentsByMethod, 'collected' => round($totalPayments, 2)],
            'cancelled' => ['records' => $cancelled],
        ];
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
