<?php
// customer/orders.php  —  Order Tracking
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/order_helper.php';
require_once '../config/review_helper.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: auth.php');
    exit;
}

// ── Cancel pre-order ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_preorder') {
    $oid = trim($_POST['order_id'] ?? '');
    if ($oid) {
        $chk = db()->prepare("SELECT id, status, customer_id FROM orders WHERE id = ?");
        $chk->execute([$oid]);
        $ord = $chk->fetch();
        if ($ord && (string)$ord['customer_id'] === (string)$_SESSION['customer_id'] && $ord['status'] === 'pre_order') {
            changeOrderStatus($oid, 'rejected');
        }
    }
    header('Location: orders.php'); exit;
}

// ── Rate a delivered order ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review' && reviewsEnabled()) {
    $ok = saveReview((string)$_SESSION['customer_id'], trim($_POST['order_id'] ?? ''), (int)($_POST['rating'] ?? 0), (string)($_POST['comment'] ?? ''));
    header('Location: orders.php' . ($ok ? '?reviewed=1' : '') . '#past'); exit;
}

$customerId = $_SESSION['customer_id'];

// Load orders + items
$stmt = db()->prepare('SELECT * FROM orders WHERE customer_id = ? ORDER BY placed_at DESC');
$stmt->execute([$customerId]);
$orders = $stmt->fetchAll();

foreach ($orders as &$o) {
    $si = db()->prepare('SELECT * FROM order_items WHERE order_id = ?');
    $si->execute([$o['id']]);
    $o['items'] = $si->fetchAll();
}
unset($o);

$active = array_filter($orders, fn($o) => !in_array($o['status'], ['delivered','rejected']));

// Load rider info for on_the_way orders
$riderInfoMap = [];
$riderEnabled = (settings()['rider_management_enabled'] ?? '0') === '1';
if ($riderEnabled) {
    try {
        $riderIds = array_filter(array_column($orders, 'rider_id'));
        if (!empty($riderIds)) {
            $pl = implode(',', array_fill(0, count($riderIds), '?'));
            $rs = db()->prepare("SELECT id,name,phone,vehicle_type FROM riders WHERE id IN ($pl)");
            $rs->execute(array_values($riderIds));
            foreach ($rs->fetchAll() as $rd) $riderInfoMap[$rd['id']] = $rd;
        }
    } catch (Exception $e) {}
}
$past   = array_filter($orders, fn($o) =>  in_array($o['status'], ['delivered','rejected']));
$preOrds= array_filter($orders, fn($o) => $o['status'] === 'pre_order');

// Fetch initials
$stmt2 = db()->prepare('SELECT first_name, last_name FROM customers WHERE id = ?');
$stmt2->execute([$customerId]);
$cust = $stmt2->fetch();
$initials = strtoupper(($cust['first_name'][0] ?? '') . ($cust['last_name'][0] ?? ''));

