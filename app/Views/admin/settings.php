<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<div class="page-heading"><div><div class="eyebrow">FARM SYSTEM CONFIGURATION</div><h1>Settings</h1><p>Configure monitoring intervals and agricultural response thresholds.</p></div><span class="pill pill-neutral">LOCAL PROTOTYPE</span></div>
<form id="settings-form">
<ul class="nav nav-tabs settings-tabs" role="tablist">
<li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-simulation" type="button" role="tab" aria-selected="true">Simulation</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-water" type="button" role="tab" aria-selected="false">Water resources</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-waste" type="button" role="tab" aria-selected="false">Farm waste</button></li>
<li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-irrigation" type="button" role="tab" aria-selected="false">Irrigation</button></li>
</ul>
<div class="tab-content pt-3">

<div class="tab-pane fade show active" id="tab-simulation" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Simulation</h2><p>Controls how often the simulated sensor readings advance.</p></div></div><div class="settings-grid"><div class="setting-field"><label for="simulation-enabled">Simulation engine</label><select id="simulation-enabled" class="form-select"><option value="true" <?= $state['settings']['simulation_enabled'] ? 'selected' : '' ?>>Enabled</option><option value="false" <?= ! $state['settings']['simulation_enabled'] ? 'selected' : '' ?>>Paused</option></select></div><div class="setting-field"><label for="tick-seconds">Refresh interval</label><div class="input-group"><input id="tick-seconds" class="form-control" type="number" min="2" max="30" value="<?= esc($state['settings']['tick_seconds']) ?>"><span class="input-group-text">seconds</span></div><small>Choose from 2 to 30 seconds.</small></div></div></section>
</div>

<div class="tab-pane fade" id="tab-water" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Water resource thresholds</h2><p>Automatic pump and warning levels</p></div></div><div class="settings-grid"><div class="setting-field"><label for="flood-safe">Safe level</label><div class="input-group"><input id="flood-safe" class="form-control" type="number" min="0" max="100" value="<?= esc($state['flood']['safe']) ?>"><span class="input-group-text">%</span></div></div><div class="setting-field"><label for="flood-warn">Warning level</label><div class="input-group"><input id="flood-warn" class="form-control" type="number" min="0" max="100" value="<?= esc($state['flood']['warn']) ?>"><span class="input-group-text">%</span></div></div><div class="setting-field"><label for="flood-critical">Critical level</label><div class="input-group"><input id="flood-critical" class="form-control" type="number" min="0" max="100" value="<?= esc($state['flood']['critical']) ?>"><span class="input-group-text">%</span></div></div></div></section>
</div>

<div class="tab-pane fade" id="tab-waste" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Farm waste collection</h2><p>Bin fill level that creates a collection task</p></div></div><div class="setting-field"><label for="waste-threshold">Collection threshold</label><div class="input-group"><input id="waste-threshold" class="form-control" type="number" min="20" max="100" value="<?= esc($state['waste']['threshold']) ?>"><span class="input-group-text">%</span></div></div></section>
</div>

<div class="tab-pane fade" id="tab-irrigation" role="tabpanel">
<section class="panel"><div class="panel-heading"><div><h2>Smart irrigation</h2><p>Soil moisture pump start and stop levels</p></div></div><div class="settings-grid"><div class="setting-field"><label for="soil-min">Start watering below</label><div class="input-group"><input id="soil-min" class="form-control" type="number" min="1" max="100" value="<?= esc($state['irrigation']['minimum']) ?>"><span class="input-group-text">%</span></div></div><div class="setting-field"><label for="soil-stop">Stop watering at</label><div class="input-group"><input id="soil-stop" class="form-control" type="number" min="1" max="100" value="<?= esc($state['irrigation']['stop_at']) ?>"><span class="input-group-text">%</span></div></div></div></section>
</div>

</div>
<div class="settings-submit"><div id="settings-message" class="form-hint" aria-live="polite"></div><button class="btn btn-primary btn-lg" type="submit">Save settings</button></div></form>
<?= $this->endSection() ?>
