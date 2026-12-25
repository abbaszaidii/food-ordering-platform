<?php
// admin/dashboard.php — The owner's home: live orders on the rail, then today's numbers.
require_once '../config/db.php';
$activePage = 'dashboard';
require '_layout.php';

$today     = date('Y-m-d');
$lastWeek  = date('Y-m-d', strtotime('-7 days'));
$thisMonth = date('Y-m');
$last7     = date('Y-m-d', strtotime('-6 days'));
$counted   = "status NOT IN ('rejected','pre_order')";

// Sensible blanks, so a failed number can never stop the rail from showing
$now = ['n' => 0, 't' => 0];
$takingsNote = '';
$ordersNote = '';
$avgOrder = 0;
$newCustomers = 0;
$week = [];
for ($i = 6; $i >= 0; $i--) $week[] = [$i === 0 ? 'Today' : date('D', strtotime("-$i days")), 0.0];
$weekTop = 1;
$sellers = [];
$sellersTitle = 'Top sellers today';
$needs = [];
$recentOrders = [];

try {
    $now  = dayTotals($today, $counted);
    $then = dayTotals($lastWeek, $counted);
    $yest = dayTotals(date('Y-m-d', strtotime('-1 day')), $counted);

    $takingsNote = '';
    if ((float)$then['t'] > 0) {
        $pct = round(((float)$now['t'] - (float)$then['t']) / (float)$then['t'] * 100);
        $takingsNote = ($pct >= 0 ? 'Up ' : 'Down ') . abs($pct) . '% on last ' . date('l');
    }
    $ordersDiff = (int)$now['n'] - (int)$yest['n'];
    $ordersNote = $ordersDiff === 0 ? 'Same as yesterday' : abs($ordersDiff) . ($ordersDiff > 0 ? ' more' : ' fewer') . ' than yesterday';

    $month = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(total),0) t FROM orders WHERE placed_at >= ? AND $counted");
    $month->execute([$thisMonth . '-01']);
    $m = $month->fetch(PDO::FETCH_ASSOC);
    $avgOrder = (int)$m['n'] > 0 ? (float)$m['t'] / (int)$m['n'] : 0;

    $newCustomers = db()->prepare('SELECT COUNT(*) FROM customers WHERE created_at >= ?');
    $newCustomers->execute([$last7]);
    $newCustomers = (int)$newCustomers->fetchColumn();

    // Takings for the last 7 days
    $rev = db()->prepare("SELECT DATE(placed_at) d, COALESCE(SUM(total),0) r FROM orders WHERE placed_at >= ? AND $counted GROUP BY DATE(placed_at)");
    $rev->execute([$last7]);
    $rev = $rev->fetchAll(PDO::FETCH_KEY_PAIR);
    $week = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $week[] = [$i === 0 ? 'Today' : date('D', strtotime($d)), (float)($rev[$d] ?? 0)];
    }
    $weekTop = max(array_column($week, 1)) ?: 1;

    // Top sellers: today, or this week until today has sales
    $sellersQuery = "SELECT oi.item_name, SUM(oi.qty) n FROM order_items oi JOIN orders o ON o.id = oi.order_id
                     WHERE o.placed_at >= ? AND o.$counted GROUP BY oi.item_name ORDER BY n DESC LIMIT 5";
    $sellers = db()->prepare($sellersQuery);
    $sellers->execute([$today]);
    $sellers = $sellers->fetchAll(PDO::FETCH_ASSOC);
    $sellersTitle = 'Top sellers today';
    if (!$sellers) {
        $sellers = db()->prepare($sellersQuery);
        $sellers->execute([$last7]);
        $sellers = $sellers->fetchAll(PDO::FETCH_ASSOC);
        $sellersTitle = 'Top sellers this week';
    }

    // Things the owner should act on
    try {
        $low = db()->query('SELECT name, quantity, unit FROM inventory WHERE min_quantity > 0 AND quantity <= min_quantity ORDER BY quantity LIMIT 3')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($low as $l) $needs[] = ['bad', htmlspecialchars($l['name']) . ' is low: ' . (float)$l['quantity'] . ' ' . htmlspecialchars((string)$l['unit']) . ' left', 'inventory.php', 'Restock'];
    } catch (Exception $e) {}
    try {
        require_once '../config/cash_helper.php';
        foreach (cashNeeds(date('Y-m-d H:i:s')) as $n) $needs[] = [$n[0], htmlspecialchars($n[1]), $n[2], $n[3]];
        require_once '../config/deals_helper.php';
        require_once '../config/dine_helper.php';
        foreach (dineNeeds(date('Y-m-d H:i:s')) as $n) $needs[] = [$n[0], htmlspecialchars($n[1]), $n[2], $n[3]];
    } catch (Exception $e) { error_log('Dashboard cash needs failed: ' . $e->getMessage()); }
    $old = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status IN ('pending','pre_order','preparing','on_the_way') AND placed_at < NOW() - INTERVAL 2 DAY AND (scheduled_for IS NULL OR scheduled_for < NOW())")->fetchColumn();
    if ($old) $needs[] = ['', $old . ' older order' . ($old === 1 ? ' was' : 's were') . ' never closed', 'orders.php', 'Close them'];

    // Recent orders
    try {
        $recentOrders = db()->query("
            SELECT o.id, o.status, o.total, o.placed_at,
                   COALESCE(NULLIF(TRIM(CONCAT_WS(' ',c.first_name,c.last_name)),''),NULLIF(o.customer_name,''),NULLIF(o.guest_name,''),'Guest') AS cname,
                   COALESCE(NULLIF(c.phone,''),NULLIF(o.customer_phone,''),NULLIF(o.guest_phone,''),'—') AS cphone
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            ORDER BY o.placed_at DESC
            LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { $recentOrders = []; error_log('Dashboard recent orders failed: ' . $e->getMessage()); }
} catch (Throwable $e) {
    error_log('Dashboard numbers failed: ' . $e->getMessage());
}

function dayTotals(string $day, string $counted): array {
    $s = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(total),0) t FROM orders WHERE DATE(placed_at) = ? AND $counted");
    $s->execute([$day]);
    return $s->fetch(PDO::FETCH_ASSOC);
}