function statusBadge(string $s): string {
    $map    = ['pending'=>'badge-wait','preparing'=>'badge-prep','on_the_way'=>'badge-way','delivered'=>'badge-done','rejected'=>'badge-rej','pre_order'=>'badge-pre'];
    $labels = ['pending'=>'⏳ Pending','preparing'=>'👨‍🍳 Preparing','on_the_way'=>'🛵 On the Way','delivered'=>'✓ Delivered','rejected'=>'✕ Rejected','pre_order'=>'📅 Pre-Order'];
    return '<span class="badge '.($map[$s]??'badge-wait').'">'.($labels[$s]??$s).'</span>';
}
?>
<?php
$base = '../'; $activeTab = 'orders';
$store = settings();
$pageTitle = $store['store_name'] . ' — Your orders';
$itemLine  = fn($o) => implode(', ', array_map(fn($i) => ($i['qty'] > 1 ? $i['qty'] . ' × ' : '') . $i['item_name'], $o['items']));
$activeList = array_values($active);
$whatsapp  = preg_replace('/[^0-9]/', '', $store['whatsapp_number'] ?? '');
$branchRow = function ($id) { static $c = []; if (!$id) return null; if (!array_key_exists($id, $c)) { $q = db()->prepare('SELECT name, address, prep_time_mins FROM branches WHERE id = ?'); $q->execute([$id]); $c[$id] = $q->fetch() ?: null; } return $c[$id]; };
// The steps follow how the order reaches the customer
$stepsFor = function (array $o): array {
    $type = $o['order_type'] ?? 'delivery';
    if ($type === 'pickup')  return ['pending' => ['receipt', 'Received'], 'preparing' => ['flame', 'In the kitchen'], 'delivered' => ['bag', 'Collected']];
    if ($type === 'dine_in') return ['pending' => ['receipt', 'Received'], 'preparing' => ['flame', 'In the kitchen'], 'delivered' => ['check', 'Served']];
    return ['pending' => ['receipt', 'Received'], 'preparing' => ['flame', 'In the kitchen'], 'on_the_way' => ['bike', 'On the way'], 'delivered' => ['check', 'Delivered']];
};
$headline = function (array $o): string {
    $type = $o['order_type'] ?? 'delivery';
    return [
        'pending'    => 'Waiting for the restaurant to accept',
        'preparing'  => $type === 'pickup' ? 'Being made. We will have it ready' : ($type === 'dine_in' ? 'Being made for your table' : 'Being made in the kitchen'),
        'on_the_way' => 'On its way to you',
        'pre_order'  => 'Scheduled',
    ][$o['status']] ?? 'In progress';
};
$typeLabel = fn($o) => ['pickup' => 'Pickup', 'dine_in' => 'Dine-in'][$o['order_type'] ?? ''] ?? 'Delivery';
$payLabel  = fn($m) => ['cod' => 'Cash', 'bank_transfer' => 'Bank transfer', 'jazzcash' => 'JazzCash', 'stripe' => 'Card', 'card' => 'Card'][$m] ?? ucfirst(str_replace('_', ' ', (string)$m));
require '../partials/shop_head.php';
require '../partials/shop_header.php';
?>
<main class="tk-page">
<?php if (!$activeList): ?>
  <section class="tk-band tk-band-empty">
    <span class="tk-kick">Your orders</span>
    <h1>Nothing cooking right now</h1>
    <p>When you order, you can follow it here, step by step.</p>
    <a class="tk-btn" href="../index.php"><?= shopIcon('menu', 18) ?>Browse the menu</a>
  </section>
<?php endif; ?>

<?php foreach ($activeList as $o):
    $steps = $stepsFor($o);
    $keys  = array_keys($steps);
    $cur   = array_search($o['status'], $keys, true);
    $b     = $branchRow($o['branch_id'] ?? null);
    $prep  = (int)($b['prep_time_mins'] ?? 25);
    $ready = strtotime($o['placed_at']) + ($prep + (($o['order_type'] ?? 'delivery') === 'delivery' ? 15 : 0)) * 60;
    $isPre = $o['status'] === 'pre_order';
