(() => {
  const one = (selector, root = document) => root.querySelector(selector);
  const all = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const csrf = () => one('meta[name="csrf"]')?.content || '';
  let mutationQueue = Promise.resolve();
  const toast = message => {
    const area = one('#toast-area'); if (!area) return;
    const item = document.createElement('div'); item.className = 'app-toast'; item.textContent = message; area.append(item);
    window.setTimeout(() => item.remove(), 3800);
  };
  const api = (url, body, method = 'POST') => {
    const send = async () => {
    const options = {method, headers: {'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}};
    if (method !== 'GET') { options.headers['Content-Type'] = 'application/json'; options.headers['X-CSRF-TOKEN'] = csrf(); options.body = JSON.stringify(body || {}); }
    const response = await fetch(url, options);
    let data;
    try { data = await response.json(); } catch (_) { throw new Error('The server returned an unexpected response. Refresh the page and try again.'); }
    if (data.csrf && one('meta[name="csrf"]')) one('meta[name="csrf"]').content = data.csrf;
    if (!response.ok) throw new Error(data.error || 'The request could not be completed.');
    return data;
    };
    if (method === 'GET') return send();
    const pending = mutationQueue.then(send, send);
    mutationQueue = pending.catch(() => {});
    return pending;
  };
  const showError = (target, message) => { const node = typeof target === 'string' ? one(target) : target; if (node) node.textContent = message; else toast(message); };
  const statusClass = value => String(value || '').toLowerCase().replace(/[^a-z0-9]+/g, '-');
  const metrics = state => {
    const bins = Object.values(state.waste?.bins || {});
    const needsCollection = bins.filter(bin => bin.status !== 'Clear' && bin.status !== 'Collected').length;
    const unread = (state.notifications || []).filter(item => !item.read).length;
    const ready = Object.values(state.crop_harvest?.readiness || {}).reduce((sum, crop) => sum + Number(crop.ready || 0), 0);
    const openOrders = (state.orders || []).filter(order => !['Completed', 'Cancelled'].includes(order.status)).length;
    const available = Object.values(state.products || {}).reduce((sum, product) => sum + Math.max(0, Number(product.stock) - Number(product.reserved)), 0);
    return [
      ['SOIL MOISTURE', (state.irrigation?.moisture ?? '—') + '%', 'S'],
      ['AIR TEMPERATURE', (state.environment?.temperature ?? '—') + ' °C', 'E'],
      ['WATER LEVEL', (state.flood?.level ?? '—') + '%', 'W'],
      ['WASTE TASKS OPEN', needsCollection, '♧'],
      ['GREENHOUSE TEMP', (state.greenhouse?.temperature ?? '—') + ' °C', 'G'],
      ['READY TO HARVEST', ready, '◉'],
      ['OPEN CUSTOMER REQUESTS', openOrders, '▣'],
      ['AVAILABLE PRODUCE', available + ' kg', '♧']
    ];
  };
  const renderMetrics = state => {
    const target = one('#dashboard-metrics'); if (!target) return;
    const cardTargets = {'SOIL MOISTURE':/smart irrigation/i,'AIR TEMPERATURE':/soil|environment/i,'WATER LEVEL':/water/i,'WASTE TASKS OPEN':/waste/i,'GREENHOUSE TEMP':/greenhouse/i,'READY TO HARVEST':/crop harvest/i,'OPEN CUSTOMER REQUESTS':'/orders','AVAILABLE PRODUCE':'/inventory'};
    const linkFor = label => { const rule = cardTargets[label]; if (!rule) return null; if (typeof rule === 'string') return rule; const link = Array.from(document.querySelectorAll('.side-nav a')).find(a => rule.test(a.textContent)); return link ? link.getAttribute('href') : null; };
    target.innerHTML = metrics(state).map(item => { const href = linkFor(item[0]); const inner = '<span>' + item[0] + '</span><strong>' + escapeHtml(item[1]) + '</strong><i>' + item[2] + '</i>'; return href ? '<a class="metric-card metric-link" href="' + escapeHtml(href) + '" aria-label="Open ' + escapeHtml(item[0].toLowerCase()) + '">' + inner + '</a>' : '<article class="metric-card">' + inner + '</article>'; }).join('');
  };
  const renderActivity = state => {
    const target = one('#recent-activity'); if (!target) return;
    const items = state.activity || [];
    target.innerHTML = items.length ? items.slice(0, 7).map(item => '<div class="activity-row"><span class="status-dot ' + escapeHtml(statusClass(item.category)) + '"></span><div><b>' + escapeHtml(item.category) + '</b><span>' + escapeHtml(item.message) + '</span></div><time>' + escapeHtml(new Date(item.time).toLocaleTimeString([], {hour:'numeric', minute:'2-digit'})) + '</time></div>').join('') : '<div class="empty-state">No farm activity recorded yet.</div>';
  };
  const renderServiceStatus = state => {
    const target = one('#service-status'); if (!target) return;
    const rows = [
      ['Water resources', state.flood?.pump ? 'Pump active' : (state.flood?.level >= state.flood?.warn ? 'Water warning' : 'Normal'), state.flood?.alarm ? 'danger' : 'success'],
      ['Farm waste', Object.values(state.waste?.bins || {}).filter(bin => bin.status !== 'Clear' && bin.status !== 'Collected').length + ' open tasks', 'warning'],
      ['Soil & environment', (state.environment?.temperature ?? '—') + ' °C, ' + (state.environment?.humidity ?? '—') + '% RH', 'info'],
      ['Greenhouse', state.greenhouse?.fan ? 'Ventilation active' : 'Conditions stable', 'info'],
      ['Crop harvest readiness', Object.values(state.crop_harvest?.readiness || {}).reduce((sum, crop) => sum + Number(crop.ready || 0), 0) + ' ready to harvest', 'info'],
      ['Smart irrigation', state.irrigation?.pump ? 'Pump active' : 'Standby', 'success']
    ];
    target.innerHTML = rows.map(row => '<div class="service-status-row"><span class="status-dot ' + row[2] + '"></span><span>' + escapeHtml(row[0]) + '</span><b>' + escapeHtml(row[1]) + '</b></div>').join('');
  };
  let floodChart;
  const renderFloodChart = state => {
    const canvas = one('#flood-chart'); if (!canvas || !window.Chart) return;
    if (floodChart) floodChart.destroy();
    const history = [...(state.flood?.history || [])].reverse();
    floodChart = new Chart(canvas, {type:'line', data:{labels:history.map(item => item.time.slice(11, 19)), datasets:[{label:'Water level',data:history.map(item => item.level),borderColor:'#779341',backgroundColor:'rgba(119,147,65,.12)',fill:true,tension:.35,pointRadius:2}]}, options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{y:{min:0,max:100,ticks:{callback:value => value + '%'}}}}});
  };
  const paintDashboard = state => { renderMetrics(state); renderActivity(state); renderServiceStatus(state); renderFloodChart(state); };

  const dashboard = () => {
    let state = window.CITY_INITIAL || {};
    paintDashboard(state);
    const refresh = async (advance = false) => {
      try { const result = await api(advance ? '/api/tick' : '/api/state', {}, advance ? 'POST' : 'GET'); state = result.state; paintDashboard(state); }
      catch (error) { showError(null, error.message); }
    };
    if (state.settings?.simulation_enabled) window.setInterval(() => refresh(true), Math.max(2, Number(state.settings.tick_seconds) || 5) * 1000);
    else window.setInterval(() => refresh(false), 10000);
  };

  const renderTasks = state => {
    const target = one('#personnel-tasks'); if (!target) return;
    const bins = Object.values(state.waste?.bins || {});
    target.innerHTML = bins.length ? bins.map(bin => '<article class="task-row"><div class="task-icon">♧</div><div class="task-main"><b>' + escapeHtml(bin.name) + '</b><span>' + escapeHtml(bin.fill) + '% full</span></div><span class="status-badge ' + escapeHtml(statusClass(bin.status)) + '">' + escapeHtml(bin.status) + '</span><select class="form-select form-select-sm task-status" data-bin="' + escapeHtml(bin.id) + '"><option>Assigned</option><option>In Progress</option><option>Collected</option></select><button class="btn btn-sm btn-outline-primary" data-waste-update="' + escapeHtml(bin.id) + '">Update</button></article>').join('') : '<div class="empty-state">No collection tasks are assigned to your account.</div>';
  };
  const personnel = () => {
    let state = window.CITY_INITIAL || {};
    renderTasks(state);
    window.setInterval(async () => { try { const result = await api('/api/tick', {}); state = result.state; renderTasks(state); } catch (error) { showError(null, error.message); } }, 5000);
  };

  const renderAdminParking = parking => {
    const grid = one('#admin-parking-grid');
    if (grid) grid.innerHTML = Object.values(parking.slots || {}).map(slot => '<div class="parking-slot ' + escapeHtml(statusClass(slot.status)) + '"><b>P' + escapeHtml(slot.number) + '</b><small>' + escapeHtml(slot.status) + '</small></div>').join('');
    const table = one('#reservations-table');
    if (table) {
      const reservations = Object.values(parking.reservations || {});
      table.innerHTML = reservations.length ? reservations.slice().reverse().map(item => '<tr><td><b>' + escapeHtml(item.code) + '</b></td><td>P' + escapeHtml(item.slot) + '</td><td>' + escapeHtml(item.plate) + '</td><td><span class="status-badge ' + escapeHtml(statusClass(item.status)) + '">' + escapeHtml(item.status) + '</span></td><td>' + escapeHtml(new Date(item.created_at).toLocaleString()) + '</td><td>' + (item.status !== 'Released' ? '<button class="btn btn-sm btn-outline-danger" data-release="' + escapeHtml(item.id) + '">Release</button>' : '') + '</td></tr>').join('') : '<tr><td colspan="6" class="text-muted py-4">No reservations yet.</td></tr>';
    }
    const barrier = one('#barrier-status'); if (barrier) barrier.textContent = parking.barrier;
  };
  let facilityChart;
  const renderFacilityChart = (module, state) => {
    const canvas = one('#facility-chart'); if (!canvas || !window.Chart) return;
    if (facilityChart) facilityChart.destroy();
    const source = module === 'flood' ? state.history : state.history;
    const key = module === 'flood' ? 'level' : 'moisture';
    const history = [...(source || [])].reverse();
    facilityChart = new Chart(canvas, {type:'line',data:{labels:history.map(item => item.time.slice(11,19)),datasets:[{label:module === 'flood' ? 'Water level %' : 'Soil moisture %',data:history.map(item => item[key]),borderColor:module === 'flood' ? '#779341' : '#596d32',backgroundColor:'rgba(119,147,65,.12)',fill:true,tension:.35}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{y:{min:0,max:100}}}});
  };
  const facility = () => {
    const module = window.CITY_MODULE; let state = window.CITY_INITIAL || {};
    if (module === 'parking') renderAdminParking(state);
    renderFacilityChart(module, state);
    // Seed staff data into localStorage for realtime dropdown sync
    if (window.CITY_USERS) localStorage.setItem('farmconnect:staff', JSON.stringify(window.CITY_USERS));
    all('[data-value]').forEach(node => {
      const parts = node.dataset.value.split('.'); let value = state;
      parts.forEach(part => { value = value?.[part]; });
      if (value !== undefined) {
        const field = parts[parts.length - 1];
        if (typeof value === 'boolean' && ['pump', 'fan'].includes(field)) node.textContent = value ? 'Running' : 'Off';
        else if (typeof value === 'boolean' && field === 'motion') node.textContent = value ? 'Detected' : 'None';
        else if (typeof value === 'boolean' && field === 'alarm') node.textContent = value ? 'Active' : 'Clear';
        else node.textContent = typeof value === 'boolean' ? (value ? 'Active' : 'Off') : String(value);
      }
    });
    const assignModal = one('#assign-waste-modal');
    if (assignModal) {
      const rebuildAssignList = () => {
        const list = one('#assign-staff-list');
        if (!list) return;
        const staff = JSON.parse(localStorage.getItem('farmconnect:staff') || '[]').filter(u => u.role === 'personnel' && u.active);
        if (staff.length === 0) { list.innerHTML = '<div class="empty-state">No staff accounts available.</div>'; return; }
        list.innerHTML = staff.map(u => '<button type="button" class="staff-pick" data-staff-id="' + escapeHtml(u.id) + '"><span class="staff-avatar">' + escapeHtml(String(u.name || '?')[0].toUpperCase()) + '</span><span class="staff-pick-info"><b>' + escapeHtml(u.name) + '</b><small>' + escapeHtml(u.department) + ' · @' + escapeHtml(u.username) + '</small></span><span class="staff-pick-check">✓</span></button>').join('');
      };
      let selectedStaffId = '';
      const selectAssignedStaff = staffId => {
        selectedStaffId = staffId || '';
        const hidden = one('#assign-staff-id'); if (hidden) hidden.value = selectedStaffId;
        all('.staff-pick', one('#assign-staff-list')).forEach(btn => btn.classList.toggle('is-selected', btn.dataset.staffId === selectedStaffId));
      };
      assignModal.addEventListener('click', event => {
        const pick = event.target.closest('[data-staff-id]');
        if (pick) selectAssignedStaff(pick.dataset.staffId);
      });
      assignModal.addEventListener('show.bs.modal', event => {
        const btn = event.relatedTarget;
        if (!btn) return;
        if (one('#assign-bin-id')) one('#assign-bin-id').value = btn.dataset.binId || '';
        const title = one('#assign-waste-title'); if (title) title.textContent = btn.dataset.binName || 'Assign Staff Member';
        rebuildAssignList();
        selectAssignedStaff(btn.dataset.currentAssignee || '');
        showError('#assign-waste-message', '');
      });
      // Also rebuild on storage changes from other tabs
      window.addEventListener('storage', rebuildAssignList);
      one('#save-waste-assign')?.addEventListener('click', async () => {
        const binId = one('#assign-bin-id')?.value;
        const staffId = selectedStaffId || null;
        if (!binId) return;
        try {
          await api('/api/waste/' + encodeURIComponent(binId) + '/assign', { user_id: staffId });
          toast('Staff assigned successfully.');
          window.location.reload();
        } catch (error) {
          showError('#assign-waste-message', error.message);
        }
      });
    }
    document.addEventListener('click', async event => {
      const command = event.target.closest('[data-command]');
      if (command) {
        if (command.dataset.confirm && !window.confirm(command.dataset.confirm)) return;
        let value = command.dataset.value;
        if (command.dataset.json === 'true') value = true;
        if (command.dataset.json === 'false') value = false;
        try { const result = await api('/api/module/' + encodeURIComponent(command.dataset.command) + '/command', {action:command.dataset.action,value}); if (result.ok) { toast('Facility command applied.'); window.location.reload(); } }
        catch (error) { toast(error.message); }
      }
      const light = event.target.closest('[data-light-toggle]');
      if (light) {
        const value = light.dataset.on === 'true';
        try { await api('/api/module/streetlights/command', {action:'manual',value:{id:light.dataset.lightToggle,on:value}}); toast('Streetlight updated.'); window.location.reload(); } catch (error) { toast(error.message); }
      }
      const release = event.target.closest('[data-release]');
      if (release && window.confirm('Release this reservation and free the parking space?')) {
        try { await api('/api/reservations/' + encodeURIComponent(release.dataset.release) + '/release', {}); toast('Reservation released.'); window.location.reload(); } catch (error) { toast(error.message); }
      }
    });
    const verify = one('#verify-reservation-form');
    if (verify) verify.addEventListener('submit', async event => { event.preventDefault(); const code = one('#verify-code').value.trim(); try { const result = await api('/api/reservations/' + encodeURIComponent(code) + '/verify', {}); toast(result.message || 'Reservation verified.'); window.location.reload(); } catch (error) { toast(error.message); } });
    window.setInterval(async () => { try { const result = await api('/api/tick', {}); state = result.state[module]; if (module === 'parking') renderAdminParking(state); renderFacilityChart(module, state); } catch (_) {} }, 5000);
  };

  const publicParking = () => {
    let selected = null;
    const grid = one('#parking-grid');
    const draw = async () => {
      try {
        const result = await api('/api/public/parking', {}, 'GET');
        const parking = result.parking;
        if (one('#available-count')) one('#available-count').textContent = parking.available;
        if (grid) grid.innerHTML = Object.values(parking.slots).map(slot => '<button class="parking-slot ' + escapeHtml(statusClass(slot.status)) + (selected === slot.number ? ' selected' : '') + '" data-slot="' + escapeHtml(slot.number) + '" ' + (slot.status === 'available' && window.CITY?.role === 'resident' ? '' : 'disabled') + '><b>P' + escapeHtml(slot.number) + '</b><small>' + escapeHtml(slot.status) + '</small></button>').join('');
      } catch (error) { if (grid) grid.innerHTML = '<div class="empty-state">' + escapeHtml(error.message) + '</div>'; }
    };
    draw(); window.setInterval(draw, 10000);
    if (grid) grid.addEventListener('click', event => { const slot = event.target.closest('[data-slot]'); if (slot && !slot.disabled) { selected = Number(slot.dataset.slot); const label = one('#selected-slot-label'); if (label) label.textContent = 'Space P' + selected + ' selected'; draw(); } });
    const form = one('#reserve-form');
    if (form) form.addEventListener('submit', async event => {
      event.preventDefault(); const message = one('#reserve-message');
      if (selected === null) { showError(message, 'Select an available parking space first.'); return; }
      try { const result = await api('/api/reservations', {slot:selected,plate:one('#plate').value.trim()}); message.innerHTML = 'Reserved. Confirmation code: <b>' + escapeHtml(result.reservation.code) + '</b>. <a href="/reservation-status">Check status</a>'; message.classList.add('success-copy'); selected = null; form.reset(); await draw(); }
      catch (error) { showError(message, error.message); }
    });
  };

  const reservationStatus = () => {
    const form = one('#status-form'); if (!form) return;
    form.addEventListener('submit', async event => {
      event.preventDefault(); const result = one('#status-result'); result.textContent = 'Looking up reservation…';
      try { const data = await api('/api/public/reservation-status', {code:one('#reservation-code').value.trim()}); result.innerHTML = '<div class="reservation-result"><span class="status-badge ' + escapeHtml(statusClass(data.reservation.status)) + '">' + escapeHtml(data.reservation.status) + '</span><h3>Space P' + escapeHtml(data.reservation.slot) + '</h3><p>Confirmation ' + escapeHtml(data.reservation.code) + '</p><small>Created ' + escapeHtml(new Date(data.reservation.created_at).toLocaleString()) + '</small></div>'; }
      catch (error) { result.innerHTML = '<div class="alert alert-warning mb-0">' + escapeHtml(error.message) + '</div>'; }
    });
  };

  const notifications = () => {
    const list = one('#notifications-list');
    const filter = one('#notification-filter');
    if (filter) filter.addEventListener('change', () => all('.notification-row', list).forEach(row => { row.hidden = filter.value !== 'all' && row.dataset.category !== filter.value; }));
    if (list) list.addEventListener('click', async event => { const button = event.target.closest('[data-mark-read]'); if (!button) return; try { await api('/api/notifications/' + encodeURIComponent(button.dataset.markRead) + '/read', {}); button.closest('.notification-row').classList.add('is-read'); button.remove(); toast('Notification marked as read.'); } catch (error) { toast(error.message); } });
  };

  const users = () => {
    const create = one('#create-user-modal');
    if (create) {
      const submit = one('#create-user-submit', create);
      const run = async () => {
        const message=one('#user-form-message', create);
        if (!one('#create-user-form', create).reportValidity()) return;
        submit.disabled = true;
        try {
          const result = await api('/api/users', {name:one('#new-name', create).value.trim(),username:one('#new-username', create).value.trim(),password:one('#new-password', create).value});
          toast('Staff account created.');
          // Save newly created staff to localStorage for realtime assign dropdown sync
          const stored = JSON.parse(localStorage.getItem('farmconnect:staff') || '[]');
          const newStaff = { ...result.user, department: result.user.department || (result.user.role === 'personnel' ? 'Farm Staff' : 'Community') };
          localStorage.setItem('farmconnect:staff', JSON.stringify([...stored, newStaff]));
          window.location.reload();
        } catch (error) { showError(message,error.message); submit.disabled = false; }
      };
      submit?.addEventListener('click', run);
      one('#create-user-form', create)?.addEventListener('submit', event => { event.preventDefault(); run(); });
    }
    document.addEventListener('click', async event => {
      const activeButton=event.target.closest('[data-user-active]');
      if (!activeButton) return;
      const active=activeButton.dataset.active==='true';
      if (!window.confirm((active?'Activate':'Deactivate')+' this account?')) return;
      try { await api('/api/users/'+encodeURIComponent(activeButton.dataset.userActive)+'/status',{active});
        // Keep localStorage staff cache in sync with activation status
        const stored = JSON.parse(localStorage.getItem('farmconnect:staff') || '[]');
        localStorage.setItem('farmconnect:staff', JSON.stringify(stored.map(user => user.id === activeButton.dataset.userActive ? { ...user, active } : user)));
        toast('Account status updated.'); window.location.reload(); }
      catch(error){toast(error.message);}
    });
    const search=one('#user-search'); if (search) search.addEventListener('input',()=>all('[data-user-row]').forEach(row=>row.hidden=!row.dataset.userRow.includes(search.value.toLowerCase())));
  };

  const settings = () => {
    const form=one('#settings-form'); if (!form) return;
    form.addEventListener('submit',async event=>{
      event.preventDefault(); const message=one('#settings-message');
      const data={simulation_enabled:one('#simulation-enabled').value==='true',tick_seconds:Number(one('#tick-seconds').value),flood:{safe:Number(one('#flood-safe').value),warn:Number(one('#flood-warn').value),critical:Number(one('#flood-critical').value)},waste:{threshold:Number(one('#waste-threshold').value)},irrigation:{minimum:Number(one('#soil-min').value),stop_at:Number(one('#soil-stop').value)}};
      try { await api('/api/settings',data); showError(message,'Settings saved.'); message.classList.add('success-copy'); toast('Settings saved.'); }
      catch(error){showError(message,error.message);message.classList.remove('success-copy');}
    });
  };

  const reports = () => {
    const state=window.CITY_REPORT || {};
    if (!window.Chart) return;
    const history=[...(state.flood?.history||[])].reverse();
    const flood=one('#report-flood-chart');
    if (flood) new Chart(flood,{type:'line',data:{labels:history.map(item=>item.time.slice(0,10)),datasets:[{label:'Water level %',data:history.map(item=>item.level),borderColor:'#779341',backgroundColor:'rgba(119,147,65,.1)',fill:true,tension:.3}]},options:{responsive:true,maintainAspectRatio:false,scales:{y:{min:0,max:100}}}});
    const counts={}; (state.activity||[]).forEach(item=>{counts[item.category]=(counts[item.category]||0)+1;});
    const activity=one('#report-activity-chart');
    if (activity) new Chart(activity,{type:'bar',data:{labels:Object.keys(counts),datasets:[{label:'Events',data:Object.values(counts),backgroundColor:'#779341',borderRadius:5}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}}}});
    const apply=one('#apply-report-filter');
    if (apply) apply.addEventListener('click',()=>{
      const category=one('#report-facility').value, from=one('#report-from').value, to=one('#report-to').value;
      all('#report-activity-table tr').forEach(row=>{const date=row.dataset.time, cat=row.dataset.category; row.hidden=(category!=='all'&&cat!==category)||(from&&date<from)||(to&&date>to);});
    });
  };

  const globalUi = () => {
    const toggle=one('.menu-toggle'); if (toggle) toggle.addEventListener('click',()=>document.body.classList.toggle('nav-open'));
    document.addEventListener('click', event => {
      const button=event.target.closest('[data-command]'); if (button && !one('.facility-panel')) { event.preventDefault(); }
    });
  };

  window.CityControl = {dashboard,personnel,facility,publicParking,reservationStatus,notifications,users,settings,reports};
  document.addEventListener('DOMContentLoaded', () => {
    globalUi();
    const path=document.body.dataset.page;
    if (path==='parking') publicParking();
    if (path==='reservation-status') reservationStatus();
    if (path==='notifications') notifications();
    if (path==='users') users();
    if (path==='settings') settings();
  });
})();

/* =====================================================================
   UI PATCH — sidebar cleanup + active indicator, notification bell,
   live-value flash. Shared by the farmer / community / personnel themes.
   ===================================================================== */
(() => {
  const one = (s, r = document) => r.querySelector(s);
  const norm = p => (p.replace(/\/+$/, '') || '/');
  const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

  /* ---------- sidebar: drop the Notifications page link, mark active page ---------- */
  const cleanSidebar = () => {
    document.querySelectorAll('.public-links a[href$="/notifications"]').forEach(a => a.remove());
    document.querySelectorAll('.side-nav a[href]').forEach(a => {
      let p; try { p = norm(new URL(a.href, location.origin).pathname); } catch { return; }
      if (/\/notifications$/.test(p)) a.remove();
    });
    document.querySelectorAll('.side-nav').forEach(nav => {            // hide a now-empty section + its label
      if (nav.querySelector('a')) return;
      nav.hidden = true;
      const prev = nav.previousElementSibling; if (prev && prev.classList.contains('nav-label')) prev.hidden = true;
    });
  };
  const markActiveNav = () => {
    const links = Array.from(document.querySelectorAll('.side-nav a[href]'));
    const here = norm(location.pathname);
    let best = null, bestLen = -1;
    links.forEach(a => {
      let path; try { path = norm(new URL(a.href, location.origin).pathname); } catch { return; }
      if ((path === here || (path !== '/' && here.startsWith(path + '/'))) && path.length > bestLen) { best = a; bestLen = path.length; }
    });
    links.forEach(a => { a.classList.toggle('active', a === best); a === best ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current'); });
    return links;
  };

  /* ---------- notification bell ---------- */
  const BELL = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8.5a6 6 0 0 0-12 0c0 6.5-2.5 8.5-2.5 8.5h17S18 15 18 8.5"/><path d="M13.8 20.5a2 2 0 0 1-3.6 0"/></svg>';
  const csrfMeta = () => one('meta[name="csrf"]');
  const call = async (url, method = 'GET', body) => {
    const o = { method, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
    if (method !== 'GET') { o.headers['Content-Type'] = 'application/json'; o.headers['X-CSRF-TOKEN'] = csrfMeta()?.content || ''; o.body = JSON.stringify(body || {}); }
    const r = await fetch(url, o); const d = await r.json();
    if (d.csrf && csrfMeta()) csrfMeta().content = d.csrf;
    if (!r.ok) throw new Error(d.error || 'Request failed');
    return d;
  };
  const stamp = t => { const d = new Date(String(t).replace(' ', 'T')); return isNaN(d) ? 0 : d.getTime(); };
  const ago = t => {
    const s = Math.max(0, (Date.now() - stamp(t)) / 1000); if (!stamp(t)) return '';
    if (s < 45) return 'just now'; if (s < 3600) return Math.round(s / 60) + 'm ago';
    if (s < 86400) return Math.round(s / 3600) + 'h ago'; return Math.round(s / 86400) + 'd ago';
  };

  const mountBell = () => {
    let bar = one('.topbar-right'), anchor = null;
    if (!bar) {                                            // public pages (home / farm-community / about) use .public-links
      const pl = one('.public-links');
      if (pl && one('form[action*="logout"]', pl)) { bar = pl; anchor = one('form[action*="logout"]', pl); }
    }
    if (!bar) return;
    const wrap = document.createElement('div'); wrap.className = 'bell-wrap';
    wrap.innerHTML =
      '<button type="button" class="bell-btn" aria-label="Notifications" aria-haspopup="true" aria-expanded="false">' + BELL + '<span class="bell-badge" hidden>0</span></button>' +
      '<div class="bell-menu" role="dialog" aria-label="Notifications" hidden>' +
        '<div class="bell-head"><h3>Notifications</h3><span class="bell-count" hidden></span><button type="button" class="bell-markall" hidden>Mark all as read</button></div>' +
        '<div class="bell-list"></div></div>';
    const old = one('.icon-link', bar) || one('a[href$="/notifications"]', bar);
    if (old) old.replaceWith(wrap); else bar.insertBefore(wrap, one('.user-chip', bar) || anchor || bar.firstChild);

    const btn = one('.bell-btn', wrap), badge = one('.bell-badge', wrap), menu = one('.bell-menu', wrap),
          list = one('.bell-list', wrap), count = one('.bell-count', wrap), markAll = one('.bell-markall', wrap);
    let items = [], lastUnread = null;
    const unread = () => items.filter(i => !i.read).length;

    const render = () => {
      const n = unread();
      badge.hidden = n === 0; badge.textContent = n > 99 ? '99+' : n;
      count.hidden = n === 0; count.textContent = n + ' NEW'; markAll.hidden = n === 0;
      btn.setAttribute('aria-label', n ? 'Notifications, ' + n + ' unread' : 'Notifications');
      list.innerHTML = items.length ? items.slice(0, 20).map(i =>
        '<button type="button" class="bell-item ' + (i.read ? '' : 'is-unread') + '" data-id="' + esc(i.id) + '">' +
        '<span class="status-dot ' + esc(i.level) + '"></span>' +
        '<span class="bell-copy"><b>' + esc(i.category) + '</b><span>' + esc(i.message) + '</span></span>' +
        '<time>' + esc(ago(i.time)) + '</time></button>').join('')
        : '<div class="bell-empty">' + BELL + '<b>You\u2019re all caught up</b>New alerts will appear here.</div>';
      if (lastUnread !== null && n > lastUnread) { btn.classList.remove('ring'); void btn.offsetWidth; btn.classList.add('ring'); }
      lastUnread = n;
    };
    const load = async () => {
      try {
        const d = await call('/api/state');
        items = (d.state?.notifications || []).slice().sort((a, b) => stamp(b.time) - stamp(a.time));
        render();
      } catch (_) { /* keep what we have */ }
    };
    const setOpen = open => {
      menu.hidden = !open; btn.setAttribute('aria-expanded', String(open));
      if (open) render();
    };
    const markRead = async ids => {
      const targets = items.filter(i => ids.includes(String(i.id)) && !i.read);
      targets.forEach(i => { i.read = true; }); render();
      for (const i of targets) { try { await call('/api/notifications/' + encodeURIComponent(i.id) + '/read', 'POST', {}); } catch (_) { i.read = false; render(); } }
    };

    btn.addEventListener('click', e => { e.stopPropagation(); setOpen(menu.hidden); });
    list.addEventListener('click', e => { const row = e.target.closest('.bell-item.is-unread'); if (row) markRead([row.dataset.id]); });
    markAll.addEventListener('click', () => markRead(items.filter(i => !i.read).map(i => String(i.id))));
    document.addEventListener('click', e => { if (!menu.hidden && !e.composedPath().includes(wrap)) setOpen(false); });   // composedPath: the clicked row is re-rendered (detached) by the time we get here
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !menu.hidden) { setOpen(false); btn.focus(); } });

    // the dashboard's "Unread alerts" card opens the bell instead of a separate page
    const cardLabel = el => el.querySelector(':scope > span')?.textContent.trim();
    document.addEventListener('mouseover', e => { const c = e.target.closest?.('.metric-card'); if (c && cardLabel(c) === 'UNREAD ALERTS') c.classList.add('opens-bell'); });
    document.addEventListener('click', e => { const c = e.target.closest?.('.metric-card'); if (c && cardLabel(c) === 'UNREAD ALERTS') { e.stopPropagation(); setOpen(true); } });

    if (Array.isArray(window.CITY_INITIAL?.notifications)) { items = window.CITY_INITIAL.notifications.slice().sort((a, b) => stamp(b.time) - stamp(a.time)); render(); }
    load();
    setInterval(() => { if (!document.hidden) load(); }, 8000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
    window.FarmBell = { open: () => setOpen(true), refresh: load };
  };

  /* ---------- init ---------- */
  const init = () => {
    cleanSidebar();
    const links = markActiveNav();
    links.forEach(a => a.addEventListener('click', e => {           // instant feedback before the next page loads
      if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0 || a.target === '_blank') return;
      links.forEach(l => { l.classList.remove('active'); l.removeAttribute('aria-current'); });
      a.classList.add('active'); a.setAttribute('aria-current', 'page');
      document.documentElement.classList.add('is-navigating');
    }));
    window.addEventListener('pageshow', () => document.documentElement.classList.remove('is-navigating'));
    mountBell();

    // The server rotates the CSRF token after every API call (tick, commands...). Forms rendered at
    // page load (Log out!) would then carry a stale token and be rejected on the first click.
    // Copy the current token into every form right before it is submitted.
    document.addEventListener('submit', () => {
      const token = csrfMeta()?.content; if (!token) return;
      document.querySelectorAll('form input[type="hidden"][name*="csrf" i]').forEach(i => { i.value = token; });
    }, true);

    // flash a reading when its value actually changes
    const last = new Map();
    const check = box => {
      const label = box.querySelector(':scope > span')?.textContent.trim(); const strong = box.querySelector('strong');
      if (!label || !strong) return;
      const value = strong.textContent.trim();
      if (last.has(label) && last.get(label) !== value && value !== '—') {
        strong.classList.remove('value-flash'); void strong.offsetWidth; strong.classList.add('value-flash');
        strong.addEventListener('animationend', () => strong.classList.remove('value-flash'), { once: true });
      }
      last.set(label, value);
    };
    const sel = '.metric-card, .facility-metrics > div';
    document.querySelectorAll(sel).forEach(check);
    new MutationObserver(muts => {
      const touched = new Set();
      muts.forEach(m => { const b = (m.target.nodeType === 1 ? m.target : m.target.parentElement)?.closest(sel); if (b) touched.add(b); });
      touched.forEach(check);
    }).observe(document.body, { subtree: true, childList: true, characterData: true });
  };
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', init) : init();
})();


/* =====================================================================
   SIDEBAR FIT v2 — picks the loosest spacing level at which every link
   and the "Simulation online" footer fit without scrolling
   ===================================================================== */
(() => {
  const fit = () => {
    const sb = document.querySelector('.sidebar'); if (!sb || matchMedia('(max-width:760px)').matches) return;
    for (let level = 0; level <= 4; level++) {
      sb.dataset.density = String(level);
      if (sb.scrollHeight <= sb.clientHeight + 1) return;
    }
  };
  let t; const later = () => { clearTimeout(t); t = setTimeout(fit, 60); };
  window.addEventListener('resize', later);
  window.addEventListener('load', fit);
  if (document.fonts?.ready) document.fonts.ready.then(fit);
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', fit) : fit();
})();
