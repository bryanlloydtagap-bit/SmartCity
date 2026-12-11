<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>
<?php
$accountRow = static fn (array $user): string => '<tr data-user-row="' . esc($user['id']) . '" data-search="' . esc(strtolower($user['name'] . ' ' . $user['username'])) . '"><td><b>' . esc($user['name']) . '</b></td><td>' . esc($user['username']) . '</td><td><span class="status-badge ' . ($user['active'] ? 'active' : 'inactive') . '">' . ($user['active'] ? 'Active' : 'Inactive') . '</span></td><td><button class="btn btn-sm btn-quiet" data-user-toggle="' . esc($user['id']) . '" data-active="' . ($user['active'] ? 'true' : 'false') . '">' . ($user['active'] ? 'Deactivate' : 'Activate') . '</button></td></tr>';
?>
<div class="page-heading"><div><div class="eyebrow">ACCESS CONTROL</div><h1>User management</h1><p>Manage staff and customer accounts.</p></div><input id="user-search" class="form-control form-control-sm search-input" placeholder="Search accounts"><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#create-user-modal">Create account</button></div>

<ul class="nav nav-tabs users-tabs" role="tablist">
  <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-staff" type="button" role="tab" aria-selected="true">Staff accounts <span class="pill pill-neutral ms-1"><?= count($staff) ?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-customers" type="button" role="tab" aria-selected="false">Customer accounts <span class="pill pill-neutral ms-1"><?= count($customers) ?></span></button></li>
</ul>

<div class="tab-content pt-3">
  <div class="tab-pane fade show active" id="tab-staff" role="tabpanel">
    <table class="table data-table"><thead><tr><th>Name</th><th>Username</th><th>Status</th><th>Account action</th></tr></thead><tbody id="staff-table"><?php foreach ($staff as $user) echo $accountRow($user) ?></tbody></table>
  </div>
  <div class="tab-pane fade" id="tab-customers" role="tabpanel">
    <table class="table data-table"><thead><tr><th>Name</th><th>Username</th><th>Status</th><th>Account action</th></tr></thead><tbody id="customers-table"><?php foreach ($customers as $user) echo $accountRow($user) ?></tbody></table>
  </div>
</div>

<div class="modal fade" id="create-user-modal" tabindex="-1" aria-labelledby="create-user-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="create-user-title">Create a staff account</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><p class="form-hint">Only staff accounts can be created here. Customer accounts are created through registration.</p><form id="create-user-form"><div class="mb-3"><label for="new-name">Full name</label><input class="form-control" id="new-name" required maxlength="80"></div><div class="mb-3"><label for="new-username">Username</label><input class="form-control" id="new-username" required minlength="3" maxlength="30" pattern="[A-Za-z0-9]+"></div><div class="mb-3"><label for="new-password">Temporary password</label><input class="form-control" id="new-password" type="password" required minlength="8" maxlength="100"></div><div id="user-form-message" class="form-hint" aria-live="polite"></div></form></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="create-user-submit">Create account</button></div></div></div></div>

<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script>document.addEventListener('DOMContentLoaded', () => CityControl.users());</script><?= $this->endSection() ?>