?>
  <article class="tk-order" aria-labelledby="h<?= htmlspecialchars($o['id']) ?>">
    <section class="tk-band">
      <div class="tk-bandtop">
        <span class="tk-kick"><?= $typeLabel($o) ?> · Order <?= htmlspecialchars($o['id']) ?></span>
        <span class="tk-placed">Placed <?= date('g:i a', strtotime($o['placed_at'])) ?></span>
      </div>
      <h1 id="h<?= htmlspecialchars($o['id']) ?>"><?= $isPre ? 'Scheduled for <em>' . ($o['scheduled_for'] ? date('D g:i a', strtotime($o['scheduled_for'])) : 'later') . '</em>' : htmlspecialchars($headline($o)) ?></h1>
      <?php if (!$isPre && in_array($o['status'], ['pending', 'preparing', 'on_the_way'], true)): ?>
        <p class="tk-eta"><?= shopIcon('clock', 16) ?><?= ($o['order_type'] ?? 'delivery') === 'delivery' ? 'Expected at your door around ' : 'Expected ready around ' ?><b><?= date('g:i a', max($ready, time() + 5 * 60)) ?></b></p>
      <?php endif; ?>
      <?php if (!$isPre): ?>
      <ol class="tk-steps" style="--n:<?= count($keys) ?>;--at:<?= max(0, (int)$cur) ?>" aria-label="Order progress">
        <?php foreach ($steps as $k => [$icon, $label]): $i = array_search($k, $keys, true); $st = $i < $cur ? 'done' : ($i === $cur ? 'now' : 'next'); ?>
          <li class="tk-<?= $st ?>" <?= $st === 'now' ? 'aria-current="step"' : '' ?>><i><?= shopIcon($st === 'done' ? 'check' : $icon, 20) ?></i><span><?= $label ?></span></li>
        <?php endforeach; ?>
      </ol>
      <?php endif; ?>
    </section>

    <div class="tk-grid">
      <section class="tk-card tk-receipt" aria-label="What you ordered">
        <h2>Your order</h2>
        <ul>
          <?php foreach ($o['items'] as $it): $vars = $it['variants_json'] ? array_column((array)json_decode($it['variants_json'], true), 'name') : []; ?>
            <li><span class="tk-qty"><?= (int)$it['qty'] ?>×</span><span class="tk-item"><?= htmlspecialchars($it['item_name']) ?><?php if ($vars): ?><small><?= htmlspecialchars(implode(', ', $vars)) ?></small><?php endif; ?></span><b><?= shopMoney($it['item_total']) ?></b></li>
          <?php endforeach; ?>
        </ul>
        <dl>
          <div><dt>Subtotal</dt><dd><?= shopMoney($o['subtotal']) ?></dd></div>
          <?php if ((float)$o['discount'] > 0): ?><div class="tk-save"><dt>Discount</dt><dd>− <?= shopMoney($o['discount']) ?></dd></div><?php endif; ?>
          <?php if ((float)($o['delivery_fee'] ?? 0) > 0): ?><div><dt>Delivery</dt><dd><?= shopMoney($o['delivery_fee']) ?></dd></div><?php endif; ?>
          <?php if ((float)($o['tax_amount'] ?? 0) > 0): ?><div><dt>Tax</dt><dd><?= shopMoney($o['tax_amount']) ?></dd></div><?php endif; ?>
          <div class="tk-total"><dt>Total</dt><dd><?= shopMoney($o['total']) ?></dd></div>
        </dl>
        <p class="tk-pay"><?= shopIcon(($o['payment_method'] ?? 'cod') === 'cod' ? 'cash' : 'bank', 16) ?><?= $payLabel($o['payment_method'] ?? 'cod') ?><?= ($o['payment_status'] ?? '') === 'paid' ? ' · Paid' : (($o['payment_method'] ?? 'cod') === 'cod' ? ' · Pay when you get it' : '') ?></p>
      </section>

      <section class="tk-card tk-info" aria-label="Order details">
        <?php if ($o['status'] === 'on_the_way' && !empty($o['rider_id']) && isset($riderInfoMap[(int)$o['rider_id']])): $rd = $riderInfoMap[(int)$o['rider_id']]; ?>
          <div class="tk-rider"><span class="tk-av"><?= shopIcon('bike', 22) ?></span><div><b><?= htmlspecialchars($rd['name']) ?></b><small>Your rider<?= $rd['vehicle_type'] ? ' · ' . htmlspecialchars($rd['vehicle_type']) : '' ?></small></div><a class="tk-btn sm" href="tel:<?= htmlspecialchars($rd['phone']) ?>"><?= shopIcon('phone', 16) ?>Call</a></div>
        <?php endif; ?>
        <div class="tk-row"><?= shopIcon(($o['order_type'] ?? 'delivery') === 'delivery' ? 'pin' : 'store', 18) ?><div><small><?= ($o['order_type'] ?? 'delivery') === 'delivery' ? 'Delivering to' : 'Collect from' ?></small><b><?= htmlspecialchars(($o['order_type'] ?? 'delivery') === 'delivery' ? ($o['customer_address'] ?: '—') : ($b['name'] ?? $store['store_name'])) ?></b><?php if (($o['order_type'] ?? 'delivery') !== 'delivery' && !empty($b['address'])): ?><small><?= htmlspecialchars($b['address']) ?></small><?php endif; ?></div></div>
        <?php if ($isPre): ?>
          <form method="POST" data-confirm="The restaurant will not make it." data-confirm-title="Cancel this order?" data-confirm-ok="Cancel order" data-danger><input type="hidden" name="action" value="cancel_preorder"><input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>"><button class="tk-btn ghost" type="submit">Cancel this order</button></form>
        <?php endif; ?>
        <?php if ($whatsapp): ?>
          <a class="tk-btn ghost" href="https://wa.me/<?= $whatsapp ?>?text=<?= rawurlencode('Hi, about my order ' . $o['id']) ?>" target="_blank" rel="noopener"><?= shopIcon('phone', 16) ?>Need help? WhatsApp us</a>
        <?php endif; ?>
      </section>
    </div>
  </article>
