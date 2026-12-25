<?php
$activePage = 'orders';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/order_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/dine_helper.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }

// Handle status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['order_id'], $_POST['new_status'])) {
    $riderId = isset($_POST['rider_id']) && (int)$_POST['rider_id'] > 0 ? (int)$_POST['rider_id'] : null;
    $oid = (string)$_POST['order_id']; $to = (string)$_POST['new_status'];
    $vq = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $vq->execute([$oid]);
    $vrow = $vq->fetch();
    if ($vrow && $vrow['visit_id']) {
        // Table orders: rejecting cancels the round with a reason; they are finished only when the table's bill closes
        require_once '../config/deals_helper.php';
        require_once '../config/dine_helper.php';
        if ($to === 'rejected') {
            try { cancelRound($oid, 'Not accepted', !empty($_SESSION['admin_id']) ? 'owner' : 'cashier:' . (int)$_SESSION['cashier_id']); } catch (DineError $e) {}
        } elseif ($to === 'preparing') {
            acceptTableRound($oid);
        } elseif ($to !== 'delivered') {
            changeOrderStatus($oid, $to, $riderId);
        }
    } elseif ($vrow && $to === 'preparing' && isTableRequest($vrow)) {
        // A website dine-in request needs a table first (Save a table on the dashboard rail or the cashier's Tables panel)
        header('Location: orders.php?need_table=' . urlencode($oid)); exit;
    } else {
        changeOrderStatus($oid, $to, $riderId);
    }
    header('Location: orders.php');
    exit;
}

$st = settings();

// Cashiers only see their own branch
$branchWhere  = '';
$branchParams = [];
$cashierBranch = !empty($_SESSION['admin_id']) ? 0 : (int)($_SESSION['cashier_branch'] ?? 0);
if ($cashierBranch && ($st['multi_branch_enabled'] ?? '0') === '1') {
    $branchWhere  = 'WHERE branch_id = ?';
    $branchParams = [$cashierBranch];
}

// Detect columns
$cols       = db()->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
$hasPayment = in_array('payment_method', $cols);
$hasGuest   = in_array('guest_name',     $cols);
$hasSource  = in_array('order_source',   $cols);

$selectExtra = '';
if ($hasPayment) $selectExtra .= ', payment_method, payment_status';
if ($hasGuest)   $selectExtra .= ', guest_name, guest_phone';
$hasRedeem    = in_array('pts_redeemed',  $cols);
$hasOrderType = in_array('order_type',    $cols);
$hasTax       = in_array('tax_amount',    $cols);
$hasTip       = in_array('tip_amount',    $cols);
$hasScheduled = in_array('scheduled_for', $cols);
if ($hasRedeem)    $selectExtra .= ', pts_redeemed, redeemed_reward';
if ($hasSource)    $selectExtra .= ', order_source';
if ($hasOrderType) $selectExtra .= ', order_type';
if ($hasTax)       $selectExtra .= ', tax_amount';
if ($hasTip)       $selectExtra .= ', tip_amount';
if ($hasScheduled) $selectExtra .= ', scheduled_for';
if (in_array('car_number', $cols)) $selectExtra .= ', car_number, salesman_id';
if (in_array('visit_id', $cols)) $selectExtra .= ', visit_id, table_id, cancel_reason, cancelled_by';

