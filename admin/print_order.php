<?php
// admin/print_order.php — Thermal print for receipt or kitchen ticket
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/cash_helper.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }

$orderId = trim($_GET['id'] ?? '');
$type    = $_GET['type'] ?? 'receipt'; // 'receipt' or 'kitchen'
$visitId = (int)($_GET['visit'] ?? 0); // a whole table's bill: all its orders on one receipt

if ($visitId) {
    // One receipt for the table visit, built from its orders, with the tax and tip actually paid
    $vs = db()->prepare('SELECT * FROM table_visits WHERE id = ?');
    $vs->execute([$visitId]);
    $visit = $vs->fetch();
    if (!$visit) { echo 'Bill not found'; exit; }
    $type  = 'receipt';
    $first = db()->prepare("SELECT * FROM orders WHERE visit_id = ? AND status <> 'rejected' ORDER BY placed_at, id LIMIT 1");
    $first->execute([$visitId]);
    $order = $first->fetch() ?: [];
    $order = array_merge($order, [
        'id' => 'Bill ' . $visitId, 'placed_at' => $visit['closed_at'] ?: $visit['opened_at'], 'payment_method' => $visit['pay_method'] ?: 'cod',
        'subtotal' => $visit['subtotal'], 'discount' => $visit['discount'], 'tax_amount' => $visit['tax_amount'], 'tip_amount' => $visit['tip_amount'],
        'total' => $visit['total'], 'delivery_fee' => 0, 'pts_redeemed' => 0, 'promo_used' => null, 'customer_phone' => '', 'customer_address' => '',
        'order_type' => 'dine_in', 'visit_id' => $visitId,
    ]);
    $orderId = 'Bill ' . $visitId;
    $iStmt = db()->prepare("SELECT oi.* FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.visit_id = ? AND o.status <> 'rejected' AND oi.cancelled_at IS NULL ORDER BY oi.id");
    $iStmt->execute([$visitId]);
    $items = $iStmt->fetchAll();
} else {
    if (!$orderId) { echo 'No order ID'; exit; }

    // ── Load order ────────────────────────────────────────────
    $stmt = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();
    if (!$order) { echo 'Order not found'; exit; }

    // ── Load order items (cancelled ones are left off) ───────
    $iStmt = db()->prepare('SELECT * FROM order_items WHERE order_id = ? AND cancelled_at IS NULL');
    $iStmt->execute([$orderId]);
    $items = $iStmt->fetchAll();
}

// ── Load store settings ───────────────────────────────────
$s = settings();
$storeName    = $s['store_name']    ?: 'FoodFlow';
$storeAddress = $s['shop_address']  ?: '';
$whatsapp     = $s['whatsapp_number'] ?: '';
$logoPath     = $s['store_logo']    ?: '';

