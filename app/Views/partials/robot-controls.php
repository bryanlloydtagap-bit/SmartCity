<?php
/**
 * Shared robot-vision control panel.
 * Vars: $robot (state + config summary), $config (summary), $products, $role, $section.
 */
$r = is_array($robot ?? null) ? $robot : [];
$cfg = is_array($config ?? null) ? $config : ($r['config'] ?? []);
$isSimulation = ($cfg['mode'] ?? 'simulation') === 'simulation';
$estop = (bool) ($r['emergency_stop'] ?? false);
$armState = (string) ($r['arm_state'] ?? 'idle');
$cameraOnline = (bool) ($r['camera_connected'] ?? false);
$last = is_array($r['last_decision'] ?? null) ? $r['last_decision'] : null;
$decisions = is_array($r['decisions'] ?? null) ? $r['decisions'] : [];
$isAdmin = ($role ?? '') === 'admin';
$section = in_array($section ?? 'overview', ['overview', 'decisions', 'harvest'], true) ? $section : 'overview';
$tabs = [
    'overview' => ['label' => 'Overview', 'href' => '/crop-vision'],
    'decisions' => ['label' => 'Vision decisions', 'href' => '/crop-vision/decisions'],
    'harvest' => ['label' => 'Harvest', 'href' => '/crop-vision/harvest'],
];
$armStateLabel = match ($armState) {
    'emergency_stop' => 'EMERGENCY STOP',
    'dispatching' => 'Dispatching',
    'fault' => 'Fault',
    default => 'Idle',
};
?>
<nav class="crop-vision-subnav mb-4" aria-label="Crop vision sections">
    <ul class="nav nav-tabs crop-vision-tabs">
        <?php foreach ($tabs as $key => $tab): ?>
            <li class="nav-item">
                <a class="nav-link<?= $section === $key ? ' active' : '' ?>" href="<?= esc($tab['href']) ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= esc($tab['label']) ?></a>
            </li>
        <?php endforeach ?>
    </ul>
</nav>

<?php if ($section === 'overview'): ?>
<div class="info-banner mb-4">
    <span class="service-icon icon-water">◉</span>
    <div>
        <b>ESP32-CAM snapshot → Python YOLO/OpenCV → validated decision → ESP32 robotic arm</b>
        <p>
            Every AI detection is re-validated by the farm control plane (crop class, confidence, capture freshness, workspace bounds, servo limits, emergency stop and duplicate ids) before an arm command can be dispatched.
            <?php if ($isSimulation): ?>This installation is in <b>simulation mode</b>; picks are logged locally and no physical arm is contacted.<?php else: ?>This installation is in <b>hardware mode</b>; validated commands are forwarded to the configured ESP32 arm.<?php endif ?>
        </p>
    </div>
</div>

<section class="panel mb-4">
    <div class="panel-heading">
        <div><h2>Robot safety controls</h2><p>Operator stop is latched locally and sent to the arm when hardware mode is configured.</p></div>
        <span class="pill <?= $isSimulation ? 'pill-cyan' : 'pill-neutral' ?>"><?= $isSimulation ? 'SIMULATION MODE' : 'HARDWARE MODE' ?></span>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <button id="robot-estop" type="button" class="btn btn-danger">Emergency stop</button>
        <?php if ($isAdmin): ?>
            <button id="robot-reset-stop" type="button" class="btn btn-outline-primary" <?= $estop ? '' : 'disabled' ?>>Reset emergency stop</button>
        <?php endif ?>
        <?php if ($isSimulation): ?>
            <button id="robot-simulate" type="button" class="btn btn-outline-primary" <?= $estop ? 'disabled' : '' ?>>Simulate AI detection</button>
        <?php endif ?>
        <span id="robot-message" class="form-hint ms-2" aria-live="polite"></span>
    </div>
    <div class="settings-grid mt-3">
        <div class="setting-field"><label>Device token</label><small><?= ! empty($cfg['device_token_configured']) ? 'Configured (not displayed)' : 'Not configured — device routes reject all calls' ?></small></div>
        <div class="setting-field"><label>Arm endpoint</label><small><?= ! empty($cfg['arm_base_url_configured']) ? 'Configured' : 'Not configured' ?></small></div>
        <div class="setting-field"><label>Calibration</label><small><?= ! empty($cfg['calibrated']) ? 'Marked calibrated' : 'Not calibrated — hardware mode is blocked' ?></small></div>
        <div class="setting-field"><label>Allowed crop classes</label><small><?= ($cfg['allowed_classes'] ?? []) !== [] ? esc(implode(', ', $cfg['allowed_classes'])) : 'None configured' ?></small></div>
    </div>
</section>

<section class="metric-grid mb-4">
    <article class="metric-card"><span>ROBOT ARM</span><strong><?= esc($armStateLabel) ?></strong><i>R</i></article>
    <article class="metric-card"><span>EMERGENCY STOP</span><strong><?= $estop ? 'ACTIVE' : 'Clear' ?></strong><i>!</i></article>
    <article class="metric-card"><span>CAMERA HEARTBEAT</span><strong><?= $cameraOnline ? 'Online' : 'Offline' ?></strong><i>C</i></article>
    <article class="metric-card"><span>MIN CONFIDENCE</span><strong><?= esc(number_format((float) ($cfg['min_confidence'] ?? 0), 2)) ?></strong><i>%</i></article>
    <article class="metric-card"><span>MAX CAPTURE AGE</span><strong><?= esc((string) (int) ($cfg['max_decision_age_seconds'] ?? 0)) ?> s</strong><i>T</i></article>
    <article class="metric-card"><span>LAST PICK</span><strong><?= ! empty($r['last_pick_at']) ? esc(date('g:i:s a', strtotime((string) $r['last_pick_at']))) : '—' ?></strong><i>◉</i></article>
