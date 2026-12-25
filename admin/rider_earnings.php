<?php
$activePage = 'riders';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$s               = settings();
$ratePerDelivery = (float)($s['rider_per_delivery_rate'] ?? 100);

// ── Filters ───────────────────────────────────────────────────
$filterRider = (int)($_GET['rider_id'] ?? 0);
$filterRange = $_GET['range'] ?? 'this_month';

switch ($filterRange) {
    case 'today':
        $dateFrom = date('Y-m-d');
        $dateTo   = date('Y-m-d');
        break;
    case 'yesterday':
        $dateFrom = date('Y-m-d', strtotime('-1 day'));
        $dateTo   = $dateFrom;
        break;
    case 'this_week':
        $dateFrom = date('Y-m-d', strtotime('monday this week'));
        $dateTo   = date('Y-m-d');
        break;
    case 'last_week':
        $dateFrom = date('Y-m-d', strtotime('monday last week'));
        $dateTo   = date('Y-m-d', strtotime('sunday last week'));
        break;
    case 'last_month':
        $dateFrom = date('Y-m-01', strtotime('first day of last month'));
        $dateTo   = date('Y-m-t',  strtotime('last day of last month'));
        break;
    case 'custom':
        $dateFrom = $_GET['from'] ?? date('Y-m-01');
        $dateTo   = $_GET['to']   ?? date('Y-m-d');
        break;
    default: // this_month
        $dateFrom = date('Y-m-01');
        $dateTo   = date('Y-m-d');
}

// ── Load all riders ───────────────────────────────────────────
$allRiders = db()->query("SELECT id, name, phone, vehicle_type, branch_id FROM riders WHERE active=1 ORDER BY name")->fetchAll();
$riderIndex = array_column($allRiders, null, 'id');

// ── Earnings query ────────────────────────────────────────────
$where    = "WHERE DATE(rd.assigned_at) BETWEEN :from AND :to";
$params   = [':from' => $dateFrom, ':to' => $dateTo];
if ($filterRider > 0) {
    $where  .= " AND rd.rider_id = :rid";
    $params[':rid'] = $filterRider;
}