$stmt = db()->prepare("SELECT id, customer_id, customer_name, customer_phone,
    customer_address, subtotal, discount, delivery_fee, total,
    status, pts_earned, promo_used, placed_at $selectExtra
    FROM orders $branchWhere ORDER BY placed_at DESC LIMIT 300");
$stmt->execute($branchParams);
$orders = $stmt->fetchAll();

// Load all their items in one query
$itemsByOrder = [];
if ($orders) {
    $pl = implode(',', array_fill(0, count($orders), '?'));
    $si = db()->prepare("SELECT * FROM order_items WHERE order_id IN ($pl)");
    $si->execute(array_column($orders, 'id'));
    foreach ($si->fetchAll() as $row) $itemsByOrder[$row['order_id']][] = $row;
}
foreach ($orders as &$o) {
    $o['items']          = $itemsByOrder[$o['id']] ?? [];
    $o['payment_method'] = $o['payment_method'] ?? 'cod';
}
unset($o);

$pending    = array_filter($orders, fn($o) => $o['status'] === 'pending');

// ── All orders: a date range (last 7 days by default), a type filter, 15 a page, newest first, Excel download ──
function orderTypeKey(array $o): string {
    $src = $o['order_source'] ?? '';
    $type = $o['order_type'] ?? 'delivery';
    if ($type === 'dine_in') return !empty($o['table_id']) || !empty($o['visit_id']) ? 'dine_in' : 'web_dine_in';
    if (in_array($src, ['walk_in', 'whatsapp', 'foodpanda', 'car'], true)) return $src;
    return $type === 'pickup' ? 'pickup' : 'delivery';
}
const ORDER_TYPES = ['delivery' => 'Delivery', 'pickup' => 'Pickup', 'dine_in' => 'Dine-in', 'web_dine_in' => 'Website dine-in',
                     'walk_in' => 'Walk-in', 'whatsapp' => 'WhatsApp', 'foodpanda' => 'Foodpanda', 'car' => 'Car'];
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : null;
$listTo    = $validDate($_GET['to'] ?? null) ?? date('Y-m-d');
$listFrom  = $validDate($_GET['from'] ?? null) ?? date('Y-m-d', strtotime($listTo . ' -6 days'));
if ($listFrom > $listTo) [$listFrom, $listTo] = [$listTo, $listFrom];
if (strtotime($listTo) - strtotime($listFrom) > 366 * 86400) $listFrom = date('Y-m-d', strtotime($listTo . ' -366 days'));   // at most a year at once
$listType  = isset(ORDER_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$lq = db()->prepare("SELECT id, customer_id, customer_name, customer_phone, customer_address, subtotal, discount, delivery_fee, total,
    status, pts_earned, promo_used, placed_at $selectExtra FROM orders WHERE placed_at BETWEEN ? AND ?"
    . ($branchWhere ? ' AND branch_id = ?' : '') . ' ORDER BY placed_at DESC, id DESC LIMIT 5000');
$lq->execute(array_merge(["$listFrom 00:00:00", "$listTo 23:59:59"], $branchParams));
$listOrders = array_values(array_filter($lq->fetchAll(), fn($o) => $listType === '' || orderTypeKey($o) === $listType));
if ($listOrders) {
    $missing = array_values(array_diff(array_column($listOrders, 'id'), array_keys($itemsByOrder)));
    foreach (array_chunk($missing, 500) as $chunk) {
        $si = db()->prepare('SELECT * FROM order_items WHERE order_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $si->execute($chunk);
        foreach ($si->fetchAll() as $row) $itemsByOrder[$row['order_id']][] = $row;
    }
    foreach ($listOrders as &$o) { $o['items'] = $itemsByOrder[$o['id']] ?? []; $o['payment_method'] = $o['payment_method'] ?? 'cod'; }
    unset($o);
}
if (($_GET['export'] ?? '') === 'excel') {
    // A CSV file Excel opens directly (UTF-8 with BOM so Urdu names and "Rs" show correctly)
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="orders-' . $listFrom . '-to-' . $listTo . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Order ID', 'Date', 'Time', 'Type', 'Table / car', 'Customer', 'Phone', 'Address', 'Items', 'Subtotal', 'Discount', 'Tax', 'Delivery fee', 'Tip', 'Total', 'Payment', 'Status']);
    foreach ($listOrders as $o) {
        $ts = strtotime($o['placed_at']);
        fputcsv($out, [$o['id'], date('Y-m-d', $ts), date('H:i', $ts), ORDER_TYPES[orderTypeKey($o)],
            orderTableLabel($o) ?: (($o['order_source'] ?? '') === 'car' ? orderCarLabel($o) : ''),
            $o['customer_name'] ?? '', $o['customer_phone'] ?? '', $o['customer_address'] ?? '',
            implode(', ', array_map(fn($i) => $i['item_name'] . ' x' . $i['qty'], $o['items'])),
            (float)$o['subtotal'], (float)$o['discount'], (float)($o['tax_amount'] ?? 0), (float)$o['delivery_fee'], (float)($o['tip_amount'] ?? 0),
            (float)$o['total'], $o['payment_method'] ?? '', $o['status']]);
    }
    fclose($out);
    exit;
}

// Build rider name map for order cards
$riderMap = [];
try {
    // A cashier gets their own branch's riders, plus any rider already on one of the orders they can see
    $onOrders = array_values(array_unique(array_filter(array_map('intval', array_column(array_merge($orders, $listOrders ?? []), 'rider_id')))));
    $allRiders = db()->query("SELECT id, name, phone, vehicle_type FROM riders WHERE (active=1" . atBranchSql($cashierBranch) . ')'
        . ($onOrders ? ' OR id IN (' . implode(',', $onOrders) . ')' : ''))->fetchAll();
    foreach ($allRiders as $rd) $riderMap[$rd['id']] = $rd;
} catch (Exception $e) {}

// Load available riders for assignment dropdown
$availableRiders = [];
$riderEnabled    = ($st['rider_management_enabled'] ?? '0') === '1';
if ($riderEnabled) {
    try {
        $rStmt = db()->prepare("SELECT r.id, r.name, r.phone, r.vehicle_type, r.status, b.name AS branch_name
            FROM riders r LEFT JOIN branches b ON b.id=r.branch_id
            WHERE r.active=1" . atBranchSql($cashierBranch, 'r.branch_id') . " ORDER BY r.status='available' DESC, r.name");   // a cashier only sends their own branch's riders
        $rStmt->execute();
        $availableRiders = $rStmt->fetchAll();
    } catch (Exception $e) {}
}
$preOrders  = array_filter($orders, fn($o) => $o['status'] === 'pre_order');
$totalRev   = array_sum(array_map(fn($o) => $o['status'] === 'delivered' ? (float)$o['total'] : 0, $orders));
$preparing  = count(array_filter($orders, fn($o) => $o['status'] === 'preparing'));
$hasScheduled = in_array('scheduled_for', $cols);
$delivered = count(array_filter($orders, fn($o) => $o['status'] === 'delivered'));

require '_layout.php';
if (!empty($_GET['need_table'])): ?>
  <div class="alert alert-err" role="alert" style="margin-bottom:14px">Order <?= htmlspecialchars((string)$_GET['need_table']) ?> is a table request from the website. Save a table for it first (dashboard order rail, or the cashier's Tables panel), call the customer, then accept it.</div>
<?php endif;

function sBadge(string $s): string {
    $map    = ['pending'=>'badge-wait','preparing'=>'badge-prep','on_the_way'=>'badge-way','delivered'=>'badge-done','rejected'=>'badge-rej'];
    $labels = ['pending'=>'Pending','preparing'=>'Preparing','on_the_way'=>'On the Way','delivered'=>'Delivered','rejected'=>'✕ Rejected'];
    return '<span class="badge '.($map[$s]??'badge-wait').'">'.($labels[$s]??$s).'</span>';
}
function payBadge(string $m): string {
    $map = ['cod'=>['','COD'],'bank_transfer'=>['','Bank'],'jazzcash'=>['','JazzCash'],'stripe'=>['','Card']];
    [$icon,$label] = $map[$m] ?? ['','COD'];
    return "<span style='font-size:11.5px'>$icon $label</span>";
}
?>

<style>
.new-order-banner{display:none;position:fixed;top:64px;left:0;right:0;z-index:999;background:var(--primary);color:#fff;padding:12px 20px;font-size:14px;font-weight:700;text-align:center;cursor:pointer;animation:slidein .4s ease;box-shadow:0 4px 20px rgba(232,69,10,.4)}
@keyframes slidein{from{transform:translateY(-100%)}to{transform:translateY(0)}}
.pulse-dot{width:10px;height:10px;background:#fff;border-radius:50%;display:inline-block;margin-right:7px;animation:pulse 1s infinite}
@keyframes pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.5;transform:scale(1.4)}}
.notif-bar{background:var(--gl);border:1.5px solid var(--tk-rule);border-radius:10px;padding:12px 16px;margin-bottom:14px;display:flex;align-items:center;justify-content:space-between;font-size:13px}
</style>

<!-- New order banner (shown by JS when new order detected) -->
<div class="new-order-banner" id="newOrderBanner" onclick="refreshPage()">
  <span class="pulse-dot"></span> New order received! Click to refresh
</div>

<div style="margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
  <div>
    <h2 class="pg-h">Order Management</h2>
    <p style="font-size:13px;color:var(--text2);margin-top:3px">Accept or reject incoming orders in real-time</p>
  </div>
  <div style="display:flex;align-items:center;gap:10px">
    <div id="liveStatus" style="display:flex;align-items:center;gap:6px;font-size:12px;color:var(--green);font-weight:600;background:var(--greenl);border:1px solid var(--border);padding:6px 12px;border-radius:20px">
      <span id="liveDot" style="width:8px;height:8px;background:var(--green);border-radius:50%;display:inline-block"></span>
      <span id="liveLabel">Live · checking...</span>
    </div>
    <button onclick="refreshPage()" style="background:var(--bg3);border:1px solid var(--border);padding:7px 14px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;color:var(--text2)">Refresh</button>
  </div>
</div>

<!-- Stats -->
<div class="adm-stats-row" style="margin-bottom:18px">
  <div class="adm-stat-tile" style="--adm-tile-accent:var(--gold)">
    <div class="adm-stat-label">Pending</div>
    <div class="adm-stat-value" style="color:var(--gold)" id="statPending"><?= count($pending) ?></div>
  </div>
  <div class="adm-stat-tile" style="--adm-tile-accent:var(--blue)">
    <div class="adm-stat-label">Preparing</div>
    <div class="adm-stat-value" style="color:var(--blue)"><?= $preparing ?></div>
  </div>
  <div class="adm-stat-tile" style="--adm-tile-accent:var(--green)">
    <div class="adm-stat-label">Delivered</div>
    <div class="adm-stat-value" style="color:var(--green)"><?= $delivered ?></div>
  </div>
  <div class="adm-stat-tile">
    <div class="adm-stat-label">Revenue</div>
    <div class="adm-stat-value"><small>Rs</small> <?= number_format($totalRev) ?></div>
  </div>
</div>

<!-- One list at a time: waiting, pre-orders, or all orders -->
<div class="ord-tabs" role="tablist" aria-label="Order lists">
  <button type="button" class="settings-tab" role="tab" data-pane="pending">Waiting (<?= count($pending) ?>)</button>
  <?php if (!empty($preOrders)): ?><button type="button" class="settings-tab" role="tab" data-pane="pre">Pre-orders (<?= count($preOrders) ?>)</button><?php endif; ?>
  <button type="button" class="settings-tab" role="tab" data-pane="all">All orders</button>
</div>

<div class="ord-pane" id="pane-pending" role="tabpanel">
<!-- Pending orders -->
<?php if (!empty($pending)): ?>
  <div style="background:var(--gl);border:1.5px solid var(--tk-rule);border-radius:10px;padding:16px 18px;margin-bottom:18px" id="pendingSection" data-pager="10" data-pager-fit data-pager-item=":scope > div[onclick]" data-pager-label="Pending order pages">
    <div style="font-size:13.5px;font-weight:700;color:var(--gold);margin-bottom:12px">
      Pending Orders — Require Action (<?= count($pending) ?>)
    </div>
    <?php foreach ($pending as $o):
      $custName = htmlspecialchars($o['customer_name'] ?? ($o['guest_name'] ?? 'Guest'));
      $phone    = htmlspecialchars($o['customer_phone'] ?? ($o['guest_phone'] ?? '—'));
    ?>
      <div style="background:#fff;border:1px solid var(--tk-rule);border-radius:9px;padding:14px 16px;margin-bottom:10px;cursor:pointer" onclick="openOrderModal('<?= htmlspecialchars($o['id']) ?>')">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:10px">
          <div style="flex:1;min-width:200px">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:5px">
              <span style="font-weight:700;font-size:15px"><?= $o['id'] ?></span>
              <?= payBadge($o['payment_method']) ?>
              <span style="font-size:11px;color:var(--blue);font-weight:600">Click for details</span>
            </div>
            <div style="font-size:13px;font-weight:600;margin-bottom:2px"><?= $custName ?> · <?= $phone ?></div>
            <div style="font-size:12px;color:var(--text2);margin-bottom:3px"><?= htmlspecialchars($o['customer_address'] ?? '—') ?></div>
            <?php if (!empty($o['rider_id']) && isset($riderMap[(int)$o['rider_id']])): $rd=$riderMap[(int)$o['rider_id']]; ?>
            <div style="font-size:11px;color:var(--primary);font-weight:600;margin-top:2px"><?= htmlspecialchars($rd['name']) ?> · <?= htmlspecialchars($rd['phone']) ?></div>
            <?php endif; ?>
            <?php if (!empty($o['rider_rejected_reason'])): ?>
            <div style="font-size:11px;color:var(--st-bad);font-weight:600;margin-top:2px">Rejected: <?= htmlspecialchars($o['rider_rejected_reason']) ?></div>
            <?php endif; ?>
            <?php foreach ($o['items'] as $it):
              $vars = !empty($it['variants_json']) ? json_decode($it['variants_json'], true) : [];
            ?>
              <div style="font-size:12px;color:var(--text3);margin-top:2px">
                <?= ($it['emoji']??'🍽') ?> <?= htmlspecialchars($it['item_name']) ?> ×<?= $it['qty'] ?>
                <?php if (!empty($vars)): ?>
                  <span style="color:var(--primary);font-weight:500">
                    (<?= implode(', ', array_map(fn($v) => htmlspecialchars($v['name']) . (($v['price_add']??0) > 0 ? ' +Rs '.$v['price_add'] : ''), $vars)) ?>)
                  </span>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
            <div style="font-size:11.5px;color:var(--text3);margin-top:3px">
              <?= date('M j, g:i A', strtotime($o['placed_at'])) ?>
              · <b style="color:var(--primary)">Rs <?= number_format($o['total']) ?></b>
            </div>
          </div>
          <div style="display:flex;gap:8px;align-items:center;flex-shrink:0;flex-wrap:wrap" onclick="event.stopPropagation()">
            <form method="POST">
              <input type="hidden" name="order_id"   value="<?= htmlspecialchars($o['id']) ?>">
              <input type="hidden" name="new_status" value="preparing">
              <button type="submit" class="acc-btn" style="padding:10px 22px;font-size:13px">Accept</button>
            </form>
            <form method="POST">
              <input type="hidden" name="order_id"   value="<?= htmlspecialchars($o['id']) ?>">
              <input type="hidden" name="new_status" value="rejected">
              <button type="submit" class="rej-btn" style="padding:10px 22px;font-size:13px">✕ Reject</button>
            </form>
            <a href="print_order.php?id=<?= urlencode($o['id']) ?>&type=receipt" target="_blank"
               style="padding:9px 14px;font-size:12px;font-weight:600;background:var(--bg3);border:1px solid var(--border);border-radius:7px;color:var(--text2);text-decoration:none;white-space:nowrap">
              Receipt
            </a>
            <a href="print_order.php?id=<?= urlencode($o['id']) ?>&type=kitchen" target="_blank"
               style="padding:9px 14px;font-size:12px;font-weight:600;background:var(--st-warn-soft);border:1px solid var(--tk-rule);border-radius:7px;color:var(--gold);text-decoration:none;white-space:nowrap">
              Kitchen
            </a>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php else: ?>
  <div style="background:var(--greenl);border:1px solid var(--border);border-radius:8px;padding:12px 16px;margin-bottom:16px;font-size:13px;color:var(--green);font-weight:500">
    No pending orders right now — page checks automatically every 15 seconds
  </div>
<?php endif; ?>
</div>

<!-- Pre-Orders section -->
<?php if (!empty($preOrders)): ?>
<div class="ord-pane" id="pane-pre" role="tabpanel">
<div style="background:linear-gradient(135deg,#1a1a2e,#16213e);border-radius:10px;padding:14px 18px;margin-bottom:16px;color:#fff">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
    <div style="display:flex;align-items:center;gap:8px">
      <span style="font-size:18px"></span>
      <div>
        <div style="font-size:14px;font-weight:700">Pre-Orders <span style="background:var(--primary);color:#fff;font-size:11px;padding:2px 8px;border-radius:10px;margin-left:4px"><?= count($preOrders) ?></span></div>
        <div style="font-size:11.5px;color:rgba(255,255,255,.7)">Scheduled orders placed while store was closed</div>
      </div>
    </div>
  </div>
  <div style="display:flex;flex-direction:column;gap:8px" data-pager="10" data-pager-fit data-pager-label="Pre-order pages">
    <?php
    $sortedPre = array_values($preOrders);
    usort($sortedPre, fn($a,$b) => strtotime($a['scheduled_for']??'9999') <=> strtotime($b['scheduled_for']??'9999'));
    foreach ($sortedPre as $po):
      $schTime = !empty($po['scheduled_for']) ? date('D d M, g:i A', strtotime($po['scheduled_for'])) : 'Not set';
    ?>
    <div style="background:rgba(255,255,255,.08);border-radius:8px;padding:12px 14px;display:flex;align-items:center;gap:12px;flex-wrap:wrap">
      <div style="flex:1;min-width:200px">
        <div style="font-size:13px;font-weight:600"><?= htmlspecialchars($po['customer_name'] ?? $po['guest_name'] ?? 'Guest') ?></div>
        <div style="font-size:11.5px;color:rgba(255,255,255,.65);margin-top:2px"><?= htmlspecialchars($po['customer_address'] ?? '—') ?></div>
        <div style="font-size:11.5px;color:rgba(255,255,255,.65)"><?= htmlspecialchars($po['customer_phone'] ?? $po['guest_phone'] ?? '—') ?></div>
      </div>
      <div style="text-align:center;flex-shrink:0">
        <div style="font-size:11px;color:rgba(255,255,255,.5);text-transform:uppercase;letter-spacing:.05em">Scheduled For</div>
        <div style="font-size:13px;font-weight:700;color:#FFD700;margin-top:2px"><?= $schTime ?></div>
      </div>
      <div style="text-align:center;flex-shrink:0">
        <div style="font-size:11px;color:rgba(255,255,255,.5);text-transform:uppercase;letter-spacing:.05em">Total</div>
        <div style="font-size:14px;font-weight:700;margin-top:2px">Rs <?= number_format($po['total']) ?></div>
      </div>
      <div style="display:flex;gap:6px;flex-shrink:0">
        <button onclick="confirmPreOrderAdmin('<?= $po['id'] ?>')"
          style="padding:8px 14px;background:#25a244;color:#fff;border:none;border-radius:7px;font-size:12px;font-weight:700;cursor:pointer">
          Confirm
        </button>
        <button onclick="openOrderModal('<?= htmlspecialchars($po['id']) ?>')"
          style="padding:8px 12px;background:rgba(255,255,255,.15);color:#fff;border:none;border-radius:7px;font-size:12px;cursor:pointer">
          View
        </button>
        <button onclick="rejectPreOrder('<?= $po['id'] ?>')"
          style="padding:8px 12px;background:rgba(255,0,0,.3);color:#fff;border:none;border-radius:7px;font-size:12px;cursor:pointer">
          ✕
        </button>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
</div>
<?php endif; ?>

<!-- All orders table -->
<div class="ord-pane" id="pane-all" role="tabpanel">
<form class="ord-filter" method="get" aria-label="Filter orders">
  <input type="hidden" name="pane" value="all">
  <label>From <input class="fi" type="date" name="from" value="<?= $listFrom ?>" max="<?= date('Y-m-d') ?>"></label>
  <label>To <input class="fi" type="date" name="to" value="<?= $listTo ?>" max="<?= date('Y-m-d') ?>"></label>
  <label>Type <select class="fi" name="type"><option value="">All types</option><?php foreach (ORDER_TYPES as $k => $label): ?><option value="<?= $k ?>" <?= $listType === $k ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
  <button class="btn-g" type="submit">Show</button>
  <a class="btn-g" href="orders.php?pane=all">Last 7 days</a>
  <a class="btn-p" href="orders.php?export=excel&amp;from=<?= $listFrom ?>&amp;to=<?= $listTo ?>&amp;type=<?= $listType ?>">Download Excel</a>
  <span class="ord-count"><?= count($listOrders) ?> order<?= count($listOrders) === 1 ? '' : 's' ?> · Rs <?= number_format(array_sum(array_map(fn($o) => $o['status'] === 'rejected' ? 0 : (float)$o['total'], $listOrders))) ?></span>
</form>
<div class="ord-tablewrap">
<table class="ot">
  <thead>
    <tr><th>Order ID</th><th>Type</th><th>Customer</th><th>Address</th><th>Items</th><th>Total</th><th>Payment</th><th>Status</th><th>Placed</th><th>Action</th></tr>
  </thead>
  <tbody data-pager="15" data-pager-fresh data-pager-label="Order pages">
    <?php if (!$listOrders): ?><tr><td colspan="10" style="text-align:center;padding:28px;color:var(--text2)">No orders between these dates.</td></tr><?php endif; ?>
    <?php foreach ($listOrders as $o):
      $custName = htmlspecialchars($o['customer_name'] ?? ($o['guest_name'] ?? 'Guest'));
      $phone    = htmlspecialchars($o['customer_phone'] ?? ($o['guest_phone'] ?? '—'));
      $itemsStr = !empty($o['items']) ? implode(', ', array_map(fn($i) => $i['item_name'].' ×'.$i['qty'], $o['items'])) : '—';
    ?>
      <tr style="cursor:pointer" onclick="openOrderModal('<?= htmlspecialchars($o['id']) ?>')">
        <td style="font-family:monospace;font-size:11.5px;color:var(--blue);font-weight:600">
          <?= $o['id'] ?> 
          <?php if (!empty($o['cancel_reason'])): ?>
            <div style="margin-top:3px;font-size:10.5px;color:var(--st-bad);font-family:sans-serif">Cancelled: <?= htmlspecialchars($o['cancel_reason']) ?><?= !empty($o['cancelled_by']) ? ' (' . htmlspecialchars($o['cancelled_by']) . ')' : '' ?></div>
          <?php endif; ?>
        </td>
        <td><?php $tk = orderTypeKey($o); ?><span class="otype otype-<?= $tk ?>"><?= ORDER_TYPES[$tk] ?></span>
          <?php if ($tl = orderTableLabel($o)): ?><small class="otype-sub"><?= htmlspecialchars(preg_replace('/^DINE IN · /', '', $tl)) ?></small>
          <?php elseif ($tk === 'car'): ?><small class="otype-sub"><?= htmlspecialchars(orderCarLabel($o)) ?></small>
          <?php elseif ($tk === 'web_dine_in'): ?><small class="otype-sub">Needs a table</small><?php endif; ?></td>
        <td><div style="font-weight:500;font-size:13px"><?= $custName ?></div><div style="font-size:11px;color:var(--text3)"><?= $phone ?></div></td>
        <td style="font-size:11.5px;color:var(--text2);max-width:130px"><?= htmlspecialchars($o['customer_address'] ?? '—') ?></td>
        <td style="max-width:180px;font-size:12px;color:var(--text2)"><?= htmlspecialchars($itemsStr) ?></td>
        <td style="font-weight:700;color:var(--primary)">Rs <?= number_format($o['total']) ?></td>
        <td><?= payBadge($o['payment_method']) ?></td>
        <td><?= sBadge($o['status']) ?></td>
        <td style="font-size:11.5px;color:var(--text3);white-space:nowrap"><?= date('M j, g:i A', strtotime($o['placed_at'])) ?></td>
        <td onclick="event.stopPropagation()" style="white-space:nowrap">
          <div style="display:flex;flex-direction:column;gap:4px">
            <?php $atCounter = ($o['order_source'] ?? '') === 'walk_in' || ($o['order_type'] ?? 'delivery') !== 'delivery'; ?>
            <?php if ($o['status'] === 'preparing' && $atCounter): ?>
              <form method="POST"><input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>"><input type="hidden" name="new_status" value="delivered"><button type="submit" class="acc-btn" style="font-size:11px;white-space:nowrap;width:100%">Collected</button></form>
            <?php elseif ($o['status'] === 'preparing'): ?>
              <?php if ($riderEnabled && !empty($availableRiders)): ?>
              <form method="POST" style="display:flex;flex-direction:column;gap:4px">
                <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
                <input type="hidden" name="new_status" value="on_the_way">
                <select name="rider_id" style="font-size:11px;padding:4px 6px;border:1px solid var(--border);border-radius:6px;width:100%">
                  <option value="">— Assign Rider —</option>
                  <?php foreach ($availableRiders as $rd): ?>
                    <option value="<?= $rd['id'] ?>" <?= $rd['status']==='on_delivery'?'style="color:#e87020"':'' ?>>
                      <?= htmlspecialchars($rd['name']) ?> <?= $rd['status']==='on_delivery'?'(busy)':'' ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="acc-btn" style="font-size:11px;white-space:nowrap;width:100%">Dispatch</button>
              </form>
              <?php else: ?>
              <form method="POST"><input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>"><input type="hidden" name="new_status" value="on_the_way"><button type="submit" class="acc-btn" style="font-size:11px;white-space:nowrap;width:100%">Dispatch</button></form>
              <?php endif; ?>
            <?php elseif ($o['status'] === 'on_the_way'): ?>
              <form method="POST"><input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>"><input type="hidden" name="new_status" value="delivered"><button type="submit" class="acc-btn" style="font-size:11px;white-space:nowrap;width:100%"><?= $atCounter ? 'Collected' : 'Delivered' ?></button></form>
            <?php endif; ?>
            <div style="display:flex;gap:4px;margin-top:2px">
              <a href="print_order.php?id=<?= urlencode($o['id']) ?>&type=receipt" target="_blank"
                 style="flex:1;padding:5px 6px;font-size:10.5px;font-weight:600;background:var(--bg3);border:1px solid var(--border);border-radius:5px;color:var(--text2);text-decoration:none;text-align:center">Receipt</a>
              <a href="print_order.php?id=<?= urlencode($o['id']) ?>&type=kitchen" target="_blank"
                 style="flex:1;padding:5px 6px;font-size:10.5px;font-weight:600;background:var(--st-warn-soft);border:1px solid var(--tk-rule);border-radius:5px;color:var(--gold);text-decoration:none;text-align:center">Kitchen</a>
            </div>
          </div>
        </td>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
</div>
</div>
<script>
(function () {
  const tabs = document.querySelectorAll('.ord-tabs [data-pane]');
  let pick = <?= json_encode($pending ? 'pending' : 'all') ?>;
  try { const saved = sessionStorage.getItem('orders-pane'); if (saved && document.getElementById('pane-' + saved)) pick = saved; } catch (e) {}
  const asked = new URLSearchParams(location.search).get('pane');   // the date/type filter keeps the All orders list open
  if (asked && document.getElementById('pane-' + asked)) pick = asked;
  function show(name) {
    tabs.forEach(t => { const on = t.dataset.pane === name; t.classList.toggle('active', on); t.setAttribute('aria-selected', on); });
    document.querySelectorAll('.ord-pane').forEach(p => { p.hidden = p.id !== 'pane-' + name; });
    try { sessionStorage.setItem('orders-pane', name); } catch (e) {}
  }
  tabs.forEach(t => t.addEventListener('click', () => show(t.dataset.pane)));
  show(pick);
})();
</script>

<!-- ══ ORDER DETAILS MODAL ═════════════════════════════════ -->
<div class="modal-ov" id="orderDetailsMod">
  <div class="modal" style="text-align:left;max-width:480px;max-height:85vh;overflow-y:auto">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
      <h3 style="font-size:17px;font-weight:700" id="odTitle">Order Details</h3>
      <div style="display:flex;align-items:center;gap:6px">
        <a id="odPrintReceipt" href="#" target="_blank"
           style="padding:6px 12px;font-size:11.5px;font-weight:600;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--text2);text-decoration:none">Receipt</a>
        <a id="odPrintKitchen" href="#" target="_blank"
           style="padding:6px 12px;font-size:11.5px;font-weight:600;background:var(--st-warn-soft);border:1px solid var(--tk-rule);border-radius:6px;color:var(--gold);text-decoration:none">Kitchen</a>
        <button onclick="closeOrderModal()" style="background:var(--bg3);border:none;border-radius:7px;width:30px;height:30px;font-size:15px;cursor:pointer">✕</button>
      </div>
    </div>
    <div id="odBody" style="text-align:left"></div>
  </div>
</div>

<script>
// ── Order data for modal (embedded from PHP) ──────────────
const ORDERS_DATA = <?= json_encode(array_map(function($o) {
    return [
        'id'       => $o['id'],
        'customer' => $o['customer_name'] ?? ($o['guest_name'] ?? 'Guest'),
        'phone'    => $o['customer_phone'] ?? ($o['guest_phone'] ?? '—'),
        'address'  => $o['customer_address'] ?? '—',
        'status'   => $o['status'],
        'payment'  => $o['payment_method'],
        'subtotal' => $o['subtotal'],
        'discount' => $o['discount'],
        'delivery' => $o['delivery_fee'],
        'total'    => $o['total'],
        'placed'   => date('M j, Y g:i A', strtotime($o['placed_at'])),
        'pts'      => $o['pts_earned'],
        'pts_redeemed' => $o['pts_redeemed'] ?? 0,
        'redeemed_reward' => $o['redeemed_reward'] ?? null,
        'promo'    => $o['promo_used'],
        'source'   => $o['order_source'] ?? 'online',
        'car'      => orderCarLabel($o) ?: orderTableLabel($o),
        'items'    => array_map(function($it) {
            return [
                'name'  => $it['item_name'],
                'emoji' => $it['emoji'] ?? '🍽',
                'qty'   => $it['qty'],
                'price' => $it['price'],
                'variants' => !empty($it['variants_json']) ? json_decode($it['variants_json'], true) : [],
            ];
        }, $o['items']),
    ];
}, $orders)) ?>;
</script>

<script src="../js/app.js"></script>
<script>
// ── Order details modal ───────────────────────────────────
// Names, phones and addresses come from customers, so they go through esc() (js/app.js) before being shown as HTML
function openOrderModal(orderId) {
  const order = ORDERS_DATA.find(o => o.id === orderId);
  if (!order) return;

  document.getElementById('odTitle').textContent = order.id + ' — Order Details';

  // Wire up print buttons
  const base = 'print_order.php?id=' + encodeURIComponent(order.id);
  document.getElementById('odPrintReceipt').href = base + '&type=receipt';
  document.getElementById('odPrintKitchen').href = base + '&type=kitchen';

  const statusLabels = {
    pending:'Pending', preparing:'Preparing', on_the_way:'On the Way',
    delivered:'Delivered', rejected:'✕ Rejected'
  };
  const payLabels = { cod:'Cash on Delivery', bank_transfer:'Bank Transfer', jazzcash:'JazzCash', stripe:'Card / Stripe' };
  const srcLabels = { online:'Online', walk_in:'Walk-in', whatsapp:'WhatsApp', foodpanda:'FoodPanda', car:'Car' };
  const srcColors = { online:'background:var(--bluel);color:var(--blue)', walk_in:'background:var(--greenl);color:var(--green)', whatsapp:'background:#e7ffe7;color:#25a244', foodpanda:'background:#fff0f5;color:#d9006b' };

  let itemsHtml = '';
  order.items.forEach(it => {
    let varsHtml = '';
    if (it.variants && it.variants.length) {
      varsHtml = '<div style="margin-top:4px;padding-left:8px;border-left:2px solid var(--pl)">';
      it.variants.forEach(v => {
        const priceTag = (v.price_add && v.price_add > 0) ? ` <span style="color:var(--primary);font-weight:700">+Rs ${Number(v.price_add)}</span>` : ' <span style="color:var(--text3)">Free</span>';
        varsHtml += `<div style="font-size:12px;color:var(--text2);padding:2px 0">• ${esc(v.name)}${priceTag}</div>`;
      });
      varsHtml += '</div>';
    }
    itemsHtml += `
      <div style="border:1px solid var(--border);border-radius:8px;padding:10px 12px;margin-bottom:8px">
        <div style="display:flex;justify-content:space-between;align-items:center">
          <div style="font-weight:600;font-size:13.5px">${esc(it.emoji)} ${esc(it.name)} <span style="color:var(--text3);font-weight:500">×${Number(it.qty)}</span></div>
          <div style="font-weight:700;color:var(--primary)">Rs ${Number(it.price * it.qty).toLocaleString()}</div>
        </div>
        ${varsHtml}
      </div>`;
  });

  document.getElementById('odBody').innerHTML = `
    <div style="display:flex;gap:8px;margin-bottom:12px">
      <span class="badge ${{'pending':'badge-wait','preparing':'badge-prep','on_the_way':'badge-way','delivered':'badge-done','rejected':'badge-rej'}[order.status]}">${statusLabels[order.status]}</span>
      <span class="badge" style="background:var(--bg3);color:var(--text2)">${esc(payLabels[order.payment] || order.payment)}</span>
      <span class="badge" style="${srcColors[order.source]||'background:var(--bg3);color:var(--text2)'}">${esc(order.car || srcLabels[order.source]||order.source||'Online')}</span>
    </div>

    <div style="background:var(--bg3);border-radius:8px;padding:12px;margin-bottom:12px">
      <div style="font-weight:700;font-size:13.5px;margin-bottom:4px">${esc(order.customer)}</div>
      <div style="font-size:12.5px;color:var(--text2)">${esc(order.phone)}</div>
      <div style="font-size:12.5px;color:var(--text2)">${esc(order.address)}</div>
      <div style="font-size:11.5px;color:var(--text3);margin-top:4px">${order.placed}</div>
    </div>

    <div style="font-size:13px;font-weight:700;margin-bottom:8px">Items Ordered</div>
    ${itemsHtml}

    <div style="border-top:1px solid var(--border);padding-top:10px;margin-top:10px">
      <div style="display:flex;justify-content:space-between;font-size:13px;color:var(--text2);margin-bottom:4px"><span>Subtotal</span><span>Rs ${Number(order.subtotal).toLocaleString()}</span></div>
      ${order.discount > 0 ? `<div style="display:flex;justify-content:space-between;font-size:13px;color:var(--green);margin-bottom:4px"><span>Discount ${order.promo ? '('+esc(order.promo)+')' : ''}</span><span>-Rs ${Number(order.discount).toLocaleString()}</span></div>` : ''}
      <div style="display:flex;justify-content:space-between;font-size:13px;color:var(--text2);margin-bottom:4px"><span>Delivery Fee</span><span>Rs ${Number(order.delivery).toLocaleString()}</span></div>
      <div style="display:flex;justify-content:space-between;font-size:15px;font-weight:700;border-top:1px solid var(--border);padding-top:6px;margin-top:4px"><span>Total</span><span style="color:var(--primary)">Rs ${Number(order.total).toLocaleString()}</span></div>
      ${order.pts > 0 ? `<div style="margin-top:8px;padding:8px 10px;background:var(--gl);border-radius:6px;font-size:12px;color:var(--gold);font-weight:600">+${order.pts} loyalty points earned</div>` : ''}
      ${order.pts_redeemed > 0 ? `<div style="margin-top:8px;padding:8px 10px;background:var(--pl);border-radius:6px;font-size:12px;color:var(--primary);font-weight:600">Redeemed ${order.pts_redeemed} pts${order.redeemed_reward ? ' for: ' + esc(order.redeemed_reward) : ' as discount'}</div>` : ''}
    </div>
  `;

  document.getElementById('orderDetailsMod').classList.add('open');
}


function copyForRider(orderId) {
  const order = ORDERS_DATA.find(o => o.id === orderId);
  if (!order) return;
  const payLabels = {cod:'Cash on Delivery',bank_transfer:'Bank Transfer',jazzcash:'JazzCash',stripe:'Card'};
  // Build rider map from PHP
  const RIDER_MAP = <?= json_encode($riderMap) ?>;
  const rider = order.rider_id ? RIDER_MAP[order.rider_id] : null;
  const riderLine = rider ? `\nRider: ${rider.name} · ${rider.phone}` : '';
  const text = [
    `Order ${order.id}`,
    `${order.customer}`,
    `${order.phone}`,
    `${order.address}`,
    `Rs ${Number(order.total).toLocaleString()} (${payLabels[order.payment]||order.payment})`,
    `${order.placed}`,
  ].join('\n') + riderLine;
  navigator.clipboard.writeText(text).then(()=>{
    showToast('Copied! Paste into WhatsApp for rider.');
  }).catch(()=>{
    const ta=document.createElement('textarea');
    ta.value=text; ta.style.position='fixed'; ta.style.opacity='0';
    document.body.appendChild(ta); ta.select();
    document.execCommand('copy'); document.body.removeChild(ta);
    showToast('Copied! Paste into WhatsApp for rider.');
  });
}
function closeOrderModal() {
  document.getElementById('orderDetailsMod').classList.remove('open');
}
document.getElementById('orderDetailsMod').addEventListener('click', function(e){
  if (e.target === this) closeOrderModal();
});

// ── Current pending order IDs on page load ─────────────────
let knownIds = new Set(<?= json_encode(array_values(array_map(fn($o) => $o['id'], iterator_to_array((function() use ($pending) { foreach($pending as $o) yield $o; })())))) ?>);
let pollInterval = null;
let missedCount  = 0;

// ── Request browser notification permission ───────────────
if ('Notification' in window && Notification.permission === 'default') {
  Notification.requestPermission();
}

// ── Notification sound (beep via Web Audio API) ───────────
function playAlert() {
  if (window.ffAlarm && ffAlarm(3)) return;   // the loud FoodFlow alarm
  try {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    [0, 150, 300].forEach(delay => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.connect(gain); gain.connect(ctx.destination);
      osc.frequency.value = 880;
      osc.type = 'sine';
      gain.gain.setValueAtTime(0.4, ctx.currentTime + delay/1000);
      gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + delay/1000 + 0.3);
      osc.start(ctx.currentTime + delay/1000);
      osc.stop(ctx.currentTime + delay/1000 + 0.3);
    });
  } catch(e) {}
}

// ── Browser push notification ────────────────────────────
function pushNotif(title, body) {
  if ('Notification' in window && Notification.permission === 'granted') {
    new Notification(title, { body, tag: 'new-order' });
  }
}

// ── Update live indicator ────────────────────────────────
function setLiveStatus(ok) {
  const dot   = document.getElementById('liveDot');
  const label = document.getElementById('liveLabel');
  if (!dot || !label) return;
  if (ok) {
    dot.style.background   = 'var(--green)';
    label.style.color      = 'var(--green)';
    label.textContent      = 'Live · ' + new Date().toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'});
  } else {
    dot.style.background   = '#ccc';
    label.style.color      = 'var(--text3)';
    label.textContent      = 'Reconnecting...';
  }
}

// ── Poll the server ───────────────────────────────────────
function pollOrders() {
  fetch('poll_orders.php', { cache: 'no-store' })
    .then(r => r.json())
    .then(data => {
      setLiveStatus(true);
      missedCount = 0;

      // Update page title with pending count
      document.title = data.count > 0
        ? '(' + data.count + ') Orders — Admin'
        : 'Orders — Admin';

      // Check for NEW orders not on page yet
      const incoming = data.orders.filter(o => !knownIds.has(o.id));
      if (incoming.length > 0) {
        incoming.forEach(o => knownIds.add(o.id));
        playAlert();
        document.getElementById('newOrderBanner').style.display = 'block';
        pushNotif(
          '' + incoming.length + ' New Order' + (incoming.length > 1 ? 's' : '') + '!',
          incoming.map(o => o.id + ' · ' + o.name + ' · Rs ' + Number(o.total).toLocaleString()).join('\n')
        );
      }

      // Update pending count badge in stat card
      const sp = document.getElementById('statPending');
      if (sp) sp.textContent = data.count;
    })
    .catch(() => {
      missedCount++;
      if (missedCount >= 3) setLiveStatus(false);
    });
}

// ── Auto-refresh full page every 60s, poll every 15s ─────
function refreshPage() {
  window.location.reload();
}

// Start polling immediately then every 15 seconds
pollOrders();
pollInterval = setInterval(pollOrders, 15000);

// Full page reload every 5 minutes to keep table fresh
setTimeout(() => window.location.reload(), 5 * 60 * 1000);

// ── Visibility: poll faster when tab is active ────────────
document.addEventListener('visibilitychange', () => {
  clearInterval(pollInterval);
  if (!document.hidden) {
    pollOrders();
    pollInterval = setInterval(pollOrders, 15000);
  } else {
    pollInterval = setInterval(pollOrders, 30000); // slower when tab hidden
  }
});

// ── Pre-Order admin actions ───────────────────────────────
async function confirmPreOrderAdmin(orderId) {
  if (!(await ffConfirm('The kitchen starts preparing it now.', { title: 'Confirm this pre-order?', ok: 'Start preparing' }))) return;
  fetch('orders.php', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:`order_id=${orderId}&new_status=preparing`
  }).then(()=>{ showToast('Pre-order confirmed — now preparing!'); setTimeout(()=>window.location.reload(),800); });
}
async function rejectPreOrder(orderId) {
  if (!(await ffConfirm('The pre-order is cancelled.', { title: 'Reject this pre-order?', ok: 'Reject', danger: true }))) return;
  fetch('orders.php', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:`order_id=${orderId}&new_status=rejected`
  }).then(()=>{ showToast('Pre-order rejected.'); setTimeout(()=>window.location.reload(),800); });
}

// ── Toast ─────────────────────────────────────────────────
function showToast(msg) {
  if (window.showToast) { window.showToast(msg); return; }
  let t = document.getElementById('toast');
  if (!t) return;
  t.textContent = msg; t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3000);
}
</script>

