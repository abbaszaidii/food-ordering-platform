/* js/ff-floor.js — The floor plan: tables drawn where they stand, coloured by what each needs, with today's bookings.
   FFFloor.mount(el, {mode, api, branch, onOpenTable, load, call}) -> {reload, setMode, mode}
     mode: 'live' (till and owner: seat, book, move), 'edit' (owner: move, add, change, remove tables), 'view' (waiter: look only)
     api:  admin/floor_api.php (live and edit). A host can pass load() and call(action, fields) instead (the waiter phone does).
     onOpenTable(tableId, kind): kind 'order' or 'bill'. Without it those buttons are not shown.
   Needs js/ff-dialog.js (ffConfirm, ffPrompt) and css/floor.css. */
(function () {
  'use strict';
  const LABEL = { free: 'Free', reserved: 'Reserved', seated: 'Seated', food: 'Waiting for food', bill: 'Wants the bill', late: 'Booking late' };
  const TAGS = { birthday: 'Birthday', vip: 'VIP', advance_paid: 'Advance paid' };
  const SHAPES = { round: [100, 100, 2], square: [100, 100, 4], long: [180, 80, 6], diamond: [100, 100, 4] };
  const W = 1000, H = 680, SNAP = 20;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const rs = n => 'Rs ' + Math.round(Number(n) || 0).toLocaleString('en-PK');
  const guests = n => n + (n === 1 ? ' guest' : ' guests');
  const snap = v => Math.round(v / SNAP) * SNAP;
  const pad = n => String(n).padStart(2, '0');

  function mount(root, o) {
    o = o || {};
    const S = { mode: o.mode || 'live', data: null, area: null, sel: null, walk: 0, moving: null, picking: null, tab: 'plan', wa: null, err: '', scale: 1, timer: null, accTables: null };
    root.classList.add('fff');
    root.innerHTML = `
      <div class="f-bar">
        <div class="f-pills" role="tablist"><button type="button" data-tab="list">List</button><button type="button" data-tab="plan" class="on">Plan</button></div>
        <div class="f-areas" role="tablist" aria-label="Floors"></div>
        <div class="f-legend" aria-hidden="true">${Object.entries({ free: '#fff', reserved: '#cfe3fb', seated: '#bfe9eb', food: '#ffe1b8', bill: '#fff1a8', late: '#fbd3cf' })
          .map(([k, c]) => `<span><i style="background:${c}"></i>${k === 'food' ? 'Food' : k === 'bill' ? 'Bill' : k === 'late' ? 'Late' : LABEL[k]}</span>`).join('')}</div>
      </div>
      <div class="f-body">
        <aside class="f-side" aria-label="Bookings and seated tables">
          <div class="f-list" aria-live="polite"></div>
          ${S.mode === 'view' ? '' : `<button type="button" class="f-newbk" data-act="new">+ Booking</button>
          <div class="f-walk"><p>Walk-in: how many guests? Then tap a free table.</p><div>${[1, 2, 3, 4, 5, 6, 7, 8].map(n => `<button type="button" data-walk="${n}" aria-pressed="false">${n}</button>`).join('')}</div></div>`}
        </aside>
        <section class="f-planwrap" aria-label="Floor plan">
          <p class="f-hint" hidden></p>
          <div class="f-scale"><div class="f-canvas"></div></div>
        </section>
        <aside class="f-panel" hidden></aside>
      </div>
      <div class="f-toast" role="status" style="position:fixed;left:50%;bottom:20px;transform:translateX(-50%);background:#1d1b16;color:#fff;padding:12px 18px;border-radius:12px;font-weight:800;z-index:200;display:none"></div>`;
    const q = s => root.querySelector(s);
    const els = { areas: q('.f-areas'), list: q('.f-list'), wrap: q('.f-planwrap'), scale: q('.f-scale'), canvas: q('.f-canvas'), panel: q('.f-panel'), hint: q('.f-hint'), toast: q('.f-toast') };

    function toast(m) { els.toast.textContent = m; els.toast.style.display = 'block'; clearTimeout(toast.t); toast.t = setTimeout(() => { els.toast.style.display = 'none'; }, 2600); }
    async function call(action, fields) {
      if (o.call) return o.call(action, fields || {});
      const fd = new FormData();
      fd.append('action', action);
      if (o.branch) fd.append('branch', o.branch);
      Object.entries(fields || {}).forEach(([k, v]) => fd.append(k, v ?? ''));
      const r = await fetch(o.api, { method: 'POST', body: fd, credentials: 'same-origin' });
      const body = await r.json().catch(() => ({ error: 'The server did not answer. Try again.' }));
      if (!r.ok || body.error) throw new Error(body.error || 'Please try again.');
      return body;
    }
    const tables = () => S.data ? S.data.areas.flatMap(a => a.tables.map(t => Object.assign(t, { area_id: a.id }))) : [];
    const tableById = id => tables().find(t => t.id === id);
    const bookingById = id => (S.data && S.data.upcoming || []).find(b => b.id === id);
    const editing = () => S.mode === 'edit';

    async function reload() {
      try {
        S.data = o.load ? await o.load() : await call('state');
        const shown = S.data.areas.filter(a => editing() || a.tables.length);
        if (!shown.some(a => a.id === S.area)) S.area = shown.length ? shown[0].id : null;
        S.err = '';
      } catch (e) { S.err = e.message; }
      draw();
    }

    // ── Drawing ─────────────────────────────────────────────
    function draw() {
      root.classList.toggle('f-edit', editing());
      root.classList.toggle('f-view', S.mode === 'view');
      root.dataset.tab = S.tab;
      root.querySelectorAll('[data-tab]').forEach(b => b.classList.toggle('on', b.dataset.tab === S.tab));
      drawAreas(); drawList(); drawCanvas(); drawHint();
      const typing = els.panel.contains(document.activeElement) && /INPUT|SELECT|TEXTAREA/.test(document.activeElement.tagName);
      if (!typing) drawPanel();
      fit();
    }
    function drawAreas() {
      if (!S.data) { els.areas.innerHTML = ''; return; }
      els.areas.innerHTML = S.data.areas.filter(a => editing() || a.tables.length).map(a =>
        `<button type="button" role="tab" aria-selected="${a.id === S.area}" class="${a.id === S.area ? 'on' : ''}" data-area="${a.id}">${esc(a.name)}${editing() ? '' : ` <small>(${a.tables.filter(t => t.state === 'free').length} free)</small>`}</button>`).join('');
    }
    function tagHtml(b) {
      return (b.tags || []).map(t => `<span class="f-tag ${esc(t)}">${esc(TAGS[t] || t)}</span>`).join('')
        + (b.note ? `<span class="f-tag note">${esc(b.note.length > 28 ? b.note.slice(0, 27) + '…' : b.note)}</span>` : '')
        + (b.noshows ? `<span class="f-tag warn">${b.noshows} no-show${b.noshows > 1 ? 's' : ''} before</span>` : '');
    }
    function drawList() {
      if (!S.data) { els.list.innerHTML = S.err ? `<p class="f-empty">${esc(S.err)}</p>` : '<p class="f-empty">Loading…</p>'; return; }
      const up = S.data.upcoming || [], seated = S.data.seated || [];
      const live = S.mode === 'live';
      els.list.innerHTML =
        `<div class="f-grp"><span>Upcoming</span><span>${up.length} · ${up.reduce((n, b) => n + b.party, 0)} guests</span></div>` +
        (up.length ? up.map(b => {
          const chip = b.status === 'requested' ? ['requested', 'New'] : b.late ? ['late', 'Late'] : ['confirmed', b.table ? esc(b.table) : 'Booked'];
          return `<button type="button" class="f-bk ${S.sel && S.sel.booking === b.id ? 'on' : ''}" data-booking="${b.id}" ${live ? 'draggable="true"' : ''}>
            <time>${esc(b.time).replace(' ', '<br>')}</time>
            <div><b>${esc(b.name)}</b><small><span>${guests(b.party)}</span>${b.table ? `<span>${esc(b.table)}</span>` : '<span>No table yet</span>'}</small>${tagHtml(b)}</div>
            <span class="f-st ${chip[0]}">${chip[1]}</span></button>`;
        }).join('') : '<p class="f-empty">No more bookings today.</p>') +
        `<div class="f-grp"><span>Seated</span><span>${seated.length} tables</span></div>` +
        (seated.length ? seated.map(t => `<button type="button" class="f-bk" data-goto="${t.table_id}">
            <time>${t.minutes}<br>min</time>
            <div><b>${esc(t.guest || 'Walk-in')}</b><small><span>${esc(t.table)}</span>${t.party ? `<span>${guests(t.party)}</span>` : ''}${t.bill ? `<span>${rs(t.bill)}</span>` : ''}</small></div>
            <span class="f-st ${t.state}">${t.state === 'bill' ? 'Bill' : t.state === 'food' ? 'Food' : 'In'}</span></button>`).join('') : '<p class="f-empty">Nobody seated.</p>');
    }
    function drawCanvas() {
      const area = S.data && S.data.areas.find(a => a.id === S.area);
      if (!area) { els.canvas.innerHTML = `<div class="f-noplan">${S.data ? 'No tables yet.' + (editing() ? ' Add one with the buttons on the right.' : ' The owner adds them on the Tables page.') : ''}</div>`; return; }
      const pickable = t => t.state === 'free' && (S.walk || S.moving || S.picking);
      els.canvas.innerHTML = area.tables.map(t => {
        const inner = editing() ? `<b>${t.seats}</b>seats` : t.state === 'free' ? `<b>${t.seats}</b>seats`
          : ['seated', 'food', 'bill'].includes(t.state) ? `<b>${t.party ? guests(t.party) : ''}</b>${t.minutes} min` : `<b>${t.party ? guests(t.party) : ''}</b>${LABEL[t.state]}`;
        return `<div class="f-tbl ${esc(t.shape)} ${t.state || 'free'} ${S.sel && S.sel.table === t.id ? 'sel' : ''} ${pickable(t) ? 'pickable' : ''}" data-id="${t.id}"
          style="left:${t.x}px;top:${t.y}px;width:${t.w}px;height:${t.h}px" tabindex="0" role="button"
          aria-label="${esc(t.name)}, ${t.seats} seats, ${LABEL[t.state || 'free']}${t.guest ? ', ' + esc(t.guest) : ''}">
          <div class="in">${inner}</div>${t.guest && !editing() ? `<span class="who">${esc(t.guest)}</span>` : ''}<span class="num">${esc(t.name)}</span></div>`;
      }).join('');
    }
    function drawHint() {
      let text = '';
      if (S.moving) text = 'Tap a free table to move them';
      else if (S.picking) { const b = bookingById(S.picking); text = b ? `Tap a free table to ${b.status === 'requested' ? 'accept' : 'seat'} ${b.name}` : ''; }
      else if (S.walk) text = `Walk-in of ${S.walk}: tap a free table`;
      els.hint.hidden = !text;
      els.hint.innerHTML = text ? `<span>${esc(text)}</span><button type="button" data-act="cancel-pick">Cancel</button>` : '';
      root.querySelectorAll('[data-walk]').forEach(b => { b.classList.toggle('on', +b.dataset.walk === S.walk); b.setAttribute('aria-pressed', +b.dataset.walk === S.walk); });
    }
    function fit() {
      const w = els.wrap.clientWidth - 28;
      S.scale = Math.max(0.55, Math.min(1, w / W));   // on phones the plan scrolls sideways inside its box rather than shrinking past reading
      els.scale.style.width = W * S.scale + 'px';
      els.scale.style.height = H * S.scale + 'px';
      els.canvas.style.transform = `scale(${S.scale})`;
    }

    // ── The panel (details and actions) ────────────────────
    const showPanel = html => { els.panel.innerHTML = `<button type="button" class="f-close" data-act="close-panel" aria-label="Close">&times;</button>${S.err ? `<p class="f-err" role="alert">${esc(S.err)}</p>` : ''}${html}`; els.panel.hidden = false; };
    const hidePanelSmall = () => { if (window.matchMedia('(max-width:1180px)').matches && !S.sel) els.panel.hidden = true; };
    function drawPanel() {
      if (editing()) return editPanel();
      if (S.sel && S.sel.table) return tablePanel(tableById(S.sel.table));
      if (S.sel && S.sel.booking) return bookingPanel(bookingById(S.sel.booking));
      if (S.sel && S.sel.newBooking) return newBookingPanel(S.sel.newBooking);
      const all = tables(), busy = all.filter(t => t.state !== 'free').length;
      showPanel(`<h3>Today</h3><p class="sub">${busy} of ${all.length} tables in use</p>
        <dl class="f-kv"><dt>Bookings to come</dt><dd>${(S.data && S.data.upcoming || []).length}</dd><dt>Open bills</dt><dd>${rs((S.data && S.data.seated || []).reduce((n, t) => n + t.bill, 0))}</dd></dl>
        <p class="f-empty" style="padding:0">${S.mode === 'view' ? 'Tap a table to see who is there.' : 'Tap a table for its details. Drag a booking onto a free table (or tap the booking, then the table) to seat it. For a walk-in, pick the party size, then tap a free table.'}</p>`);
      hidePanelSmall();
    }
    function tablePanel(t) {
      if (!t) { S.sel = null; return drawPanel(); }
      const live = S.mode === 'live', st = t.state || 'free';
      const kv = [];
      if (t.guest) kv.push(['Guest', esc(t.guest)]);
      if (t.party) kv.push(['Party', guests(t.party)]);
      if (['seated', 'food', 'bill'].includes(st)) { kv.push(['Seated', t.minutes + ' min']); kv.push(['Bill so far', rs(t.bill)]); }
      if (t.next) kv.push(['Next booking', `${esc(t.next.time)} · ${esc(t.next.name)} (${t.next.party})`]);
      let acts = '';
      if (live) {
        if (st === 'free') acts = `<p class="sub" style="margin:0">Seat a walk-in: how many?</p><div class="f-sizes">${[1, 2, 3, 4, 5, 6, 7, 8].filter(n => n <= t.seats).map(n => `<button type="button" data-act="walkin" data-size="${n}">${n}</button>`).join('')}</div>
          <button type="button" class="f-btn g" data-act="new" data-table="${t.id}">Book this table</button>`;
        if (['reserved', 'late'].includes(st) && t.booking_id) acts = `<button type="button" class="f-btn y" data-act="seat" data-booking="${t.booking_id}">Guests arrived: seat them</button>
          ${st === 'late' ? `<button type="button" class="f-btn g" data-act="noshow" data-booking="${t.booking_id}">No-show: free the table</button>` : ''}
          <button type="button" class="f-btn g" data-act="open-booking" data-booking="${t.booking_id}">Booking details</button>`;
        if (st === 'reserved' && !t.booking_id && t.visit_id) acts = `<p class="f-empty" style="padding:0">Held for a website dine-in order.</p>${o.onOpenTable ? `<button type="button" class="f-btn y" data-act="bill">Open on the till</button>` : ''}`;
        if (['seated', 'food', 'bill'].includes(st)) acts = `${o.onOpenTable ? `<button type="button" class="f-btn y" data-act="order">Take an order</button><button type="button" class="f-btn g" data-act="bill">${st === 'bill' ? 'Close the bill' : 'Open the bill'}</button>` : ''}
          <button type="button" class="f-btn g" data-act="move">Move to another table</button>`;
      }
      showPanel(`<h3>${esc(t.name)}</h3><p class="sub">${t.seats} seats · ${LABEL[st]}</p>
        ${kv.length ? `<dl class="f-kv">${kv.map(([k, v]) => `<dt>${k}</dt><dd>${v}</dd>`).join('')}</dl>` : ''}<div class="f-acts">${acts}</div>`);
    }
    function waButton() { return S.wa ? `<a class="f-btn wa" href="${esc(S.wa)}" target="_blank" rel="noopener">Send WhatsApp</a>` : ''; }
    function bookingPanel(b) {
      if (!b) {
        if (S.wa) return showPanel(`<h3>Done</h3><p class="sub">Send the customer the message.</p><div class="f-acts">${waButton()}</div>`);
        S.sel = null; return drawPanel();
      }
      const live = S.mode === 'live';
      const kv = [['When', esc(b.time)], ['Party', guests(b.party)], ['Table', b.table ? esc(b.table) : 'Not picked yet']];
      if (b.phone && live) kv.push(['Phone', `<a href="tel:${esc(b.phone.replace(/[^0-9+]/g, ''))}">${esc(b.phone)}</a>`]);
      if (b.note) kv.push(['Note', esc(b.note)]);
      kv.push(['From', esc({ website: 'Website', phone: 'Phone', whatsapp: 'WhatsApp', walk_in: 'Walk-in' }[b.source] || b.source)]);
      let acts = '';
      if (live && b.status === 'requested') {
        const opts = S.accTables && S.accTables.id === b.id ? S.accTables.list : null;
        acts = opts === null ? '<p class="f-empty" style="padding:0">Finding free tables…</p>'
          : opts.length ? `<label class="f-field">Table<select id="fAccTable">${opts.map(t => `<option value="${t.id}">${esc(t.name)} · ${t.seats} seats · ${esc(t.area)}</option>`).join('')}</select></label>
            <button type="button" class="f-btn y" data-act="accept" data-booking="${b.id}">Accept</button>`
          : '<p class="f-err" style="margin:0">No table is free then for this party. Decline, or move another booking first.</p>';
        acts += `<button type="button" class="f-btn r" data-act="decline" data-booking="${b.id}">Decline</button>`;
        if (!opts) loadAccTables(b.id);
      } else if (live) {
        acts = `${b.table_id ? `<button type="button" class="f-btn y" data-act="seat" data-booking="${b.id}">Guests arrived: seat at ${esc(b.table)}</button>` : ''}
          <button type="button" class="f-btn g" data-act="pick" data-booking="${b.id}">Seat at another table</button>
          ${b.late ? `<button type="button" class="f-btn g" data-act="noshow" data-booking="${b.id}">No-show: free the table</button>` : ''}
          <button type="button" class="f-btn g" data-act="whatsapp" data-booking="${b.id}">WhatsApp confirmation</button>
          <button type="button" class="f-btn r" data-act="cancel" data-booking="${b.id}">Cancel booking</button>`;
      }
      showPanel(`<h3>${esc(b.name)}</h3><p class="sub">${b.status === 'requested' ? 'Website request: accept or decline' : b.late ? 'Late' : 'Booked'}</p>
        <dl class="f-kv">${kv.map(([k, v]) => `<dt>${k}</dt><dd>${v}</dd>`).join('')}</dl>${tagHtml(b) ? `<p style="margin:0 0 10px">${tagHtml(b)}</p>` : ''}<div class="f-acts">${waButton()}${acts}</div>`);
    }
    async function loadAccTables(id) {
      try { S.accTables = { id, list: (await call('free_tables', { booking: id })).tables }; } catch (e) { S.accTables = { id, list: [] }; S.err = e.message; }
      if (S.sel && S.sel.booking === id) drawPanel();
    }
    function newBookingPanel(nb) {
      const now = new Date(Date.now() + 30 * 60000);
      const m = Math.ceil(now.getMinutes() / 15) * 15;
      now.setMinutes(m % 60); if (m === 60) now.setHours(now.getHours() + 1);
      const date = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`, time = `${pad(now.getHours())}:${pad(now.getMinutes())}`;
      const all = tables();
      showPanel(`<h3>New booking</h3><p class="sub">For a phone or WhatsApp booking. It is confirmed straight away.</p>
        <form id="fBook" novalidate>
          <label class="f-field">Name<input name="name" maxlength="120" required autocomplete="off"></label>
          <label class="f-field">Phone (WhatsApp)<input name="phone" type="tel" inputmode="tel" maxlength="30" required autocomplete="off"></label>
          <div class="f-row2"><label class="f-field">Guests<input name="party_size" type="number" min="1" max="30" value="2" inputmode="numeric"></label>
            <label class="f-field">From<select name="source"><option value="phone">Phone</option><option value="whatsapp">WhatsApp</option><option value="walk_in">In person</option></select></label></div>
          <div class="f-row2"><label class="f-field">Date<input name="date" type="date" value="${date}"></label><label class="f-field">Time<input name="time" type="time" step="900" value="${time}"></label></div>
          <label class="f-field">Table<select name="table_id">${all.map(t => `<option value="${t.id}" ${nb.table === t.id ? 'selected' : ''}>${esc(t.name)} · ${t.seats} seats</option>`).join('')}</select></label>
          <div class="f-checks">${Object.entries(TAGS).map(([k, l]) => `<label><input type="checkbox" name="tag" value="${k}">${l}</label>`).join('')}</div>
          <label class="f-field">Note<textarea name="note" maxlength="300"></textarea></label>
          <div class="f-acts"><button type="submit" class="f-btn y">Save booking</button><button type="button" class="f-btn g" data-act="close-panel">Cancel</button></div>
        </form>`);
    }
    function editPanel() {
      const t = S.sel && S.sel.table && tableById(S.sel.table);
      const areas = S.data ? S.data.areas : [];
      showPanel(`<h3>Edit layout</h3><p class="sub">Drag tables to where they really stand. Every change saves straight away, for every till and waiter phone.</p>
        <div class="f-tools">${Object.keys(SHAPES).map(s => `<button type="button" data-add="${s}"><span style="${s === 'round' ? 'border-radius:50%' : s === 'long' ? 'width:26px;border-radius:3px' : s === 'diamond' ? 'transform:rotate(45deg)' : 'border-radius:3px'}"></span>Add ${s}</button>`).join('')}</div>
        ${t ? `<form id="fEdit" novalidate>
          <label class="f-field">Table name<input name="name" value="${esc(t.name)}" maxlength="30"></label>
          <div class="f-row2"><label class="f-field">Seats<input name="seats" type="number" min="1" max="30" value="${t.seats}"></label>
          <label class="f-field">Shape<select name="shape">${Object.keys(SHAPES).map(s => `<option value="${s}" ${s === t.shape ? 'selected' : ''}>${s}</option>`).join('')}</select></label></div>
          <label class="f-field">Floor<select name="area_id">${areas.map(a => `<option value="${a.id}" ${a.id === t.area_id ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}</select></label>
          <div class="f-acts"><button type="submit" class="f-btn y">Save table</button><button type="button" class="f-btn r" data-act="remove">Remove ${esc(t.name)}</button></div></form>`
        : '<p class="f-empty" style="padding:0">Tap a table to rename it, change its seats or shape, or move it to another floor.</p>'}`);
      if (!t) hidePanelSmall();
    }

    // ── Actions ─────────────────────────────────────────────
    async function run(fn) {
      S.err = '';
      try { await fn(); } catch (e) { S.err = e.message; drawPanel(); if (els.panel.hidden) toast(e.message); }
    }
    const clearPicks = () => { S.walk = 0; S.moving = null; S.picking = null; };
    async function walkIn(tableId, size) {
      const t = tableById(tableId);
      let out = await call('walkin', { table: tableId, party: size });
      if (!out.visit_id && out.warning) {
        if (!(await window.ffConfirm(out.warning, { title: `Seat ${guests(size)} at ${t ? t.name : 'this table'}?`, ok: 'Seat them' }))) return;
        out = await call('walkin', { table: tableId, party: size, confirm: 1 });
      }
      clearPicks(); S.sel = { table: tableId };
      toast(`${guests(size)} seated at ${t ? t.name : 'the table'}`);
      await reload();
    }
    async function seatOrAccept(bookingId, tableId) {
      const b = bookingById(bookingId), t = tableById(tableId);
      if (!b) return;
      if (b.status === 'requested') {
        const out = await call('accept', { booking: bookingId, table: tableId });
        S.wa = out.whatsapp; S.sel = { booking: bookingId }; clearPicks();
        toast(`${b.name} booked on ${t ? t.name : 'the table'}. Send the WhatsApp.`);
      } else {
        // Seating hours early is rarely meant: tapping a booking to read it arms the next table tap
        const mins = Math.round((new Date(b.at.replace(' ', 'T')) - Date.now()) / 60000);
        if (mins > 30 && !(await window.ffConfirm(`${b.name} is booked for ${b.time}, ${mins >= 120 ? Math.round(mins / 60) + ' hours' : mins + ' minutes'} from now.`, { title: `Seat ${b.name} now at ${t ? t.name : 'this table'}?`, ok: 'Seat them now' }))) { clearPicks(); return draw(); }
        await call('seat', { booking: bookingId, table: tableId });
        clearPicks(); S.sel = { table: tableId };
        toast(`${b.name} seated`);
      }
      await reload();
    }
    async function tableTapped(id) {
      const t = tableById(id);
      if (!t) return;
      if (S.mode === 'live' && (S.moving || S.picking || S.walk) && t.state !== 'free') return toast('Pick a free table');
      if (S.mode === 'live' && S.moving) return run(async () => { await call('move', { visit: S.moving, to: id }); clearPicks(); S.sel = { table: id }; toast(`Moved to ${t.name}`); await reload(); });
      if (S.mode === 'live' && S.picking) return run(() => seatOrAccept(S.picking, id));
      if (S.mode === 'live' && S.walk) return run(() => walkIn(id, S.walk));
      S.sel = { table: id }; S.wa = null; draw();
    }

    root.addEventListener('click', async e => {
      const b = e.target.closest('button, [data-id]');
      if (!b || !root.contains(b)) return;
      const d = b.dataset;
      if (d.tab) { S.tab = d.tab; return draw(); }
      if (d.area) { S.area = +d.area; S.sel = null; return draw(); }
      if (d.walk) { S.walk = S.walk === +d.walk ? 0 : +d.walk; S.moving = null; S.picking = null; S.tab = 'plan'; return draw(); }
      if (d.goto) { const t = tableById(+d.goto); if (t) { S.area = t.area_id; S.sel = { table: t.id }; S.tab = 'plan'; } return draw(); }
      if (d.booking && b.classList.contains('f-bk')) {
        S.sel = { booking: +d.booking }; S.wa = null; S.accTables = null;
        S.picking = S.mode === 'live' ? +d.booking : null; S.walk = 0; S.moving = null;
        return draw();
      }
      if (d.id && !b.dragged) return tableTapped(+d.id);
      if (d.add) return run(async () => {
        const [w, h, seats] = SHAPES[d.add];
        const names = tables().map(t => t.name);
        let n = tables().length + 1; while (names.includes('T' + n)) n++;
        const out = await call('table_save', { name: 'T' + n, seats, area_id: S.area || '', shape: d.add, x: 420, y: 280, w, h });
        S.sel = { table: out.id }; await reload(); toast(`Table T${n} added: drag it into place`);
      });
      const a = d.act;
      if (!a) return;
      if (a === 'cancel-pick') { clearPicks(); return draw(); }
      if (a === 'close-panel') { S.sel = null; S.wa = null; els.panel.hidden = true; return draw(); }
      if (a === 'new') { S.sel = { newBooking: { table: d.table ? +d.table : null } }; S.wa = null; return draw(); }
      if (a === 'open-booking') { S.sel = { booking: +d.booking }; S.accTables = null; return draw(); }
      const t = S.sel && S.sel.table ? tableById(S.sel.table) : null;
      if (a === 'walkin' && t) return run(() => walkIn(t.id, +d.size));
      if (a === 'order' && t && o.onOpenTable) return o.onOpenTable(t.id, 'order');
      if (a === 'bill' && t && o.onOpenTable) return o.onOpenTable(t.id, 'bill');
      if (a === 'move' && t) { S.moving = t.visit_id; S.walk = 0; S.picking = null; return draw(); }
      if (a === 'pick') { S.picking = +d.booking; S.walk = 0; S.moving = null; S.tab = 'plan'; return draw(); }
      if (a === 'seat') return run(async () => { const bk = bookingById(+d.booking); await call('seat', { booking: d.booking }); clearPicks(); toast(`${bk ? bk.name : 'Guests'} seated`); if (bk && bk.table_id) S.sel = { table: bk.table_id }; await reload(); });
      if (a === 'noshow') {
        if (!(await window.ffConfirm('The table becomes free and the no-show is remembered for this phone number.', { title: 'Mark as no-show?', ok: 'No-show', danger: true }))) return;
        return run(async () => { await call('noshow', { booking: d.booking }); S.sel = null; toast('Marked as no-show'); await reload(); });
      }
      if (a === 'cancel') {
        if (!(await window.ffConfirm('The table becomes free for that time.', { title: 'Cancel this booking?', ok: 'Cancel booking', cancel: 'Keep it', danger: true }))) return;
        return run(async () => { await call('cancel', { booking: d.booking }); S.sel = null; toast('Booking cancelled'); await reload(); });
      }
      if (a === 'accept') { const sel = root.querySelector('#fAccTable'); if (sel) return run(() => seatOrAccept(+d.booking, +sel.value)); }
      if (a === 'decline') {
        const reason = await window.ffPrompt('The customer sees this in the WhatsApp message.', { title: 'Why can\'t you take this booking?', ok: 'Decline', placeholder: 'For example: fully booked that evening' });
        if (!reason || !reason.trim()) return;
        return run(async () => { const out = await call('decline', { booking: d.booking, reason }); S.wa = out.whatsapp; S.sel = { booking: +d.booking }; toast('Declined. Send the WhatsApp.'); await reload(); });
      }
      if (a === 'whatsapp') return run(async () => { const out = await call('whatsapp', { booking: d.booking }); window.open(out.whatsapp, '_blank', 'noopener'); });
      if (a === 'remove' && t) {
        if (!(await window.ffConfirm(`${t.name} disappears from the plan, the till and the waiter phones. Its QR card stops working.`, { title: `Remove ${t.name}?`, ok: 'Remove table', danger: true }))) return;
        return run(async () => { await call('table_remove', { table: t.id }); S.sel = null; toast(`${t.name} removed`); await reload(); });
      }
    });
    root.addEventListener('keydown', e => { const el = e.target.closest('.f-tbl'); if (el && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); tableTapped(+el.dataset.id); } });
    root.addEventListener('submit', e => {
      e.preventDefault();
      const f = e.target, v = n => (f.elements[n] ? f.elements[n].value : '');
      if (f.id === 'fBook') return run(async () => {
        const out = await call('book', { name: v('name'), phone: v('phone'), party_size: v('party_size'), source: v('source'), table_id: v('table_id'), note: v('note'),
          starts_at: `${v('date')} ${v('time')}:00`, tags: [...f.querySelectorAll('[name="tag"]:checked')].map(x => x.value).join(',') });
        S.wa = (await call('whatsapp', { booking: out.id })).whatsapp;
        S.sel = { booking: out.id }; toast('Booking saved'); await reload();
      });
      if (f.id === 'fEdit') return run(async () => {
        const t = tableById(S.sel.table), shape = v('shape');
        let [w, h] = [t.w, t.h];
        if (shape !== t.shape) [w, h] = SHAPES[shape];
        await call('table_save', { table: t.id, name: v('name'), seats: v('seats'), area_id: v('area_id'), shape, x: t.x, y: t.y, w, h });
        if (+v('area_id') !== t.area_id) S.area = +v('area_id');
        toast('Saved'); await reload();
      });
    });

    // Edit layout: drag a table; it snaps to the grid and saves when let go
    let drag = null;
    els.canvas.addEventListener('pointerdown', e => {
      const el = e.target.closest('.f-tbl');
      if (!el || !editing()) return;
      const t = tableById(+el.dataset.id);
      drag = { t, el, sx: e.clientX, sy: e.clientY, ox: t.x, oy: t.y, moved: false };
      el.setPointerCapture(e.pointerId);
    });
    els.canvas.addEventListener('pointermove', e => {
      if (!drag) return;
      const dx = (e.clientX - drag.sx) / S.scale, dy = (e.clientY - drag.sy) / S.scale;
      if (Math.abs(dx) + Math.abs(dy) > 4) drag.moved = true;
      drag.t.x = Math.max(0, Math.min(W - drag.t.w, snap(drag.ox + dx)));
      drag.t.y = Math.max(0, Math.min(H - drag.t.h, snap(drag.oy + dy)));
      drag.el.style.left = drag.t.x + 'px'; drag.el.style.top = drag.t.y + 'px';
    });
    const endDrag = () => {
      if (!drag) return;
      const d = drag; drag = null;
      if (!d.moved) return;
      d.el.dragged = true; setTimeout(() => { d.el.dragged = false; }, 0);
      S.sel = { table: d.t.id };
      run(async () => { await call('layout', { table: d.t.id, x: d.t.x, y: d.t.y, w: d.t.w, h: d.t.h, shape: d.t.shape }); await reload(); });
    };
    els.canvas.addEventListener('pointerup', endDrag);
    els.canvas.addEventListener('pointercancel', endDrag);

    // Live: drag a booking from the list onto a free table
    els.list.addEventListener('dragstart', e => { const b = e.target.closest('[data-booking]'); if (!b) return; e.dataTransfer.setData('text/plain', b.dataset.booking); b.classList.add('dragging'); });
    els.list.addEventListener('dragend', e => { const b = e.target.closest('[data-booking]'); if (b) b.classList.remove('dragging'); });
    els.canvas.addEventListener('dragover', e => {
      const el = e.target.closest('.f-tbl');
      els.canvas.querySelectorAll('.drop').forEach(x => x !== el && x.classList.remove('drop'));
      if (el && S.mode === 'live' && (tableById(+el.dataset.id) || {}).state === 'free') { e.preventDefault(); el.classList.add('drop'); }
    });
    els.canvas.addEventListener('drop', e => {
      const el = e.target.closest('.f-tbl');
      els.canvas.querySelectorAll('.drop').forEach(x => x.classList.remove('drop'));
      if (!el) return;
      e.preventDefault();
      run(() => seatOrAccept(+e.dataTransfer.getData('text/plain'), +el.dataset.id));
    });

    if (window.ResizeObserver) new ResizeObserver(fit).observe(els.wrap); else window.addEventListener('resize', fit);
    S.timer = setInterval(() => { if (document.visibilityState === 'visible' && !editing() && !drag && root.isConnected && root.offsetParent !== null) reload(); }, 15000);
    reload();
    return {
      reload,
      setMode(m) { S.mode = m; S.sel = null; clearPicks(); S.wa = null; reload(); },
      get mode() { return S.mode; },
      destroy() { clearInterval(S.timer); },
    };
  }
  window.FFFloor = { mount };
})();