<?php endforeach; ?>

<?php if ($past): ?>
  <section class="tk-past" id="past" aria-labelledby="pastH">
    <h2 id="pastH">Past orders</h2>
    <?php if (isset($_GET['reviewed'])): ?><p class="c-revthanks" role="status">Thank you. Your review will show once the restaurant has read it.</p><?php endif; ?>
    <?php $reviews = reviewsEnabled() ? customerReviews((string)$customerId) : null; ?>
    <ul class="tk-pastlist">
    <?php foreach (array_slice(array_values($past), 0, 15) as $o): $done = $o['status'] === 'delivered'; ?>
      <li class="tk-card">
        <div class="tk-pasthead">
          <span class="tk-chip <?= $done ? 'ok' : 'no' ?>"><?= $done ? shopIcon('check', 14) . ($typeLabel($o) === 'Delivery' ? 'Delivered' : 'Completed') : 'Not completed' ?></span>
          <small><?= date('j M Y, g:i a', strtotime($o['placed_at'])) ?></small>
        </div>
        <p class="tk-pastitems"><?= htmlspecialchars($itemLine($o)) ?></p>
        <div class="tk-pastfoot"><b><?= shopMoney($o['total']) ?></b><small><?= $typeLabel($o) ?> · <?= htmlspecialchars($o['id']) ?></small></div>
        <?php if ($reviews !== null && $done): ?>
          <?php if (isset($reviews[$o['id']])): ?>
            <p class="c-revdone">You rated this <?= reviewStars((int)$reviews[$o['id']]['rating'], 14) ?></p>
          <?php else: ?>
            <details class="c-revopen"><summary><?= shopIcon('star', 16) ?>Rate this order</summary>
            <form class="c-revform" method="post">
              <input type="hidden" name="action" value="review"><input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
              <fieldset class="c-rate"><legend>How was it?</legend><div>
                <?php for ($r = 5; $r >= 1; $r--): $rid = 'r' . htmlspecialchars($o['id']) . $r; ?><input type="radio" name="rating" value="<?= $r ?>" id="<?= $rid ?>" required><label for="<?= $rid ?>" title="<?= $r ?> star<?= $r > 1 ? 's' : '' ?>"><?= shopIcon('star', 26) ?><span class="sr-only"><?= $r ?> star<?= $r > 1 ? 's' : '' ?></span></label><?php endfor; ?>
              </div></fieldset>
              <label class="sr-only" for="c<?= htmlspecialchars($o['id']) ?>">Your comment</label>
              <textarea id="c<?= htmlspecialchars($o['id']) ?>" name="comment" rows="2" maxlength="500" placeholder="Tell others what you liked (optional)"></textarea>
              <button class="c-mini" type="submit">Send review</button>
            </form>
            </details>
          <?php endif; ?>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
</main>
<?php require '../partials/shop_tabs.php'; ?>
<?php if ($activeList): ?>
<script>
// Refresh when an order moves to its next stage
const shown = <?= json_encode(array_map(fn($o) => $o['id'] . $o['status'], $activeList)) ?>.join();
setInterval(() => {
  fetch('poll_order_status.php', { cache: 'no-store' }).then(r => r.json()).then(d => {
    if ((d.orders || []).map(o => o.id + o.status).join() !== shown) location.reload();
  }).catch(() => {});
}, 20000);
</script>
<?php endif; ?>
</body>
</html>
