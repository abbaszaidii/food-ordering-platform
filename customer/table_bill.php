<?php
// customer/table_bill.php — The table's running bill on the customer's phone: what was ordered, its status, tip and paying.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';

$base      = '../';
$pageTitle = 'Your bill · ' . (settings()['store_name'] ?? '');
$activeTab = 'menu';
$shopNow   = shopStatus();
$s         = settings();
$tableId   = (int)($_SESSION['dine']['table_id'] ?? 0);
$table     = $tableId ? getTable($tableId) : null;
$token     = (string)($_SESSION['dine']['visit_token'] ?? '');
$visit     = $token !== '' ? visitByToken($token) : null;
$closed    = $token !== '' && !$visit;           // the bill was paid and closed: this phone no longer sees it
if ($closed) { $_SESSION['dine']['visit_token'] = null; $_SESSION['dine']['scanned_at'] = null; }   // must scan again to order
$bill      = $visit ? visitBill((int)$visit['id'], 'cod') : null;
$m         = (string)($_GET['m'] ?? '');
$err       = $_SESSION['dine_msg'] ?? '';
unset($_SESSION['dine_msg']);
$rs = fn($n) => 'Rs ' . number_format((float)$n);
$roundState = function (array $o): array {
    if ($o['status'] === 'pending') return ['Waiting for a waiter to confirm', 'wait'];
    if ($o['served_at'] || $o['status'] === 'delivered') return ['Served', 'done'];
    return ['Being made', 'cook'];
};
$items = [];
if ($bill) {
    $ids = array_column($bill['rounds'], 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $q = db()->prepare("SELECT order_id, qty, item_name, item_total FROM order_items WHERE order_id IN ($in) AND cancelled_at IS NULL ORDER BY id");
    $q->execute($ids);
    foreach ($q->fetchAll() as $r) $items[$r['order_id']][] = $r;
}
$rejected = $visit ? db()->query("SELECT COUNT(*) FROM orders WHERE visit_id = " . (int)$visit['id'] . " AND status = 'rejected'")->fetchColumn() : 0;
$payTo = array_filter([
    'Bank'        => trim(($s['bank_name'] ?? '') . ' · ' . ($s['bank_account_title'] ?? '') . ' · ' . ($s['bank_account_number'] ?? ''), ' ·'),
    'IBAN'        => $s['bank_iban'] ?? '',
    'Raast ID'    => $s['raast_id'] ?? '',
    'JazzCash'    => $s['jazzcash_wallet'] ?? '',
    'Easypaisa'   => $s['easypaisa_wallet'] ?? '',
]);
$tipsOn = isTipEnabled();
$food   = $bill ? $bill['subtotal'] - $bill['discount'] : 0;
require __DIR__ . '/../partials/shop_head.php';
require __DIR__ . '/../partials/shop_header.php';
?>
<main class="tb-wrap">
  <?php if (!$table): ?>
    <section class="c-card"><h3>Scan the QR code on your table</h3><p>Then you can order and see your bill here.</p><a class="c-cta auto" href="../">See the menu</a></section>
  <?php elseif ($closed): ?>
    <section class="c-card"><h3>Your bill is closed. Thank you!</h3><p>We hope to see you again soon. To order again, scan the code on your table.</p></section>
  <?php elseif (!$bill || !$bill['rounds']): ?>
    <section class="c-card"><h3><?= htmlspecialchars($table['name']) ?></h3><p>Nothing ordered yet.</p><a class="c-cta auto" href="../">Order from the menu</a></section>
  <?php else: ?>
    <h1 class="tb-h"><?= htmlspecialchars($table['name']) ?><?= $table['area_name'] ? ' <span>· ' . htmlspecialchars($table['area_name']) . '</span>' : '' ?></h1>
    <?php if ($m === 'asked' || $visit['status'] === 'bill_requested'): ?><p class="tb-note" role="status">We've let the staff know you'd like the bill.</p><?php endif; ?>
    <?php if ($m === 'claimed' || $visit['transfer_status'] === 'claimed'): ?><p class="tb-note" role="status">Thanks! The cashier will check your transfer (ID <?= htmlspecialchars((string)$visit['transfer_ref']) ?>) and close your bill.</p><?php endif; ?>
    <?php if ($err): ?><p class="tb-note bad" role="alert"><?= htmlspecialchars($err) ?></p><?php endif; ?>
    <?php if ($rejected): ?><p class="tb-note bad">Sorry, <?= (int)$rejected === 1 ? 'one order wasn\'t' : (int)$rejected . ' orders weren\'t' ?> accepted. Please ask a waiter.</p><?php endif; ?>

    <section class="c-card">
      <?php foreach ($bill['rounds'] as $i => $o): [$label, $cls] = $roundState($o); ?>
        <div class="tb-round">
          <div class="tb-rh"><b>Order <?= $i + 1 ?></b><span class="tb-st <?= $cls ?>"><?= $label ?></span></div>
          <?php foreach ($items[$o['id']] ?? [] as $it): ?><div class="tb-line"><span><?= (int)$it['qty'] ?> × <?= htmlspecialchars($it['item_name']) ?></span><span><?= $rs($it['item_total']) ?></span></div><?php endforeach; ?>
        </div>
      <?php endforeach; ?>
      <div class="tb-tot">
        <div><span>Food</span><span><?= $rs($bill['subtotal']) ?></span></div>
        <?php if ($bill['discount'] > 0): ?><div><span>Deals</span><span>−<?= $rs($bill['discount']) ?></span></div><?php endif; ?>
        <?php if ($bill['tax_amount'] > 0): ?><div><span>Tax (estimate)</span><span><?= $rs($bill['tax_amount']) ?></span></div><?php endif; ?>
        <div class="big"><span>Total so far</span><span><?= $rs($bill['total']) ?></span></div>
        <small>Tax is final when you pay. Paying by card or transfer is usually lower tax than cash.</small>
      </div>
    </section>

    <section class="c-card">
      <h3>Paying</h3>
      <p style="margin:0 0 12px">Pay at the counter when you're done, or pay now by transfer.</p>
      <?php if ($visit['status'] !== 'bill_requested'): ?>
        <form method="post" action="table_action.php" style="margin-bottom:12px"><input type="hidden" name="action" value="ask_bill"><button class="c-cta" type="submit">Ask for the bill</button></form>
      <?php endif; ?>
      <?php if ($payTo && $visit['transfer_status'] !== 'claimed'): ?>
      <details class="tb-pay">
        <summary>Pay now by transfer</summary>
        <dl><?php foreach ($payTo as $k => $v): ?><dt><?= htmlspecialchars($k) ?></dt><dd><?= htmlspecialchars($v) ?></dd><?php endforeach; ?></dl>
        <form method="post" action="table_action.php">
          <input type="hidden" name="action" value="pay_transfer">
          <?php if ($tipsOn): ?>
          <fieldset class="tb-tips"><legend>Add a tip?</legend>
            <?php foreach (['none' => 'No tip', '5' => '5% · ' . $rs(round($food * .05)), '10' => '10% · ' . $rs(round($food * .1)), 'other' => 'Other'] as $k => $l): ?>
              <label><input type="radio" name="tip" value="<?= $k ?>" <?= $k === 'none' ? 'checked' : '' ?>><span><?= $l ?></span></label>
            <?php endforeach; ?>
            <label class="tb-other">Other amount (Rs)<input type="number" name="tip_other" min="0" step="10" inputmode="numeric"></label>
          </fieldset>
          <?php endif; ?>
          <label class="tb-f">Paid with
            <select name="method" required><option value="">Pick one</option><option value="bank_transfer">Bank transfer</option><option value="raast">Raast</option><option value="jazzcash">JazzCash</option><option value="easypaisa">Easypaisa</option></select></label>
          <label class="tb-f">Transaction ID
            <input name="ref" required minlength="4" maxlength="40" autocomplete="off" placeholder="From your payment confirmation"></label>
          <p style="font-size:13.5px;margin:0 0 10px">Send the total at the card rate (<?= $rs(visitBill((int)$visit['id'], 'bank_transfer')['total']) ?>) plus any tip.</p>
          <button class="c-cta" type="submit">I've paid</button>
        </form>
      </details>
      <?php endif; ?>
    </section>
    <p style="text-align:center"><a href="../">Order more</a></p>
  <?php endif; ?>
</main>
<style>
.tb-wrap{max-width:560px;margin:0 auto;padding:16px 16px 120px;display:grid;gap:14px}
.tb-h{font:400 32px/1.1 var(--disp);text-transform:uppercase;margin:4px 0 0}.tb-h span{font-size:20px;color:var(--muted)}
.tb-note{margin:0;padding:10px 14px;border-radius:12px;background:var(--good-soft);color:var(--good);font-weight:700}
.tb-note.bad{background:var(--bad-soft);color:var(--bad)}
.tb-round{padding:8px 0;border-bottom:1px dashed var(--line)}
.tb-rh{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:4px}
.tb-st{font-size:12.5px;font-weight:800;padding:3px 9px;border-radius:99px;background:#eee}
.tb-st.wait{background:#fdf1d6;color:#7a4c00}.tb-st.cook{background:#e6f1fb;color:#1a4f8a}.tb-st.done{background:var(--good-soft);color:var(--good)}
.tb-line{display:flex;justify-content:space-between;gap:10px;font-size:15px;padding:2px 0}
.tb-tot{padding-top:10px}.tb-tot div{display:flex;justify-content:space-between;padding:3px 0}.tb-tot .big{font:400 24px var(--disp);padding-top:6px}
.tb-tot small{display:block;color:var(--muted);margin-top:4px}
.tb-pay summary{cursor:pointer;font-weight:800;min-height:44px;display:flex;align-items:center}
.tb-pay dl{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:6px 0 12px}.tb-pay dt{color:var(--muted)}.tb-pay dd{margin:0;font-weight:700;overflow-wrap:anywhere}
.tb-tips{border:0;padding:0;margin:0 0 12px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px}
.tb-tips legend{font-weight:800;margin-bottom:6px}
.tb-tips label{display:flex;align-items:center;gap:8px;min-height:44px;padding:0 10px;border:1.5px solid var(--line);border-radius:10px}
.tb-tips .tb-other{grid-column:1/-1;flex-direction:column;align-items:stretch;gap:4px;padding:8px 10px;border:0}
.tb-f{display:flex;flex-direction:column;gap:4px;font-weight:700;margin-bottom:10px}
.tb-f input,.tb-f select,.tb-other input{min-height:46px;padding:0 12px;border:1.5px solid var(--line);border-radius:10px;font:inherit}
</style>
<script>
// Keeps the bill fresh while the customer waits, without wiping what they are typing
setInterval(function () { if (!document.querySelector('.tb-pay[open]') && document.visibilityState === 'visible') location.reload(); }, 20000);
</script>
<?php require __DIR__ . '/../partials/shop_tabs.php'; ?>
</body>
</html>
