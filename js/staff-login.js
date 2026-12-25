/* js/staff-login.js — The ticket-rail login. The form still works without this file. */
(function () {
  const $ = (s, r = document) => r.querySelector(s);
  const form = $('#form'), ticket = $('#ticket'), hang = $('#hang'), stampEl = $('#stamp');
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const pinInput = $('#pin');
  let boxes = [];

  /* Rider PIN: four boxes that fill the one real field */
  if (pinInput) {
    const wrap = document.createElement('div');
    wrap.className = 'pin';
    wrap.setAttribute('role', 'group');
    wrap.setAttribute('aria-label', '4-digit PIN');
    for (let n = 1; n <= 4; n++) {
      const b = document.createElement('input');
      b.type = 'password';
      b.inputMode = 'numeric';
      b.maxLength = 1;
      b.autocomplete = 'off';
      b.setAttribute('aria-label', 'PIN digit ' + n);
      wrap.append(b);
    }
    pinInput.type = 'hidden';
    pinInput.closest('.field').append(wrap);
    boxes = [...wrap.children];
    const sync = () => { pinInput.value = boxes.map(b => b.value).join(''); update(); };
    boxes.forEach((b, n) => {
      b.addEventListener('input', () => {
        b.value = b.value.replace(/\D/g, '').slice(-1);
        if (b.value && boxes[n + 1]) boxes[n + 1].focus();
        sync();
      });
      b.addEventListener('keydown', e => { if (e.key === 'Backspace' && !b.value && boxes[n - 1]) boxes[n - 1].focus(); });
      b.addEventListener('paste', e => {
        e.preventDefault();
        const d = (e.clipboardData.getData('text').match(/\d/g) || []).slice(0, 4);
        boxes.forEach((x, i) => { x.value = d[i] || ''; });
        (boxes[d.length] || boxes[3]).focus();
        sync();
      });
    });
  }

  const fields = [...form.querySelectorAll('[data-field]')].map(el => ({ el, input: $('input[name]', el), name: el.dataset.field }));
  const empties = { email: 'Enter your email', username: 'Enter your username', password: 'Enter your password', phone: 'Enter your phone number', pin: 'Enter all 4 digits' };

  function ok(f) {
    const v = f.input.value.trim();
    if (f.name === 'pin') return /^\d{4}$/.test(v);
    if (f.name === 'email') return /^\S+@\S+\.\S+$/.test(v);
    if (f.name === 'phone') return v.replace(/\D/g, '').length >= 10;
    return v.length > 0;
  }

  function update() {
    const n = fields.filter(f => { const good = ok(f); f.el.classList.toggle('ok', good); return good; }).length;
    const el = $('#ready');
    el.textContent = n === fields.length ? 'READY' : `${n} of ${fields.length}`;
    el.classList.toggle('ready', n === fields.length);
  }

  function setErr(name, msg) { const e = $('#err-' + name); if (e) { e.textContent = msg; e.classList.remove('caps'); } }

  fields.forEach(f => f.input.addEventListener('input', () => { update(); setErr(f.name, ''); $('#serverError').textContent = ''; }));

  form.querySelectorAll('.eye').forEach(b => b.addEventListener('click', () => {
    const input = b.previousElementSibling, show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', show);
    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    input.focus();
  }));

  const pass = $('#password');
  if (pass) pass.addEventListener('keyup', e => {
    if (!e.getModifierState) return;
    const err = $('#err-password');
    if (e.getModifierState('CapsLock')) { err.textContent = 'Caps Lock is on'; err.classList.add('caps'); }
    else if (err.classList.contains('caps')) setErr('password', '');
  });

  function stamp(text, cls) {
    stampEl.className = 'stamp ' + cls;
    stampEl.textContent = text;
    void stampEl.offsetWidth;
    stampEl.classList.add('hit');
  }

  function shake() {
    ticket.classList.remove('shake');
    void ticket.offsetWidth;
    ticket.classList.add('shake');
    kick(0.05);
  }

  function failed(msg) {
    stamp('TRY AGAIN', 'bad');
    shake();
    $('#serverError').textContent = msg;
    setTimeout(() => { stampEl.className = 'stamp'; }, 1500);
    (boxes[0] || pass || fields[0].input).focus();
    if (boxes.length) { boxes.forEach(b => { b.value = ''; }); pinInput.value = ''; update(); }
    if (pass) { pass.value = ''; update(); }
  }

  form.addEventListener('submit', async e => {
    e.preventDefault();
    let first = null;
    fields.forEach(f => {
      const good = ok(f);
      setErr(f.name, good ? '' : empties[f.name]);
      if (!good && !first) first = f.name === 'pin' ? boxes[0] : f.input;
    });
    if (first) { first.focus(); shake(); return; }

    const btn = $('.go', form), label = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Checking…';
    $('#serverError').textContent = '';
    try {
      const res = await fetch(location.href, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
      if (res.redirected) {
        stamp(form.dataset.stamp, 'good');
        setTimeout(() => {
          hang.classList.add('sent');
          setTimeout(() => location.assign(res.url), reduced ? 0 : 420);
        }, reduced ? 150 : 620);
        return;
      }
      const page = new DOMParser().parseFromString(await res.text(), 'text/html');
      const msg = page.querySelector('#serverError');
      btn.disabled = false;
      btn.textContent = label;
      failed(msg && msg.textContent.trim() ? msg.textContent.trim() : 'That did not work. Please try again.');
    } catch (err) {
      btn.disabled = false;
      btn.textContent = label;
      failed('Could not reach the server. Check your internet and try again.');
    }
  });

  /* The ticket hangs from the rail and swings like paper */
  let angle = 0, speed = 0, running = false, lastX = null;
  function frame() {
    speed += -angle * 0.035;
    speed *= 0.93;
    angle += speed;
    hang.style.transform = `rotate(${angle.toFixed(3)}rad)`;
    if (Math.abs(angle) < 0.0004 && Math.abs(speed) < 0.0004) { hang.style.transform = ''; running = false; return; }
    requestAnimationFrame(frame);
  }
  function kick(amount) {
    if (reduced) return;
    speed += amount * (Math.random() > .5 ? 1 : -1) * 0.14;
    if (!running) { running = true; requestAnimationFrame(frame); }
  }
  if (!reduced && matchMedia('(hover:hover)').matches) {
    addEventListener('pointermove', e => {
      if (lastX !== null && Math.abs(e.clientX - innerWidth / 2) < 700) {
        speed += Math.max(-0.00035, Math.min(0.00035, (e.clientX - lastX) * 0.000012));
        if (!running) { running = true; requestAnimationFrame(frame); }
      }
      lastX = e.clientX;
    }, { passive: true });
  }

  /* Decorative tickets on the rail, never real orders */
  [['#212', '2 Zinger', '1 Fries'], ['#213', '1 Club', '2 Cola'], ['#214', '3 Wraps', '1 Dip'], ['#215', '1 Family', '4 Cola'], ['#216', '2 Grill', '2 Fries'], ['#217', '1 Melt', '1 Tea']].forEach((o, i) => {
    const m = document.createElement('div');
    m.className = 'mini';
    m.style.setProperty('--d', `${-i * 10.6}s`);
    m.innerHTML = `<b>${o[0]}</b>${o[1]}<br>${o[2]}`;
    $('#drift').append(m);
  });


  /* The form is always there. Printing in is only added when the browser is drawing. */
  if (!reduced) requestAnimationFrame(() => {
    ticket.classList.add('print');
    ticket.addEventListener('animationend', () => ticket.classList.remove('print'), { once: true });
  });

  const clock = $('#clock');
  setInterval(() => { clock.textContent = new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }); }, 20000);

  update();
  if ($('#serverError').textContent.trim()) { stamp('TRY AGAIN', 'bad'); setTimeout(() => { stampEl.className = 'stamp'; }, 1500); }
  setTimeout(() => kick(0.05), 750);
  if (matchMedia('(min-width:721px)').matches) (fields[0].input.value ? (boxes[0] || pass) : fields[0].input).focus({ preventScroll: true });
})();
