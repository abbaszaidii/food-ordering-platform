<?php
// admin/customers.php  —  Customer Management
$activePage = 'customers';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';

$multiBranch     = false;
$cashierBranchId = 0;
try {
    $multiBranch     = isMultiBranchEnabled();
    $cashierBranchId = !empty($_SESSION['cashier_id']) ? (int)($_SESSION['cashier_branch'] ?? 0) : 0;
} catch (Exception $e) {}

if ($multiBranch && $cashierBranchId) {
    $hasBranch = in_array('branch_id', db()->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN));
    if ($hasBranch) {
        $stmt = db()->prepare('SELECT c.*,
            (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id AND o.branch_id = ?) AS order_count
            FROM customers c
            WHERE EXISTS (SELECT 1 FROM orders o WHERE o.customer_id = c.id AND o.branch_id = ?)
            ORDER BY c.created_at DESC');
        $stmt->execute([$cashierBranchId, $cashierBranchId]);
        $customers = $stmt->fetchAll();
    } else {
        $customers = db()->query('SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS order_count FROM customers c ORDER BY c.created_at DESC')->fetchAll();
    }
} else {
    $customers = db()->query('SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS order_count FROM customers c ORDER BY c.created_at DESC')->fetchAll();
}

$totalPts  = array_sum(array_column($customers, 'loyalty_pts'));
$goldPlus  = count(array_filter($customers, fn($c) => in_array($c['tier'], ['Gold','Platinum'])));

require '_layout.php';
?>

<div style="margin-bottom:18px">
  <h2 class="pg-h">Registered Customers</h2>
  <p style="font-size:13px;color:var(--text2);margin-top:3px">All customer accounts from the database</p>
</div>

<?php
$newThisMonth = count(array_filter($customers, fn($c) => !empty($c['created_at']) && strtotime($c['created_at']) >= strtotime('first day of this month 00:00')));
$ordering     = count(array_filter($customers, fn($c) => (int)($c['order_count'] ?? 0) > 0));
?>
<div class="own-stats">
  <div class="dash-stat hero"><span>Registered customers</span><b><?= number_format(count($customers)) ?></b><small><?= $newThisMonth ?> joined this month</small></div>
  <div class="dash-stat"><span>Have ordered</span><b><?= number_format($ordering) ?></b><small><?= count($customers) ? round($ordering / count($customers) * 100) : 0 ?>% of customers</small></div>
  <div class="dash-stat"><span>Gold and Platinum</span><b><?= number_format($goldPlus) ?></b><small>Your most loyal customers</small></div>
  <div class="dash-stat"><span>Points held</span><b><?= number_format($totalPts) ?></b><small>Not yet spent by customers</small></div>
</div>

<?php
// Total redeemed points per customer (from loyalty_history)
$redeemedByCustomer = [];
try {
    $rows = db()->query("SELECT customer_id, SUM(-points) AS redeemed FROM loyalty_history WHERE type='redeem' GROUP BY customer_id")->fetchAll();
    foreach ($rows as $r) { $redeemedByCustomer[$r['customer_id']] = (int)$r['redeemed']; }
} catch (Exception $e) {}

// Recent redemptions (for the activity panel)
$recentRedemptions = [];
try {
    $recentRedemptions = db()->query("
        SELECT lh.*, c.first_name, c.last_name
        FROM loyalty_history lh
        JOIN customers c ON c.id = lh.customer_id
        WHERE lh.type='redeem'
        ORDER BY lh.created_at DESC
        LIMIT 10
    ")->fetchAll();
} catch (Exception $e) {}
?>

<table class="ct">
  <thead>
    <tr><th>ID</th><th>Name</th><th>Email</th><th>Phone</th><th>Address</th><th>Tier</th><th>Points</th><th>Redeemed</th><th>Orders</th><th>Joined</th></tr>
  </thead>
  <tbody data-pager="25" data-pager-fit data-pager-label="Customer pages">
    <?php foreach ($customers as $c): ?>
      <?php
        $tier = $c['tier'];
        $ts   = $tier === 'Gold' ? 'background:var(--gl);color:var(--gold);border:1px solid var(--tk-rule)' :
               ($tier === 'Platinum' ? 'background:var(--bluel);color:var(--blue);border:1px solid var(--border)' :
               ($tier === 'Silver' ? 'background:var(--bg3);color:var(--text2);border:1px solid var(--border)' : 'background:var(--bg3);color:var(--text3);border:1px solid var(--border)'));
        $tierLabel = $c['loyalty_pts'] >= 2500 ? 'Platinum' : ($c['loyalty_pts'] >= 1000 ? 'Gold' : ($c['loyalty_pts'] >= 500 ? 'Silver' : 'Bronze'));
        $redeemed = $redeemedByCustomer[$c['id']] ?? 0;
      ?>
      <tr>
        <td style="font-family:monospace;font-size:11.5px;color:var(--blue)"><?= $c['id'] ?></td>
        <td style="font-weight:500"><?= htmlspecialchars($c['first_name'] . ' ' . $c['last_name']) ?></td>
        <td style="font-size:12px"><?= htmlspecialchars($c['email'] ?? '—') ?></td>
        <td style="font-size:12px;color:var(--text2)"><?= htmlspecialchars($c['phone']) ?></td>
        <td style="font-size:12px;color:var(--text2);max-width:120px"><?= htmlspecialchars($c['address']) ?></td>
        <td><span class="badge" style="<?= $ts ?>"><?= $tierLabel ?></span></td>
        <td style="font-weight:600;color:var(--gold)"><?= number_format($c['loyalty_pts']) ?></td>
        <td style="font-weight:600;color:<?= $redeemed > 0 ? 'var(--primary)' : 'var(--text3)' ?>"><?= $redeemed > 0 ? '-'.number_format($redeemed) : '—' ?></td>
        <td style="text-align:center"><?= $c['order_count'] ?></td>
        <td style="font-size:12px;color:var(--text3)"><?= htmlspecialchars($c['joined_date']) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<?php if (!empty($recentRedemptions)): ?>
<div style="margin-top:24px">
  <h3 style="font-size:15px;font-weight:700;margin-bottom:10px">Recent Loyalty Redemptions</h3>
  <table class="ct">
    <thead><tr><th>Customer</th><th>Description</th><th>Points</th><th>Date</th></tr></thead>
    <tbody data-pager="10" data-pager-label="Redemption pages">
      <?php foreach ($recentRedemptions as $r): ?>
        <tr>
          <td style="font-weight:500"><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?></td>
          <td style="font-size:12.5px;color:var(--text2)"><?= htmlspecialchars($r['description']) ?></td>
          <td style="font-weight:600;color:var(--primary)"><?= number_format($r['points']) ?></td>
          <td style="font-size:11.5px;color:var(--text3)"><?= date('M j, Y g:i A', strtotime($r['created_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

  </div>
</div>
<script src="../js/app.js"></script>
<script src="../js/pager.js?v=<?= filemtime(__DIR__ . '/../js/pager.js') ?>" defer></script>
</body>
</html>
