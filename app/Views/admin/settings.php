<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<div class="page-heading"><div><div class="eyebrow">FARM SYSTEM CONFIGURATION</div><h1>Settings</h1><p>Configure monitoring intervals and agricultural response thresholds.</p></div><span class="pill pill-neutral">LOCAL PROTOTYPE</span></div>
<form id="settings-form">
<ul class="nav nav-tabs settings-tabs" role="tablist">
<li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-simulation" type="button" role="tab" aria-selected="true">Simulation</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-water" type="button" role="tab" aria-selected="false">Water resources</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-irrigation" type="button" role="tab" aria-selected="false">Irrigation</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-device-modes" type="button" role="tab" aria-selected="false">Device modes</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-robot" type="button" role="tab" aria-selected="false">Robot vision</button></li>
</ul>
<div class="tab-content pt-3">

<div class="tab-pane fade show active" id="tab-simulation" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Simulation</h2><p>Controls how often the simulated sensor readings advance.</p></div></div><div class="settings-grid"><div class="setting-field"><label for="simulation-enabled">Simulation engine</label><select id="simulation-enabled" class="form-select"><option value="true" <?= $state['settings']['simulation_enabled'] ? 'selected' : '' ?>>Enabled</option><option value="false" <?= ! $state['settings']['simulation_enabled'] ? 'selected' : '' ?>>Paused</option></select></div><div class="setting-field"><label for="tick-seconds">Refresh interval</label><div class="input-group"><input id="tick-seconds" class="form-control" type="number" min="2" max="30" value="<?= esc($state['settings']['tick_seconds']) ?>"><span class="input-group-text">seconds</span></div><small>Choose from 2 to 30 seconds.</small></div></div></section>
</div>

<div class="tab-pane fade" id="tab-water" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Water resource thresholds</h2><p>Automatic pump and warning levels</p></div></div><div class="settings-grid"><div class="setting-field"><label for="flood-safe">Safe level</label><div class="input-group"><input id="flood-safe" class="form-control" type="number" min="0" max="100" value="<?= esc($state['flood']['safe']) ?>"><span class="input-group-text">%</span></div></div><div class="setting-field"><label for="flood-warn">Warning level</label><div class="input-group"><input id="flood-warn" class="form-control" type="number" min="0" max="100" value="<?= esc($state['flood']['warn']) ?>"><span class="input-group-text">%</span></div></div><div class="setting-field"><label for="flood-critical">Critical level</label><div class="input-group"><input id="flood-critical" class="form-control" type="number" min="0" max="100" value="<?= esc($state['flood']['critical']) ?>"><span class="input-group-text">%</span></div></div></div></section>
</div>

<div class="tab-pane fade" id="tab-irrigation" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Smart irrigation</h2><p>Soil moisture pump start and stop levels</p></div></div><div class="settings-grid"><div class="setting-field"><label for="soil-min">Start watering below</label><div class="input-group"><input id="soil-min" class="form-control" type="number" min="1" max="100" value="<?= esc($state['irrigation']['minimum']) ?>"><span class="input-group-text">%</span></div></div><div class="setting-field"><label for="soil-stop">Stop watering at</label><div class="input-group"><input id="soil-stop" class="form-control" type="number" min="1" max="100" value="<?= esc($state['irrigation']['stop_at']) ?>"><span class="input-group-text">%</span></div></div></div></section>
</div>

<div class="tab-pane fade" id="tab-device-modes" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Per-module device modes</h2><p>Choose whether each module uses simulated data or real device telemetry. Hardware mode requires provisioned devices and will ignore simulated readings.</p></div></div>
<div class="settings-grid">
<div class="setting-field">
    <label>Water resources (flood)</label>
    <select id="mode-flood" name="module_modes[flood]" class="form-select">
        <option value="simulation" <?= ($state['settings']['module_modes']['flood'] ?? 'simulation') === 'simulation' ? 'selected' : '' ?>>Simulation</option>
        <option value="hardware" <?= ($state['settings']['module_modes']['flood'] ?? 'simulation') === 'hardware' ? 'selected' : '' ?>>Hardware</option>
    </select>
    <small class="form-text text-muted">In hardware mode, the flood pump is controlled by device commands. Simulation tick does not modify this module.</small>
</div>
<div class="setting-field">
    <label>Smart irrigation</label>
    <select id="mode-irrigation" name="module_modes[irrigation]" class="form-select">
        <option value="simulation" <?= ($state['settings']['module_modes']['irrigation'] ?? 'simulation') === 'simulation' ? 'selected' : '' ?>>Simulation</option>
        <option value="hardware" <?= ($state['settings']['module_modes']['irrigation'] ?? 'simulation') === 'hardware' ? 'selected' : '' ?>>Hardware</option>
    </select>
    <small class="form-text text-muted">In hardware mode, the irrigation pump is controlled by device commands. Simulation tick does not modify this module.</small>
</div>
<div class="setting-field">
    <label>Soil &amp; environment</label>
    <select id="mode-environment" name="module_modes[environment]" class="form-select">
        <option value="simulation" <?= ($state['settings']['module_modes']['environment'] ?? 'simulation') === 'simulation' ? 'selected' : '' ?>>Simulation</option>
        <option value="hardware" <?= ($state['settings']['module_modes']['environment'] ?? 'simulation') === 'hardware' ? 'selected' : '' ?>>Hardware</option>
    </select>
    <small class="form-text text-muted">In hardware mode, temperature/humidity come from device telemetry. Simulation tick does not modify this module.</small>
</div>
<div class="setting-field">
    <label for="max-silence">Staleness threshold</label>
    <div class="input-group">
        <input id="max-silence" name="max_silence_seconds" class="form-control" type="number" min="30" max="3600" value="<?= esc($state['settings']['max_silence_seconds'] ?? 300) ?>">
        <span class="input-group-text">seconds</span>
    </div>
    <small class="form-text text-muted">If a hardware-mode module receives no telemetry for this many seconds, a "stale" alert is triggered. Range: 30–3600 seconds (default 300).</small>
</div>
</div></section>
</div>

<div class="tab-pane fade" id="tab-robot" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Robot vision configuration</h2><p>Hardware and safety values are read from <code>app/Config/Robot.php</code> and the <code>robot.*</code> entries in <code>.env</code>.</p></div></div>
<div class="settings-grid">
<div class="setting-field"><label>Mode</label><small><?= esc(strtoupper((string) ($state['robot']['config']['mode'] ?? 'simulation'))) ?></small></div>
<div class="setting-field"><label>Device token</label><small><?= ! empty($state['robot']['config']['device_token_configured']) ? 'Configured' : 'Not configured' ?></small></div>
<div class="setting-field"><label>Arm endpoint</label><small><?= ! empty($state['robot']['config']['arm_base_url_configured']) ? 'Configured' : 'Not configured' ?></small></div>
<div class="setting-field"><label>Calibration</label><small><?= ! empty($state['robot']['config']['calibrated']) ? 'Calibrated' : 'Not calibrated' ?></small></div>
</div>
<p class="help-copy">Use the Crop vision &amp; robot page for the emergency stop and simulation controls. Credentials, calibration, crop classes, workspace bounds, and servo limits are never editable from the browser.</p>
</section>
</div>

</div>
<div class="settings-submit"><div id="settings-message" class="form-hint" aria-live="polite"></div><button class="btn btn-primary btn-lg" type="submit">Save settings</button></div></form>
<?= $this->endSection() ?>