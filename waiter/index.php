<?php
// waiter/index.php — The floor staff phone screen. Waiters: tables, a table's orders (accept / served), an order pad.
// Salesmen: a Car order pad (car number + items) and their day (orders, cash they hold).
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
if (empty($_SESSION['waiter_id']) || !waiterSessionValid((int)$_SESSION['waiter_id'])) {
    unset($_SESSION['waiter_id'], $_SESSION['waiter_name'], $_SESSION['waiter_branch']);
    header('Location: auth.php'); exit;
}

$store = settings();
$isSalesman = db()->query('SELECT staff_type FROM salesmen WHERE id = ' . (int)$_SESSION['waiter_id'])->fetchColumn() === 'salesman';
// The menu for the order pad: available items with their option groups (option names are what pricing checks)
$items = db()->query("SELECT id, name, price, sale_price, category FROM menu_items WHERE available = 1 AND deleted_at IS NULL ORDER BY category, name")->fetchAll();
$groups = [];
foreach (db()->query('SELECT g.id, g.menu_item_id, g.name, g.required, o.name AS opt, o.price_add FROM variant_groups g JOIN variant_options o ON o.group_id = g.id ORDER BY g.sort_order, o.id') as $r) {
    $groups[(int)$r['menu_item_id']][(int)$r['id']]['name'] = $r['name'];
    $groups[(int)$r['menu_item_id']][(int)$r['id']]['required'] = (int)$r['required'];
    $groups[(int)$r['menu_item_id']][(int)$r['id']]['options'][] = ['name' => $r['opt'], 'add' => (float)$r['price_add']];
}
$menu = array_map(fn($i) => [
    'id' => (int)$i['id'], 'name' => $i['name'], 'cat' => $i['category'],
    'price' => (float)((float)$i['sale_price'] > 0 && (float)$i['sale_price'] < (float)$i['price'] ? $i['sale_price'] : $i['price']),
    'groups' => array_values($groups[(int)$i['id']] ?? []),
], $items);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?= $isSalesman ? 'Car orders' : 'Waiter' ?> · <?= htmlspecialchars($store['store_name'] ?? 'FoodFlow') ?></title>
<meta name="theme-color" content="#14282a">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=IBM+Plex+Mono:wght@500;700&family=Karla:wght@500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/floor.css?v=<?= filemtime(__DIR__ . '/../css/floor.css') ?>">
<script src="../js/ff-floor.js?v=<?= filemtime(__DIR__ . '/../js/ff-floor.js') ?>"></script>
<style>
:root{--ink:#1d1b16;--muted:#5d584c;--line:#d8cdb6;--tk:#fffaf0;--night:#14282a;--accent:#fbce0b;--good:#14724a;--warn:#b97a00;--bad:#b9332a}
*{box-sizing:border-box}
body{margin:0;font-family:Karla,system-ui,sans-serif;background:#f4f1e9;color:var(--ink);font-size:16px}
header{position:sticky;top:0;z-index:10;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:12px 16px;background:var(--night);color:#fff}
header b{font:400 22px Anton,sans-serif;text-transform:uppercase;letter-spacing:.02em}
header a,header button{display:inline-flex;align-items:center;color:#fff;font:800 14px Karla,sans-serif;text-decoration:none;background:none;border:2px solid #fff;border-radius:10px;min-height:40px;padding:0 12px;cursor:pointer}
main{padding:14px 16px 110px;max-width:640px;margin:0 auto}
h2{font:400 18px Anton,sans-serif;text-transform:uppercase;margin:16px 0 8px}
.tiles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.tile{display:flex;flex-direction:column;gap:2px;align-items:flex-start;text-align:left;min-height:84px;padding:10px 12px;border-radius:12px;border:2px solid var(--line);background:#fff;font:inherit;color:inherit;cursor:pointer}
.tile b{font-size:18px}.tile span{font-size:13px;color:var(--muted)}.tile em{font-style:normal;font-size:12.5px;font-weight:800}
.st-free{border-style:dashed;background:#faf8f2}.st-seated{border-color:#1a4f8a;background:#eef4fb}.st-waiting{border-color:var(--warn);background:#fff6e0}
.st-reserved{border-color:#6b4fa0;background:#f3effa}.st-bill_requested{border-color:var(--good);background:#e6f5ec}.st-bill_requested em{color:var(--good)}
.mine{box-shadow:inset 0 0 0 2px var(--accent)}
.card{background:#fff;border-radius:14px;padding:14px;margin-bottom:12px;box-shadow:0 1px 2px rgba(0,0,0,.06)}
.round{border-top:1px dashed var(--line);padding:8px 0}.round:first-child{border-top:0}
.rh{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.rh span{font-size:13px;color:var(--muted);margin-right:auto}
.item{display:flex;justify-content:space-between;gap:8px;font-size:15px;padding:2px 0}.item.off{text-decoration:line-through;color:#8a857a}
.btn{min-height:44px;padding:0 14px;border-radius:10px;border:0;background:var(--accent);color:#2e2500;font:800 15px Karla,sans-serif;cursor:pointer}
.btn.ghost{background:none;border:2px solid var(--ink);color:var(--ink)}
.btn.wide{width:100%}
.back{min-height:44px;border:0;background:none;font:800 15px Karla,sans-serif;cursor:pointer;padding:0}
.pad-cats{display:flex;gap:6px;overflow-x:auto;padding-bottom:6px}
.pad-cats button{flex:none;min-height:40px;padding:0 12px;border-radius:99px;border:1.5px solid var(--line);background:#fff;font:700 14px Karla,sans-serif}
.pad-cats button.on{background:var(--ink);color:#fff;border-color:var(--ink)}
.pad-item{display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid #eee}.pad-item div{flex:1}.pad-item small{display:block;color:var(--muted)}
.step{display:flex;align-items:center;gap:8px}.step button{width:40px;height:40px;border-radius:10px;border:1.5px solid var(--ink);background:#fff;font:800 18px Karla,sans-serif}
.opts{display:grid;gap:6px;margin:6px 0}.opts label{display:flex;gap:8px;align-items:center;min-height:40px}
.bar{position:fixed;left:0;right:0;bottom:0;padding:10px 16px calc(10px + env(safe-area-inset-bottom));background:var(--tk);border-top:1px solid var(--line);display:flex;gap:10px;align-items:center}
.bar[hidden]{display:none}.bar span{flex:1;font-weight:800}
.err{background:#fbe6e3;color:var(--bad);padding:10px 12px;border-radius:10px;font-weight:700}
.toast{position:fixed;left:50%;bottom:90px;transform:translateX(-50%);background:var(--ink);color:#fff;padding:10px 16px;border-radius:10px;font-weight:700;z-index:20}
.toast[hidden]{display:none}
.car-in{width:100%;min-height:52px;border:2px solid var(--ink);border-radius:12px;padding:0 14px;font:800 22px 'IBM Plex Mono',monospace;text-transform:uppercase;letter-spacing:.06em;background:#fff}
.car-in:focus{outline:3px solid var(--accent);outline-offset:1px}
.day{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;text-align:center}
.day b{display:block;font:400 22px Anton,sans-serif}.day span{font-size:12.5px;color:var(--muted)}
.mine-o{display:flex;justify-content:space-between;gap:8px;font-size:14px;padding:6px 0;border-top:1px solid #eee}
</style>
</head>
<body>
<header><b><?= htmlspecialchars($_SESSION['waiter_name']) ?></b><a href="logout.php">Sign out</a></header>
<main id="app" aria-live="polite"><p>Loading…</p></main>
<div class="bar" id="bar" hidden><span id="barText"></span><button class="btn" type="button" id="sendBtn">Send to kitchen</button></div>
<div class="toast" id="toast" role="status" hidden></div>
<script>
const MENU = <?= json_encode($menu, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const IS_SALESMAN = <?= $isSalesman ? 'true' : 'false' ?>;
(function () {
  const app = document.getElementById('app'), bar = document.getElementById('bar');
  const rs = n => 'Rs ' + Math.round(Number(n) || 0).toLocaleString('en-PK');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const STATE = { free: 'Free', reserved: 'Reserved', seated: 'Seated', waiting: 'Waiting for food', bill_requested: 'Wants the bill' };
  let view = 'tables', data = null, table = null, detail = null, cart = [], cat = null, sendRef = null, timer = null, plan = null;

  function toast(m) { const t = document.getElementById('toast'); t.textContent = m; t.hidden = false; setTimeout(() => { t.hidden = true; }, 2200); }
  async function api(action, fields) {
    const fd = new FormData(); fd.append('action', action);
    Object.entries(fields || {}).forEach(([k, v]) => fd.append(k, v));
    const r = await fetch('poll.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    if (r.status === 401) { location.href = 'auth.php'; throw new Error('Signed out'); }
    const out = await r.json();
    if (out.error) throw new Error(out.error);
    return out;
  }

  async function tables() {
    view = 'tables'; bar.hidden = true;
    try { data = await api('list'); } catch (e) { app.innerHTML = `<p class="err">${esc(e.message)}</p>`; return; }
    if (!data.areas.length) { app.innerHTML = '<p>No tables yet. The owner adds them on the Tables page.</p>'; return; }
    app.innerHTML = (window.FFFloor ? '<button type="button" class="btn ghost wide" data-plan="1" style="margin-top:4px">See the floor plan and bookings</button>' : '') + data.areas.map(a => `<h2>${esc(a.name)}</h2><div class="tiles">${a.tables.map(t => `
      <button type="button" class="tile st-${t.state} ${t.waiter_id === data.me ? 'mine' : ''}" data-table="${t.id}">
        <b>${esc(t.name)}</b><span>${t.seats} seats · ${STATE[t.state]}</span>
        ${t.visit_id ? `<span>${t.minutes} min · ${rs(t.bill)}${t.waiter ? ' · ' + esc(t.waiter) : ''}</span>` : ''}
        ${t.pending ? `<em>${t.pending} to accept</em>` : ''}${t.state === 'bill_requested' ? '<em>Bill asked</em>' : ''}
      </button>`).join('')}</div>`).join('');
  }

  async function openTable(id) {
    table = data.areas.flatMap(a => a.tables).find(t => t.id === id);
    view = 'table'; cart = []; sendRef = 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    detail = null;
    if (table.visit_id) { try { detail = await api('detail', { visit_id: table.visit_id }); } catch (e) { toast(e.message); } }
    drawTable();
  }

  // The menu with + / − buttons (used for tables and for Car orders)
  function menuHtml() {
    cat = cat || (MENU[0] && MENU[0].cat);
    const cats = [...new Set(MENU.map(m => m.cat))];
    return `<div class="pad-cats">${cats.map(c => `<button type="button" data-cat="${esc(c)}" class="${c === cat ? 'on' : ''}">${esc(c)}</button>`).join('')}</div>
      <div class="card">${MENU.filter(m => m.cat === cat).map(m => {
        const q = cart.filter(c => c.id === m.id).reduce((a, c) => a + c.qty, 0);
        return `<div class="pad-item"><div><b>${esc(m.name)}</b><small>${rs(m.price)}${m.groups.length ? ' · has options' : ''}</small></div>
          <div class="step">${q ? `<button type="button" data-less="${m.id}" aria-label="One less ${esc(m.name)}">−</button><b>${q}</b>` : ''}<button type="button" data-add="${m.id}" aria-label="Add ${esc(m.name)}">+</button></div></div>`;
      }).join('')}</div>`;
  }
  function drawBar() {
    const n = cart.reduce((a, c) => a + c.qty, 0);
    bar.hidden = !n;
    document.getElementById('barText').textContent = `${n} item${n === 1 ? '' : 's'} · ${rs(cart.reduce((a, c) => a + c.unit * c.qty, 0))}`;
  }
  function redraw() { return view === 'car' ? drawCar() : drawTable(); }

  // Salesman: Car order pad and his day
  let day = null, carNo = '';
  async function carPad() {
    view = 'car';
    if (!sendRef) sendRef = 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    try { day = await api('my_day'); } catch (e) { day = null; }
    drawCar();
  }
  function drawCar() {
    const keep = document.getElementById('carNo');
    if (keep) carNo = keep.value;
    app.innerHTML = `${day ? `<div class="card day"><div><b>${day.count}</b><span>Car orders today</span></div><div><b>${rs(day.sales)}</b><span>Sales today</span></div><div><b>${rs(day.cash)}</b><span>Cash with you</span></div></div>` : ''}
      <h2>New Car order</h2>
      <label for="carNo" style="font-weight:800;display:block;margin-bottom:6px">Car number *</label>
      <input class="car-in" id="carNo" maxlength="20" autocomplete="off" autocapitalize="characters" placeholder="LEA 1234" value="${esc(carNo)}">
      <h2>Items</h2>${menuHtml()}
      ${day && day.orders.length ? `<h2>Today</h2><div class="card">${day.orders.map(o => `<div class="mine-o"><span><b>${esc(o.car_number || '')}</b> · ${esc(o.id)}</span><span>${rs(o.total)} · ${o.status === 'rejected' ? 'Cancelled' : o.status === 'delivered' ? 'Done' : 'In kitchen'}</span></div>`).join('')}</div>` : ''}`;
    drawBar();
  }

  function drawTable() {
    const rounds = detail ? detail.rounds : [];
    app.innerHTML = `<button type="button" class="back" data-back="1">&larr; All tables</button>
      <h2 style="font-size:26px;margin-top:6px">${esc(table.name)}</h2>
      ${table.state === 'bill_requested' ? '<p class="err" style="background:#e6f5ec;color:#14724a">This table asked for the bill. Tell the cashier.</p>' : ''}
      ${rounds.length ? `<div class="card">${rounds.map((r, i) => `<div class="round">
        <div class="rh"><b>Order ${i + 1} · ${r.source}</b><span>${r.status === 'rejected' ? 'Cancelled' : r.status === 'pending' ? 'Waiting to accept' : r.served ? 'Served' : 'Being made'}</span>
        ${r.status === 'pending' ? `<button class="btn" type="button" data-accept="${esc(r.id)}">Accept</button>` : ''}
        ${r.status === 'preparing' && !r.served ? `<button class="btn ghost" type="button" data-served="${esc(r.id)}">Served</button>` : ''}</div>
        ${r.items.map(it => `<div class="item ${it.cancelled_at ? 'off' : ''}"><span>${it.qty} × ${esc(it.item_name)}</span><span>${rs(it.item_total)}</span></div>`).join('')}
      </div>`).join('')}<p style="margin:8px 0 0;font-weight:800">Bill so far ${rs(detail.bill)}</p></div>` : '<p>Nothing ordered yet.</p>'}
      <h2>Add an order</h2>${menuHtml()}`;
    drawBar();
  }

  function addItem(m) {
    if (!m.groups.length) { const l = cart.find(c => c.id === m.id && !c.variants.length); l ? l.qty++ : cart.push({ id: m.id, qty: 1, variants: [], unit: m.price }); return redraw(); }
    // Options: pick one per group, then add
    app.insertAdjacentHTML('beforeend', `<div class="card" id="opts"><b>${esc(m.name)}</b>${m.groups.map((g, gi) => `<fieldset style="border:0;padding:0;margin:8px 0"><legend style="font-weight:800">${esc(g.name)}${g.required ? ' *' : ''}</legend><div class="opts">${g.options.map((o, oi) => `<label><input type="radio" name="g${gi}" value="${oi}" ${g.required && oi === 0 ? 'checked' : ''}> ${esc(o.name)}${o.add ? ' +' + rs(o.add) : ''}</label>`).join('')}</div></fieldset>`).join('')}<button class="btn wide" type="button" data-optadd="${m.id}">Add</button></div>`);
    document.getElementById('opts').scrollIntoView({ behavior: 'smooth' });
  }

  app.addEventListener('click', async e => {
    const b = e.target.closest('button'); if (!b) return;
    const d = b.dataset;
    try {
      if (d.table) return openTable(+d.table);
      if (d.back) { if (plan) { plan.destroy(); plan = null; } return tables(); }
      if (d.plan) {
        view = 'plan';
        app.innerHTML = '<button type="button" class="back" data-back="1">&larr; All tables</button><div id="wFloor" style="height:78vh;margin-top:6px"></div>';
        plan = FFFloor.mount(document.getElementById('wFloor'), { mode: 'view', load: () => api('floor') });
        return;
      }
      if (d.cat) { cat = d.cat; return redraw(); }
      if (d.add) return addItem(MENU.find(m => m.id === +d.add));
      if (d.less) { const l = cart.find(c => c.id === +d.less); l.qty--; cart = cart.filter(c => c.qty > 0); return redraw(); }
      if (d.optadd) {
        const m = MENU.find(x => x.id === +d.optadd), variants = [];
        let unit = m.price;
        m.groups.forEach((g, gi) => { const sel = document.querySelector(`#opts input[name=g${gi}]:checked`); if (sel) { const o = g.options[+sel.value]; variants.push({ name: o.name }); unit += o.add; } });
        cart.push({ id: m.id, qty: 1, variants, unit });
        return redraw();
      }
      if (d.accept) { await api('accept', { order_id: d.accept }); toast('Accepted: sent to the kitchen'); return openTable(table.id); }
      if (d.served) { await api('served', { order_id: d.served }); toast('Marked served'); return openTable(table.id); }
    } catch (err) { toast(err.message); }
  });

  document.getElementById('sendBtn').addEventListener('click', async () => {
    const btn = document.getElementById('sendBtn');
    if (!cart.length || btn.disabled) return;
    btn.disabled = true;
    if (view === 'car') {
      const car = (document.getElementById('carNo').value || '').trim().toUpperCase();
      if (!car) { toast('Enter the car number first.'); btn.disabled = false; document.getElementById('carNo').focus(); return; }
      try {
        await api('car_order', { car_number: car, cart: JSON.stringify(cart.map(c => ({ id: c.id, qty: c.qty, variants: c.variants }))), client_ref: sendRef });
        toast(`Sent to the kitchen · ${car}`);
        cart = []; carNo = ''; sendRef = null;
        const keep = document.getElementById('carNo'); if (keep) keep.value = '';
        await carPad();
      } catch (e) { toast(e.message); }
      btn.disabled = false;
      return;
    }
    try {
      await api('order', { table_id: table.id, cart: JSON.stringify(cart.map(c => ({ id: c.id, qty: c.qty, variants: c.variants }))), client_ref: sendRef });
      toast('Sent to the kitchen');
      const back = table.id;
      await tables(); await openTable(back);
    } catch (e) { toast(e.message); }
    btn.disabled = false;
  });

  if (IS_SALESMAN) {
    carPad();
    timer = setInterval(() => { if (view === 'car' && !cart.length && document.visibilityState === 'visible') carPad(); }, 30000);
  } else {
    tables();
    timer = setInterval(() => { if (view === 'tables' && document.visibilityState === 'visible') tables(); }, 15000);
  }
})();
</script>
</body>
</html>
