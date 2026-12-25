/* js/shop.js — Customer menu and Meal Tray. Prices on screen always come from customer/quote.php. */
(function () {
  const $ = s => document.querySelector(s);
  const $$ = s => [...document.querySelectorAll(s)];
  const I = FF.icons;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const rs = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
  const store = (k, fb) => { try { return JSON.parse(sessionStorage.getItem(k)) ?? fb; } catch (e) { return fb; } };

  let cart = store('ff_cart', []).filter(c => FF.items[c.id]);
  let ctx = store('ff_branch_v1', {});
  ctx.orderType = FF.table ? 'dine_in' : (ctx.orderType || 'delivery');
  // A choice the owner switched off (Delivery or Dine-in) falls back to the first one still offered
  if (!FF.table && FF.types && !FF.types.includes(ctx.orderType)) ctx.orderType = FF.types[0] || 'pickup';
  ctx.branchId = ctx.branchId || (FF.branches[0] && FF.branches[0].id) || null;
  let quote = null, quoteSeq = 0, quoteTimer = null, trayOpen = false, justAdded = null, wasEmpty = !cart.length, toastTimer;

  function toast(m) {
    const t = $('#toast');
    t.textContent = m; t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { t.hidden = true; }, 2200);
  }

  const count = () => cart.reduce((a, c) => a + c.qty, 0);
  const qtyOf = id => cart.filter(c => c.id === id).reduce((a, c) => a + c.qty, 0);
  const hasOptions = it => it.groups.length > 0;
  const slotOf = it => FF.tray.drinkCats.includes(it.cat) ? 'drink' : FF.tray.sideCats.includes(it.cat) ? 'side' : 'main';

  function save() {
    sessionStorage.setItem('ff_cart', JSON.stringify(cart));
    sessionStorage.setItem('ff_branch_v1', JSON.stringify(ctx));
  }

  function addLine(it, unit, qty, variants) {
    wasEmpty = !cart.length;
    justAdded = it.id;
    const key = it.id + '_' + JSON.stringify(variants);
    const line = cart.find(c => c.key === key);
    if (line) line.qty += qty;
    else cart.push({ key, id: it.id, name: it.name, emoji: it.emoji, img: it.img, price: unit, variants, qty, category: it.cat });
    changed();
  }

  function changed() {
    save();
    drawControls();
    drawTray();
    requestQuote();
    if (justAdded && navigator.vibrate) navigator.vibrate(10);
  }

  function requestQuote() {
    clearTimeout(quoteTimer);
    if (!cart.length) { quote = null; return; }
    quoteTimer = setTimeout(() => {
      const seq = ++quoteSeq;
      const body = {
        cart: cart.map(c => ({ id: c.id, qty: c.qty, name: c.name, variants: c.variants })),
        order_type: ctx.orderType, branch_id: ctx.branchId, lat: ctx.lat ?? null, lng: ctx.lng ?? null, payment_method: 'cod',
      };
      fetch(FF.base + 'customer/quote.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'payload=' + encodeURIComponent(JSON.stringify(body)),
      }).then(r => r.json()).then(d => {
        if (seq !== quoteSeq) return;
        if (d.error) { toast(d.error); return; }
        quote = d;
        drawTray();
      }).catch(() => {});
    }, 120);
  }

  /* ── Add buttons on the menu cards ─────────────────── */
  function drawControls() {
    $$('[data-ctl]').forEach(el => {
      const id = +el.dataset.ctl, it = FF.items[id], q = qtyOf(id);
      el.innerHTML = q && !hasOptions(it)
        ? `<div class="c-step" role="group" aria-label="Quantity of ${esc(it.name)}"><button data-less="${id}" aria-label="Remove one">${I.minus}</button><b>${q}</b><button data-add="${id}" aria-label="Add one more">${I.plus}</button></div>`
        : `<button class="c-add" data-add="${id}" aria-label="Add ${esc(it.name)}">${q ? `<b>${q}</b>` : I.plus}</button>`;
    });
    const hc = $('#headCart');
    hc.hidden = !cart.length;
    $('#headCount').textContent = count();
  }

  /* ── Meal Tray ─────────────────────────────────────── */
  function meal() {
    const by = s => cart.filter(c => slotOf(FF.items[c.id]) === s);
    return { main: by('main'), drink: by('drink'), side: by('side') };
  }

  function smartTip() {
    const m = meal(), T = FF.tray, labelFor = n => n.replace(/ sandwich$/i, '');
    if (!m.main.length) return { text: 'Add a main to make it a meal', jump: T.mainCats[0], cta: 'Browse' };
    if (!m.drink.length && T.drinkItem) {
      const d = FF.items[T.drinkItem];
      return { text: `Thirsty? ${d.name}, ${rs(d.price)}`, add: d.id };
    }
    if (!m.side.length) {
      const s = FF.items[T.pairs[m.main[0].id]] || FF.items[T.sideItem];
      if (s) return { text: `${s.name} goes well with your ${labelFor(m.main[0].name)}`, add: s.id };
    }
    return { text: quote && quote.deal_saving > 0 ? `Meal complete. You're saving ${rs(quote.deal_saving)}` : 'Meal complete. Good choice', done: true };
  }

  function slot(key, lines) {
    const label = FF.tray.labels[key];
    const cats = key === 'main' ? FF.tray.mainCats : key === 'drink' ? FF.tray.drinkCats : FF.tray.sideCats;
    if (!cats.length) return '';
    const first = lines[0], q = lines.reduce((a, c) => a + c.qty, 0);
    if (!first) return `<button class="t-slot" data-jump="${esc(cats[0])}" aria-label="Add a ${esc(label.toLowerCase())}">${key === 'main' ? I.menu : key === 'drink' ? I.bag : I.plus}<span>${esc(label)}</span></button>`;
    const pic = first.img ? `<img src="${FF.base}${esc(first.img)}" alt="">` : `<span>${esc(first.emoji)}</span>`;
    return `<button class="t-slot full ${lines.some(l => l.id === justAdded) ? 'pop' : ''}" data-tray="1" aria-label="${esc(label)}: ${esc(first.name)}, ${q} added">${pic}${q > 1 ? `<b>${q}</b>` : ''}</button>`;
  }

  function drawTray() {
    const box = $('#tray');
    if (!cart.length) { box.innerHTML = ''; trayOpen = false; justAdded = null; return; }
    const m = meal(), tip = smartTip(), sub = cart.reduce((a, c) => a + c.price * c.qty, 0);
    const total = quote ? quote.total : sub;
    const fine = quote ? `${quote.deal_saving > 0 ? `Deal saving ${rs(quote.deal_saving)}. ` : ''}${quote.tax_amount > 0 ? `Tax ${rs(quote.tax_amount)}` : ''}${quote.order_type === 'delivery' ? `, delivery ${rs(quote.delivery_fee)}` : ''} included` : '';
    box.innerHTML = `<section class="t-tray ${trayOpen ? 'open' : ''} ${wasEmpty ? 'new' : ''}" aria-label="Your order"><div class="t-card">${trayOpen ? `<div class="t-list">${cart.map((c, i) => `<div class="t-line">${c.img ? `<img src="${FF.base}${esc(c.img)}" alt="">` : `<span class="t-noimg">${esc(c.emoji)}</span>`}<div><b>${esc(c.name)}</b>${c.variants.length ? `<span>${c.variants.map(v => esc(v.name)).join(', ')}</span>` : ''}</div><em>${rs(c.price * c.qty)}</em><div class="c-step t-mini"><button data-line="${i}" data-by="-1" aria-label="${c.qty === 1 ? 'Remove' : 'One less'} ${esc(c.name)}">${c.qty === 1 ? I.trash : I.minus}</button><b>${c.qty}</b><button data-line="${i}" data-by="1" aria-label="One more ${esc(c.name)}">${I.plus}</button></div></div>`).join('')}<div class="t-fine"><span>${fine}</span></div></div>` : ''}<div class="t-bar"><div class="t-slots">${slot('main', m.main)}${slot('drink', m.drink)}${slot('side', m.side)}</div><div class="t-tip ${tip.done ? 'done' : ''}">${tip.done ? I.check : ''}<span>${esc(tip.text)}</span>${tip.add ? `<button class="t-add" data-add="${tip.add}" aria-label="Add ${esc(FF.items[tip.add].name)}">${I.plus}Add</button>` : tip.jump ? `<button class="t-add" data-jump="${esc(tip.jump)}">${esc(tip.cta)}</button>` : ''}</div><button class="t-toggle" data-tray="1" aria-expanded="${trayOpen}" aria-label="${trayOpen ? 'Hide' : 'Show'} order details"><span>${count()} item${count() > 1 ? 's' : ''}</span>${I.up}</button>${FF.table ? `<button class="c-cta t-go" data-tablesend="1" ${FF.canOrder ? '' : 'disabled'}>Send order to kitchen <span>${rs(total)}</span></button>` : `<a class="c-cta t-go" href="${FF.base}customer/checkout.php">Checkout <span>${rs(total)}</span></a>`}</div></div></section>`;
    wasEmpty = false; justAdded = null;
  }

  /* ── Item options sheet ────────────────────────────── */
  let sheetItem = null, sheetQty = 1, sheetChoice = {}, lastFocus = null;

  function defaultChoice(it) {
    const c = {};
    it.groups.forEach(g => {
      c[g.id] = [];
      if (g.type === 'radio') {
        // Nothing that costs extra is ever picked for the customer
        const free = g.options.find(o => o.add === 0);
        const def = g.options.find(o => o.def && (g.required || o.add === 0));
        const pick = def || free || (g.required ? g.options[0] : null);
        if (pick) c[g.id] = [pick.id];
      }
    });
    return c;
  }

  function sheetUnit() {
    let u = sheetItem.price;
    sheetItem.groups.forEach(g => g.options.forEach(o => { if (sheetChoice[g.id].includes(o.id)) u += o.add; }));
    return u;
  }

  function drawSheet() {
    const it = sheetItem, box = $('#sheet');
    if (!it) { box.innerHTML = ''; document.body.style.overflow = ''; return; }
    document.body.style.overflow = 'hidden';
    const groups = it.groups.map(g => `<h4>${esc(g.name)} <small>${g.required ? 'Required' : 'Optional'}</small></h4>` + g.options.map(o => {
      const on = sheetChoice[g.id].includes(o.id);
      return `<label class="c-opt ${on ? 'on' : ''}"><input type="${g.type === 'radio' ? 'radio' : 'checkbox'}" name="g${g.id}" data-group="${g.id}" data-opt="${o.id}" ${on ? 'checked' : ''}><span>${esc(o.name)}</span><em>${o.add > 0 ? '+' + rs(o.add) : 'Free'}</em></label>`;
    }).join('')).join('');
    const scroll = box.querySelector('.c-sb')?.scrollTop || 0;
    box.innerHTML = `<div class="sheetwrap" data-close="1"><div class="c-sheet ${box.firstChild ? 'still' : ''}" role="dialog" aria-modal="true" aria-label="${esc(it.name)}"><button class="c-x" data-closebtn="1" aria-label="Close">${I.x}</button>${it.img ? `<img src="${FF.base}${esc(it.img)}" alt="">` : ''}<div class="c-sb"><h3>${esc(it.name)}</h3><p>${esc(it.desc)}</p>${groups}</div><div class="c-sf"><div class="c-step" role="group" aria-label="Quantity"><button data-sq="-1" aria-label="One less" ${sheetQty === 1 ? 'disabled' : ''}>${I.minus}</button><b>${sheetQty}</b><button data-sq="1" aria-label="One more">${I.plus}</button></div>${FF.canOrder ? `<button class="c-cta" data-confirm="1">Add to cart <span>${rs(sheetUnit() * sheetQty)}</span></button>` : ''}</div></div></div>`;
    box.querySelector('.c-sb').scrollTop = scroll;
  }

  function openSheet(id) {
    sheetItem = FF.items[id];
    sheetQty = 1;
    sheetChoice = defaultChoice(sheetItem);
    lastFocus = document.activeElement;
    drawSheet();
    $('#sheet .c-x').focus();
  }

  function closeSheet() {
    sheetItem = null;
    drawSheet();
    if (lastFocus && document.contains(lastFocus)) lastFocus.focus();
  }

  /* ── Order type, branch and hero text ──────────────── */
  function drawHow() {
    $$('[data-how]').forEach(b => {
      const on = b.dataset.how === ctx.orderType;
      b.classList.toggle('on', on);
      b.setAttribute('aria-pressed', on);
    });
    const br = FF.branches.find(b => b.id === ctx.branchId) || FF.branches[0];
    const prep = br ? br.prep : 25;
    const eta = $('#heroEta span');
    if (eta) eta.textContent = ctx.orderType === 'delivery' ? `${prep + 10}–${prep + 20} min to your door` : ctx.orderType === 'pickup' ? `Ready in about ${prep} min` : 'Order to your table';
    const note = $('#howNote');
    if (note) note.textContent = FF.table ? `Ordering for ${FF.table.name} · Pay at the counter or by transfer when you're done`
      : (ctx.orderType === 'delivery' ? (br ? `Delivery from ${rs(br.fee)}` : '') : 'No delivery fee') + ' · Pay cash or by bank transfer';
    const pick = $('#branchPick');
    if (pick && ctx.branchId) { pick.value = ctx.branchId; if (pick.ffSync) pick.ffSync(); }
    if (br && $('#whereLabel span')) $('#whereLabel span').textContent = br.name;
  }

  function distance(a, b, c, d) {
    const R = 6371, p = Math.PI / 180, x = Math.sin((c - a) * p / 2) ** 2 + Math.cos(a * p) * Math.cos(c * p) * Math.sin((d - b) * p / 2) ** 2;
    return R * 2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x));
  }

  function locate() {
    if (!navigator.geolocation) { toast('Your browser cannot share location. Please pick a branch.'); return; }
    navigator.geolocation.getCurrentPosition(pos => {
      ctx.lat = pos.coords.latitude; ctx.lng = pos.coords.longitude;
      const near = [...FF.branches].sort((x, y) => distance(ctx.lat, ctx.lng, x.lat, x.lng) - distance(ctx.lat, ctx.lng, y.lat, y.lng))[0];
      ctx.branchId = near.id;
      toast('Nearest branch: ' + near.name);
      save(); drawHow(); requestQuote();
    }, () => toast('Could not get your location. Please pick a branch.'));
  }

  /* ── Seated at a table: the order goes straight to the table's bill ── */
  // Sending the same cart again (after "No connection") reuses its reference, so an order that did arrive is not saved twice
  let tableSend = { cart: '', ref: '' };
  async function sendTableOrder(btn) {
    if (!cart.length || btn.disabled) return;
    btn.disabled = true;
    try {
      const lines = cart.map(c => ({ id: c.id, qty: c.qty, name: c.name, variants: c.variants }));
      const key = JSON.stringify(lines);
      if (tableSend.cart !== key) tableSend = { cart: key, ref: 'q' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12) };
      const fd = new FormData();
      fd.append('payload', JSON.stringify({ cart: lines, client_ref: tableSend.ref }));
      const res = await fetch(FF.base + 'customer/table_order.php', { method: 'POST', body: fd, credentials: 'same-origin' });
      const out = await res.json();
      if (!out.success) { toast(out.error || 'Could not send your order. Please try again.'); btn.disabled = false; return; }
      cart = []; trayOpen = false; tableSend = { cart: '', ref: '' };   // the next order is a new one, even if it's the same food
      changed();
      toast(out.status === 'pending' ? 'Sent. A waiter will confirm your order.' : 'Sent to the kitchen.');
    } catch (e) {
      toast('No connection. Please try again.');
      btn.disabled = false;
    }
  }

  /* ── Clicks ────────────────────────────────────────── */
  document.addEventListener('click', e => {
    const t = e.target.closest('button,.sheetwrap,a');
    if (!t) return;
    const d = t.dataset;
    if (t.classList.contains('sheetwrap')) { if (e.target === t) closeSheet(); return; }
    if (d.closebtn) return closeSheet();
    if (d.tablesend) return sendTableOrder(t);
    if (d.open) return openSheet(+d.open);
    if (d.add) {
      const it = FF.items[+d.add];
      if (hasOptions(it) && !qtyOf(it.id) && !t.classList.contains('t-add')) return openSheet(it.id);
      if (hasOptions(it) && qtyOf(it.id)) return openSheet(it.id);
      addLine(it, it.price, 1, []);
      return;
    }
    if (d.less) {
      const l = cart.find(c => c.id === +d.less);
      l.qty--;
      if (!l.qty) cart = cart.filter(c => c !== l);
      return changed();
    }
    if (d.line) {
      const l = cart[+d.line];
      l.qty += +d.by;
      if (l.qty < 1) cart.splice(+d.line, 1);
      return changed();
    }
    if (d.tray || t.id === 'headCart') { trayOpen = !trayOpen; return drawTray(); }
    if (d.jump) {
      const el = document.getElementById('sec-' + d.jump);
      if (el) el.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion:reduce)').matches ? 'auto' : 'smooth', block: 'start' });
      return;
    }
    if (d.how) { ctx.orderType = d.how; save(); drawHow(); requestQuote(); return; }
    if (d.sq) { sheetQty = Math.max(1, sheetQty + +d.sq); return drawSheet(); }
    if (d.confirm) {
      const it = sheetItem, vars = [];
      it.groups.forEach(g => g.options.forEach(o => { if (sheetChoice[g.id].includes(o.id)) vars.push({ name: o.name, price_add: o.add }); }));
      const missing = it.groups.find(g => g.required && !sheetChoice[g.id].length);
      if (missing) { toast('Please choose ' + missing.name); return; }
      addLine(it, sheetUnit(), sheetQty, vars);
      closeSheet();
      return;
    }
    if (t.id === 'locateBtn') locate();
  });

  document.addEventListener('change', e => {
    const d = e.target.dataset;
    if (d.opt) {
      const g = sheetItem.groups.find(x => x.id === +d.group), id = +d.opt;
      if (g.type === 'radio') sheetChoice[g.id] = [id];
      else sheetChoice[g.id] = e.target.checked ? [...sheetChoice[g.id], id] : sheetChoice[g.id].filter(x => x !== id);
      drawSheet();
    }
    if (e.target.id === 'branchPick') { ctx.branchId = +e.target.value; save(); drawHow(); requestQuote(); }
  });

  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (sheetItem) closeSheet();
    else if (trayOpen) { trayOpen = false; drawTray(); }
  });

  $('#menuSearch').addEventListener('input', e => {
    const q = e.target.value.trim().toLowerCase();
    let shown = 0;
    $$('.c-sec .c-tile').forEach(c => { const on = !q || c.dataset.name.includes(q); c.hidden = !on; if (on) shown++; });
    $$('.c-sec').forEach(s => { s.hidden = !s.querySelector('.c-tile:not([hidden])'); });
    $$('.c-revsec').forEach(s => { s.hidden = !!q; });
    const pop = $('#popular');
    if (pop) pop.hidden = !!q;
    $('#noResults').hidden = !!shown;
  });

  save(); drawHow(); drawControls(); drawTray(); requestQuote();
  document.body.classList.add('enter');
})();
