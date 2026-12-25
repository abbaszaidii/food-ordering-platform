<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/order_helper.php';
if (empty($_SESSION['rider_id'])) { header('Location: auth.php'); exit; }

$riderId   = (int)$_SESSION['rider_id'];
$riderName = $_SESSION['rider_name'] ?? 'Rider';

// ── Mark delivered ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_delivered') {
    $oid = trim($_POST['order_id'] ?? '');
    if ($oid) {
        $chk = db()->prepare('SELECT id,status,rider_id FROM orders WHERE id=?');
        $chk->execute([$oid]);
        $ord = $chk->fetch();
        if ($ord && (int)$ord['rider_id'] === $riderId && $ord['status'] === 'on_the_way') {
            changeOrderStatus($oid, 'delivered');
        }
    }
    header('Location: portal.php'); exit;
}

// ── Reject order ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reject_order') {
    $oid    = trim($_POST['order_id'] ?? '');
    $reason = trim($_POST['reason'] ?? 'No reason given');
    if ($oid) {
        $chk = db()->prepare('SELECT id,status,rider_id FROM orders WHERE id=?');
        $chk->execute([$oid]);
        $ord = $chk->fetch();
        if ($ord && (int)$ord['rider_id'] === $riderId && $ord['status'] === 'on_the_way') {
            $now = date('Y-m-d H:i:s');
            // Bounce back to preparing, clear rider, save reason
            db()->prepare("UPDATE orders SET status='preparing', rider_id=NULL, rider_rejected_reason=? WHERE id=?")
               ->execute([$reason, $oid]);
            db()->prepare("UPDATE riders SET status='available' WHERE id=?")->execute([$riderId]);
            // Log rejection
            try {
                db()->prepare('INSERT INTO rider_deliveries (rider_id,order_id,assigned_at,rejected_at,reject_reason,earning) VALUES (?,?,NOW(),?,?,0)')
                   ->execute([$riderId,$oid,$now,$reason]);
            } catch (Exception $e) {}
        }
    }
    header('Location: portal.php'); exit;
}

// ── Update status ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_status') {
    $status = in_array($_POST['status'] ?? '', ['available','off_duty']) ? $_POST['status'] : 'available';
    db()->prepare('UPDATE riders SET status=? WHERE id=?')->execute([$status, $riderId]);
    header('Location: portal.php'); exit;
}

$store = settings();
$ratePerDelivery = (float)($store['rider_per_delivery_rate'] ?? 100);

// Load rider
$riderStmt = db()->prepare('SELECT r.*, b.name AS branch_name FROM riders r LEFT JOIN branches b ON b.id=r.branch_id WHERE r.id=?');
$riderStmt->execute([$riderId]);
$rider = $riderStmt->fetch();

