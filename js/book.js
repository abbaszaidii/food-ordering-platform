// js/book.js — Book a table: pick guests, a day and a free time, then send. Talks to customer/book.php.
(() => {
  const page = document.getElementById('bookPage');
  if (!page) return;
  const api = page.dataset.api;
  const $ = id => document.getElementById(id);
  const state = { party: 0, date: '', at: '', branch: $('bkBranch') ? $('bkBranch').value : '' };
  const ref = 'bk' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);

  const get = async params => {
    const r = await fetch(api + '?' + new URLSearchParams(params), { credentials: 'same-origin' });
    const body = await r.json().catch(() => ({ error: 'Please check your connection and try again.' }));
    if (!r.ok) throw new Error(body.error || 'Please try again.');
    return body;
  };
  const press = (box, btn) => {
    box.querySelectorAll('.bk-chip').forEach(b => b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'));
  };
  const showErr = msg => { const e = $('bkErr'); e.textContent = msg || ''; e.hidden = !msg; };

  async function loadDays() {
    try {
      const { days } = await get({ action: 'days', branch: state.branch });
      $('bkDays').innerHTML = '';
      days.forEach(d => {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'bk-chip bk-day'; b.dataset.date = d.date; b.disabled = !d.open;
        b.setAttribute('aria-pressed', 'false');
        b.innerHTML = '<b></b><small></small>';
        b.querySelector('b').textContent = d.label;
        b.querySelector('small').textContent = d.open ? '' : 'Closed';
        $('bkDays').appendChild(b);
      });
    } catch (e) { $('bkDays').innerHTML = ''; showErr(e.message); }
  }

  async function loadTimes() {
    state.at = '';
    const box = $('bkTimes');
    if (!state.party || !state.date) return;
    box.innerHTML = '<span class="c-hint">Finding free tables…</span>';
    try {
      const { slots } = await get({ action: 'slots', date: state.date, party: state.party, branch: state.branch });
      box.innerHTML = '';
      if (!slots.length) { box.innerHTML = '<span class="c-hint">No free tables that day for ' + state.party + '. Try another day.</span>'; return; }
      slots.forEach(s => {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'bk-chip'; b.dataset.at = s.at; b.textContent = s.label;
        b.setAttribute('aria-pressed', 'false');
        box.appendChild(b);
      });
    } catch (e) { box.innerHTML = ''; showErr(e.message); }
  }

  $('bkParty').addEventListener('click', e => {
    const b = e.target.closest('[data-party]'); if (!b) return;
    state.party = +b.dataset.party; press($('bkParty'), b); showErr(''); loadTimes();
  });
  $('bkDays').addEventListener('click', e => {
    const b = e.target.closest('[data-date]'); if (!b || b.disabled) return;
    state.date = b.dataset.date; press($('bkDays'), b); showErr(''); loadTimes();
  });
  $('bkTimes').addEventListener('click', e => {
    const b = e.target.closest('[data-at]'); if (!b) return;
    state.at = b.dataset.at; press($('bkTimes'), b); showErr('');
  });
  if ($('bkBranch')) $('bkBranch').addEventListener('change', () => { state.branch = $('bkBranch').value; state.date = ''; loadDays(); $('bkTimes').innerHTML = '<span class="c-hint">Pick the guests and a day first.</span>'; });

  $('bookForm').addEventListener('submit', async e => {
    e.preventDefault();
    if (!state.party) return showErr('Pick how many guests.');
    if (!state.date) return showErr('Pick a day.');
    if (!state.at) return showErr('Pick a time.');
    const name = $('bkName').value.trim(), phone = $('bkPhone').value.trim();
    if (!name) { $('bkName').focus(); return showErr('Please give your name.'); }
    if (phone.replace(/\D/g, '').length < 10) { $('bkPhone').focus(); return showErr('Please give a WhatsApp number we can reach.'); }
    const btn = $('bkSend'); btn.disabled = true; showErr('');
    try {
      const r = await fetch(api, {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'send', date: state.date, at: state.at, party: state.party, branch: state.branch,
          name, phone, note: $('bkNote').value.trim(), website: $('bkWebsite').value, client_ref: ref }),
      });
      const body = await r.json().catch(() => ({}));
      if (!r.ok || !body.ok) throw new Error(body.error || 'Please try again.');
      const when = $('bkTimes').querySelector('[aria-pressed="true"]');
      const day = $('bkDays').querySelector('[aria-pressed="true"] b');
      $('bkDoneText').textContent = 'We have your request for ' + state.party + (state.party === 1 ? ' guest' : ' guests') + ', '
        + (day ? day.textContent : state.date) + ' at ' + (when ? when.textContent : '') + '. We will confirm on WhatsApp shortly.';
      $('bookForm').hidden = true; $('bkDone').hidden = false; window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (err) {
      showErr(err.message);
      if (/no longer free/.test(err.message)) loadTimes();
    } finally { btn.disabled = false; }
  });

  loadDays();
})();
