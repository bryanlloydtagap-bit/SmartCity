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

  // Keep every Bootstrap modal at top level so its backdrop never covers it
  all('.modal').forEach(modal => { if (modal.parentElement !== document.body) document.body.appendChild(modal); });

  const catalog = () => {
    const modal = one('#order-modal');
    if (modal) {
      modal.addEventListener('show.bs.modal', event => {
        const btn = event.relatedTarget;
        one('#order-form').dataset.product = btn.dataset.product;
        one('#order-title').textContent = 'Order ' + btn.dataset.name;
        one('#order-qty').max = btn.dataset.available;
        message('', '#order-message');
      });
      const updatePaymentFields = () => {
        const method = one('#order-method').value;
        const label = one('#order-account-label');
        const group = one('#order-account-group');
        const refGroup = one('#order-ref').closest('.mb-3');
        const proofGroup = one('#order-proof').closest('.mb-3');
        if (method === 'Cash') {
          if (group) group.style.display = 'none';
          if (refGroup) refGroup.style.display = 'none';
          if (proofGroup) proofGroup.style.display = 'none';
        } else {
          if (group) group.style.display = 'block';
          if (refGroup) refGroup.style.display = 'block';
          if (proofGroup) proofGroup.style.display = 'block';
          if (label) label.textContent = method + ' Mobile Number';
        }
      };
      const methodSelect = one('#order-method');
      if (methodSelect) {
        methodSelect.addEventListener('change', updatePaymentFields);
        updatePaymentFields();
      }
      one('#order-submit').addEventListener('click', async () => {
        const form = one('#order-form'); const product = form.dataset.product;
        const qty = Number(one('#order-qty').value);
        const type = one('#order-type').value;
        const method = one('#order-method').value;
        const accountNumber = one('#order-account-number')?.value.trim() || '';
        const ref = one('#order-ref').value.trim();
        const proofInput = one('#order-proof');
        let proof = null;
        if (proofInput && proofInput.files && proofInput.files[0]) {
          if (proofInput.files[0].size > 4 * 1024 * 1024) { message('Proof of payment must be under 4 MB.', '#order-message'); return; }
          proof = await new Promise((resolve) => {
            const reader = new FileReader();
            reader.onload = e => resolve(e.target.result);
            reader.readAsDataURL(proofInput.files[0]);
          });
        }
        if (method !== 'Cash' && !accountNumber) { message('Enter your ' + method + ' mobile number.', '#order-message'); return; }
        if (method !== 'Cash' && !ref) { message('Enter payment reference.', '#order-message'); return; }
        if (method !== 'Cash' && !proof) { message('Attach screenshot or proof of payment.', '#order-message'); return; }
        try {
          await request('/api/orders', { product_id: product, quantity: qty, type, payment_method: method, payment_reference: ref || null, payment_proof: proof || null, payment_account: accountNumber || null });
          toast('Request submitted.'); location.reload();
        } catch (e) { message(e.message, '#order-message'); }
      });
    }
    all('[data-watch]').forEach(button => button.classList.toggle('watching', button.dataset.enabled === 'false'));
    all('[data-watch]').forEach(button => button.addEventListener('click', async () => {
      const enabled = button.dataset.enabled === 'true';
      const label = button.getAttribute('title') || '';
      try { await request('/api/subscriptions', { product_id: button.dataset.watch, enabled }); button.dataset.enabled = String(!enabled);
        const next = enabled ? 'Stop availability alerts' : 'Notify me when available';
        button.setAttribute('title', next); button.setAttribute('aria-label', next);
        button.classList.toggle('watching', enabled);
        toast(enabled ? 'Availability alert enabled.' : 'Availability alert removed.');
        if (label) { /* keep icon-only button unchanged visually */ }
      }
      catch (error) { message(error.message, '#catalog-message'); }
    }));
  };

  const robotVision = () => {
    const harvest = one('#harvest-form');
    if (harvest) harvest.addEventListener('submit', async event => {
      event.preventDefault();
      const form = event.currentTarget || harvest;
      const productId = one('#harvest-product', form)?.value || '';
      const quantity = Number(one('#harvest-quantity', form)?.value);
      const source = one('#harvest-source', form)?.value === 'robot_pick' ? 'robot_pick' : 'manual';
      if (!productId) { message('Choose a vegetable before recording the picked crop.', '#harvest-message'); return; }
      if (!Number.isInteger(quantity) || quantity < 1 || quantity > 500) { message('Enter a whole number of kilograms between 1 and 500.', '#harvest-message'); return; }
      const button = one('button[type="submit"]', form); if (button) button.disabled = true;
      const payload = { product_id: productId, quantity, source };
      if (source === 'robot_pick' && form.dataset.decisionId) payload.decision_id = form.dataset.decisionId;
      try {
        await request('/api/harvests', payload);
        message('Picked crop recorded. Inventory and monthly staff reports have been updated.', '#harvest-message');
        one('#harvest-message')?.classList.add('success-copy');
        toast(quantity + ' kg harvest recorded.');
        window.setTimeout(() => location.reload(), 900);
      } catch (error) { message(error.message, '#harvest-message'); if (button) button.disabled = false; }
    });
    one('#robot-estop')?.addEventListener('click', async event => {
      const button = event.currentTarget; if (button.disabled) return; button.disabled = true;
      try {
        const result = await request('/api/robot/emergency-stop', {});
        toast(result.arm_notified ? 'Emergency stop activated and sent to the robot arm.' : 'Emergency stop activated. Robot arm movement is locked out.');
        location.reload();
      } catch (error) { message(error.message, '#robot-message'); toast(error.message); button.disabled = false; }
    });
    one('#robot-reset-stop')?.addEventListener('click', async event => {
      const button = event.currentTarget; if (button.disabled) return; button.disabled = true;
      try {
        const result = await request('/api/robot/reset-stop', {});
        toast(result.arm_notified ? 'Emergency stop reset and the robot arm was notified.' : 'Emergency stop reset.');
        location.reload();
      } catch (error) { message(error.message, '#robot-message'); toast(error.message); button.disabled = false; }
    });
    one('#robot-simulate')?.addEventListener('click', async event => {
      const button = event.currentTarget; if (button.disabled) return; button.disabled = true;
      try {
        const result = await request('/api/robot/simulate', {});
        toast(result.simulated ? 'Simulated detection validated and logged as a simulated pick.' : 'Simulated detection processed.');
        location.reload();
      } catch (error) { message(error.message, '#robot-message'); toast(error.message); button.disabled = false; }
    });
  };

  const inventory = () => {
    const modalProduct = (id) => all('[data-inventory-row]').map(row => row.dataset.inventoryRow).includes(id) ? id : null;
    const productData = window.__inventoryProducts || {};
    const get = (id) => productData[id] || {};

    // View / update image + description
    const viewModal = one('#product-view-modal');
    if (viewModal) {
      let currentId = null;
      viewModal.addEventListener('show.bs.modal', event => {
        currentId = event.relatedTarget?.dataset.productView || null;
        const product = get(currentId);
        one('#product-view-name').value = product.name || '';
        one('#product-view-price').value = product.price ?? '';
        one('#product-view-stock').value = product.stock ?? '';
        one('#product-view-description').value = product.description || '';
        one('#product-view-image-url').value = product.image || '';
        one('#product-view-image').src = product.image || '/assets/images/vegetable-blank.svg';
        message('', '#product-view-message');
      });
      one('#product-view-save').addEventListener('click', async () => {
        const saveButton = one('#product-view-save'); saveButton.disabled = true;
        try {
          const product = get(currentId);
          const stockInput = one('#product-view-stock');
          const priceInput = one('#product-view-price');
          const stockValue = stockInput.value.trim() === '' ? null : Number(stockInput.value);
          const priceValue = priceInput.value.trim() === '' ? null : Number(priceInput.value);
          if (stockValue !== null && (!Number.isInteger(stockValue) || stockValue < 0)) { message('Stock must be a whole number of kilograms.', '#product-view-message'); saveButton.disabled = false; return; }
          if (stockValue !== null && stockValue < (product.reserved || 0)) { message('Stock cannot be lower than the ' + (product.reserved || 0) + ' kg already reserved for customers.', '#product-view-message'); saveButton.disabled = false; return; }
          if (priceValue !== null && (!Number.isFinite(priceValue) || priceValue < 0)) { message('Price cannot be negative.', '#product-view-message'); saveButton.disabled = false; return; }
          const detailsChanged = one('#product-view-description').value !== (product.description || '') || (one('#product-view-image-url').value.trim() || null) !== (product.image || null);
          const inventoryChanged = (stockValue !== null && stockValue !== product.stock) || (priceValue !== null && priceValue !== product.price);
          if (inventoryChanged) await request('/api/inventory/' + encodeURIComponent(currentId), { stock: stockValue, price: priceValue });
          if (detailsChanged || !inventoryChanged) {
            await request('/api/products/' + encodeURIComponent(currentId) + '/details', { description: one('#product-view-description').value, image: one('#product-view-image-url').value.trim() || null });
          }
          toast('Item updated successfully.'); location.reload();
        } catch (error) { message(error.message, '#product-view-message'); saveButton.disabled = false; }
      });
      one('#product-view-image-url').addEventListener('change', event => { one('#product-view-image').src = event.target.value.trim() || '/assets/images/vegetable-blank.svg'; });
    }

    // Price history
    const historyModal = one('#price-history-modal');
    if (historyModal) historyModal.addEventListener('show.bs.modal', event => {
      const product = get(event.relatedTarget?.dataset.productHistory || '');
      const body = one('#price-history-body');
      body.innerHTML = (product.price_history || []).slice().reverse().map(entry => '<tr><td>' + String(entry.date || '—') + '</td><td>₱' + Number(entry.price || 0).toFixed(2) + '</td></tr>').join('') || '<tr><td colspan="2">No price changes recorded.</td></tr>';
      one('#price-history-title').textContent = 'Price history — ' + (product.name || 'item');
    });

    // Archive / restore with confirmation popup
    const confirmModalElement = one('#archive-confirm-modal');
    if (confirmModalElement) {
      let pendingId = null, pendingArchived = false;
      confirmModalElement.addEventListener('show.bs.modal', event => {
        const button = event.relatedTarget;
        pendingId = button?.dataset.productArchive || null;
        pendingArchived = button?.dataset.archive === 'true';
        one('#archive-confirm-text').textContent = (pendingArchived ? 'Archive ' : 'Restore ') + (button?.dataset.productName || 'this item') + '?';
        one('#archive-confirm-yes').textContent = pendingArchived ? 'Archive' : 'Restore';
      });
      one('#archive-confirm-yes').addEventListener('click', async () => {
        try { await request('/api/products/' + encodeURIComponent(pendingId) + '/archive', { archived: pendingArchived }); toast(pendingArchived ? 'Item archived.' : 'Item restored.'); location.reload(); }
        catch (error) { message(error.message, '#inventory-message'); }
      });
    }

    // Add new product
    const addModal = one('#add-product-modal');
    if (addModal) {
      addModal.addEventListener('show.bs.modal', event => {
        one('#add-product-name').value = '';
        one('#add-product-price').value = '';
        one('#add-product-stock').value = '';
        one('#add-product-description').value = '';
        one('#add-product-image-url').value = '';
        message('', '#add-product-message');
      });
      one('#add-product-image-url').addEventListener('change', event => {
        const preview = one('#add-product-image');
        if (preview) preview.src = event.target.value.trim() || '/assets/images/vegetable-blank.svg';
      });
      one('#add-product-save').addEventListener('click', async () => {
        const saveButton = one('#add-product-save'); saveButton.disabled = true;
        try {
          const name = one('#add-product-name').value.trim();
          const price = Number(one('#add-product-price').value);
          const stock = Number(one('#add-product-stock').value);
          const description = one('#add-product-description').value.trim();
          const imageInput = one('#add-product-image-url').value.trim();
          const image = imageInput === '' ? null : imageInput;
          if (name === '') { message('Enter a vegetable name.', '#add-product-message'); saveButton.disabled = false; return; }
          if (!Number.isFinite(price) || price < 0) { message('Price cannot be negative.', '#add-product-message'); saveButton.disabled = false; return; }
          if (!Number.isInteger(stock) || stock < 0) { message('Stock must be a whole number of kilograms.', '#add-product-message'); saveButton.disabled = false; return; }
          if (image !== null && ! /^https?:\/\/\S+$/i.test(image) && ! /^\/[\w\-./]+\.(?:png|jpe?g|gif|webp|svg)$/i.test(image)) { message('Image must be a URL or a local image path.', '#add-product-message'); saveButton.disabled = false; return; }
          await request('/api/products', { name, price, stock, description, image });
          toast('Product added.'); location.reload();
        } catch (error) { message(error.message, '#add-product-message'); saveButton.disabled = false; }
      });
    }
    return modalProduct;
  };

  const orders = () => all('.order-status').forEach(select => select.addEventListener('change', async () => {
    select.disabled = true;
    try { await request('/api/orders/' + encodeURIComponent(select.dataset.order) + '/status', { status: select.value }); toast('Customer request updated.'); location.reload(); }
    catch (error) { message(error.message, '#orders-message'); select.disabled = false; }
  }));

  window.FarmConnect = { catalog, robotVision, inventory, orders };
})();