function statusClass(string $s): string {
    return match($s) {
        'pending','pre_order' => 'adm-status adm-status-pending',
        'preparing' => 'adm-status adm-status-preparing',
        'ready','on_the_way' => 'adm-status adm-status-ready',
        'delivered','completed' => 'adm-status adm-status-delivered',
        'cancelled','rejected'  => 'adm-status adm-status-cancelled',
        default     => 'adm-status',
    };
}
function statusLabel(string $s): string {
    return match($s) {
        'pending'   => 'Pending',
        'pre_order' => 'Pre-order',
        'preparing' => 'Preparing',
        'ready'     => 'Ready',
        'on_the_way' => 'On the way',
        'delivered' => 'Delivered',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'rejected'  => 'Rejected',
        default     => ucfirst($s),
    };
}
?>

<section class="dash-pass" aria-labelledby="passTitle">
  <h2 class="sr" id="passTitle">Live orders</h2>
  <div class="dash-rail" aria-hidden="true"></div>
  <div class="jump" id="railJump" role="group" aria-label="Jump to a lane"></div>
  <div class="lanes" id="lanes"><p class="empty" style="margin-left:22px">Loading orders…</p></div>
  <noscript><p style="color:#fff;padding:0 22px">Open the <a href="orders.php" style="color:#fff">Orders page</a> to manage orders.</p></noscript>
</section>

<?php if (!empty($_SESSION['admin_id'])): $webOff = webOrdersPaused(); ?>
<form method="post" action="web_orders.php" id="webOrders" class="web-switch <?= $webOff ? 'is-paused' : '' ?>"
  data-confirm="<?= $webOff ? 'Customers can order on your website again.' : 'Customers cannot order on your website until you resume. The till, waiters, salesmen and QR tables keep working.' ?>"
  data-confirm-title="<?= $webOff ? 'Resume website orders?' : 'Pause website orders?' ?>" data-confirm-ok="<?= $webOff ? 'Resume' : 'Pause' ?>" <?= $webOff ? '' : 'data-danger' ?>>
  <div>
    <b>Website orders: <span class="<?= $webOff ? 'is-off' : 'is-on' ?>"><?= $webOff ? 'Paused' : 'On' ?></span></b>
    <small><?= $webOff ? 'Only orders taken at the restaurant (till, waiters, salesmen, QR tables) come in. Paused ' . htmlspecialchars(date('j M, g:i a', strtotime((string)(settings()['web_orders_paused_at'] ?? 'now')))) . '.' : 'Customers can order delivery, pickup and pre-orders on your website.' ?></small>
  </div>
  <input type="hidden" name="paused" value="<?= $webOff ? '0' : '1' ?>">
  <button class="<?= $webOff ? 'btn-p' : 'btn-g' ?>" type="submit"><?= $webOff ? 'Resume website orders' : 'Pause website orders' ?></button>
</form>
<?php endif; ?>
<div class="sr" id="railLive" aria-live="polite"></div>
<section class="set-card book-reqs" id="bookReqs" aria-live="polite" hidden></section>

