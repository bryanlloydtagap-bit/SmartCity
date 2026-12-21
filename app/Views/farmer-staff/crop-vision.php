<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<div class="page-heading">
    <div>
        <div class="eyebrow">FARMER/STAFF WORKSPACE</div>
        <h1>Crop vision &amp; robotic picking</h1>
        <p>Monitor the ESP32-CAM detection pipeline, stop the arm if needed, and confirm picked crops for inventory.</p>
    </div>
    <span class="sim-badge"><i></i> <?= esc(strtoupper((string) ($config['mode'] ?? 'simulation'))) ?> MODE</span>
</div>
<?= $this->include('partials/robot-controls') ?>
<?= $this->endSection() ?><?= $this->section('scripts') ?>
<script>window.CITY_INITIAL=<?= json_encode($state, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;FarmConnect.robotVision();</script>
<?= $this->endSection() ?>
