<?php
// customer/loyalty.php  —  Loyalty Points & Rewards
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/order_helper.php';
require_once '../config/shop_helper.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: auth.php');
    exit;
}

if (!loyaltyEnabled()) {
    header('Location: ../index.php');
    exit;
}

$customerId = $_SESSION['customer_id'];
$stmt = db()->prepare('SELECT * FROM customers WHERE id = ?');
$stmt->execute([$customerId]);
$cust = $stmt->fetch();

$pts  = (int)$cust['loyalty_pts'];
$tier = $pts >= 2500 ? 'Platinum' : ($pts >= 1000 ? 'Gold' : ($pts >= 500 ? 'Silver' : 'Bronze'));
$next = $pts >= 2500 ? null : ($pts >= 1000 ? ['Platinum', 2500] : ($pts >= 500 ? ['Gold', 1000] : ['Silver', 500]));
$pct  = $next ? min(100, round($pts / $next[1] * 100)) : 100;

$hist = db()->prepare('SELECT * FROM loyalty_history WHERE customer_id = ? ORDER BY created_at DESC LIMIT 8');
$hist->execute([$customerId]);
$history = $hist->fetchAll();

$base = '../'; $activeTab = 'points';
$pageTitle = settings()['store_name'] . ' — Your points';
require '../partials/shop_head.php';
require '../partials/shop_header.php';
?>
<main>
<div class="c-page">
  <div class="c-ptscard">
    <span>Your points</span><b><?= number_format($pts) ?></b><em><?= $tier ?> member</em>
    <div class="c-progress dark"><i style="width:<?= $pct ?>%"></i></div>
    <small><?= $next ? number_format($next[1] - $pts) . ' more points to reach ' . $next[0] : 'You have reached the top level' ?></small>
  </div>
  <h3 class="c-h">Use your points</h3>
  <div class="c-tiles rewards">
    <?php foreach (loyaltyRewardTiers() as $r): $can = $pts >= $r['pts']; ?>
      <div class="c-reward"><span class="c-av"><?= shopIcon('star', 22) ?></span><div><b><?= htmlspecialchars($r['label']) ?></b><span><?= $can ? (int)$r['pts'] . ' points' : number_format($r['pts'] - $pts) . ' more points needed' ?></span></div></div>
    <?php endforeach; ?>
  </div>
  <p class="c-hint" style="margin:0">Choose a reward at checkout on your next order.</p>
  <a class="c-cta auto" href="../index.php">Order now</a>
  <h3 class="c-h">Recent activity</h3>
  <div class="c-card">
    <?php foreach ($history as $h): ?>
      <div class="c-row"><span><?= htmlspecialchars($h['description']) ?></span><b class="<?= $h['points'] > 0 ? 'plus' : '' ?>"><?= ($h['points'] > 0 ? '+' : '−') . number_format(abs($h['points'])) ?></b></div>
    <?php endforeach; ?>
    <?php if (!$history): ?><p class="c-hint" style="margin:0">Nothing yet. Points appear here after your first delivery.</p><?php endif; ?>
  </div>
</div>
</main>
<?php require '../partials/shop_tabs.php'; ?>
</body>
</html>