// ── Helpers ───────────────────────────────────────────────
function fmt($n) { return 'Rs ' . number_format($n); }
$payLabels = [
    'cod'           => 'Cash on Delivery',
    'bank_transfer' => 'Bank Transfer',
    'jazzcash'      => 'JazzCash',
    'stripe'        => 'Card / Stripe',
];
$payLabel = $payLabels[$order['payment_method'] ?? 'cod'] ?? 'Cash on Delivery';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $type === 'kitchen' ? 'Kitchen Ticket' : 'Receipt' ?> — <?= htmlspecialchars($orderId) ?></title>
<style>
/* ── Reset ──────────────────────────────────────────────── */
* { margin:0; padding:0; box-sizing:border-box; }
html, body { background:#fff; color:#000; }

/* ── Screen styles (preview before printing) ──────────── */
body {
  font-family: 'Courier New', Courier, monospace;
  font-size: 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 20px;
  background: #f5f5f5;
}

.slip {
  width: 220px; /* ~58mm at 96dpi */
  background: #fff;
  padding: 10px 8px;
  box-shadow: 0 2px 12px rgba(0,0,0,.15);
}

.actions {
  display: flex;
  gap: 10px;
  margin-bottom: 16px;
}
.btn-print {
  background: #1a1a1a;
  color: #fff;
  border: none;
  padding: 10px 20px;
  font-size: 13px;
  font-weight: 700;
  border-radius: 6px;
  cursor: pointer;
}
.btn-close {
  background: #e5e5e5;
  color: #333;
  border: none;
  padding: 10px 20px;
  font-size: 13px;
  border-radius: 6px;
  cursor: pointer;
}

/* ── Slip layout ─────────────────────────────────────────── */
.center   { text-align: center; }
.bold     { font-weight: bold; }
.big      { font-size: 16px; font-weight: bold; }
.huge     { font-size: 28px; font-weight: bold; letter-spacing: -1px; }
.divider  { border: none; border-top: 1px dashed #999; margin: 6px 0; }
.divider-solid { border: none; border-top: 1px solid #000; margin: 6px 0; }
.row      { display: flex; justify-content: space-between; align-items: flex-start; margin: 2px 0; }
.row-name { flex: 1; padding-right: 6px; }
.row-price{ flex-shrink: 0; text-align: right; }
.variant  { font-size: 10px; color: #555; padding-left: 8px; margin-top: 1px; }
.total-row { display: flex; justify-content: space-between; font-weight: bold; font-size: 13px; margin: 3px 0; }
.logo-img { max-width: 80px; max-height: 40px; object-fit: contain; }

/* ── 58mm thermal @media print ──────────────────────────── */
@media print {
  .actions { display: none !important; }
  body {
    padding: 0;
    background: #fff;
  }
  .slip {
    width: 58mm;
    box-shadow: none;
    padding: 4px 3mm;
  }
  @page {
    size: 58mm auto;
    margin: 0;
  }
}
</style>
</head>
<body>

<div class="actions">
  <button class="btn-print" onclick="window.print()">🖨 Print</button>
  <button class="btn-close" onclick="window.close()">✕ Close</button>
</div>

<!-- ═══════════════ KITCHEN TICKET ═══════════════════════ -->
<?php if ($type === 'kitchen'): ?>

<div class="slip">
  <div class="center bold" style="font-size:11px;letter-spacing:1px;margin-bottom:4px">— KITCHEN TICKET —</div>

  <div class="center" style="margin-bottom:6px">
    <div style="font-size:11px;color:#555"><?= date('d/m/Y H:i', strtotime($order['placed_at'])) ?></div>
  </div>

  <div class="center" style="margin-bottom:8px">
    <div style="font-size:11px">ORDER</div>
    <div class="huge"><?= htmlspecialchars($orderId) ?></div>
    <?php if ($carLabel = orderCarLabel($order) ?: orderTableLabel($order)): ?><div class="bold" style="font-size:16px;margin-top:4px"><?= htmlspecialchars($carLabel) ?></div><?php endif; ?>
  </div>

  <hr class="divider-solid">

  <?php foreach ($items as $item):
    $vars = !empty($item['variants_json']) ? json_decode($item['variants_json'], true) : [];
  ?>
    <div style="margin: 5px 0">
      <div class="row">
        <div class="row-name bold" style="font-size:13px">
          <?= ($item['emoji'] ?? '') ?> <?= htmlspecialchars($item['item_name']) ?>
        </div>
        <div class="row-price bold" style="font-size:15px">×<?= (int)$item['qty'] ?></div>
      </div>
      <?php if (!empty($vars)): ?>
        <?php foreach ($vars as $v): ?>
          <div class="variant">▸ <?= htmlspecialchars($v['name']) ?></div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <hr class="divider-solid">


  <?php if (!empty($order['delivery_note'] ?? '')): ?>
    <div style="margin-top:6px;padding:4px;border:1px dashed #999;font-size:11px">
      📝 NOTE: <?= htmlspecialchars($order['delivery_note']) ?>
    </div>
  <?php endif; ?>
</div>

<!-- ═══════════════ CUSTOMER RECEIPT ════════════════════= -->
<?php else: ?>

<div class="slip">
  <!-- Header / branding -->
  <div class="center" style="margin-bottom:6px">
    <?php if ($logoPath && file_exists('../' . $logoPath)): ?>
      <img src="../<?= htmlspecialchars($logoPath) ?>" class="logo-img" alt="Logo"><br>
    <?php endif; ?>
    <div class="big" style="margin-top:4px"><?= htmlspecialchars($storeName) ?></div>
    <?php if ($storeAddress): ?>
      <div style="font-size:10px;color:#555;margin-top:2px"><?= htmlspecialchars($storeAddress) ?></div>
    <?php endif; ?>
    <?php if ($whatsapp): ?>
      <div style="font-size:10px;color:#555">WA: <?= htmlspecialchars($whatsapp) ?></div>
    <?php endif; ?>
    <?php if (!empty($s['tax_number'])): ?>
      <div style="font-size:10px;color:#555">NTN/STRN: <?= htmlspecialchars($s['tax_number']) ?></div>
    <?php endif; ?>
  </div>

  <hr class="divider-solid">

  <!-- Order meta -->
  <div style="font-size:11px;margin-bottom:4px">
    <div class="row"><span>Order #</span><span class="bold"><?= htmlspecialchars($orderId) ?></span></div>
    <div class="row"><span>Date</span><span><?= date('d/m/Y H:i', strtotime($order['placed_at'])) ?></span></div>
    <div class="row"><span>Payment</span><span><?= htmlspecialchars($payLabel) ?></span></div>
    <?php if ($carLabel = orderCarLabel($order) ?: orderTableLabel($order)): ?><div class="row bold"><span><?= htmlspecialchars($carLabel) ?></span></div><?php endif; ?>
  </div>

  <!-- No customer details on the customer's copy: the rider already has them -->

  <hr class="divider">

  <!-- Items -->
  <?php
  $subtotal = 0;
  foreach ($items as $item):
    $vars    = !empty($item['variants_json']) ? json_decode($item['variants_json'], true) : [];
    $lineTotal = (float)($item['item_total'] ?? ($item['price'] * $item['qty']));
    $subtotal += $lineTotal;
  ?>
    <div style="margin: 4px 0">
      <div class="row">
        <div class="row-name"><?= htmlspecialchars($item['item_name']) ?> ×<?= (int)$item['qty'] ?></div>
        <div class="row-price"><?= fmt($lineTotal) ?></div>
      </div>
      <?php foreach ($vars as $v): ?>
        <div class="variant">
          <?= htmlspecialchars($v['name']) ?>
          <?php if (($v['price_add'] ?? 0) > 0): ?> +<?= fmt($v['price_add']) ?><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>

  <hr class="divider">

  <!-- Totals -->
  <div style="font-size:11px">
    <div class="row"><span>Subtotal</span><span><?= fmt($order['subtotal'] ?? $subtotal) ?></span></div>
    <?php $ptsOff = (float)($order['loyalty_discount'] ?? 0); $otherOff = (float)($order['discount'] ?? 0) - $ptsOff; ?>
    <?php if ($otherOff > 0): ?>
      <div class="row"><span>Discount<?= !empty($order['promo_used']) ? ' ('.$order['promo_used'].')' : '' ?></span><span>-<?= fmt($otherOff) ?></span></div>
    <?php endif; ?>
    <?php if (($order['pts_redeemed'] ?? 0) > 0): ?>
      <div class="row"><span><?= !empty($order['redeemed_reward']) ? htmlspecialchars($order['redeemed_reward']) : 'Points' ?> (<?= (int)$order['pts_redeemed'] ?> pts)</span><span><?= $ptsOff > 0 ? '-' . fmt($ptsOff) : '' ?></span></div>
    <?php endif; ?>
    <?php
    $taxInfo = getTaxRate($order['payment_method'] ?? 'cod');
    $taxAmt  = (float)($order['tax_amount'] ?? 0);
    if ($taxAmt > 0):
    ?>
      <div class="row"><span><?= htmlspecialchars($taxInfo['name']) ?> (<?= $taxInfo['rate'] ?>%)</span><span><?= fmt($taxAmt) ?></span></div>
    <?php endif; ?>
    <?php if (($order['order_type'] ?? '') !== 'dine_in'): ?><div class="row"><span>Delivery</span><span><?= fmt($order['delivery_fee'] ?? 80) ?></span></div><?php endif; ?>
    <?php $tipAmt = (float)($order['tip_amount'] ?? 0); if ($tipAmt > 0): ?>
      <div class="row"><span>💝 Tip</span><span><?= fmt($tipAmt) ?></span></div>
    <?php endif; ?>
  </div>

  <hr class="divider-solid">
  <div class="total-row">
    <span>TOTAL</span>
    <span><?= fmt($order['total']) ?></span>
  </div>
  <hr class="divider-solid">

  <!-- Footer -->
  <div class="center" style="margin-top:8px;font-size:10px;color:#555;line-height:1.6">
    Thank you for your order!<br>
    <?php if ($whatsapp): ?>For queries: <?= htmlspecialchars($whatsapp) ?><br><?php endif; ?>
    Powered by FoodFlow
  </div>
</div>

<?php endif; ?>

<script>
// Auto-focus window for quick keyboard printing
window.focus();
</script>
</body>
</html>
