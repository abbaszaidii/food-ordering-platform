/* js/rail.js — Live orders hanging on the dashboard rail. */
(function () {
  const lanesEl = document.getElementById('lanes');
  if (!lanesEl) return;
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const LANES = [
    { key: 'new', title: 'New', empty: 'No new orders' },
    { key: 'cook', title: 'Cooking', empty: 'Nothing cooking' },
    { key: 'out', title: 'On the way', empty: 'No orders out' },
  ];
  const rs = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const live = document.getElementById('railLive');
  let orders = [], riders = [], freeTables = [], known = null, picking = null, audio = null, busy = false;

  addEventListener('pointerdown', () => { if (!audio && window.AudioContext) audio = new AudioContext(); }, { once: true });

  function ding() {
    if (window.ffAlarm && ffAlarm(3)) return;   // the loud FoodFlow alarm
    if (!audio) return;
    const o = audio.createOscillator(), g = audio.createGain();
    o.frequency.value = 880;
    g.gain.setValueAtTime(0.18, audio.currentTime);
    g.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + 0.5);
    o.connect(g).connect(audio.destination);
    o.start();
    o.stop(audio.currentTime + 0.5);
  }

  function action(o) {
    // A website dine-in order needs a table saved before it can be accepted
    if (o.dine && o.dine.request && o.lane === 'new') {
      if (picking !== o.id) return `<button class="next" data-pick>Save a table</button><button class="no" data-to="rejected">Reject</button>`;
      return freeTables.length
        ? `<div class="pick" role="group" aria-label="Choose a table">${freeTables.map(t => `<button class="rider" data-reserve="${t.id}">${esc(t.name)}</button>`).join('')}<button class="no" data-pick>Cancel</button></div>`
        : `<p class="empty">No free tables</p><button class="no" data-pick>Cancel</button>`;
    }
    if (o.lane === 'new') return `<button class="next" data-to="preparing">${o.when ? 'Confirm' : 'Accept'}</button><button class="no" data-to="rejected">Reject</button>`;
    if (o.dine && o.dine.table) return `<button class="next" data-to="served">Mark served</button>`;
    if (o.lane === 'cook') {
      if (o.type !== 'delivery') return `<button class="next" data-to="delivered">Mark collected</button>`;
      if (!riders.length) return `<button class="next" data-to="on_the_way">Send out</button>`;
      if (picking !== o.id) return `<button class="next" data-pick>Send with rider</button>`;
      return `<div class="pick" role="group" aria-label="Choose a rider">${riders.map(r =>
        `<button class="rider" data-to="on_the_way" data-rider="${r.id}">${esc(r.name)}${r.status === 'on_delivery' ? ' (busy)' : ''}</button>`).join('')}<button class="no" data-pick>Cancel</button></div>`;
    }
    return `<button class="next" data-to="delivered">${o.type === 'delivery' ? 'Mark delivered' : 'Mark collected'}</button>`;
  }

  function ticket(o, isNew) {
    const qrWait = o.dine && o.dine.wait >= 3;   // a customer's table order waiting 3+ minutes for staff to accept
    const late = qrWait || (!o.when && (o.lane === 'new' ? o.mins >= 10 : o.mins >= 45));
    const span = o.mins < 60 ? `${o.mins} min` : o.mins < 1440 ? `${Math.floor(o.mins / 60)} hr` : `${Math.floor(o.mins / 1440)} days`;
    const age = o.when ? 'PRE-ORDER' : qrWait ? `! ${span} WAITING` : `${late ? '! ' : ''}${span}${late ? ' LATE' : ''}`;
    const kind = o.dine ? (o.dine.request ? 'Dine-in request' : o.dine.qr ? 'QR' : 'Dine in') : ({ pickup: 'Pickup', walk_in: 'Walk-in', car: 'Car' }[o.type] || 'Dine in');
    const type = o.type === 'delivery' ? '' : `<span class="kind">${kind}</span>`;
    return `<article class="tk ${late ? 'late' : ''} ${o.when ? 'pre' : ''} ${isNew ? 'new' : ''}" data-id="${esc(o.id)}" aria-label="Order ${esc(o.id)} for ${esc(o.who)}">
      <span class="stamp" aria-hidden="true">DONE</span>
      <header><span>${esc(o.id)}</span><span class="age">${age}</span></header>
      <div class="who">${esc(o.who)}</div>
      ${o.when ? `<div class="when">For ${esc(o.when)}</div>` : ''}
      ${o.branch ? `<div class="branch">${esc(o.branch)}</div>` : ''}
      ${o.dine && o.dine.request ? `<div class="when">Call ${esc(o.dine.phone)} to confirm</div>` : ''}
      <ul>${o.items.slice(0, 4).map(i => `<li>${esc(i)}</li>`).join('')}${o.items.length > 4 ? `<li>+ ${o.items.length - 4} more</li>` : ''}</ul>
      <div class="sum"><span>${esc(o.pay)} ${type}</span><span>${rs(o.total)}</span></div>
      <div class="acts">${action(o)}</div>
    </article>`;
  }

  function draw(fresh) {
    const before = new Map([...lanesEl.querySelectorAll('.tk')].map(t => [t.dataset.id, t.getBoundingClientRect()]));
    lanesEl.innerHTML = LANES.map(l => {
      const list = orders.filter(o => o.lane === l.key);
      return `<div class="lane"><h2>${l.title} <b>${list.length}</b></h2><div class="row">${list.length ? list.map(o => ticket(o, fresh && fresh.has(o.id))).join('') : `<p class="empty">${l.empty}</p>`}</div></div>`;
    }).join('');
    document.getElementById('railJump').innerHTML = LANES.map((l, i) => `<button type="button" data-lane="${i}">${l.title} ${orders.filter(o => o.lane === l.key).length}</button>`).join('');
    if (reduced) return;
    lanesEl.querySelectorAll('.tk').forEach(t => {
      const was = before.get(t.dataset.id);
      if (!was) return;
      const dx = was.left - t.getBoundingClientRect().left;
      if (Math.abs(dx) > 1) t.animate([{ transform: `translateX(${dx}px) rotate(${dx > 0 ? -2 : 2}deg)` }, { transform: 'none' }], { duration: 420, easing: 'cubic-bezier(.2,.8,.3,1)' });
    });
  }

  function toast(msg) {
    if (typeof window.showToast === 'function') window.showToast(msg);
    live.textContent = msg;
  }

  // While a new order is still waiting to be accepted, ring again every 20 seconds so it is never missed
  setInterval(() => {
    if (document.visibilityState === 'visible' && orders.some(o => o.lane === 'new' && !o.when) && window.ffAlarm) ffAlarm(1);
  }, 20000);

  async function load() {
    if (busy) return;
    try {
      const res = await fetch('rail.php', { credentials: 'same-origin' });
      if (res.status === 401) { location.href = 'auth.php'; return; }
      const d = await res.json();
      riders = d.riders;
      freeTables = d.free_tables || [];
      const ids = new Set(d.orders.map(o => o.id));
      const fresh = known ? new Set([...ids].filter(i => !known.has(i))) : null;
      known = ids;
      const same = JSON.stringify(orders) === JSON.stringify(d.orders);
      orders = d.orders;
      if (!same && picking === null) draw(fresh);
      if (fresh && fresh.size) {
        ding();
        const n = d.orders.find(o => fresh.has(o.id));
        toast(fresh.size > 1 ? `${fresh.size} new orders` : (n.when ? `New pre-order from ${n.who}` : `New order from ${n.who}`));
      }
      document.getElementById('todayTakings').textContent = rs(d.takings);
      document.getElementById('todayOrders').textContent = d.count;
    } catch (e) {   // the next poll tries again; until the first load works, say so instead of "Loading" for ever
      if (!known) lanesEl.innerHTML = '<p class="empty">Could not load orders. Trying again…</p>';
    }
  }

  lanesEl.addEventListener('click', async e => {
    const pick = e.target.closest('[data-pick]');
    const el = e.target.closest('.tk');
    if (pick && el) { picking = picking === el.dataset.id ? null : el.dataset.id; draw(); return; }
    const res = e.target.closest('[data-reserve]');
    if (res && el && !busy) {
      busy = true;
      try {
        const r = await fetch('rail.php', { method: 'POST', body: new URLSearchParams({ action: 'reserve', order_id: el.dataset.id, table_id: res.dataset.reserve }), credentials: 'same-origin' });
        const d = await r.json();
        toast(d.ok ? 'Table saved. Call the customer, then Accept.' : (d.error || 'That did not work.'));
      } catch (err) { toast('Could not reach the server. Check your internet.'); }
      picking = null; busy = false; load(); return;
    }
    const b = e.target.closest('[data-to]');
    if (!b || !el || busy) return;
    const to = b.dataset.to, id = el.dataset.id;
    if (to === 'rejected' && !(await ffConfirm('It will not be made.', { title: `Reject order ${id}?`, ok: 'Reject', danger: true }))) return;
    busy = true;
    picking = null;
    el.querySelectorAll('button').forEach(x => { x.disabled = true; });
    const body = new URLSearchParams({ order_id: id, new_status: to });
    if (b.dataset.rider) body.set('rider_id', b.dataset.rider);
    try {
      const res = await fetch('rail.php', { method: 'POST', body, credentials: 'same-origin' });
      const d = await res.json();
      if (!d.ok) { toast(d.error || 'That did not work. Please try again.'); busy = false; load(); return; }
      if (to === 'delivered' || to === 'served') {
        el.classList.add('done');
        await new Promise(r => setTimeout(r, reduced ? 0 : 450));
      }
      if (to === 'delivered' || to === 'rejected' || to === 'served') {
        el.classList.add('gone');
        await new Promise(r => setTimeout(r, reduced ? 0 : 420));
      }
      toast(`Order ${id} updated`);
    } catch (err) {
      toast('Could not reach the server. Check your internet.');
    }
    busy = false;
    load();
  });

  document.getElementById('railJump').addEventListener('click', e => {
    const b = e.target.closest('[data-lane]');
    if (b) lanesEl.querySelectorAll('.lane')[+b.dataset.lane].scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', inline: 'start', block: 'nearest' });
  });

  load();
  setInterval(() => { if (!document.hidden) load(); }, 15000);
})();
