<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<div class="page-heading">
    <div>
        <div class="eyebrow">FARM APPLICATION</div>
        <h1>ESP32-CAM crop vision &amp; robotic picking</h1>
        <p>Review validated AI picking decisions, control the robotic arm, and confirm picked harvest quantities.</p>
    </div>
    <span class="sim-badge"><i></i> <?= esc(strtoupper((string) ($config['mode'] ?? 'simulation'))) ?> MODE</span>
</div>
<?= $this->include('partials/robot-controls') ?>
<?= $this->endSection() ?><?= $this->section('scripts') ?>
<script>window.CITY_INITIAL=<?= json_encode($state, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;FarmConnect.robotVision();</script>
<?= $this->endSection() ?>