</section>
<?php elseif ($section === 'decisions'): ?>
<section class="panel mb-4">
    <div class="panel-heading">
        <div><h2>Latest vision decision</h2><p>Most recent detection received from the Python vision service.</p></div>
        <?php if ($last !== null): ?><span class="pill pill-neutral"><?= esc(strtoupper((string) ($last['status'] ?? 'unknown'))) ?></span><?php endif ?>
    </div>
    <?php if ($last === null): ?>
        <div class="empty-state">No vision decisions have been received yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table data-table">
                <tbody>
                <tr><th>Decision id</th><td><?= esc((string) ($last['id'] ?? '—')) ?></td><th>Crop</th><td><?= esc((string) ($last['crop_name'] ?? $last['crop_class'] ?? '—')) ?></td></tr>
                <tr><th>Confidence</th><td><?= isset($last['confidence']) ? esc(number_format((float) $last['confidence'], 3)) : '—' ?></td><th>Coordinates</th><td><?php $coords = is_array($last['coordinates'] ?? null) ? $last['coordinates'] : []; ?><?= isset($coords['x'], $coords['y']) ? esc('x=' . $coords['x'] . ', y=' . $coords['y']) : '—' ?></td></tr>
                <tr><th>Status</th><td><?= esc((string) ($last['status'] ?? '—')) ?></td><th>Reason / result</th><td><?= esc((string) ($last['reason'] ?? '—')) ?></td></tr>
                <tr><th>Received</th><td><?= ! empty($last['received_at']) ? esc(date('M j, Y g:i:s a', strtotime((string) $last['received_at']))) : '—' ?></td><th>Completed</th><td><?= ! empty($last['completed_at']) ? esc(date('M j, Y g:i:s a', strtotime((string) $last['completed_at']))) : '—' ?></td></tr>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>

<section class="panel mb-4">
    <div class="panel-heading">
        <div><h2>Decision audit log</h2><p>Recent accepted, rejected, simulated, and failed commands (newest first).</p></div>
        <span class="pill pill-neutral"><?= count($decisions) ?> recent</span>
    </div>
    <?php if ($decisions === []): ?>
        <div class="empty-state">Decision history will appear here after the vision service posts a detection.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table data-table">
                <thead><tr><th>Received</th><th>Decision id</th><th>Crop</th><th>Confidence</th><th>Source</th><th>Status</th><th>Reason</th></tr></thead>
                <tbody>
                <?php foreach ($decisions as $entry): ?>
                    <tr>
                        <td><?= ! empty($entry['received_at']) ? esc(date('M j g:i:s a', strtotime((string) $entry['received_at']))) : '—' ?></td>
                        <td><code><?= esc((string) ($entry['id'] ?? '—')) ?></code></td>
                        <td><?= esc((string) ($entry['crop_name'] ?? $entry['crop_class'] ?? '—')) ?></td>
                        <td><?= isset($entry['confidence']) ? esc(number_format((float) $entry['confidence'], 3)) : '—' ?></td>
                        <td><?= esc((string) ($entry['source'] ?? '—')) ?></td>
                        <td><span class="status-badge <?= esc(strtolower(str_replace('_', '-', (string) ($entry['status'] ?? 'unknown')))) ?>"><?= esc((string) ($entry['status'] ?? 'unknown')) ?></span></td>
                        <td><?= esc((string) ($entry['reason'] ?? '—')) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<?php else: ?>
<section class="panel">
    <div class="panel-heading">
        <div><h2>Record picked crop</h2><p>After the arm has picked produce, confirm the actual quantity to add it to inventory and the monthly harvest report.</p></div>
    </div>
    <form id="harvest-form" class="d-flex flex-wrap gap-2 align-items-end"<?= $last !== null && ! empty($last['id']) ? ' data-decision-id="' . esc((string) $last['id']) . '"' : '' ?>>
        <div class="setting-field">
            <label for="harvest-product">Vegetable</label>
            <select id="harvest-product" class="form-select" required>
                <?php foreach (($products ?? []) as $product): ?>
                    <option value="<?= esc((string) $product['id']) ?>"><?= esc((string) $product['name']) ?> (<?= esc((string) ($product['unit'] ?? 'kg')) ?>)</option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="setting-field">
            <label for="harvest-quantity">Picked quantity</label>
            <div class="input-group">
                <input id="harvest-quantity" class="form-control" type="number" min="1" max="500" step="1" required>
                <span class="input-group-text">kg</span>
            </div>
        </div>
        <div class="setting-field">
            <label for="harvest-source">Source</label>
            <select id="harvest-source" class="form-select">
                <option value="manual">Manual harvest</option>
                <option value="robot_pick"<?= $last !== null && in_array((string) ($last['status'] ?? ''), ['picked', 'simulated'], true) ? ' selected' : '' ?>>Robot arm pick (latest decision)</option>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Record picked crop</button>
        <span id="harvest-message" class="form-hint ms-2" aria-live="polite"></span>
    </form>
</section>
<?php endif ?>
