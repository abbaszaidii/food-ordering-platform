/* js/checkout.js — Three-step checkout. Every amount shown here comes from customer/quote.php. */
(function () {
  const $ = s => document.querySelector(s);
  const $$ = s => [...document.querySelectorAll(s)];
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const rs = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
  const store = (k, fb) => { try { return JSON.parse(sessionStorage.getItem(k)) ?? fb; } catch (e) { return fb; } };

  const cart = store('ff_cart', []);
  const ctx = store('ff_branch_v1', {});
  ctx.orderType = ctx.orderType || 'delivery';
  if (FFC.types && !FFC.types.includes(ctx.orderType)) ctx.orderType = FFC.types[0] || 'pickup';   // a choice the owner switched off
  let step = 1, Q = null, quoteSeq = 0, timer = null, pay = 'cod', redeem = 'none', promo = '', toastTimer;

  if (!$('#coBody')) return;
  if (!cart.length) {
    $('#coBody').hidden = true;
    $('#emptyCart').hidden = false;
    $('#payBar').hidden = true;
    return;
  }

  function toast(m) {
    const t = $('#toast');
    t.textContent = m; t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { t.hidden = true; }, 2600);
  }

  const redeemPts = () => redeem === 'discount' ? +$('#ptsRange').value : 0;
  // The free item the customer picked for their reward, and the options they chose for it
  let rewardItem = null, rewardVars = {};
  const rewardNow = () => $('#rewardPick') ? (FFC.rewards || []).find(r => r.id === +$('#rewardPick').value) : null;
  const rewardReady = () => redeem === 'reward' && rewardItem;

  function inputs() {
    return {
      cart: cart.map(c => ({ id: c.id, qty: c.qty, name: c.name, variants: c.variants || [] })),
      promo: promo || null, payment_method: pay, redeem_mode: redeem === 'reward' && !rewardItem ? 'none' : redeem, pts_redeemed: redeemPts(),
      reward_id: rewardReady() ? rewardNow().id : null,
      reward_item: rewardReady() ? { id: rewardItem, variants: Object.values(rewardVars).filter(Boolean).map(name => ({ name })) } : null,
      order_type: ctx.orderType, branch_id: ctx.branchId || null, lat: ctx.lat ?? null, lng: ctx.lng ?? null,
    };
  }

  function post(url, data) {
    return fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'payload=' + encodeURIComponent(JSON.stringify(data)),
    }).then(r => r.json());
  }

  function getQuote() {
    clearTimeout(timer);
    timer = setTimeout(() => {
      const seq = ++quoteSeq;
      post('quote.php', inputs()).then(d => {
        if (seq !== quoteSeq) return;
        if (d.error) { toast(d.error); return; }
        Q = d;
        paint();
      }).catch(() => toast('Could not update your total. Please check your connection.'));
    }, 120);
  }

  function paint() {
    const bin = (attr, label) => `<button type="button" class="c-rm" ${attr} aria-label="${label}">${FFC.icons.trash}</button>`;
    $('#sumLines').innerHTML = cart.map((c, i) => `<li>${c.img ? `<img src="../${esc(c.img)}" alt="">` : ''}<div><b>${c.qty} × ${esc(c.name)}</b>${(c.variants || []).length ? `<span>${c.variants.map(v => esc(v.name)).join(', ')}</span>` : ''}<em>${Q && Q.lines[i] ? rs(Q.lines[i].line_total) : ''}</em></div>${bin(`data-rm="${i}"`, 'Remove ' + esc(c.name))}</li>`).join('')
      + (Q ? Q.lines.filter(l => l.free).map(l => { const it = rewardNow() && rewardNow().items.find(x => x.id === l.id); return `<li class="c-freeline">${it && it.image ? `<img src="../${esc(it.image)}" alt="">` : ''}<div><b>1 × ${esc(l.name)}</b>${l.variants.length ? `<span>${l.variants.map(v => esc(v.name)).join(', ')}</span>` : ''}<em>${rs(l.line_total)}</em></div>${bin('data-rmreward="1"', 'Remove the free item')}</li>`; }).join('') : '');
    if (!Q) return;
    const row = (l, v, cls) => `<div class="${cls || ''}"><dt>${l}</dt><dd>${v}</dd></div>`;
    $('#sumRows').innerHTML = row('Subtotal', rs(Q.subtotal))
      + (Q.deal_saving > 0 ? row(esc(Q.deal_labels.join(' + ')) || 'Deal', '−' + rs(Q.deal_saving), 'save') : '')
      + (Q.promo_discount > 0 ? row('Promo ' + esc(Q.promo_code), '−' + rs(Q.promo_discount), 'save') : '')
      + (Q.loyalty_discount > 0 ? row(Q.redeemed_reward ? esc(Q.redeemed_reward) + ` (${Q.pts_redeemed} points)` : 'Points', '−' + rs(Q.loyalty_discount), 'save') : '')
      + (Q.tax_amount > 0 ? row(`${esc(Q.tax_name)} (${Q.tax_rate}%)`, rs(Q.tax_amount)) : '')
      + (Q.order_type === 'delivery' ? row('Delivery', Q.delivery_fee > 0 ? rs(Q.delivery_fee) : 'Free') : '')
      + row('Total', rs(Q.total), 'tot');
    $('#barTotal').textContent = rs(Q.total);
    if (promo) {
      const ok = !!Q.promo_code;
      $('#promoOk').hidden = !ok;
      $('#promoErr').hidden = ok;
      if (ok) $('#promoOk').textContent = Q.promo_discount > 0 ? `${Q.promo_code} applied. You save ${rs(Q.promo_discount)}.` : `${Q.promo_code} applied.`;
      else $('#promoErr').textContent = 'That code is not valid for this order.';
    }
    if (redeem === 'discount') $('#ptsLabel').textContent = `Use ${(+$('#ptsRange').value).toLocaleString()} points for ${rs(Q.loyalty_discount)} off`;
    if (step === 3) drawReview();
  }

  function drawHow() {
    $$('[data-how]').forEach(b => {
      const on = b.dataset.how === ctx.orderType;
      b.classList.toggle('on', on);
      b.setAttribute('aria-pressed', on);
    });
    const delivery = ctx.orderType === 'delivery';
    $('#addrBox').hidden = !delivery;
    $('#pickupInfo').hidden = delivery;
    $('#detailsTitle').textContent = delivery ? 'Where should we deliver?' : 'Your details';
    $('#cashSub').textContent = delivery ? 'Pay when it arrives' : 'Pay at the counter';
    const pick = $('#branchPick');
    if (pick && ctx.branchId) { pick.value = ctx.branchId; if (pick.ffSync) pick.ffSync(); }
  }

  /* ── Steps ─────────────────────────────────────────── */
  function setErr(id, msg, field) {
    const e = $(id);
    e.textContent = msg; e.hidden = !msg;
    const box = e.closest('.c-field');
    box.classList.toggle('bad', !!msg);
    if (field) {
      field.setAttribute('aria-invalid', !!msg);
      if (msg) field.setAttribute('aria-describedby', id.slice(1)); else field.removeAttribute('aria-describedby');
    }
  }

  function checkDetails() {
    const bad = [];
    if ($('#slotPick')) {
      const none = !$('#slotPick').value;
      setErr('#slotErr', none ? 'Choose a time' : '', $('#slotPick'));
      if (none) bad.push($('#slotPick'));
    }
    if (ctx.orderType === 'delivery') {
      const none = !$('#fAddr').value.trim();
      setErr('#eAddr', none ? 'Enter your delivery address' : '', $('#fAddr'));
      if (none) bad.push($('#fAddr'));
    } else setErr('#eAddr', '', $('#fAddr'));
    if (!FFC.loggedIn) {
      const noName = !$('#fName').value.trim();
      setErr('#eName', noName ? 'Enter your name' : '', $('#fName'));
      if (noName) bad.push($('#fName'));
      const badPhone = !/^(\+92|0)3\d{2}[ -]?\d{7}$/.test($('#fPhone').value.trim());
      setErr('#ePhone', badPhone ? 'Enter a mobile number like 0300 1234567' : '', $('#fPhone'));
      if (badPhone) bad.push($('#fPhone'));
    }
    if (bad.length) { bad[0].focus(); return false; }
    return true;
  }

  function drawReview() {
    const delivery = ctx.orderType === 'delivery';
    const label = { delivery: 'Delivery', pickup: 'Pickup', dine_in: 'Dine in' }[ctx.orderType];
    const branch = FFC.branches.find(b => b.id === ctx.branchId);
    const row = (a, b, to) => `<div class="c-rev"><span>${a}</span><b>${esc(b)}</b><button type="button" data-goto="${to}">Change</button></div>`;
    let html = row(label, delivery ? $('#fAddr').value.trim() : (branch ? branch.name : 'At the restaurant'), 1);
    if ($('#slotPick')) html += row('Time', $('#slotPick').selectedOptions[0].textContent, 1);
    if (!FFC.loggedIn) html += row('Contact', `${$('#fName').value.trim()}, ${$('#fPhone').value.trim()}`, 1);
    html += row('Payment', pay === 'cod' ? 'Cash' : 'Bank transfer', 2);
    $('#reviewRows').innerHTML = html;
  }

  function show(n) {
    step = n;
    $$('[data-step]').forEach(s => { s.hidden = +s.dataset.step !== n; });
    $$('[data-prog]').forEach(li => {
      const p = +li.dataset.prog;
      li.className = p < n ? 'done' : p === n ? 'now' : '';
      if (p === n) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
      li.querySelector('i').innerHTML = p < n ? FFC.icons.check : p;
    });
    $('#sumCol').classList.toggle('show', n === 3);
    $('#nextBtn').innerHTML = (n === 1 ? 'Continue to payment' : n === 2 ? 'Review order' : 'Place order') + FFC.icons.arrow;
    // Going back: the Back button, or tapping a finished step at the top
    $('#backBtn').hidden = n === 1;
    $$('[data-prog]').forEach(li => {
      const back = +li.dataset.prog < n;
      li.classList.toggle('c-canback', back);
      if (back) { li.setAttribute('role', 'button'); li.tabIndex = 0; li.setAttribute('aria-label', 'Back to ' + li.textContent.trim()); }
      else { li.removeAttribute('role'); li.removeAttribute('tabindex'); li.removeAttribute('aria-label'); }
    });
    if (n === 3) drawReview();
    window.scrollTo(0, 0);
    getQuote();
  }

  function place() {
    const btn = $('#nextBtn');
    btn.disabled = true;
    btn.textContent = 'Placing your order…';
    const data = Object.assign(inputs(), {
      expected_total: Q ? Q.total : undefined,
      delivery_address: $('#fAddr').value.trim(),
      delivery_note: $('#fNote').value.trim(),
      guest_name: FFC.loggedIn ? null : $('#fName').value.trim(),
      guest_phone: FFC.loggedIn ? null : $('#fPhone').value.trim(),
      scheduled_for: $('#slotPick') ? $('#slotPick').value : null,
    });
    post('place_order.php', data).then(d => {
      if (d.success) {
        sessionStorage.removeItem('ff_cart');
        $('#doneId').textContent = d.order_id;
        $('#donePts').textContent = d.pts_earned > 0 ? `You'll earn ${d.pts_earned} points when it's delivered.` : '';
        $('#checkout').hidden = true;
        $('#payBar').hidden = true;
        $('#doneBox').hidden = false;
        window.scrollTo(0, 0);
        return;
      }
      if (d.quote) { Q = d.quote; paint(); }
      toast(d.error || 'We could not place your order. Please try again.');
      btn.disabled = false;
      show(step);
    }).catch(() => {
      toast('Could not reach the restaurant. Please check your connection and try again.');
      btn.disabled = false;
      show(step);
    });
  }

  /* ── Events ────────────────────────────────────────── */
  // The reward's items: tap one to make it your free item; its options (if any) show underneath
  function drawRewardItems() {
    const r = rewardNow();
    if (!r || !$('#rewardItems')) return;
    if (rewardItem && !r.items.some(x => x.id === rewardItem)) { rewardItem = null; rewardVars = {}; }
    $('#rewardItems').innerHTML = r.items.length ? r.items.map(it => `
      <label class="c-rwitem ${it.id === rewardItem ? 'on' : ''}"><input type="radio" name="rwitem" value="${it.id}" ${it.id === rewardItem ? 'checked' : ''}>
        ${it.image ? `<img src="../${esc(it.image)}" alt="">` : ''}<span><b>${esc(it.name)}</b><small>${it.you_pay > 0 ? `Free · you pay ${rs(it.you_pay)}` : 'Free'}</small></span></label>`).join('')
      : '<p class="c-hint">No items are available for this reward right now.</p>';
    const it = r.items.find(x => x.id === rewardItem);
    $('#rewardOpts').innerHTML = it && it.groups.length ? it.groups.map((g, gi) => `
      <div class="c-field"><label for="rwg${gi}">${esc(g.name)}${g.required ? ' *' : ''}</label>
      <select id="rwg${gi}" data-rwgroup="${gi}">${g.required ? '' : '<option value="">None</option>'}${g.options.map(o => `<option value="${esc(o.name)}" ${rewardVars[gi] === o.name ? 'selected' : ''}>${esc(o.name)}${o.add ? ' (+' + rs(o.add) + ')' : ''}</option>`).join('')}</select></div>`).join('') : '';
    if (it) it.groups.forEach((g, gi) => { if (g.required && !rewardVars[gi]) rewardVars[gi] = g.options[0].name; });
  }

  $('#backBtn') && $('#backBtn').addEventListener('click', () => { if (step > 1) show(step - 1); });
  document.addEventListener('click', e => { const li = e.target.closest('li.c-canback'); if (li) show(+li.dataset.prog); });
  document.addEventListener('keydown', e => { const li = e.target.closest && e.target.closest('li.c-canback'); if (li && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); show(+li.dataset.prog); } });

  $('#nextBtn').addEventListener('click', () => {
    if (step === 2 && redeem === 'reward' && !rewardItem) { toast('Pick your free item, or choose another way to use your points.'); $('#rewardItems').scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
    if (step === 1 && !checkDetails()) return;
    if (step < 3) show(step + 1); else place();
  });

  document.addEventListener('click', e => {
    const t = e.target.closest('button');
    if (!t) return;
    // The bin in the order summary: take an item out of the cart (or the free item off the order)
    if (t.dataset.rm !== undefined) {
      const [gone] = cart.splice(+t.dataset.rm, 1);
      try { sessionStorage.setItem('ff_cart', JSON.stringify(cart)); } catch (err) {}
      if (!cart.length) { $('#coBody').hidden = true; $('#emptyCart').hidden = false; $('#payBar').hidden = true; window.scrollTo(0, 0); return; }
      Q = null; paint(); getQuote();
      toast(`${gone ? gone.name : 'Item'} removed.`);
      return;
    }
    if (t.dataset.rmreward !== undefined) {
      const none = document.querySelector('input[name=redeem][value=none]');
      if (none) { none.checked = true; none.dispatchEvent(new Event('change', { bubbles: true })); }
      rewardItem = null; rewardVars = {};
      toast('Free item removed. Your points are kept.');
      return;
    }
    if (t.dataset.how) {
      ctx.orderType = t.dataset.how;
      sessionStorage.setItem('ff_branch_v1', JSON.stringify(ctx));
      drawHow(); getQuote();
    }
    if (t.dataset.goto) show(+t.dataset.goto);
    if (t.id === 'showLogin') { $('#loginBox').hidden = false; t.hidden = true; $('#ilEmail').focus(); }
    if (t.id === 'promoBtn') { promo = $('#promoIn').value.trim().toUpperCase(); getQuote(); }
    if (t.id === 'loginBtn') {
      const err = $('#loginErr');
      err.hidden = true;
      post('inline_auth.php', { action: 'login', email: $('#ilEmail').value.trim(), password: $('#ilPass').value }).then(d => {
        if (d.success) location.reload();
        else { err.textContent = d.error || 'Could not sign in.'; err.hidden = false; }
      }).catch(() => { err.textContent = 'Could not sign in. Please try again.'; err.hidden = false; });
    }
  });

  document.addEventListener('change', e => {
    const t = e.target;
    if (t.name === 'pay') {
      pay = t.value;
      $$('input[name=pay]').forEach(r => r.closest('.c-opt').classList.toggle('on', r.checked));
      $('#bankBox').hidden = pay !== 'bank_transfer';
      getQuote();
    }
    if (t.name === 'redeem') {
      redeem = t.value;
      $$('input[name=redeem]').forEach(r => r.closest('.c-opt').classList.toggle('on', r.checked));
      if ($('#discBox')) $('#discBox').hidden = redeem !== 'discount';
      if ($('#rewardBox')) $('#rewardBox').hidden = redeem !== 'reward';
      if (redeem === 'reward') drawRewardItems();
      getQuote();
    }
    if (t.id === 'rewardPick') { rewardItem = null; rewardVars = {}; drawRewardItems(); getQuote(); }
    if (t.name === 'rwitem') { rewardItem = +t.value; rewardVars = {}; drawRewardItems(); getQuote(); }
    if (t.dataset && t.dataset.rwgroup !== undefined) { rewardVars[t.dataset.rwgroup] = t.value; getQuote(); }
    if (t.id === 'ptsRange') getQuote();
    if (t.id === 'slotPick' && t.value) setErr('#slotErr', '', t);
    if (t.id === 'branchPick') {
      ctx.branchId = +t.value;
      sessionStorage.setItem('ff_branch_v1', JSON.stringify(ctx));
      getQuote();
    }
  });

  document.addEventListener('input', e => {
    const id = e.target.id;
    const map = { fAddr: '#eAddr', fName: '#eName', fPhone: '#ePhone' };
    if (map[id] && !$(map[id]).hidden) setErr(map[id], '', e.target);
  });

  drawHow(); paint(); show(1);
})();