// Active orders
$activeStmt = db()->prepare("
    SELECT o.*, (SELECT COUNT(*) FROM order_items WHERE order_id=o.id) AS item_count
    FROM orders o WHERE o.rider_id=? AND o.status='on_the_way'
    ORDER BY o.rider_assigned_at DESC
");
$activeStmt->execute([$riderId]);
$activeOrders = $activeStmt->fetchAll();

// Today stats
$todayStmt = db()->prepare("SELECT COUNT(*) FROM orders WHERE rider_id=? AND status='delivered' AND DATE(placed_at)=CURDATE()");
$todayStmt->execute([$riderId]);
$todayCount = (int)$todayStmt->fetchColumn();
$todayEarnings = $todayCount * $ratePerDelivery;
$totalCount = (int)($rider['total_deliveries'] ?? 0);

// Delivery history (last 20)
$histStmt = db()->prepare("
    SELECT rd.*, o.customer_name, o.guest_name, o.customer_address, o.total
    FROM rider_deliveries rd
    LEFT JOIN orders o ON o.id = rd.order_id
    WHERE rd.rider_id = ?
    ORDER BY rd.id DESC LIMIT 20
");
$histStmt->execute([$riderId]);
$history = $histStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?= htmlspecialchars($store['store_name']) ?> — Rider Portal</title>
<link rel="manifest" href="../manifest.php">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="theme-color" content="<?= htmlspecialchars($store['primary_color'] ?? '#E8450A') ?>">
<link rel="stylesheet" href="../css/style.css">
<?= settingsCSS() ?>
<style>
:root{--safe-bottom:env(safe-area-inset-bottom,0px);--safe-top:env(safe-area-inset-top,0px)}
*{-webkit-tap-highlight-color:transparent;box-sizing:border-box}
body{background:var(--bg3);min-height:100vh;padding-bottom:calc(20px + var(--safe-bottom));font-family:inherit}

/* Navbar */
.r-nav{background:var(--primary);padding:14px 16px;padding-top:calc(14px + var(--safe-top));
  display:flex;align-items:center;justify-content:space-between;color:#fff;
  position:sticky;top:0;z-index:100;box-shadow:0 2px 8px rgba(0,0,0,.15)}
.r-logout{background:rgba(255,255,255,.2);border:none;color:#fff;padding:7px 14px;border-radius:8px;font-size:12px;cursor:pointer;text-decoration:none}

/* Alert banner */
.new-order-alert{display:none;position:fixed;top:0;left:0;right:0;z-index:9999;
  background:var(--primary);color:#fff;padding:14px 18px;
  padding-top:calc(14px + var(--safe-top));
  text-align:center;font-size:14px;font-weight:700;
  animation:pulseAlert 1s infinite alternate;cursor:pointer}
@keyframes pulseAlert{from{opacity:1}to{opacity:.8}}
.alert-sub{font-size:12px;font-weight:400;opacity:.85;margin-top:2px}

/* Status bar */
.status-bar{background:#fff;border-bottom:1px solid var(--border);padding:10px 16px;
  display:flex;align-items:center;justify-content:space-between;gap:8px}
.s-pill{padding:7px 16px;border-radius:20px;font-size:12.5px;font-weight:700;
  border:2px solid transparent;cursor:pointer;transition:.15s}
.s-on{background:var(--primary);color:#fff;border-color:var(--primary)}
.s-off{background:var(--bg3);color:var(--text2);border-color:var(--border)}

/* Stats */
.stats-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;padding:14px 16px}
.stat-box{background:#fff;border-radius:12px;padding:12px;text-align:center;box-shadow:0 1px 4px rgba(0,0,0,.06)}
.stat-val{font-size:22px;font-weight:700;color:var(--primary)}
.stat-lbl{font-size:10.5px;color:var(--text3);margin-top:3px}

/* Tabs */
.tabs{display:flex;background:#fff;border-bottom:1px solid var(--border);padding:0 16px}
.tab{flex:1;padding:12px 8px;text-align:center;font-size:13px;font-weight:600;color:var(--text3);cursor:pointer;border-bottom:2px solid transparent;transition:.15s}
.tab.active{color:var(--primary);border-bottom-color:var(--primary)}
.tab-pane{display:none;padding:14px 16px}
.tab-pane.active{display:block}

/* Order card */
.o-card{background:#fff;border-radius:14px;padding:16px;margin-bottom:10px;box-shadow:0 1px 6px rgba(0,0,0,.07);border-left:4px solid var(--primary)}
.o-card.new-card{border-left-color:#25a244;animation:newCardPulse .5s ease}
@keyframes newCardPulse{0%{transform:scale(1.02)}100%{transform:scale(1)}}
.o-id{font-size:11px;color:var(--text3);font-weight:600;margin-bottom:5px}
.o-name{font-size:15px;font-weight:700;margin-bottom:4px}
.o-addr{font-size:13px;color:var(--text2);margin-bottom:8px;line-height:1.5}
.o-pills{display:flex;gap:7px;flex-wrap:wrap;margin-bottom:12px}
.o-pill{font-size:11px;padding:3px 9px;border-radius:8px;font-weight:600}
.o-actions{display:grid;gap:8px}
.o-btn-row{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.r-btn{padding:11px;border:none;border-radius:10px;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:5px;transition:.15s}
.r-btn:active{transform:scale(.96)}
.btn-call{background:#e8f5ff;color:#1a6ea8}
.btn-wa{background:#e8fff1;color:#1a7a3c}
.btn-done{background:var(--primary);color:#fff}
.btn-rej{background:#fff0f0;color:#cc0000;border:1.5px solid #ffcccc}

/* Reject modal */
.rej-modal-ov{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:5000;align-items:flex-end;justify-content:center}
.rej-modal-ov.open{display:flex}
.rej-modal{background:#fff;border-radius:20px 20px 0 0;width:100%;max-width:480px;padding:20px;padding-bottom:calc(20px + var(--safe-bottom))}
.rej-option{padding:13px 16px;border:2px solid var(--border);border-radius:10px;cursor:pointer;font-size:13.5px;font-weight:600;transition:.15s;margin-bottom:8px}
.rej-option:active,.rej-option.sel{border-color:#cc0000;background:#fff0f0;color:#cc0000}

/* History */
.hist-card{background:#fff;border-radius:10px;padding:12px 14px;margin-bottom:8px;display:flex;align-items:center;gap:10px}
.hist-icon{width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0}
.hist-done{background:#e8fff1}
.hist-rej{background:#fff0f0}

/* Empty */
.empty-state{text-align:center;padding:40px 20px;color:var(--text3)}
</style>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=IBM+Plex+Mono:wght@400;500;700&family=Karla:wght@400;500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/staff.css?v=<?= filemtime(__DIR__ . '/../css/staff.css') ?>">
<script src="../js/ff-dialog.js?v=<?= filemtime(__DIR__ . '/../js/ff-dialog.js') ?>" defer></script>
<script src="../js/ff-alarm.js?v=<?= filemtime(__DIR__ . '/../js/ff-alarm.js') ?>" defer></script>
<link rel="stylesheet" href="../css/rider-portal.css?v=<?= filemtime(__DIR__ . '/../css/rider-portal.css') ?>">
<?= shopThemeCSS() ?>

<script>
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/rider/sw-rider.js', { scope: '/rider/' })
      .then(reg => console.log('[SW Rider] registered', reg.scope))
      .catch(err => console.warn('[SW Rider] failed', err));
  });
}
</script>
</head>
<body>

<!-- New order alert banner (hidden by default) -->
<div class="new-order-alert" id="newOrderAlert" onclick="dismissAlert()">
  <div>🛵 New Order Assigned!</div>
  <div class="alert-sub">Tap to view — scroll down to see your deliveries</div>
</div>

<div class="r-shell">
<!-- Navbar -->
<div class="r-nav">
  <?php if (!empty($store['store_logo'])): ?><div class="plate"><img src="../<?= htmlspecialchars($store['store_logo']) ?>" alt=""></div><?php endif; ?>
  <div class="r-hello"><?= htmlspecialchars($riderName) ?><small><?= htmlspecialchars($rider['branch_name'] ?? $store['store_name']) ?></small></div>
  <a href="logout.php" class="r-logout">Sign out</a>
</div>

<!-- Status toggle -->
<div class="status-bar">
  <span style="font-size:13px;font-weight:600;color:var(--text2)">My Status:</span>
  <div style="display:flex;gap:8px">
    <form method="POST" style="display:inline">
      <input type="hidden" name="action" value="set_status">
      <input type="hidden" name="status" value="available">
      <button type="submit" class="s-pill <?= $rider['status']==='available'?'s-on':'s-off' ?>">On shift</button>
    </form>
    <form method="POST" style="display:inline">
      <input type="hidden" name="action" value="set_status">
      <input type="hidden" name="status" value="off_duty">
      <button type="submit" class="s-pill <?= $rider['status']==='off_duty'?'s-on':'s-off' ?>">Off shift</button>
    </form>
  </div>
</div>

<!-- Stats -->
<div class="stats-grid">
  <div class="stat-box"><div class="stat-val"><?= $todayCount ?></div><div class="stat-lbl">Delivered today</div></div>
  <div class="stat-box"><div class="stat-val"><?= $totalCount ?></div><div class="stat-lbl">Total</div></div>
  <div class="stat-box"><div class="stat-val">Rs <?= number_format($todayEarnings) ?></div><div class="stat-lbl">Earned today</div></div>
</div>

<!-- Tabs -->
<div class="tabs">
  <div class="tab active" onclick="switchTab('deliveries',this)">
    Deliveries
    <?php if (!empty($activeOrders)): ?><span id="activeCount" style="background:var(--primary);color:#fff;border-radius:10px;padding:1px 7px;font-size:10px;margin-left:4px"><?= count($activeOrders) ?></span><?php endif; ?>
  </div>
  <div class="tab" onclick="switchTab('history',this)">History</div>
</div>

<!-- Deliveries tab -->
<div class="tab-pane active" id="tab-deliveries">
  <div class="r-rail" style="margin-inline:-14px;margin-bottom:0" aria-hidden="true"></div>
  <?php if (empty($activeOrders)): ?>
    <div class="empty-state">
      <h2>All done</h2>
      <p>New deliveries appear here by themselves.</p>
    </div>
  <?php else: ?>
    <?php foreach ($activeOrders as $o):
      $custName  = $o['customer_name'] ?: $o['guest_name'] ?: 'Customer';
      $custPhone = $o['customer_phone'] ?: $o['guest_phone'] ?: '';
      $address   = $o['customer_address'] ?? '—';
      $waPhone   = preg_replace('/[^0-9]/', '', $custPhone);
      $waMsg     = urlencode("Hi {$custName}! Your order #{$o['id']} from {$store['store_name']} is on its way 🛵 I'm your rider {$riderName}. Delivering to: {$address}. Feel free to call or message me!");
      $isNew     = !empty($o['rider_assigned_at']) && (time() - strtotime($o['rider_assigned_at'])) < 300; // new if assigned < 5 min ago
    ?>
    <div class="o-card <?= $isNew ? 'new-card' : '' ?>" id="order-<?= $o['id'] ?>">
      <div class="o-stamp" aria-hidden="true">DELIVERED</div>
      <div class="o-id"><?= htmlspecialchars($o['id']) ?> · <?= date('g:i a', strtotime($o['placed_at'])) ?><?= $isNew ? ' · New' : '' ?></div>
      <div class="o-name"><?= htmlspecialchars($custName) ?></div>
      <div class="o-addr"><?= htmlspecialchars($address) ?></div>
      <?php $mapsUrl = 'https://maps.google.com/?q=' . urlencode($address); $isCash = ($o['payment_method'] ?? 'cod') === 'cod'; ?>
      <div class="o-meta"><?= (int)$o['item_count'] ?> item<?= (int)$o['item_count'] === 1 ? '' : 's' ?> · <?= $isCash ? 'Cash' : htmlspecialchars(ucfirst(str_replace('_', ' ', $o['payment_method'] ?? ''))) ?></div>
      <div class="o-collect"><span><?= $isCash ? 'Collect cash' : 'Already paid' ?></span><b class="<?= $isCash ? '' : 'paid' ?>">Rs <?= number_format($isCash ? $o['total'] : 0) ?></b></div>
      <div class="o-actions">
        <div class="o-btn-row <?= $custPhone ? 'three' : '' ?>">
          <?php if ($custPhone): ?>
            <a href="tel:<?= htmlspecialchars($custPhone) ?>" class="r-btn">Call</a>
            <a href="https://wa.me/<?= $waPhone ?>?text=<?= $waMsg ?>" target="_blank" rel="noopener" class="r-btn">WhatsApp</a>
          <?php endif; ?>
          <a href="<?= htmlspecialchars($mapsUrl) ?>" target="_blank" rel="noopener" class="r-btn">Map</a>
        </div>
        <form method="POST" class="deliver-form">
          <input type="hidden" name="action" value="mark_delivered">
          <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
          <button type="submit" class="r-btn btn-done">Delivered</button>
        </form>
        <button type="button" class="r-btn btn-rej" onclick="openReject('<?= htmlspecialchars($o['id'], ENT_QUOTES) ?>')">I have a problem</button>
      </div>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<!-- History tab -->
<div class="tab-pane" id="tab-history">
  <?php if (empty($history)): ?>
    <div class="empty-state"><p>No delivery history yet.</p></div>
  <?php else: ?>
    <?php foreach ($history as $h):
      $isDelivered = !empty($h['delivered_at']);
      $isRejected  = !empty($h['rejected_at']);
      $custName    = $h['customer_name'] ?: $h['guest_name'] ?: 'Customer';
    ?>
    <div class="hist-card">
      <div class="hist-icon <?= $isDelivered ? 'hist-done' : 'hist-rej' ?>"><?= $isDelivered ? '✓' : '✕' ?></div>
      <div style="flex:1;min-width:0">
        <div style="font-size:13px;font-weight:600">Order #<?= htmlspecialchars($h['order_id']) ?> · <?= htmlspecialchars($custName) ?></div>
        <div style="font-size:11.5px;color:var(--text3)">
          <?php if ($isDelivered): ?>
            Delivered <?= date('d M, g:i A', strtotime($h['delivered_at'])) ?>
          <?php elseif ($isRejected): ?>
            Rejected · <?= htmlspecialchars($h['reject_reason']) ?>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($isDelivered): ?>
        <div style="font:500 14px var(--mono);flex-shrink:0">Rs <?= number_format($h['earning']) ?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<!-- Reject modal -->
<div class="rej-modal-ov" id="rejModal">
  <div class="rej-modal">
    <div style="font-size:16px;font-weight:700;margin-bottom:4px">Reject Order</div>
    <div style="font-size:13px;color:var(--text3);margin-bottom:16px">Select a reason:</div>
    <div id="rejReasons">
      <?php foreach (['Too far away','Bike issue / breakdown','Personal emergency','Area unsafe','Too many orders','Other'] as $reason): ?>
        <div class="rej-option" onclick="selReason(this,'<?= addslashes($reason) ?>')"><?= $reason ?></div>
      <?php endforeach; ?>
    </div>
    <form method="POST" id="rejForm" style="margin-top:8px">
      <input type="hidden" name="action" value="reject_order">
      <input type="hidden" name="order_id" id="rejOrderId">
      <input type="hidden" name="reason" id="rejReason" value="">
      <div style="display:flex;gap:8px;margin-top:12px">
        <button type="button" onclick="closeReject()" style="flex:1;padding:12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;cursor:pointer;background:#fff">Cancel</button>
        <button type="submit" id="rejSubmit" disabled style="flex:1;padding:12px;background:#cc0000;color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:700;cursor:pointer;opacity:.5">Confirm Reject</button>
      </div>
    </form>
  </div>
</div>

<script>
// ── Tabs ──────────────────────────────────────────────────
function switchTab(name, el) {
  document.querySelectorAll('.tab').forEach(t=>t.classList.remove('active'));
  document.querySelectorAll('.tab-pane').forEach(p=>p.classList.remove('active'));
  el.classList.add('active');
  document.getElementById('tab-'+name).classList.add('active');
}

// ── Reject modal ──────────────────────────────────────────
let currentRejOrderId = null;
function openReject(orderId) {
  currentRejOrderId = orderId;
  document.getElementById('rejOrderId').value = orderId;
  document.getElementById('rejReason').value = '';
  document.getElementById('rejSubmit').disabled = true;
  document.getElementById('rejSubmit').style.opacity = '.5';
  document.querySelectorAll('.rej-option').forEach(o=>o.classList.remove('sel'));
  document.getElementById('rejModal').classList.add('open');
}
function closeReject() {
  document.getElementById('rejModal').classList.remove('open');
}
function selReason(el, reason) {
  document.querySelectorAll('.rej-option').forEach(o=>o.classList.remove('sel'));
  el.classList.add('sel');
  document.getElementById('rejReason').value = reason;
  document.getElementById('rejSubmit').disabled = false;
  document.getElementById('rejSubmit').style.opacity = '1';
}

// ── Alert dismiss ─────────────────────────────────────────
function dismissAlert() {
  document.getElementById('newOrderAlert').style.display = 'none';
  // Switch to deliveries tab
  document.querySelectorAll('.tab')[0].click();
  window.scrollTo({top:200, behavior:'smooth'});
}

// ── Sound alert + vibration ──────────────────────────────
let audioCtx = null;
function playAlert() {
  if (window.ffAlarm && ffAlarm(3)) return;   // the loud FoodFlow alarm (vibrates too)
  // Vibrate (works on Android Chrome)
  if ('vibrate' in navigator) navigator.vibrate([200, 100, 200, 100, 400]);
  try {
    audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
    [523, 659, 784, 1047].forEach((freq, i) => {
      const o = audioCtx.createOscillator();
      const g = audioCtx.createGain();
      o.connect(g); g.connect(audioCtx.destination);
      o.frequency.value = freq;
      o.type = 'sine';
      g.gain.setValueAtTime(0.3, audioCtx.currentTime + i*0.1);
      g.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + i*0.1 + 0.3);
      o.start(audioCtx.currentTime + i*0.1);
      o.stop(audioCtx.currentTime + i*0.1 + 0.3);
    });
  } catch(e) {}
}

// ── Live polling ──────────────────────────────────────────
let lastOrderCount = <?= count($activeOrders) ?>;
let lastOrderIds   = new Set([<?= implode(',', array_map(fn($o) => "'".$o['id']."'", $activeOrders)) ?>]);
let pollActive     = true;

function pollOrders() {
  if (!pollActive) return;
  fetch('poll.php', {cache:'no-store'})
    .then(r => r.json())
    .then(data => {
      if (data.error) return;
      const newIds = new Set(data.orders.map(o => o.id));
      // Check for new orders
      let hasNew = false;
      newIds.forEach(id => { if (!lastOrderIds.has(id)) hasNew = true; });
      if (hasNew && data.count > 0) {
        // Show alert + play sound
        document.getElementById('newOrderAlert').style.display = 'block';
        playAlert();
        // Update badge
        const badge = document.getElementById('activeCount');
        if (badge) badge.textContent = data.count;
        // Reload page to show new order cards
        setTimeout(() => window.location.reload(), 1500);
      }
      lastOrderIds = newIds;
      lastOrderCount = data.count;
    })
    .catch(() => {});
}

// Vibrate on load if active orders exist (phone was just unlocked)
if (lastOrderCount > 0 && 'vibrate' in navigator) {
  navigator.vibrate([100, 50, 100]);
}

// Poll every 5 seconds
setInterval(pollOrders, 5000);

// Stop polling when tab hidden (save battery)
document.addEventListener('visibilitychange', () => {
  pollActive = !document.hidden;
  if (!document.hidden) pollOrders(); // immediate check when tab becomes visible
});

// Unlock audio on first touch (iOS requirement)
document.addEventListener('touchstart', () => {
  if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
  if (audioCtx.state === 'suspended') audioCtx.resume();
}, {once: true});
</script>
<script>
document.querySelectorAll('.deliver-form').forEach(f => f.addEventListener('submit', async e => {
  e.preventDefault();
  if (!(await ffConfirm('Only once the customer has the food.', { title: 'Delivered?', ok: 'Yes, delivered' }))) return;
  const card = f.closest('.o-card');
  card.classList.add('stamped');
  setTimeout(() => card.classList.add('gone'), 520);
  setTimeout(() => f.submit(), 900);
}));
</script>
<script src="../js/logo-plate.js?v=<?= filemtime(__DIR__ . '/../js/logo-plate.js') ?>" defer></script>
</div>
</body>
</html>
