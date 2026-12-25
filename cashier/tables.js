/* cashier/tables.js — The cashier's Tables panel: who is seated, each table's bill, closing it, transfers, cancelling. */
(function () {
  const $ = id => document.getElementById(id);
  const ov = $('tbOv');
  if (!ov) return;
  const rs = n => 'Rs ' + Math.round(Number(n) || 0).toLocaleString('en-PK');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const STATE = { free: 'Free', reserved: 'Reserved', seated: 'Seated', waiting: 'Waiting for food', bill_requested: 'Wants the bill' };
  const ROUND = r => r.status === 'rejected' ? 'Cancelled' : r.status === 'pending' ? 'Waiting to accept' : (r.served || r.status === 'delivered') ? 'Served' : 'Being made';
  let data = null, open = null, pay = 'cod', tip = 'none', closeRef = null, busy = false, timer = null;

  function error(m) { $('tbErr').textContent = m || ''; $('tbErr').hidden = !m; }
  async function post(action, fields) {
    const fd = new FormData();
    fd.append('action', action);
    Object.entries(fields || {}).forEach(([k, v]) => fd.append(k, v));
    const r = await fetch('tables.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    if (!r.ok) throw new Error('The server did not answer. Try again.');
    const out = await r.json();
    if (out.error) throw new Error(out.error);
    return out;
  }

  // Keeps the Dine-in table and waiter pickers on the order screen current
  function fillPickers() {
    const t = $('dineTable'), w = $('dineWaiter');
    if (t && data) {
      const keep = t.value;
      t.innerHTML = '<option value="">Pick table</option>' + data.areas.map(a => `<optgroup label="${esc(a.name)}">${a.tables.map(x => `<option value="${x.id}">${esc(x.name)} · ${x.seats} seats${x.state === 'free' ? '' : ' · ' + STATE[x.state].toLowerCase()}</option>`).join('')}</optgroup>`).join('');
      t.value = keep;
    }
    if (w && data) {
      const keep = w.value;
      w.innerHTML = '<option value="">No waiter</option>' + data.waiters.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('');
      w.value = keep;
    }
  }

  async function refresh() {
    if (!navigator.onLine) return null;
    try { data = await post('list'); fillPickers(); badge(); return data; } catch (e) { return null; }
  }

  // The header button shows how many tables need the cashier (bill wanted or transfer to check)
  function badge() {
    const b = $('tablesBtn');
    if (!b || !data) return;
    const n = data.areas.reduce((a, ar) => a + ar.tables.filter(t => t.state === 'bill_requested' || t.transfer).length, 0);
    b.dataset.count = n || '';
  }

  function drawGrid() {
    $('tbDetail').hidden = true; $('tbGrid').hidden = false;
    if (!data || !data.areas.length) { $('tbGrid').innerHTML = '<p class="cash-lead">No tables yet. The owner adds them on the Tables page.</p>'; return; }
    const free = data.areas.flatMap(a => a.tables).filter(t => t.state === 'free');
    const reqs = (data.requests || []).map(r => `<div class="tb-req">
        <div><b>${esc(r.name || 'Customer')}</b> · ${esc(r.phone || '')} · ${rs(r.total)}${r.scheduled_for ? ' · for ' + esc(r.scheduled_for.slice(0, 16)) : ''}</div>
        <div class="tb-req-row"><select class="pos-input" data-req-table="${esc(r.id)}" aria-label="Table for ${esc(r.name || 'customer')}"><option value="">Pick a free table</option>${free.map(t => `<option value="${t.id}">${esc(t.name)} · ${t.seats} seats</option>`).join('')}</select>
        <button type="button" class="tb-x" data-reserve="${esc(r.id)}">Save table</button></div></div>`).join('');
    $('tbGrid').innerHTML = (reqs ? `<h3 class="tb-area">Website table requests: save a table, then call to confirm</h3>${reqs}` : '') + data.areas.map(a => `<h3 class="tb-area">${esc(a.name)}</h3><div class="tb-tiles">${a.tables.map(t => `
      <button type="button" class="tb-tile st-${t.state}${t.transfer ? ' st-transfer' : ''}" data-table="${t.id}" ${t.visit_id ? '' : 'data-free="1"'}>
        <b>${esc(t.name)}</b><span>${t.seats} seats · ${STATE[t.state]}</span>
        ${t.visit_id ? `<span>${t.minutes} min · ${rs(t.bill)}${t.waiter ? ' · ' + esc(t.waiter) : ''}</span>` : ''}
        ${t.reserved ? `<span>${esc(t.reserved.name || '')} ${esc(t.reserved.phone || '')}</span>` : ''}
        ${t.pending ? `<em>${t.pending} to accept</em>` : ''}${t.transfer ? '<em>Transfer to confirm</em>' : ''}
      </button>`).join('')}</div>`).join('');
  }

  async function openTable(tableId) {
    const t = data.areas.flatMap(a => a.tables).find(x => x.id === tableId);
    if (!t || !t.visit_id) return;
    error('');
    try { open = await post('detail', { visit_id: t.visit_id }); } catch (e) { return error(e.message); }
    pay = open.transfer ? (open.transfer.method === 'jazzcash' || open.transfer.method === 'easypaisa' ? 'jazzcash' : 'bank_transfer') : 'cod';
    tip = 'none'; closeRef = 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    drawDetail();
    updateBill();
  }

  function drawDetail() {
    $('tbGrid').hidden = true; $('tbDetail').hidden = false;
    const waiters = data.waiters.map(w => `<option value="${w.id}" ${open.waiter_id === +w.id ? 'selected' : ''}>${esc(w.name)}</option>`).join('');
    const reserved = open.status === 'reserved';
    $('tbDetail').innerHTML = `
      <button type="button" class="tb-back" data-back="1">&larr; All tables</button>
      <h3 class="tb-dh">${esc(open.table)}</h3>
      <label class="cash-field">Waiter<select class="pos-input" id="tbWaiter"><option value="">No waiter</option>${waiters}</select></label>
      ${open.rounds.map((r, i) => `<div class="tb-round ${r.status === 'rejected' ? 'off' : ''}">
        <div class="tb-rh"><b>Order ${i + 1} · ${r.source}</b><span>${ROUND(r)}</span>${r.status !== 'rejected' ? `<button type="button" class="tb-x" data-cancel-round="${esc(r.id)}">Cancel order</button>` : ''}</div>
        ${r.items.map(it => `<div class="tb-item ${it.cancelled_at ? 'off' : ''}"><span>${it.qty} × ${esc(it.item_name)}</span><span>${rs(it.item_total)}</span>${!it.cancelled_at && r.status !== 'rejected' ? `<button type="button" class="tb-x" data-cancel-item="${it.id}" aria-label="Cancel ${esc(it.item_name)}">Cancel</button>` : ''}</div>`).join('')}
        ${r.cancel_reason ? `<small>Cancelled: ${esc(r.cancel_reason)}</small>` : ''}
      </div>`).join('') || `<p class="cash-lead">${open.status === 'reserved' ? 'Reserved' : 'Seated'}, nothing ordered yet.</p>`}
      ${open.transfer ? `<div class="tb-transfer"><b>Customer says they paid by ${esc(open.transfer.method.replace('_', ' '))}</b><span>Transaction ID ${esc(open.transfer.ref)}${open.transfer.tip ? ' · tip ' + rs(open.transfer.tip) : ''}</span><button type="button" class="pos-place" data-confirm-transfer="1">Money arrived: close bill</button></div>` : ''}
      ${!reserved && !open.rounds.some(r => r.status !== 'rejected') ? '<button type="button" class="pos-place" data-clear="1">Clear table (nothing on the bill)</button>' : ''}
      ${reserved || !open.rounds.some(r => r.status !== 'rejected') ? '' : `<div class="tb-pay">
        <div class="cash-tabs" role="group" aria-label="Paid with">${[['cod', 'Cash'], ['stripe', 'Card'], ['bank_transfer', 'Bank']].map(([k, l]) => `<button type="button" class="cash-tab ${pay === k ? 'on' : ''}" data-pay="${k}" aria-pressed="${pay === k}">${l}</button>`).join('')}</div>
        ${data.tips ? `<div class="cash-tabs tb-tips" role="group" aria-label="Tip">${[['none', 'No tip'], ['5', '5%'], ['10', '10%'], ['other', 'Other']].map(([k, l]) => `<button type="button" class="cash-tab ${tip === k ? 'on' : ''}" data-tip="${k}" aria-pressed="${tip === k}">${l}</button>`).join('')}</div>
        <label class="cash-field" id="tbOtherWrap" ${tip === 'other' ? '' : 'hidden'}>Tip amount (Rs)<input class="pos-input" id="tbTipOther" type="number" min="0" step="10" inputmode="numeric"></label>` : ''}
        <div class="tb-bill" id="tbBill" aria-live="polite"></div>
        <button type="button" class="pos-place" data-close-bill="1">Close bill</button>
      </div>`}`;
  }

  async function updateBill() {
    const box = $('tbBill');
    if (!box) return;
    try {
      const b = await post('bill', { visit_id: open.visit_id, pay_method: pay, tip_choice: tip, tip_other: ($('tbTipOther') || {}).value || 0 });
      box.innerHTML = `<div><span>Food</span><span>${rs(b.subtotal)}</span></div>${b.discount > 0 ? `<div><span>Deals</span><span>−${rs(b.discount)}</span></div>` : ''}${b.tax_amount > 0 ? `<div><span>Tax ${b.tax_rate}%</span><span>${rs(b.tax_amount)}</span></div>` : ''}${b.tip > 0 ? `<div><span>Tip</span><span>${rs(b.tip)}</span></div>` : ''}<div class="big"><span>Total</span><span>${rs(b.total)}</span></div>`;
    } catch (e) { error(e.message); }
  }

  async function act(fn) {
    if (busy) return;
    busy = true; error('');
    try { await fn(); } catch (e) { error(e.message); } finally { busy = false; }
  }

  function done(out) {
    $('tbDetail').innerHTML = `<div class="cash-result is-ok"><div class="cash-diff"><span>Bill closed</span><b>${rs(out.total)}</b></div></div>
      <a class="pos-place" href="${out.receipt}" target="_blank" rel="noopener" style="display:flex;align-items:center;justify-content:center;text-decoration:none">Print receipt</a>
      <button type="button" class="tb-back" data-back="1" style="margin-top:12px">&larr; All tables</button>`;
    refresh();
  }

  ov.addEventListener('click', async e => {
    const b = e.target.closest('button');
    if (e.target === ov) return close();
    if (!b) return;
    const d = b.dataset;
    if (d.view) return setView(d.view);
    if (b.closest('#tbFloor')) return;
    if (d.table && !d.free) return openTable(+d.table);
    if (d.reserve) {
      const sel = ov.querySelector(`[data-req-table="${CSS.escape(d.reserve)}"]`);
      if (!sel || !sel.value) return error('Pick a free table first.');
      return act(async () => { await post('reserve', { order_id: d.reserve, table_id: sel.value }); await refresh(); drawGrid(); window.toast && toast('Table saved. Call the customer, then accept their order.'); });
    }
    if (d.clear) {
      if (!(await ffConfirm('Nothing is on its bill.', { title: 'Free this table?', ok: 'Free table' }))) return;
      return act(async () => { await post('clear', { visit_id: open.visit_id }); await refresh(); drawGrid(); });
    }
    if (d.back) return refresh().then(drawGrid);
    if (d.pay) { pay = d.pay; drawDetail(); return updateBill(); }
    if (d.tip) { tip = d.tip; drawDetail(); return updateBill(); }
    if (d.cancelItem || d.cancelRound) {
      const reason = await ffPrompt('The reason is kept with the bill.', { title: d.cancelItem ? 'Why is this item cancelled?' : 'Why is this order cancelled?', ok: 'Cancel it', placeholder: 'For example: customer changed their mind' });
      if (!reason || !reason.trim()) return;
      return act(async () => {
        await post(d.cancelItem ? 'cancel_item' : 'cancel_round', d.cancelItem ? { order_item_id: d.cancelItem, reason } : { order_id: d.cancelRound, reason });
        await openTable(data.areas.flatMap(a => a.tables).find(x => x.visit_id === open.visit_id).id);
      });
    }
    if (d.closeBill) {
      if (!(await ffConfirm('The table becomes free.', { title: 'Close this bill?', ok: 'Close bill' }))) return;
      return act(async () => done(await post('close', { visit_id: open.visit_id, pay_method: pay, tip_choice: tip, tip_other: ($('tbTipOther') || {}).value || 0, client_ref: closeRef })));
    }
    if (d.confirmTransfer) {
      if (!(await ffConfirm('Check your bank or wallet app first.', { title: 'Has the money arrived?', ok: 'Yes, it arrived', cancel: 'Not yet' }))) return;
      return act(async () => done(await post('confirm_transfer', { visit_id: open.visit_id, client_ref: closeRef })));
    }
  });
  ov.addEventListener('input', e => { if (e.target.id === 'tbTipOther') updateBill(); });
  ov.addEventListener('change', e => {
    if (e.target.id === 'tbWaiter') act(() => post('set_waiter', { visit_id: open.visit_id, waiter_id: e.target.value }));
  });

  // Floor view: the drawn plan with bookings (js/ff-floor.js). The cashier's choice of view is remembered on this till.
  let floor = null, view = 'floor';
  try { view = localStorage.getItem('ff-tables-view') || 'floor'; } catch (e) {}
  function setView(v) {
    view = window.FFFloor ? v : 'list';
    try { localStorage.setItem('ff-tables-view', view); } catch (e) {}
    ov.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', b.dataset.view === view));
    ov.querySelector('.tb-sheet').classList.toggle('is-floor', view === 'floor');
    $('tbFloor').hidden = view !== 'floor';
    if (view === 'floor') {
      $('tbGrid').hidden = true; $('tbDetail').hidden = true;
      if (!floor) floor = FFFloor.mount($('tbFloor'), { mode: 'live', api: '../admin/floor_api.php', onOpenTable: fromFloor });
      else floor.reload();
    } else drawGrid();
  }
  // From the plan: 'bill' opens the table's bill here; 'order' goes to the order screen with Dine-in and the table picked
  async function fromFloor(tableId, kind) {
    await refresh();
    if (kind === 'order') {
      close();
      const pill = document.querySelector('.src-pill[data-src="dine_in"]');
      if (pill && window.setSource) window.setSource(pill);
      const sel = $('dineTable');
      if (sel) { sel.value = String(tableId); sel.dispatchEvent(new Event('change')); }
      window.toast && toast('Dine-in: add the items, then place the order');
      return;
    }
    view = 'list';
    ov.querySelector('.tb-sheet').classList.remove('is-floor');
    $('tbFloor').hidden = true;
    ov.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', b.dataset.view === 'list'));
    drawGrid();
    openTable(tableId);
  }

  async function show() {
    ov.hidden = false; error('');
    $('tbOffline').hidden = navigator.onLine;
    if (!navigator.onLine) { $('tbFloor').hidden = true; return; }
    await refresh();
    if (view === 'floor' && window.FFFloor) { setView('floor'); return; }
    drawGrid();
    clearInterval(timer);
    timer = setInterval(() => { if (!ov.hidden && $('tbDetail').hidden && view === 'list') refresh().then(drawGrid); }, 15000);
  }
  function close() { ov.hidden = true; clearInterval(timer); }

  $('tablesBtn') && $('tablesBtn').addEventListener('click', show);
  $('tbClose').addEventListener('click', close);
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && !ov.hidden) close(); });
  window.ffTables = { refresh, show };
  document.addEventListener('DOMContentLoaded', refresh);
  setInterval(() => { if (ov.hidden) refresh(); }, 30000);
})();
