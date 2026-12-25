/* cashier/cash.js — The Cash panel: open a shift, receive cash from riders and salesmen, paid out, close with a blind count. */
(function () {
  const $ = id => document.getElementById(id);
  const ov = $('cashOv');
  if (!ov) return;
  const rs = n => 'Rs ' + Math.round(Number(n) || 0).toLocaleString('en-PK');
  const newRef = () => 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  // One reference per form, kept through errors and retries, replaced only after the server confirms.
  // If a reply is lost and the cashier taps again, the server sees the same reference and saves it once.
  const refs = {};
  const ref = form => (refs[form.id] = refs[form.id] || newRef());
  const doneRef = form => { delete refs[form.id]; };
  let status = null, busy = false;

  function show(id) {
    ['paneOpen', 'paneShift', 'paneResult'].forEach(p => { $(p).hidden = p !== id; });
  }
  function error(msg) { $('cashErr').textContent = msg || ''; $('cashErr').hidden = !msg; }

  async function post(action, data) {
    const fd = data instanceof FormData ? data : new FormData();
    fd.append('action', action);
    const resp = await fetch('cash.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    if (!resp.ok) throw new Error('The server did not answer. Try again.');
    const out = await resp.json();
    if (out.error) throw new Error(out.error);
    return out;
  }

  // Keeps the Car order salesman list current
  function fillSalesmen(list) {
    const sel = $('carSalesman');
    if (!sel || !Array.isArray(list)) return;
    const keep = sel.value;
    sel.innerHTML = '<option value="">Pick salesman</option>' + list.map(s => `<option value="${s.id}">${escapeHtml(s.name)}</option>`).join('');
    sel.value = keep;
  }
  function escapeHtml(s) { return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }

  function render() {
    error('');
    if (!status.shift_open) {
      show('paneOpen');
      $('openFloat').value = Math.round(status.default_float || 0);
      const needs = !!status.needs_branch;
      $('openBranchWrap').hidden = !needs;
      $('openBranch').required = needs;
      if (needs) $('openBranch').innerHTML = '<option value="">Pick branch</option>' + (status.branches || []).map(b => `<option value="${b.id}">${escapeHtml(b.name)}</option>`).join('');
      return;
    }
    show('paneShift');
    const t = new Date(String(status.opened_at).replace(' ', 'T'));
    $('shiftMeta').textContent = `Shift open since ${t.toLocaleTimeString('en-PK', { hour: 'numeric', minute: '2-digit' })} · started with ${rs(status.opening_float)}`;
    const people = status.people || [];
    $('recPerson').innerHTML = people.length
      ? '<option value="">Pick rider or salesman</option>' + people.map(p => `<option value="${p.type}:${p.id}" data-amount="${p.amount}">${escapeHtml(p.name)} (${p.type}) · holds ${rs(p.amount)}</option>`).join('')
      : '<option value="">No riders or salesmen yet</option>';
  }

  async function refresh() {
    if (!navigator.onLine) return null;
    try {
      status = await post('status');
      fillSalesmen(status.salesmen);
      return status;
    } catch (e) { return null; }
  }

  async function openPanel() {
    ov.hidden = false;
    error('');
    const offline = !navigator.onLine;
    $('cashOffline').hidden = !offline;
    ov.querySelectorAll('form button, form input, form select').forEach(el => { el.disabled = offline; });
    if (offline) { show(status && status.shift_open ? 'paneShift' : 'paneOpen'); return; }
    if (await refresh()) render(); else error('Could not reach the server. Check the internet and try again.');
  }
  function closePanel() { ov.hidden = true; }

  async function submit(form, action, extra, done) {
    if (busy) return;
    busy = true;
    const btn = form.querySelector('button[type="submit"]');
    if (btn) btn.disabled = true;
    try {
      const fd = new FormData(form);
      Object.entries(extra || {}).forEach(([k, v]) => fd.set(k, v));
      const out = await post(action, fd);
      await done(out);
    } catch (e) {
      error(e.message);
    } finally {
      busy = false;
      if (btn) btn.disabled = false;
    }
  }

  $('cashBtn') && $('cashBtn').addEventListener('click', openPanel);
  $('cashClose').addEventListener('click', closePanel);
  ov.addEventListener('click', e => { if (e.target === ov) closePanel(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && !ov.hidden) closePanel(); });

  ov.querySelectorAll('.cash-tab').forEach(tab => tab.addEventListener('click', () => {
    ov.querySelectorAll('.cash-tab').forEach(t => { const on = t === tab; t.classList.toggle('on', on); t.setAttribute('aria-selected', on); });
    ov.querySelectorAll('#paneShift .cash-pane').forEach(p => { p.hidden = p.dataset.pane !== tab.dataset.tab; });
    error('');
  }));

  // Changing what is entered makes it a different action, so it gets a fresh reference
  ['formReceive', 'formPaidOut'].forEach(id => ['input', 'change'].forEach(ev => $(id).addEventListener(ev, () => doneRef($(id)))));

  $('recPerson').addEventListener('change', e => {
    const opt = e.target.selectedOptions[0];
    const held = opt ? Number(opt.dataset.amount || 0) : 0;
    $('recAmount').value = held > 0 ? Math.round(held) : '';
  });

  $('paneOpen').addEventListener('submit', e => {
    e.preventDefault();
    submit(e.target, 'open', {}, async () => { await refresh(); closePanel(); window.toast && toast('Shift started'); });
  });

  $('formReceive').addEventListener('submit', e => {
    e.preventDefault();
    const [type, id] = String($('recPerson').value).split(':');
    if (!type) { error('Pick who is handing in cash.'); return; }
    submit(e.target, 'receive', { person_type: type, person_id: id, client_ref: ref(e.target) }, async () => {
      doneRef(e.target);
      e.target.reset();
      await refresh(); render();
      window.toast && toast('Cash received');
    });
  });

  $('formPaidOut').addEventListener('submit', e => {
    e.preventDefault();
    submit(e.target, 'paid_out', { client_ref: ref(e.target) }, async () => { doneRef(e.target); e.target.reset(); window.toast && toast('Paid out recorded'); });
  });

  // Note counts add up into the total; typing a total directly also works
  const noteInputs = [...ov.querySelectorAll('[data-note]')];
  noteInputs.forEach(inp => inp.addEventListener('input', () => {
    const total = noteInputs.reduce((sum, i) => sum + (Number(i.value) || 0) * Number(i.dataset.note), 0);
    $('closeCounted').value = total || '';
  }));

  $('formCloseShift').addEventListener('submit', async e => {
    e.preventDefault();
    const counted = Number($('closeCounted').value || 0);
    if (!(await ffConfirm(`You counted ${rs(counted)}. This can't be changed afterwards.`, { title: 'Close the shift?', ok: 'Close shift' }))) return;
    const notes = {};
    noteInputs.forEach(i => { if (Number(i.value) > 0) notes[i.dataset.note] = Number(i.value); });
    submit(e.target, 'close', { note_counts: JSON.stringify(notes) }, async out => {
      $('resExpected').textContent = rs(out.expected);
      $('resCounted').textContent = rs(out.counted);
      const exact = Math.abs(out.difference) < 1;
      const side  = out.difference < 0 ? 'short by' : 'over by';
      $('resLabel').textContent = out.status === 'ok' ? (exact ? 'Matches' : 'OK · ' + side) : side.charAt(0).toUpperCase() + side.slice(1);
      $('resDiff').textContent = exact ? '' : rs(Math.abs(out.difference));
      $('resultBox').className = 'cash-result is-' + out.status;
      e.target.reset();
      $('startNext').dataset.float = out.counted;
      show('paneResult');
    });
  });

  $('startNext').addEventListener('click', async () => {
    await refresh();
    render();
    $('openFloat').value = Math.round(Number($('startNext').dataset.float) || 0);
  });

  // Before the first order: if no shift is open, ask for the opening cash
  window.ffCash = { refresh, open: openPanel, isOpen: () => !!(status && status.shift_open) };
  document.addEventListener('DOMContentLoaded', async () => {
    const st = await refresh();
    if (st && !st.shift_open) openPanel();
  });
  window.addEventListener('online', refresh);
})();
