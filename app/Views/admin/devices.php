<?= $this->extend('layouts/portal') ?><?= $this->section('content') ?>
<?php $deviceHealthById = array_column($state['deviceHealth']['devices'] ?? [], null, 'id'); ?>
<div class="page-heading">
    <div>
        <div class="eyebrow">DEVICE REGISTRY</div>
        <h1>IoT Devices</h1>
        <p>Provision and manage physical devices (sensors, actuators, cameras) for the farm.</p>
    </div>
    <span class="pill pill-neutral">LOCAL PROTOTYPE</span>
</div>

<!-- Provision modal -->
<div class="modal fade" id="provision-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Provision New Device</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="provision-form">
                <div class="modal-body">
                    <div class="setting-field mb-3">
                        <label for="prov-name" class="form-label">Name</label>
                        <input type="text" id="prov-name" name="name" class="form-control" maxlength="80" required placeholder="e.g., Soil Sensor Node #1">
                    </div>
                    <div class="setting-field mb-3">
                        <label for="prov-type" class="form-label">Type</label>
                        <select id="prov-type" name="type" class="form-select" required>
                            <?php foreach ($deviceTypes as $key => $label): ?>
                                <option value="<?= esc($key) ?>"><?= esc($label) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <div class="setting-field mb-3">
                        <label for="prov-module" class="form-label">Module (optional)</label>
                        <select id="prov-module" name="module" class="form-select">
                            <option value="">— None —</option>
                            <option value="flood">Water Resources</option>
                            <option value="irrigation">Smart Irrigation</option>
                            <option value="environment">Soil &amp; Environment</option>
                            <option value="robot">Robot Vision &amp; Arm</option>
                        </select>
                        <small class="form-text text-muted">Binding restricts this device to telemetry for the selected module only.</small>
                    </div>
                    <div class="setting-field mb-3">
                        <label for="prov-location" class="form-label">Location (optional)</label>
                        <input type="text" id="prov-location" name="location" class="form-control" maxlength="120" placeholder="e.g., Greenhouse A, Zone 3">
                    </div>
                    <div class="setting-field mb-3">
                        <label for="prov-order" class="form-label">Display Order</label>
                        <input type="number" id="prov-order" name="display_order" class="form-control" value="0" min="0">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="prov-submit">Provision</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Token reveal modal -->
<div class="modal fade" id="token-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-warning">
            <div class="modal-header bg-warning bg-opacity-10">
                <h5 class="modal-title text-warning"><span class="me-2">🔐</span>Device Token — Shown Once</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small">Copy this token now. It will never be shown again.</p>
                <div class="input-group mb-3">
                    <input type="text" id="token-value" class="form-control font-monospace" readonly aria-label="Device token">
                    <button type="button" class="btn btn-outline-secondary" id="token-copy" title="Copy to clipboard">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                    </button>
                </div>
                <div class="alert alert-warning small mb-0">
                    <strong>Important:</strong> Store this token securely in your device firmware/config. If lost, use <em>Rotate Token</em> to generate a new one (the old token will be invalidated immediately).
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" id="token-got-it" data-bs-dismiss="modal">I've copied it</button>
            </div>
        </div>
    </div>
</div>

<!-- Device detail modal -->
<div class="modal fade" id="detail-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="detail-title">Device Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="detail-body">
                <div class="text-center text-muted py-5">Loading…</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Send command modal -->
<div class="modal fade" id="command-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Send Command</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="command-form">
                <input type="hidden" id="cmd-device-id" name="device_id">
                <div class="modal-body">
                    <div class="setting-field mb-3">
                        <label for="cmd-action" class="form-label">Action</label>
                        <select id="cmd-action" name="action" class="form-select" required>
                            <option value="">— Select action —</option>
                            <option value="pump_on">Pump On</option>
                            <option value="pump_off">Pump Off</option>
                        </select>
                    </div>
                    <div class="setting-field mb-3">
                        <label for="cmd-payload" class="form-label">Payload (JSON, optional)</label>
                        <textarea id="cmd-payload" name="payload" class="form-control font-monospace" rows="3" placeholder='{}'></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning text-dark" id="cmd-submit">Enqueue Command</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Rotate token confirmation modal -->
