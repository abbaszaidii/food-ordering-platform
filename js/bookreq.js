/* js/bookreq.js — "Booking requests" on the dashboard: website bookings waiting for staff to accept or decline.
   Checks every 20 seconds. A new request rings the order alarm once (never on repeat) and the card appears. */
(function () {
  const box = document.getElementById('bookReqs');
  if (!box) return;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let newest = null, list = [], picking = null, busy = false;

  async function call(action, fields) {
    const fd = new FormData();
    fd.append('action', action);
    Object.entries(fields || {}).forEach(([k, v]) => fd.append(k, v));
    const r = await fetch('floor_api.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    const body = await r.json().catch(() => ({ error: 'The server did not answer. Try again.' }));
    if (!r.ok || body.error) throw new Error(body.error || 'Please try again.');
    return body;
  }

  function draw(err) {
    box.hidden = !list.length && !err;
    box.innerHTML = `<div class="br-head"><h3>Booking requests <span class="br-count">${list.length}</span></h3><a href="bookings.php?status=requested&view=week">See all</a></div>
      ${err ? `<p class="br-err" role="alert">${esc(err)}</p>` : ''}
      ${list.map(b => `<div class="br-row" data-id="${b.id}">
        <div><b>${esc(b.name)}</b><span>${esc(b.when)} · ${b.party} guest${b.party === 1 ? '' : 's'} · ${esc(b.phone)}</span>
          ${b.note ? `<em>${esc(b.note)}</em>` : ''}${b.noshows ? `<em class="warn">${b.noshows} no-show${b.noshows > 1 ? 's' : ''} before</em>` : ''}</div>
        <div class="br-acts">${picking && picking.id === b.id
          ? (picking.tables.length ? `<select class="fi" aria-label="Table for ${esc(b.name)}">${picking.tables.map(t => `<option value="${t.id}">${esc(t.name)} · ${t.seats} seats</option>`).join('')}</select>
             <button type="button" class="btn-p" data-do="accept">Save</button>` : '<span class="br-none">No table free then</span>') + '<button type="button" class="btn-g" data-do="back">Back</button>'
          : '<button type="button" class="btn-p" data-do="pick">Accept</button><button type="button" class="btn-g" data-do="decline">Decline</button>'}</div>
      </div>`).join('')}`;
  }

  async function load() {
    if (busy || picking) return;
    try {
      const out = await call('requests');
      if (newest !== null && out.newest_id > newest && window.ffAlarm) ffAlarm(1);   // once, not on repeat
      newest = out.newest_id;
      list = out.requests;
      draw();
    } catch (e) { /* the next check tries again */ }
  }

  async function sendWa(url) {
    if (await ffConfirm('WhatsApp opens with the message filled in. Press send there.', { title: 'Send the customer a WhatsApp?', ok: 'Open WhatsApp', cancel: 'Not now' })) window.open(url, '_blank', 'noopener');
  }

  box.addEventListener('click', async e => {
    const b = e.target.closest('[data-do]'); if (!b || busy) return;
    const row = b.closest('.br-row'), id = +row.dataset.id;
    busy = true;
    try {
      if (b.dataset.do === 'pick') { picking = { id, tables: (await call('free_tables', { booking: id })).tables }; draw(); }
      else if (b.dataset.do === 'back') { picking = null; draw(); }
      else if (b.dataset.do === 'accept') {
        const out = await call('accept', { booking: id, table: row.querySelector('select').value });
        picking = null; busy = false; await load(); await sendWa(out.whatsapp);
      } else if (b.dataset.do === 'decline') {
        const reason = await ffPrompt('The customer sees this in the WhatsApp message.', { title: 'Why can\'t you take this booking?', ok: 'Decline', placeholder: 'For example: fully booked that evening' });
        if (reason && reason.trim()) { const out = await call('decline', { booking: id, reason }); busy = false; await load(); await sendWa(out.whatsapp); }
      }
    } catch (ex) { picking = null; draw(ex.message); }
    busy = false;
  });

  load();
  setInterval(() => { if (document.visibilityState === 'visible') load(); }, 20000);
})();
