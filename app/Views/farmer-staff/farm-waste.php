<?= $this->extend('layouts/portal') ?>
<?= $this->section('content') ?>
<?php
$staffName = (string) session('user');
$staffId = (string) session('userId');
// Static sample farm tasks — frontend-only data, ready to be replaced by a database later.
$allFarmTasks = [
    ['id' => 'FT-1001', 'title' => 'Compost turning — North Crop Plot', 'description' => 'Turn and aerate the compost windrow, then record the internal temperature on the task sheet.', 'assigned_date' => '2026-12-08', 'due_date' => '2026-12-12', 'priority' => 'High', 'status' => 'In Progress', 'progress' => 'Windrow turned halfway; core temperature at 58 °C.', 'assignee' => 'staff-1'],
    ['id' => 'FT-1002', 'title' => 'Collect clippings — Greenhouse Lane', 'description' => 'Gather grass and plant clippings along Greenhouse Lane and move them to the compost area.', 'assigned_date' => '2026-12-09', 'due_date' => '2026-12-11', 'priority' => 'Medium', 'status' => 'Assigned', 'progress' => 'Awaiting start — wheelbarrow assigned at the tool shed.', 'assignee' => 'staff-1'],
    ['id' => 'FT-1003', 'title' => 'Bin inspection — Farm Storage', 'description' => 'Inspect the farm storage bin, note the fill level, and request collection if it is above 80%.', 'assigned_date' => '2026-12-10', 'due_date' => '2026-12-13', 'priority' => 'Medium', 'status' => 'Assigned', 'progress' => 'Not started yet.', 'assignee' => 'staff-1'],
    ['id' => 'FT-0997', 'title' => 'Segregate harvest waste — Packing shed', 'description' => 'Separate biodegradable and non-biodegradable waste from the morning harvest line.', 'assigned_date' => '2026-12-05', 'due_date' => '2026-12-07', 'priority' => 'Low', 'status' => 'Completed', 'progress' => 'All sacks segregated and delivered to the compost pad.', 'assignee' => 'staff-1'],
    ['id' => 'FT-0995', 'title' => 'Drain cleaning — Water Station', 'description' => 'Clear drainage channels around the water station before the scheduled maintenance visit.', 'assigned_date' => '2026-12-03', 'due_date' => '2026-12-06', 'priority' => 'High', 'status' => 'Completed', 'progress' => 'Channels cleared; photos submitted to the farm manager.', 'assignee' => 'staff-1'],
    ['id' => 'FT-1004', 'title' => 'Community Garden mulching', 'description' => 'Spread rice hull mulch around the community garden beds after the morning watering.', 'assigned_date' => '2026-12-10', 'due_date' => '2026-12-14', 'priority' => 'Low', 'status' => 'Assigned', 'progress' => 'Not started yet.', 'assignee' => 'staff-2'],
];
$farmTasks = array_values(array_filter($allFarmTasks, static fn (array $task): bool => $task['assignee'] === $staffId));
$assignedCount = count(array_filter($farmTasks, static fn (array $task): bool => $task['status'] !== 'Completed'));
$accomplishedCount = count(array_filter($farmTasks, static fn (array $task): bool => $task['status'] === 'Completed'));
$priorityClass = static fn (string $priority): string => ['High' => 'critical', 'Medium' => 'pending', 'Low' => 'inactive'][$priority] ?? 'inactive';
$statusClass = static fn (string $status): string => ['Completed' => 'success', 'In Progress' => 'in-progress', 'Assigned' => 'reserved'][$status] ?? 'inactive';
?>
<div class="page-heading"><div><div class="eyebrow">AGRICULTURAL PERSONNEL WORKSPACE</div><h1>Farm Tasks</h1><p>Welcome, <?= esc($staffName) ?> — track your assigned farm tasks and update progress as work proceeds.</p></div><span class="update-stamp"><span class="live-dot"></span> Updating every <?= (int) ($state['settings']['tick_seconds'] ?? 5) ?> seconds</span></div>
<section class="task-summary row g-3 mb-4"><div class="col-md-6"><div class="metric-card"><span>ASSIGNED TASKS</span><strong><?= $assignedCount ?></strong><i>♧</i></div></div><div class="col-md-6"><div class="metric-card"><span>ACCOMPLISHED TASKS</span><strong><?= $accomplishedCount ?></strong><i>✓</i></div></div></section>
<section class="panel mb-4"><div class="panel-heading"><div><h2>Assigned farm tasks</h2><p>Complete task details for the work assigned to you, <?= esc(explode(' ', $staffName)[0]) ?>.</p></div><span class="pill pill-neutral">SAMPLE DATA</span></div><div class="table-responsive"><table class="table data-table farm-tasks-table"><thead><tr><th>Task ID</th><th>Task Title</th><th>Description</th><th>Assigned Date</th><th>Due Date</th><th>Priority</th><th>Status</th><th>Task Update / Progress</th><th>Action</th></tr></thead><tbody><?php if ($farmTasks === []): ?><tr><td colspan="9" class="text-muted py-4">No farm tasks are assigned to your account yet.</td></tr><?php endif; foreach ($farmTasks as $task): ?><tr><td><b><?= esc($task['id']) ?></b></td><td><?= esc($task['title']) ?></td><td class="farm-task-description"><?= esc($task['description']) ?></td><td><?= esc(date('M j, Y', strtotime($task['assigned_date']))) ?></td><td><?= esc(date('M j, Y', strtotime($task['due_date']))) ?></td><td><span class="status-badge <?= esc($priorityClass($task['priority'])) ?>"><?= esc($task['priority']) ?></span></td><td><span class="status-badge <?= esc($statusClass($task['status'])) ?>"><?= esc($task['status']) ?></span></td><td class="farm-task-progress"><?= esc($task['progress']) ?></td><td><button type="button" class="btn btn-sm btn-outline-primary" data-task-update="<?= esc($task['id']) ?>" data-task-title="<?= esc($task['title']) ?>" data-task-status="<?= esc($task['status']) ?>" data-task-progress="<?= esc($task['progress']) ?>" <?= $task['status'] === 'Completed' ? 'disabled' : '' ?>>Update</button></td></tr><?php endforeach ?></tbody></table></div><div id="farm-tasks-message" class="form-hint" aria-live="polite"></div></section>
<div class="modal fade" id="task-update-modal" tabindex="-1" aria-labelledby="task-update-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="task-update-title">Update task progress</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><form id="task-update-form"><div class="mb-3"><label class="form-label">Task</label><input type="text" class="form-control" id="task-update-name" readonly></div><div class="mb-3"><label for="task-update-status">Status</label><select class="form-select" id="task-update-status"><option>Assigned</option><option>In Progress</option><option>Completed</option></select></div><div class="mb-3"><label for="task-update-progress">Progress update</label><textarea class="form-control" id="task-update-progress" rows="3" maxlength="300" placeholder="Describe the progress made on this task"></textarea></div><p class="form-hint">Updates are saved to your working session (sample data — no database yet).</p><div id="task-update-message" class="form-hint" aria-live="polite"></div></form></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="save-task-update">Save update</button></div></div></div></div>
<section id="tasks" class="panel"><div class="panel-heading"><div><h2>Assigned collection routes</h2><p>Update each waste collection task as work progresses.</p></div><span class="pill pill-neutral">Farm Waste</span></div><div id="personnel-tasks" class="task-list"><?php foreach ($state['waste']['bins'] as $bin): ?><article class="task-row"><div class="task-icon">♧</div><div class="task-main"><b><?= esc($bin['name']) ?></b><span><?= esc($bin['fill']) ?>% full · Updated <?= esc(date('g:i a', strtotime($bin['updated_at']))) ?></span></div><span class="status-badge <?= esc(strtolower(str_replace(' ', '-', $bin['status']))) ?>"><?= esc($bin['status']) ?></span><select class="form-select form-select-sm task-status" data-bin="<?= esc($bin['id']) ?>"><option>Assigned</option><option>In Progress</option><option>Collected</option></select><button class="btn btn-sm btn-outline-primary" data-waste-update="<?= esc($bin['id']) ?>">Update</button></article><?php endforeach ?></div></section>
<section class="panel mt-4"><div class="panel-heading"><div><h2>Relevant alerts</h2><p>Updates for your assigned department.</p></div><a href="/notifications" class="text-link">All notifications →</a></div><div id="staff-alerts" class="activity-list"><?php foreach (array_slice($state['notifications'], 0, 5) as $item): ?><div class="activity-row"><span class="status-dot <?= esc($item['level']) ?>"></span><div><b><?= esc($item['category']) ?></b><span><?= esc($item['message']) ?></span></div><time><?= esc(date('g:i a', strtotime($item['time']))) ?></time></div><?php endforeach ?></div></section>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script>window.CITY_INITIAL=<?= json_encode($state, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;</script><script>window.CITY_FARM_TASKS=<?= json_encode($farmTasks, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;</script><script>CityControl.personnel();</script><script>
(() => {
  const one = selector => document.querySelector(selector);
  const modal = one('#task-update-modal');
  if (!modal) return;
  const tasks = window.CITY_FARM_TASKS || [];
  let current = null;
  modal.addEventListener('show.bs.modal', event => {
    const btn = event.relatedTarget;
    if (!btn) return;
    current = tasks.find(task => task.id === btn.dataset.taskUpdate) || null;
    one('#task-update-name').value = (current ? current.id + ' — ' + current.title : btn.dataset.taskTitle) || '';
    one('#task-update-status').value = btn.dataset.taskStatus || 'Assigned';
    one('#task-update-progress').value = btn.dataset.taskProgress || '';
    one('#task-update-message').textContent = '';
  });
  one('#save-task-update').addEventListener('click', () => {
    if (!current) return;
    current.status = one('#task-update-status').value;
    current.progress = one('#task-update-progress').value.trim() || current.progress;
    const row = document.querySelector('[data-task-update="' + CSS.escape(current.id) + '"]');
    if (row) {
      const cell = row.closest('tr');
      const badges = cell.querySelectorAll('.status-badge');
      const statusBadge = badges[badges.length - 1];
      if (statusBadge) { statusBadge.textContent = current.status; statusBadge.className = 'status-badge ' + ({'Completed':'success','In Progress':'in-progress','Assigned':'reserved'}[current.status] || 'inactive'); }
      cell.querySelector('.farm-task-progress').textContent = current.progress;
      row.disabled = current.status === 'Completed';
      row.textContent = current.status === 'Completed' ? 'Completed' : 'Update';
      row.disabled = false;
      if (current.status === 'Completed') row.disabled = true;
    }
    bootstrap.Modal.getInstance(modal)?.hide();
    const area = one('#farm-tasks-message');
    if (area) { area.textContent = 'Progress for ' + current.id + ' saved to your working session.'; area.classList.add('success-copy'); }
    const toastArea = one('#toast-area');
    if (toastArea) { const item = document.createElement('div'); item.className = 'app-toast'; item.textContent = 'Task update saved.'; toastArea.append(item); setTimeout(() => item.remove(), 3500); }
  });
})();
</script><?= $this->endSection() ?>