<div class="modal fade" id="rotate-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger bg-opacity-10">
                <h5 class="modal-title text-danger">Rotate Device Token</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>This will generate a new token and <strong>immediately invalidate the current one</strong>. The device will need to be updated with the new token.</p>
                <p class="text-muted small mb-0">Device: <strong id="rotate-device-name"></strong></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="rotate-confirm">Rotate Token</button>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Registered Devices</h5>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#provision-modal">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="me-1"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg> Provision Device
        </button>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0" id="devices-table">
                <thead class="table-light">
                    <tr>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Module</th>
                        <th>Location</th>
                        <th>Status</th>
                        <th>Last Seen</th>
                        <th>Firmware</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($devices)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">No devices provisioned yet. Click <strong>Provision Device</strong> to add one.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($devices as $device): ?>
                            <?php $health = $deviceHealthById[$device['id']] ?? ['online' => false]; ?>
                            <tr data-device-id="<?= esc($device['id']) ?>">
                                <td>
                                    <strong><?= esc($device['name']) ?></strong>
                                    <br><small class="text-muted font-monospace"><?= esc($device['id']) ?></small>
                                </td>
                                <td>
                                    <span class="badge bg-secondary"><?= esc($deviceTypes[$device['type']] ?? $device['type']) ?></span>
                                </td>
                                <td>
                                    <?php if ($device['module']): ?>
                                        <span class="badge bg-info text-dark"><?= esc(ucfirst($device['module'])) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif ?>
                                </td>
                                <td><?= esc($device['location'] ?? '—') ?></td>
                                <td>
                                    <?php if ($device['active']): ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Inactive</span>
                                    <?php endif ?>
                                </td>
                                <td>
                                    <?php if ($device['last_seen_at']): ?>
                                        <small class="d-block text-muted"><?= esc(date('M j, H:i', strtotime($device['last_seen_at']))) ?></small>
                                        <?php if (! empty($health['online'])): ?>
                                            <span class="badge bg-success">Online</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Stale</span>
                                        <?php endif ?>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Never</span>
                                    <?php endif ?>
                                </td>
                                <td><?= esc($device['firmware'] ?? '—') ?></td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">
                                        <button type="button" class="btn btn-outline-primary btn-detail" title="Details" data-device-id="<?= esc($device['id']) ?>">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
                                        </button>
                                        <?php if ($device['module'] && in_array($device['type'], ['actuator', 'arm'], true)): ?>
                                            <button type="button" class="btn btn-outline-warning text-dark btn-command" title="Send Command" data-device-id="<?= esc($device['id']) ?>">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg>
                                            </button>
                                        <?php endif ?>
                                        <button type="button" class="btn btn-outline-secondary btn-rotate" title="Rotate Token" data-device-id="<?= esc($device['id']) ?>" data-device-name="<?= esc($device['name']) ?>">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"></path><path d="M1 20v-6h6"></path><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
                                        </button>
                                        <button type="button" class="btn btn-outline-<?= $device['active'] ? 'danger' : 'success' ?> btn-toggle" title="<?= $device['active'] ? 'Deactivate' : 'Activate' ?>" data-device-id="<?= esc($device['id']) ?>" data-active="<?= $device['active'] ? 'true' : 'false' ?>">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?= $device['active'] ? '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>' : '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>' ?></svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach ?>
                    <?php endif ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(() => {
    const api = async (url, body, method = 'POST') => {
        const csrf = document.querySelector('meta[name="csrf"]')?.content || '';
        const options = { method, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf } };
        if (body) options.body = JSON.stringify(body);
        const resp = await fetch(url, options);
        let data;
        try { data = await resp.json(); } catch { throw new Error('Unexpected server response.'); }
        if (data.csrf) document.querySelector('meta[name="csrf"]').content = data.csrf;
        if (!resp.ok) throw new Error(data.error || 'Request failed.');
        return data;
    };

    const toast = msg => {
        const area = document.getElementById('toast-area');
        if (!area) return;
        const el = document.createElement('div');
        el.className = 'app-toast';
        el.textContent = msg;
        area.append(el);
        setTimeout(() => el.remove(), 3800);
    };

    let detailChart = null;

    // Provision form
    const provForm = document.getElementById('provision-form');
    if (provForm) {
        provForm.addEventListener('submit', async e => {
            e.preventDefault();
            const btn = document.getElementById('prov-submit');
            const formData = new FormData(provForm);
            const data = Object.fromEntries(formData);
            data.display_order = parseInt(data.display_order) || 0;
            btn.disabled = true;
            try {
                const result = await api('/api/devices', data);
                toast('Device provisioned. Token shown below.');
                bootstrap.Modal.getInstance(document.getElementById('provision-modal')).hide();
                provForm.reset();
                // Show token modal
                document.getElementById('token-value').value = result.token;
                new bootstrap.Modal(document.getElementById('token-modal')).show();
                // Reload page to show new device
                setTimeout(() => window.location.reload(), 500);
            } catch (err) {
                toast(err.message);
            } finally {
                btn.disabled = false;
            }
        });
    }

    // Copy token
    document.getElementById('token-copy')?.addEventListener('click', () => {
        const input = document.getElementById('token-value');
        input.select();
        document.execCommand('copy');
        toast('Token copied to clipboard.');
    });

    // Detail button
    document.getElementById('devices-table')?.addEventListener('click', async e => {
        const detailBtn = e.target.closest('.btn-detail');
        if (detailBtn) {
            const id = detailBtn.dataset.deviceId;
            const modal = new bootstrap.Modal(document.getElementById('detail-modal'));
            document.getElementById('detail-title').textContent = 'Device Details';
            const body = document.getElementById('detail-body');
            body.innerHTML = '<div class="text-center text-muted py-5">Loading…</div>';
            modal.show();
            try {
                const result = await api('/api/devices/' + encodeURIComponent(id) + '/readings', null, 'GET');
                body.innerHTML = renderDeviceDetail(result.device || {}, result.readings || [], result.commands || []);
                renderDetailChart(result.readings || []);
            } catch (err) {
                body.innerHTML = '<div class="text-center text-danger py-5">' + escapeHtml(err.message || 'Failed to load details.') + '</div>';
                toast(err.message || 'Failed to load details.');
            }
        }

        const cmdBtn = e.target.closest('.btn-command');
        if (cmdBtn) {
            const id = cmdBtn.dataset.deviceId;
            document.getElementById('cmd-device-id').value = id;
            new bootstrap.Modal(document.getElementById('command-modal')).show();
        }

        const rotateBtn = e.target.closest('.btn-rotate');
        if (rotateBtn) {
            const id = rotateBtn.dataset.deviceId;
            const name = rotateBtn.dataset.deviceName;
            document.getElementById('rotate-device-name').textContent = name;
            document.getElementById('rotate-confirm').dataset.deviceId = id;
            new bootstrap.Modal(document.getElementById('rotate-modal')).show();
        }

        const toggleBtn = e.target.closest('.btn-toggle');
        if (toggleBtn) {
            const id = toggleBtn.dataset.deviceId;
            const active = toggleBtn.dataset.active === 'true';
            if (!confirm((active ? 'Deactivate' : 'Activate') + ' this device?')) return;
            try {
                await api('/api/devices/' + encodeURIComponent(id) + '/status', { active: !active });
                toast('Device ' + (active ? 'deactivated' : 'activated') + '.');
                setTimeout(() => window.location.reload(), 300);
            } catch (err) {
                toast(err.message);
            }
        }
    });

    // Command form
    const cmdForm = document.getElementById('command-form');
    if (cmdForm) {
        cmdForm.addEventListener('submit', async e => {
            e.preventDefault();
            const btn = document.getElementById('cmd-submit');
            const deviceId = document.getElementById('cmd-device-id').value;
            const action = document.getElementById('cmd-action').value;
            let payload = {};
            try {
                payload = JSON.parse(document.getElementById('cmd-payload').value || '{}');
            } catch {
                toast('Invalid JSON payload.');
                return;
            }
            btn.disabled = true;
            try {
                await api('/api/devices/' + encodeURIComponent(deviceId) + '/command', { action, payload });
                toast('Command enqueued.');
                bootstrap.Modal.getInstance(document.getElementById('command-modal')).hide();
                cmdForm.reset();
            } catch (err) {
                toast(err.message);
            } finally {
                btn.disabled = false;
            }
        });
    }

    // Rotate confirm
    document.getElementById('rotate-confirm')?.addEventListener('click', async e => {
        const id = e.target.dataset.deviceId;
        try {
            const result = await api('/api/devices/' + encodeURIComponent(id) + '/rotate-token', {});
            toast('Token rotated. New token shown below.');
            bootstrap.Modal.getInstance(document.getElementById('rotate-modal')).hide();
            document.getElementById('token-value').value = result.token;
            new bootstrap.Modal(document.getElementById('token-modal')).show();
        } catch (err) {
            toast(err.message);
        }
    });

    function renderDetailChart(readings) {
        const canvas = document.getElementById('detail-readings-chart');
        if (!canvas || !window.Chart) return;
        if (detailChart) { detailChart.destroy(); detailChart = null; }
        if (!readings.length) return;

        const metrics = [...new Set(readings.map(r => r.metric))];
        const labels = [...new Set(readings.map(r => r.recorded_at))];
        const palette = [
            { border: '#779341', fill: 'rgba(119,147,65,.12)' },
            { border: '#3b82f6', fill: 'rgba(59,130,246,.12)' },
            { border: '#f59e0b', fill: 'rgba(245,158,11,.12)' },
            { border: '#ef4444', fill: 'rgba(239,68,68,.12)' }
        ];
        const datasets = metrics.map((metric, index) => {
            const byTime = {};
            readings.filter(r => r.metric === metric).forEach(r => { byTime[r.recorded_at] = Number(r.value); });
            const color = palette[index % palette.length];
            return {
                label: metric,
                data: labels.map(label => Object.prototype.hasOwnProperty.call(byTime, label) ? byTime[label] : null),
                borderColor: color.border,
                backgroundColor: color.fill,
                tension: 0.35,
                pointRadius: 2,
                spanGaps: true
            };
        });

        detailChart = new Chart(canvas, {
            type: 'line',
            data: { labels, datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: metrics.length > 1 } },
                scales: { x: { ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } } }
            }
        });
    }

    function renderDeviceDetail(device, readings, commands) {
        const statusBadge = status => {
            const value = String(status || 'unknown');
            const key = value.toLowerCase();
            let cls = 'bg-warning text-dark';
            if (key === 'acked') cls = 'bg-success';
            else if (key === 'failed') cls = 'bg-danger';
            else if (key === 'expired') cls = 'bg-secondary';
            else if (key === 'delivered') cls = 'bg-info text-dark';
            return '<span class="badge ' + cls + '">' + escapeHtml(value) + '</span>';
        };
        const snippet = value => {
            if (value === null || value === undefined || value === '') return '—';
            const text = typeof value === 'string' ? value : JSON.stringify(value);
            const clipped = text.length > 60 ? text.slice(0, 57) + '…' : text;
            return escapeHtml(clipped);
        };
        const commandRows = commands.length
            ? commands.map(cmd => `
                <tr>
                    <td>${escapeHtml(cmd.action)}</td>
                    <td>${statusBadge(cmd.status)}</td>
                    <td><small>${escapeHtml(cmd.created_at || '—')}</small></td>
                    <td><small>${escapeHtml(cmd.acked_at || '—')}</small></td>
                    <td><small class="font-monospace">${snippet(cmd.result)}</small></td>
                </tr>`).join('')
            : '<tr><td colspan="5" class="text-center text-muted py-3">No commands yet.</td></tr>';

        return `
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label text-muted small">ID</label><code class="font-monospace small">${escapeHtml(device.id)}</code></div>
                <div class="col-md-6"><label class="form-label text-muted small">Name</label><div>${escapeHtml(device.name)}</div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Type</label><div><span class="badge bg-secondary">${escapeHtml(device.type)}</span></div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Module</label><div>${device.module ? '<span class="badge bg-info text-dark">' + escapeHtml(device.module) + '</span>' : '<span class="text-muted">—</span>'}</div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Location</label><div>${escapeHtml(device.location || '—')}</div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Status</label><div>${device.active ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>'}</div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Last Seen</label><div>${device.last_seen_at ? escapeHtml(device.last_seen_at) : '<span class="text-muted">Never</span>'}</div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Firmware</label><div>${escapeHtml(device.firmware || '—')}</div></div>
                <div class="col-md-6"><label class="form-label text-muted small">Display Order</label><div>${escapeHtml(device.display_order)}</div></div>
            </div>
            <div class="mt-4">
                <label class="form-label text-muted small">Recent readings</label>
                <div class="chart-wrap" style="height:240px"><canvas id="detail-readings-chart"></canvas></div>
                ${readings.length ? '' : '<div class="text-muted small">No sensor readings recorded yet.</div>'}
            </div>
            <div class="mt-4">
                <label class="form-label text-muted small">Command history</label>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Action</th><th>Status</th><th>Created</th><th>Acked</th><th>Result</th></tr></thead>
                        <tbody>${commandRows}</tbody>
                    </table>
                </div>
            </div>
        `;
    }

    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}));
    }
})();
</script>
<?= $this->endSection() ?>