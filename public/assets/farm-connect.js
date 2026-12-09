(() => {
  const one = (selector, root = document) => root.querySelector(selector);
  const all = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  const csrf = () => one('meta[name="csrf"]')?.content || '';
  const request = async (url, body = {}) => {
    const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(body) });
    let data; try { data = await response.json(); } catch (_) { throw new Error('The server returned an unexpected response.'); }
    if (data.csrf && one('meta[name="csrf"]')) one('meta[name="csrf"]').content = data.csrf;
    if (!response.ok) throw new Error(data.error || 'The request could not be completed.');
    return data;
  };
  const message = (text, selector) => { const node = one(selector); if (node) node.textContent = text; };
  const toast = text => { const area = one('#toast-area'); if (!area) return; const node = document.createElement('div'); node.className = 'app-toast'; node.textContent = text; area.append(node); setTimeout(() => node.remove(), 3500); };

  const catalog = () => {
    all('.product-order-form').forEach(form => form.addEventListener('submit', async event => {
      event.preventDefault(); const product = form.dataset.product;
      try { const result = await request('/api/orders', { product_id: product, quantity: Number(one('input[type="number"]', form).value), type: one('.order-type', form).value });
        message('Request ' + result.order.reference + ' submitted. Check My Orders for updates.', '#catalog-message'); toast('Order or reservation submitted.'); form.reset();
      } catch (error) { message(error.message, '#catalog-message'); }
    }));
    all('[data-watch]').forEach(button => button.addEventListener('click', async () => {
      const enabled = button.dataset.enabled === 'true';
      try { await request('/api/subscriptions', { product_id: button.dataset.watch, enabled }); button.dataset.enabled = String(!enabled); button.textContent = enabled ? 'Stop availability alerts' : 'Notify me when available'; toast(enabled ? 'Availability alert enabled.' : 'Availability alert removed.'); }
      catch (error) { message(error.message, '#catalog-message'); }
    }));
  };

  const cropHarvest = () => {
    const scan = one('#scan-crops');
    if (scan) scan.addEventListener('click', async () => { scan.disabled = true; try { await request('/api/crop/scan'); toast('Sample harvest estimates refreshed.'); location.reload(); } catch (error) { message(error.message, '#harvest-message'); scan.disabled = false; } });
    all('.harvest-form').forEach(form => form.addEventListener('submit', async event => {
      event.preventDefault(); const input = one('input[type="number"]', form); const quantity = Number(input.value);
      if (quantity > Number(form.dataset.ready)) { message('Enter a quantity at or below the ready estimate.', '#harvest-message'); return; }
      try { await request('/api/harvests', { product_id: form.dataset.product, quantity }); message('Harvest confirmed. Inventory and monthly staff records have been updated.', '#harvest-message'); toast('Harvest recorded.'); location.reload(); }
      catch (error) { message(error.message, '#harvest-message'); }
    }));
  };

  const inventory = () => all('[data-inventory-save]').forEach(button => button.addEventListener('click', async () => {
    const row = button.closest('[data-inventory-row]'); button.disabled = true;
    try { await request('/api/inventory/' + encodeURIComponent(button.dataset.inventorySave), { stock: Number(one('.inventory-stock', row).value), price: Number(one('.inventory-price', row).value), active: one('.inventory-active', row).value === 'true' }); toast('Inventory saved.'); location.reload(); }
    catch (error) { message(error.message, '#inventory-message'); button.disabled = false; }
  }));

  const orders = () => all('.order-status').forEach(select => select.addEventListener('change', async () => {
    select.disabled = true;
    try { await request('/api/orders/' + encodeURIComponent(select.dataset.order) + '/status', { status: select.value }); toast('Customer request updated.'); location.reload(); }
    catch (error) { message(error.message, '#orders-message'); select.disabled = false; }
  }));

  const wasteTasks = () => {
    if (one('.facility-panel')) return;
    document.addEventListener('click', async event => {
      const button = event.target.closest('[data-waste-update]'); if (!button) return;
      const id = button.dataset.wasteUpdate; const select = one('.task-status[data-bin="' + CSS.escape(id) + '"]'); button.disabled = true;
      try { await request('/api/waste/' + encodeURIComponent(id) + '/status', { status: select?.value || 'Assigned' }); toast('Farm-waste task updated.'); location.reload(); }
      catch (error) { toast(error.message); button.disabled = false; }
    });
  };

  window.FarmConnect = { catalog, cropHarvest, inventory, orders };
  wasteTasks();
})();
