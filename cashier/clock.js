/* cashier/clock.js — Clock in / out at the till: tap your name, type your 4-digit PIN.
   Offline, the punch is kept on this till (with the time it was made) and sent when the internet is back;
   the PIN is checked then, so a wrong PIN shows up as "not saved" with the person's name. */
(function () {
  const $ = id => document.getElementById(id);
  const ov = $('ckOv');
  if (!ov) return;
  const QUEUE = 'ff_clock_queue', STAFF = 'ff_clock_staff', PROBLEMS = 'ff_clock_problems';
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const load = k => { try { return JSON.parse(localStorage.getItem(k) || '[]'); } catch (e) { return []; } };
  const save = (k, v) => { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} };
  const initials = n => (String(n).replace(/[^\p{L}\s]/gu, '').trim().split(/\s+/).slice(0, 2).map(w => w[0] || '').join('') || '?').toUpperCase();
  const timeText = t => { const [h, m] = String(t).split(':').map(Number); return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'am' : 'pm'}`; };
  let staff = [], who = null, pin = '', busy = false, doneTimer = null, syncing = null;
  // On a clock-in screen (clock-screen.php) the panel is the whole page and never closes
  const SCREEN = !!window.FF_CLOCK_SCREEN;
  // The server said no to this device (screen removed in HR) or to this till (signed out): not the same as no internet
  const GONE = SCREEN ? 'This device is no longer set up for clock-in. Ask the owner.' : 'This till is signed out. Sign in again, then clock in.';

  function view(name) {
    $('ckPick').hidden = name !== 'pick';
    $('ckPad').hidden = name !== 'pad';
    $('ckDone').hidden = name !== 'done';
  }
  function err(m) { $('ckErr').textContent = m || ''; $('ckErr').hidden = !m; }
  function dots() { [...$('ckDots').children].forEach((d, i) => d.classList.toggle('on', i < pin.length)); }

  function showProblems() {
    const p = load(PROBLEMS);
    $('ckProblems').hidden = !p.length;
    $('ckProblems').innerHTML = p.length ? `<b>Not saved:</b><ul>${p.map(x => `<li>${esc(x.name)}: ${esc(x.error)}</li>`).join('')}</ul><button type="button" class="btn-g" data-clear-problems>OK</button>` : '';
  }

  function drawGrid() {
    const q = $('ckSearch').value.trim().toLowerCase();
    $('ckSearch').hidden = staff.length <= 12;
    const list = staff.filter(s => !q || s.name.toLowerCase().includes(q));
    $('ckGrid').innerHTML = list.length ? list.map(s => `
      <li><button type="button" class="ck-tile ${s.state === 'in' ? 'is-in' : ''}" data-staff="${s.id}">
        ${s.photo && navigator.onLine ? `<img src="clock.php?action=photo&id=${s.id}" alt="" loading="lazy">` : `<span class="ck-av" aria-hidden="true">${esc(initials(s.name))}</span>`}
        <b>${esc(s.name)}</b><small>${esc(s.role)}${s.state === 'in' ? ' · In' : ''}</small>
      </button></li>`).join('') : '<li class="ck-none">Nobody to show. The owner adds staff in HR.</li>';
  }

  async function refresh() {
    $('ckOffline').hidden = navigator.onLine;
    if (navigator.onLine) {
      try {
        const r = await fetch('clock.php?action=list', { credentials: 'same-origin', cache: 'no-store' });
        if (r.status === 401 && SCREEN) { location.reload(); return; }   // the page then says the device is not set up
        const out = await r.json();
        if (out.staff) { staff = out.staff; save(STAFF, staff); }
      } catch (e) { staff = load(STAFF); }
    } else {
      staff = load(STAFF);
    }
    drawGrid();
  }

  async function send(p) {
    const fd = new FormData();
    fd.append('action', 'punch');
    Object.entries(p).forEach(([k, v]) => { if (k !== 'name') fd.append(k, v); });
    const r = await fetch('clock.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    if (r.status === 401) { const e = new Error('gone'); e.gone = true; throw e; }
    if (!r.ok) throw new Error('offline');
    return r.json();
  }

  // Sends punches saved while offline, oldest first. One the server refuses is shown once, then dropped.
  function sync() {
    if (!syncing) syncing = sendQueue().finally(() => { syncing = null; });
    return syncing;
  }
  async function sendQueue() {
    if (!navigator.onLine) return;
    const q = load(QUEUE);
    if (!q.length) return;
    const left = [], problems = load(PROBLEMS);
    let gone = false;
    for (const p of q) {
      if (gone) { if (SCREEN) problems.push({ name: p.name, error: GONE }); else left.push(p); continue; }
      try {
        const out = await send(p);
        if (out.error) problems.push({ name: p.name, error: out.error });
      } catch (e) {
        if (e.gone) { gone = true; if (SCREEN) problems.push({ name: p.name, error: GONE }); else left.push(p); }   // a signed-out till keeps them for after sign-in
        else left.push(p);
      }
    }
    save(QUEUE, left);
    save(PROBLEMS, problems);
    if (!ov.hidden) { showProblems(); refresh(); }
  }

  function finished(text) {
    $('ckDone').innerHTML = text;
    view('done');
    clearTimeout(doneTimer);
    doneTimer = setTimeout(() => { if (!ov.hidden) { view('pick'); refresh(); } }, 3000);
  }

  async function punch() {
    if (busy || !who) return;
    busy = true;
    const p = { staff_id: who.id, pin, intent: who.state === 'in' ? 'out' : 'in', taken_at: new Date().toISOString(), client_ref: 'ck' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10), name: who.name };
    try {
      if (!navigator.onLine) throw new Error('offline');
      await sync();   // punches saved earlier on this till go first, in order
      const out = await send(p);
      if (out.error) { err(out.error); pin = ''; dots(); return; }
      finished(`<b>${esc(out.name)}</b><span>${out.action === 'in' ? 'Clocked in' : 'Clocked out'} · ${timeText(out.time)}</span>`);
    } catch (e) {
      if (e.gone) {
        finished(`<b>${esc(who.name)}</b><span>Not saved. ${esc(GONE)}</span>`);
        if (SCREEN) setTimeout(() => location.reload(), 4000);
        return;
      }
      save(QUEUE, [...load(QUEUE), p]);
      finished(`<b>${esc(who.name)}</b><span>Saved on this till. It will be sent when the internet is back.</span>`);
    } finally {
      busy = false;
    }
  }

  function key(k) {
    if (k === 'back') { view('pick'); return; }
    if (k === 'del') { pin = pin.slice(0, -1); dots(); return; }
    if (pin.length >= 4) return;
    pin += k; err(''); dots();
    if (pin.length === 4) punch();
  }

  function open() {
    ov.hidden = false;
    view('pick');
    showProblems();
    $('ckSearch').value = '';
    refresh();
    sync();
  }
  function close() { if (SCREEN) { view('pick'); who = null; pin = ''; return; } ov.hidden = true; who = null; pin = ''; clearTimeout(doneTimer); }

  ov.addEventListener('click', e => {
    if (e.target === ov) return close();
    const b = e.target.closest('button');
    if (!b) return;
    if (b.id === 'ckClose') return close();
    if (b.dataset.clearProblems !== undefined) { save(PROBLEMS, []); return showProblems(); }
    if (b.dataset.staff) {
      who = staff.find(s => s.id === Number(b.dataset.staff));
      pin = ''; dots(); err('');
      $('ckWho').innerHTML = `<b>${esc(who.name)}</b><span>${who.state === 'in' ? 'Type your PIN to clock out' : 'Type your PIN to clock in'}</span>`;
      view('pad');
      return;
    }
    if (b.dataset.key) key(b.dataset.key);
  });
  $('ckSearch').addEventListener('input', drawGrid);
  document.addEventListener('keydown', e => {
    if (ov.hidden) return;
    if (e.key === 'Escape') return SCREEN ? key('back') : close();
    if (!$('ckPad').hidden) {
      if (/^\d$/.test(e.key)) key(e.key);
      else if (e.key === 'Backspace') key('del');
    }
  });
  $('clockBtn') && $('clockBtn').addEventListener('click', open);
  window.addEventListener('online', sync);
  sync();
  if (SCREEN) {
    open();
    setInterval(() => { if (!$('ckPick').hidden && document.visibilityState === 'visible') refresh(); }, 60000);
  }
})();
