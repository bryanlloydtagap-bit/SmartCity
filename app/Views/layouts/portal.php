<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf" content="<?= csrf_hash() ?>">
    <title><?= esc($pageTitle ?? 'Farm Community') ?> · Farm Operations</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php $assetRole = session('role') === 'admin' ? 'admin' : (session('role') === 'personnel' ? 'farmer-staff' : 'customer') ?>
    <link href="/assets/<?= $assetRole ?>/<?= $assetRole ?>.css" rel="stylesheet">
</head>
<body data-role="<?= esc(session('role') ?? 'guest') ?>" data-page="<?= esc(trim(uri_string(), '/')) ?>">
<?php if (in_array(session('role'), ['admin', 'personnel'], true)): ?>
    <div class="app-shell">
        <?= $this->include('partials/sidebar') ?>
        <div class="app-main">
            <?= $this->include('partials/topbar') ?>
            <main class="content-area">
                <?= $this->renderSection('content') ?>
            </main>
        </div>
    </div>
<?php else: ?>
    <?= $this->include('partials/public-nav') ?>
    <main class="public-main">
        <?= $this->renderSection('content') ?>
    </main>
<?php endif ?>
<div id="toast-area" class="toast-container position-fixed bottom-0 end-0 p-3"></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>window.CITY={role:<?= json_encode(session('role') ?? 'guest') ?>,userId:<?= json_encode(session('userId') ?? '') ?>};</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="/assets/<?= $assetRole ?>/<?= $assetRole ?>.js"></script>
<script src="/assets/farm-connect.js"></script>
<?= $this->renderSection('scripts') ?>
</body>
</html>