$earningsStmt = db()->prepare("
    SELECT
        rd.rider_id,
        COUNT(CASE WHEN rd.delivered_at IS NOT NULL THEN 1 END) AS deliveries,
        COUNT(CASE WHEN rd.rejected_at  IS NOT NULL THEN 1 END) AS rejections,
        SUM(CASE WHEN rd.delivered_at IS NOT NULL THEN rd.earning ELSE 0 END) AS total_earning,
        MIN(rd.assigned_at) AS first_at,
        MAX(COALESCE(rd.delivered_at, rd.rejected_at)) AS last_at
    FROM rider_deliveries rd
    $where
    GROUP BY rd.rider_id
    ORDER BY total_earning DESC
");
$earningsStmt->execute($params);
$earningsRows = $earningsStmt->fetchAll();

// Build summary per rider
$summaries = [];
$grandTotal = 0;
$grandDeliveries = 0;

foreach ($earningsRows as $row) {
    $rid = (int)$row['rider_id'];
    $rider = $riderIndex[$rid] ?? null;
    if (!$rider) continue;

    $summaries[] = [
        'id'          => $rid,
        'name'        => $rider['name'],
        'phone'       => $rider['phone'],
        'vehicle'     => $rider['vehicle_type'] ?? '—',
        'deliveries'  => (int)$row['deliveries'],
        'rejections'  => (int)$row['rejections'],
        'earning'     => (float)$row['total_earning'],
        'first_at'    => $row['first_at'],
        'last_at'     => $row['last_at'],
    ];
    $grandTotal      += (float)$row['total_earning'];
    $grandDeliveries += (int)$row['deliveries'];
}

// ── Daily breakdown for selected rider ───────────────────────
$dailyRows = [];
if ($filterRider > 0) {
    $dStmt = db()->prepare("
        SELECT
            DATE(rd.assigned_at) AS day,
            COUNT(CASE WHEN rd.delivered_at IS NOT NULL THEN 1 END) AS deliveries,
            COUNT(CASE WHEN rd.rejected_at  IS NOT NULL THEN 1 END) AS rejections,
            SUM(CASE WHEN rd.delivered_at IS NOT NULL THEN rd.earning ELSE 0 END) AS earning
        FROM rider_deliveries rd
        WHERE rd.rider_id = :rid
          AND DATE(rd.assigned_at) BETWEEN :from AND :to
        GROUP BY DATE(rd.assigned_at)
        ORDER BY day DESC
    ");
    $dStmt->execute([':rid' => $filterRider, ':from' => $dateFrom, ':to' => $dateTo]);
    $dailyRows = $dStmt->fetchAll();
}

// ── Recent deliveries for selected rider ─────────────────────
$recentRows = [];
if ($filterRider > 0) {
    $rStmt = db()->prepare("
        SELECT rd.*, o.customer_name, o.guest_name, o.customer_address, o.total AS order_total
        FROM rider_deliveries rd
        LEFT JOIN orders o ON o.id = rd.order_id
        WHERE rd.rider_id = :rid
          AND DATE(rd.assigned_at) BETWEEN :from AND :to
        ORDER BY rd.id DESC
        LIMIT 50
    ");
    $rStmt->execute([':rid' => $filterRider, ':from' => $dateFrom, ':to' => $dateTo]);
    $recentRows = $rStmt->fetchAll();
}

// Range label for display
$rangeLabels = [
    'today'      => 'Today',
    'yesterday'  => 'Yesterday',
    'this_week'  => 'This Week',
    'last_week'  => 'Last Week',
    'this_month' => 'This Month',
    'last_month' => 'Last Month',
    'custom'     => date('d M', strtotime($dateFrom)) . ' – ' . date('d M Y', strtotime($dateTo)),
];
$rangeLabel = $rangeLabels[$filterRange] ?? $filterRange;

require '_layout.php';
?>

<style>
.er-filter-bar{background:#fff;border:1px solid var(--border);border-radius:10px;padding:14px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.er-filter-bar select,.er-filter-bar input{padding:7px 10px;border:1.5px solid var(--border);border-radius:7px;font-size:13px;background:#fff;color:var(--text1)}
.er-filter-bar label{font-size:12px;font-weight:600;color:var(--text2)}
.er-table{width:100%;border-collapse:collapse;font-size:13px}
.er-table th{background:var(--bg3);padding:10px 14px;text-align:left;font-size:11.5px;font-weight:700;color:var(--text2);text-transform:uppercase;letter-spacing:.04em;border-bottom:2px solid var(--border)}
.er-table td{padding:11px 14px;border-bottom:1px solid var(--border);vertical-align:middle}
.er-table tr:hover td{background:var(--bg3)}
.er-table tfoot td{font-weight:700;background:var(--bg3);border-top:2px solid var(--border);font-size:13.5px}
.earn-chip{display:inline-block;background:var(--greenl);color:var(--green);font-weight:700;padding:3px 10px;border-radius:8px;font-size:12.5px}
.rej-chip{display:inline-block;background:var(--st-bad-soft);color:var(--st-bad);font-weight:700;padding:3px 10px;border-radius:8px;font-size:12.5px}
.daily-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px;margin-bottom:18px}
.day-card{background:#fff;border-radius:10px;padding:12px;border:1px solid var(--border);text-align:center}
.day-card-val{font-size:18px;font-weight:700;color:var(--primary)}
.day-card-sub{font-size:10.5px;color:var(--text3);margin-top:3px}
</style>

<!-- Header -->
<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px">
  <div>
    <h2 class="pg-h">Rider Earnings Report</h2>
    <div style="font-size:13px;color:var(--text3)"><?= $rangeLabel ?> · Rs <?= number_format($ratePerDelivery) ?> per delivery</div>
  </div>
  <a href="riders.php" style="font-size:13px;color:var(--primary);font-weight:600;text-decoration:none">← Back to Riders</a>
</div>

<!-- Filters -->
<form method="GET" class="er-filter-bar">
  <div>
    <label>Period</label><br>
    <select name="range" onchange="this.form.submit()">
      <?php foreach (['today'=>'Today','yesterday'=>'Yesterday','this_week'=>'This Week','last_week'=>'Last Week','this_month'=>'This Month','last_month'=>'Last Month','custom'=>'Custom Range'] as $val=>$lbl): ?>
        <option value="<?= $val ?>" <?= $filterRange===$val?'selected':'' ?>><?= $lbl ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($filterRange === 'custom'): ?>
  <div>
    <label>From</label><br>
    <input type="date" name="from" value="<?= htmlspecialchars($dateFrom) ?>">
  </div>
  <div>
    <label>To</label><br>
    <input type="date" name="to" value="<?= htmlspecialchars($dateTo) ?>">
  </div>
  <?php endif; ?>
  <div>
    <label>Rider</label><br>
    <select name="rider_id" onchange="this.form.submit()">
      <option value="0">All Riders</option>
      <?php foreach ($allRiders as $r): ?>
        <option value="<?= $r['id'] ?>" <?= $filterRider===(int)$r['id']?'selected':'' ?>><?= htmlspecialchars($r['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($filterRange === 'custom'): ?>
    <button type="submit" class="btn-g" style="margin-top:16px">Apply</button>
  <?php endif; ?>
</form>

<!-- Grand totals -->
<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:18px">
  <div class="set-card" style="text-align:center;padding:18px">
    <div style="font-size:28px;font-weight:800;color:var(--green)">Rs <?= number_format($grandTotal) ?></div>
    <div style="font-size:12px;color:var(--text3);margin-top:4px">Total Payout Due</div>
  </div>
  <div class="set-card" style="text-align:center;padding:18px">
    <div style="font-size:28px;font-weight:800;color:var(--primary)"><?= $grandDeliveries ?></div>
    <div style="font-size:12px;color:var(--text3);margin-top:4px">Total Deliveries</div>
  </div>
  <div class="set-card" style="text-align:center;padding:18px">
    <div style="font-size:28px;font-weight:800;color:var(--blue)"><?= count($summaries) ?></div>
    <div style="font-size:12px;color:var(--text3);margin-top:4px">Active Riders</div>
  </div>
</div>

<!-- Rider summary table -->
<?php if (empty($summaries)): ?>
  <div class="set-card" style="text-align:center;padding:40px;color:var(--text3)">
    <div style="font-size:36px;margin-bottom:10px"></div>
    <div style="font-size:14px;font-weight:600">No deliveries in this period</div>
  </div>
<?php else: ?>
<div class="set-card" style="padding:0;overflow:hidden;margin-bottom:18px">
  <table class="er-table">
    <thead>
      <tr>
        <th>Rider</th>
        <th>Vehicle</th>
        <th style="text-align:center">Deliveries</th>
        <th style="text-align:center">Rejections</th>
        <th style="text-align:right">Earnings</th>
        <th style="text-align:center">Action</th>
      </tr>
    </thead>
    <tbody data-pager="25" data-pager-fit>
      <?php foreach ($summaries as $row): ?>
      <tr>
        <td>
          <div style="font-weight:700"><?= htmlspecialchars($row['name']) ?></div>
          <div style="font-size:11.5px;color:var(--text3)"><?= htmlspecialchars($row['phone']) ?></div>
        </td>
        <td style="color:var(--text2)"><?= htmlspecialchars($row['vehicle']) ?></td>
        <td style="text-align:center"><span class="earn-chip"><?= $row['deliveries'] ?></span></td>
        <td style="text-align:center">
          <?php if ($row['rejections'] > 0): ?>
            <span class="rej-chip"><?= $row['rejections'] ?></span>
          <?php else: ?>
            <span style="color:var(--text3);font-size:12px">—</span>
          <?php endif; ?>
        </td>
        <td style="text-align:right;font-weight:700;font-size:14px;color:var(--green)">Rs <?= number_format($row['earning']) ?></td>
        <td style="text-align:center">
          <a href="?range=<?= urlencode($filterRange) ?>&rider_id=<?= $row['id'] ?><?= $filterRange==='custom'?'&from='.urlencode($dateFrom).'&to='.urlencode($dateTo):'' ?>"
             style="font-size:12px;color:var(--primary);font-weight:600;text-decoration:none;background:var(--pl);padding:5px 12px;border-radius:7px">
            Details
          </a>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr>
        <td colspan="2" style="color:var(--text2)">Total — <?= count($summaries) ?> rider<?= count($summaries)>1?'s':'' ?></td>
        <td style="text-align:center"><?= $grandDeliveries ?></td>
        <td></td>
        <td style="text-align:right;color:var(--green)">Rs <?= number_format($grandTotal) ?></td>
        <td></td>
      </tr>
    </tfoot>
  </table>
</div>
<?php endif; ?>

<!-- Per-rider daily breakdown (shown when a single rider is selected) -->
<?php if ($filterRider > 0 && !empty($dailyRows)):
  $selectedRiderName = $riderIndex[$filterRider]['name'] ?? 'Rider';
?>
<div style="font-size:15px;font-weight:700;margin-bottom:12px">Daily Breakdown — <?= htmlspecialchars($selectedRiderName) ?></div>
<div class="daily-grid">
  <?php foreach ($dailyRows as $d): ?>
  <div class="day-card">
    <div style="font-size:11.5px;color:var(--text3);margin-bottom:6px"><?= date('D, d M', strtotime($d['day'])) ?></div>
    <div class="day-card-val">Rs <?= number_format($d['earning']) ?></div>
    <div class="day-card-sub"><?= $d['deliveries'] ?> deliver<?= $d['deliveries']!=1?'ies':'y' ?></div>
    <?php if ($d['rejections'] > 0): ?>
      <div style="font-size:10px;color:var(--st-bad);margin-top:2px"><?= $d['rejections'] ?> rejected</div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<!-- Recent delivery list -->
<div style="font-size:15px;font-weight:700;margin-bottom:12px">Recent Deliveries</div>
<div class="set-card" style="padding:0;overflow:hidden">
  <table class="er-table">
    <thead>
      <tr>
        <th>Order</th>
        <th>Customer</th>
        <th>Address</th>
        <th>Assigned</th>
        <th>Result</th>
        <th style="text-align:right">Pay</th>
      </tr>
    </thead>
    <tbody data-pager="25" data-pager-fit>
      <?php foreach ($recentRows as $d):
        $isDelivered = !empty($d['delivered_at']);
        $isRejected  = !empty($d['rejected_at']);
        $custName    = $d['customer_name'] ?: $d['guest_name'] ?: 'Customer';
      ?>
      <tr>
        <td style="font-family:monospace;font-weight:600;color:var(--blue)"><?= htmlspecialchars($d['order_id']) ?></td>
        <td style="font-weight:500"><?= htmlspecialchars($custName) ?></td>
        <td style="font-size:11.5px;color:var(--text2);max-width:150px"><?= htmlspecialchars($d['customer_address'] ?? '—') ?></td>
        <td style="font-size:11.5px;color:var(--text3);white-space:nowrap"><?= date('d M, g:i A', strtotime($d['assigned_at'])) ?></td>
        <td>
          <?php if ($isDelivered): ?>
            <span style="background:var(--greenl);color:var(--green);font-size:11px;font-weight:700;padding:2px 8px;border-radius:8px">Delivered</span>
          <?php elseif ($isRejected): ?>
            <span style="background:var(--st-bad-soft);color:var(--st-bad);font-size:11px;font-weight:700;padding:2px 8px;border-radius:8px">✕ <?= htmlspecialchars($d['reject_reason'] ?? 'Rejected') ?></span>
          <?php endif; ?>
        </td>
        <td style="text-align:right;font-weight:700;color:<?= $isDelivered?'var(--green)':'var(--text3)' ?>">
          <?= $isDelivered ? 'Rs '.number_format($d['earning']) : '—' ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- Print / Export hint -->
<div style="margin-top:18px;padding:12px 16px;background:var(--bg3);border-radius:8px;font-size:12.5px;color:var(--text2)">
  To export: use <b>Ctrl+P → Save as PDF</b> for a printable payout sheet.
</div>

<script src="../js/pager.js?v=<?= filemtime(__DIR__ . '/../js/pager.js') ?>" defer></script>