<style>
.ord-filter{display:flex;flex-wrap:wrap;gap:8px 10px;align-items:flex-end;margin:0 0 12px}
.ord-filter label{display:flex;flex-direction:column;gap:3px;font:700 11px var(--mono);text-transform:uppercase;letter-spacing:.04em;color:var(--text2)}
.ord-filter .fi{min-height:40px;width:auto}
.ord-filter .btn-p,.ord-filter .btn-g{width:auto;flex:none;min-height:40px}
.ord-count{margin-left:auto;font-weight:800;color:var(--text2);align-self:center}
.ord-tablewrap{overflow-x:auto}
.otype{display:inline-block;padding:3px 9px;border-radius:99px;font-size:11.5px;font-weight:800;white-space:nowrap;background:var(--bg3);color:var(--text)}
.otype-dine_in{background:#eef4fb;color:#1a4f8a}.otype-web_dine_in{background:#f3effa;color:#5b3f8f}
.otype-walk_in{background:#e8f8ef;color:var(--st-good)}.otype-whatsapp{background:#e7ffe7;color:#1d7f36}
.otype-foodpanda{background:#fff0f5;color:#b3005a}.otype-car{background:#fdf1d6;color:#7a4c00}.otype-pickup{background:#fff6d9;color:#7a5a00}
.otype-sub{display:block;margin-top:3px;color:var(--text3);font-size:11px;white-space:nowrap}
</style>
<?php require '_layout_end.php'; ?>