<div class="dash-stats">
  <div class="dash-stat hero"><span>Today's takings</span><b id="todayTakings">Rs <?= number_format((float)$now['t']) ?></b><small><?= htmlspecialchars($takingsNote ?: 'So far today') ?></small></div>
  <div class="dash-stat"><span>Orders today</span><b id="todayOrders"><?= (int)$now['n'] ?></b><small><?= htmlspecialchars($ordersNote) ?></small></div>
  <div class="dash-stat"><span>Average order</span><b>Rs <?= number_format($avgOrder) ?></b><small>This month</small></div>
  <div class="dash-stat"><span>New customers</span><b><?= $newCustomers ?></b><small>Last 7 days</small></div>
</div>

<div class="dash-grid">
  <section class="dash-card">
    <h3 id="chartTitle">Takings, last 7 days</h3>
    <div class="bars">
      <?php foreach ($week as $i => [$day, $val]): $isToday = $i === 6; $isBest = $val === $weekTop && $val > 0; ?>
        <div class="bar <?= $isToday ? 'now' : '' ?>" tabindex="0" aria-label="<?= $day ?>: Rs <?= number_format($val) ?>">
          <span class="tip" aria-hidden="true"><?= $day ?>: Rs <?= number_format($val) ?></span>
          <?php if (($isToday || $isBest) && $val > 0): ?><em aria-hidden="true"><?= $val >= 1000 ? round($val / 1000) . 'k' : number_format($val) ?></em><?php endif; ?>
          <i style="height:<?= max(2, round($val / $weekTop * 82)) ?>%"></i>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="days" aria-hidden="true"><?php foreach ($week as [$day]): ?><span><?= $day ?></span><?php endforeach; ?></div>
    <table class="sr" aria-labelledby="chartTitle"><tr><th>Day</th><th>Takings</th></tr><?php foreach ($week as [$day, $val]): ?><tr><td><?= $day ?></td><td>Rs <?= number_format($val) ?></td></tr><?php endforeach; ?></table>
  </section>
  <section class="dash-card">
    <h3><?= $sellersTitle ?></h3>
    <?php if (!$sellers): ?>
      <p style="margin:0;color:var(--text2)">Your best sellers will show here after your first orders.</p>
    <?php else: $topN = (int)$sellers[0]['n']; ?>
      <ul class="sell">
        <?php foreach ($sellers as $s): ?>
          <li><span><?= htmlspecialchars($s['item_name']) ?></span><b><?= (int)$s['n'] ?></b><i style="width:<?= round((int)$s['n'] / max(1, $topN) * 100) ?>%"></i></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>

<?php if ($needs): ?>
<section class="dash-card">
  <h3>Needs you</h3>
  <ul class="need">
    <?php foreach ($needs as [$tone, $text, $href, $label]): ?>
      <li class="<?= $tone ?>"><span><?= $text ?></span><a href="<?= $href ?>"><?= $label ?></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<div class="adm-panel">
  <div class="adm-panel-head">
    <div class="adm-panel-title">Recent Orders</div>
    <a href="orders.php" class="adm-tb-btn">View all</a>
  </div>
  <?php if (empty($recentOrders)): ?>
    <div style="text-align:center;padding:36px 20px;color:var(--text2)">No orders yet. They'll appear here once customers start ordering.</div>
  <?php else: ?>
  <div class="adm-orders-wrap">
    <table class="adm-ot">
      <thead><tr><th>Order</th><th>Customer</th><th>Status</th><th style="text-align:right">Amount</th><th>Time</th></tr></thead>
      <tbody>
        <?php foreach ($recentOrders as $row):
          $ts = strtotime($row['placed_at']); $diff = time() - $ts; ?>
        <tr>
          <td><span style="font-family:var(--mono);font-size:13px"><?= htmlspecialchars($row['id']) ?></span></td>
          <td><div style="font-weight:700"><?= htmlspecialchars($row['cname']) ?></div><div style="font-size:13px;color:var(--text2)"><?= htmlspecialchars($row['cphone']) ?></div></td>
          <td><span class="<?= statusClass($row['status']) ?>"><?= statusLabel($row['status']) ?></span></td>
          <td style="text-align:right;font-weight:700">Rs <?= number_format($row['total']) ?></td>
          <td style="font-size:13.5px;color:var(--text2);white-space:nowrap"><?= $diff < 60 ? 'Just now' : ($diff < 3600 ? floor($diff / 60) . 'm ago' : ($diff < 86400 ? floor($diff / 3600) . 'h ago' : date('d M', $ts))) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<script src="../js/rail.js?v=<?= filemtime(__DIR__ . '/../js/rail.js') ?>" defer></script>
<script src="../js/bookreq.js?v=<?= filemtime(__DIR__ . '/../js/bookreq.js') ?>" defer></script>
<?php require '_layout_end.php'; ?>
