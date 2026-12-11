<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<?php
$ordersList = array_values(array_filter($orders, static fn ($order): bool => $order['type'] === 'order'));
$reservationsList = array_values(array_filter($orders, static fn ($order): bool => $order['type'] === 'reservation'));
$orderRow = static function (array $order): string {
    $update = '—';
    if ($order['status'] === 'Pending') $update = '<select class="form-select form-select-sm order-status" data-order="' . esc($order['id']) . '"><option>Confirmed</option><option>Cancelled</option></select>';
    elseif ($order['status'] === 'Confirmed') $update = '<select class="form-select form-select-sm order-status" data-order="' . esc($order['id']) . '"><option>Ready for Pickup</option><option>Cancelled</option></select>';
    elseif ($order['status'] === 'Ready for Pickup') $update = '<select class="form-select form-select-sm order-status" data-order="' . esc($order['id']) . '"><option>Completed</option><option>Cancelled</option></select>';
    $references = array_filter(array_map(static fn ($payment) => $payment['reference'] ?? null, $order['payments'] ?? []));
    $refs = $references === [] ? '—' : implode(', ', array_map('strval', $references));
    return '<tr><td><b>' . esc($order['reference']) . '</b><small class="d-block text-muted">' . esc(date('M j, g:i a', strtotime($order['placed_at']))) . '</small></td><td>' . esc($order['customer_name']) . '</td><td>' . esc($order['product_name']) . '</td><td>' . (int) $order['quantity'] . ' ' . esc($order['unit']) . '</td><td>₱' . esc(number_format((float) $order['total'], 2)) . '</td><td><span class="status-badge ' . esc(strtolower(str_replace(' ', '-', $order['status']))) . '">' . esc($order['status']) . '</span></td><td class="text-muted small">' . esc($refs) . '</td><td>' . $update . '</td></tr>';
};
?>
<div class="page-heading"><div><div class="eyebrow">CUSTOMER REQUESTS</div><h1>Orders &amp; reservations</h1><p>Review customer requests and update pickup or completion status.</p></div><span class="pill pill-neutral"><?= count(array_filter($orders, static fn ($order) => ! in_array($order['status'], ['Completed', 'Cancelled'], true))) ?> open</span></div>
<ul class="nav nav-tabs orders-tabs" role="tablist">
<li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-orders" type="button" role="tab" aria-selected="true">Orders <span class="pill pill-neutral ms-1"><?= count($ordersList) ?></span></button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-reservations" type="button" role="tab" aria-selected="false">Reservations <span class="pill pill-neutral ms-1"><?= count($reservationsList) ?></span></button></li>
</ul>
<div class="tab-content pt-3">
<div class="tab-pane fade show active" id="tab-orders" role="tabpanel">
<section class="panel"><div class="table-responsive"><table class="table data-table"><thead><tr><th>Reference</th><th>Customer</th><th>Produce</th><th>Qty</th><th>Total</th><th>Status</th><th>Payment references</th><th>Update</th></tr></thead><tbody><?php foreach ($ordersList as $order) echo $orderRow($order) ?></tbody></table></div><?php if ($ordersList === []): ?><div class="empty-state">No orders yet.</div><?php endif ?></section>
</div>
<div class="tab-pane fade" id="tab-reservations" role="tabpanel">
<section class="panel"><div class="table-responsive"><table class="table data-table"><thead><tr><th>Reference</th><th>Customer</th><th>Produce</th><th>Qty</th><th>Total</th><th>Status</th><th>Payment references</th><th>Update</th></tr></thead><tbody><?php foreach ($reservationsList as $order) echo $orderRow($order) ?></tbody></table></div><?php if ($reservationsList === []): ?><div class="empty-state">No reservations yet.</div><?php endif ?></section>
</div>
</div>
<div id="orders-message" class="form-hint mt-2" aria-live="polite"></div>
<?= $this->endSection() ?><?= $this->section('scripts') ?><script>document.addEventListener('DOMContentLoaded', () => FarmConnect.orders());</script><?= $this->endSection() ?>
