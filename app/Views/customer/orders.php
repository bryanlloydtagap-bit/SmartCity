<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<div class="public-content-wrap"><div class="page-heading"><div><div class="eyebrow">CUSTOMER ACCOUNT</div><h1>My orders &amp; reservations</h1><p>Track requests submitted to the farm and view receipts.</p></div><a class="btn btn-outline-primary" href="/vegetables">Browse vegetables</a></div><section class="panel"><div class="table-responsive"><table class="table data-table"><thead><tr><th>Reference</th><th>Produce</th><th>Quantity</th><th>Request</th><th>Total</th><th>Status</th><th>Placed</th><th>Receipt</th></tr></thead><tbody><?php foreach ($orders as $order): $paid = 0.0; foreach ($order['payments'] ?? [] as $payment) $paid += (float) ($payment['amount'] ?? 0); ?><tr><td><b><?= esc($order['reference']) ?></b></td><td><?= esc($order['product_name']) ?></td><td><?= (int) $order['quantity'] ?> <?= esc($order['unit']) ?></td><td><?= esc(ucfirst($order['type'])) ?></td><td>₱<?= esc(number_format((float) $order['total'], 2)) ?></td><td><span class="status-badge <?= esc(strtolower(str_replace(' ', '-', $order['status']))) ?>"><?= esc($order['status']) ?></span></td><td><?= esc(date('M j, Y g:i a', strtotime($order['placed_at']))) ?></td><td><button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#receipt-modal" data-receipt="<?= esc($order['id']) ?>">View</button></td></tr><?php endforeach ?></tbody></table></div><?php if ($orders === []): ?><div class="empty-state">You haven't placed any orders or reservations yet.</div><?php endif ?></section></div>

<div class="modal fade" id="receipt-modal" tabindex="-1" aria-labelledby="receipt-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="receipt-title">Order receipt</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body" id="receipt-body"></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-primary" onclick="window.print()">Print</button></div></div></div></div>
<?= $this->endSection() ?><?= $this->section('scripts') ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const orders = <?= json_encode(array_values(array_map(static function (array $order): array {
        unset($order['customer_id']);
        return $order;
    }, $orders)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const peso = (value) => '₱' + Number(value || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtDate = (value) => value ? new Date(value).toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—';
    const modal = document.getElementById('receipt-modal');
    modal.addEventListener('show.bs.modal', (event) => {
        const id = event.relatedTarget?.getAttribute('data-receipt');
        const order = orders.find((item) => item.id === id);
        const body = document.getElementById('receipt-body');
        if (! order) { body.innerHTML = '<p class="form-hint">Receipt not found.</p>'; return; }
        const paid = (order.payments || []).reduce((sum, payment) => sum + Number(payment.amount || 0), 0);
        const balance = Math.max(0, Number(order.total) - paid);
        const rows = (order.payments || []).map((payment, index) => `
            <tr><td>${index + 1}</td><td>${payment.method || '—'}</td><td>${payment.reference ? esc(payment.reference) : 'Cash payment'}</td><td>${peso(payment.amount)}</td><td>${fmtDate(payment.paid_at)}</td><td>${payment.proof ? `<a href="${payment.proof}" target="_blank" rel="noopener">View proof</a>` : '—'}</td></tr>`).join('');
        body.innerHTML = `
            <div class="receipt-head mb-3"><h4 class="mb-1">Farm Connect</h4><p class="form-hint mb-0">Reference <b>${esc(order.reference)}</b> · ${esc((order.type || 'order').charAt(0).toUpperCase() + (order.type || 'order').slice(1))}</p><p class="form-hint mb-0">Placed ${fmtDate(order.placed_at)}</p></div>
            <table class="table data-table mb-3"><thead><tr><th>Item</th><th>Qty</th><th>Unit price</th><th>Total</th></tr></thead><tbody><tr><td>${esc(order.product_name)}</td><td>${order.quantity} ${esc(order.unit)}</td><td>${peso(order.unit_price)}</td><td>${peso(order.total)}</td></tr></tbody></table>
            <div class="receipt-totals mb-3"><div class="d-flex justify-content-between"><span>Total</span><b>${peso(order.total)}</b></div><div class="d-flex justify-content-between"><span>Payments made</span><b>${peso(paid)}</b></div><div class="d-flex justify-content-between"><span>Balance</span><b>${peso(balance)}</b></div></div>
            <h6 class="mb-2">Payment info</h6>
            ${(order.payments || []).length ? `<table class="table data-table mb-0"><thead><tr><th>#</th><th>Method</th><th>Reference</th><th>Amount</th><th>Date</th><th>Proof</th></tr></thead><tbody>${rows}</tbody></table>` : '<p class="form-hint">No payments recorded yet.</p>'}
            ${order.status === 'Cancelled' ? `<p class="form-hint mt-2">Cancelled ${fmtDate(order.cancelled_at)}${order.cancelled_by_name ? ' by ' + esc(order.cancelled_by_name) : ''}.</p>` : ''}`;
    });
    function esc(value) { const div = document.createElement('div'); div.textContent = value == null ? '' : String(value); return div.innerHTML; }
});
</script>
<?= $this->endSection() ?>
