<?php
// admin/hr_payslip.php — A printable A5 payslip for one person and month (owner only). Paid months print what was paid.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
require_once '../config/hr_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$staff = getStaff((int)($_GET['staff'] ?? 0));
$ym    = (string)($_GET['ym'] ?? date('Y-m'));
if (!$staff || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) { http_response_code(404); exit('Payslip not found.'); }
$l     = salaryLine($staff, $ym, date('Y-m-d H:i:s'));
$store = settings();
$rs    = fn($n) => 'Rs ' . number_format((float)$n);
$branchName = $staff['branch_id'] ? (string)db()->query('SELECT name FROM branches WHERE id = ' . (int)$staff['branch_id'])->fetchColumn() : '';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Payslip · <?= htmlspecialchars($staff['full_name']) ?> · <?= date('F Y', strtotime("$ym-01")) ?></title>
<style>
@page{size:A5;margin:10mm}
*{box-sizing:border-box}
body{margin:0;background:#eee;font-family:system-ui,-apple-system,'Segoe UI',sans-serif;color:#1d1b16}
.slip{width:min(148mm,calc(100% - 24px));min-height:200mm;margin:16px auto;background:#fff;padding:12mm 11mm;box-shadow:0 4px 18px rgba(0,0,0,.12)}
header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;border-bottom:2px solid #1d1b16;padding-bottom:10px;margin-bottom:12px}
header img{max-height:48px;max-width:120px}
h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
.muted{color:#6c675a;font-size:12.5px}
.who{display:grid;grid-template-columns:1fr 1fr;gap:4px 14px;font-size:13px;margin-bottom:12px}
.who b{display:block;font-size:11px;color:#6c675a;font-weight:600;text-transform:uppercase;letter-spacing:.4px}
table{width:100%;border-collapse:collapse;font-size:13.5px}
td{padding:6px 0;border-bottom:1px dashed #d8cdb6}
td:last-child{text-align:right;font-variant-numeric:tabular-nums}
tr.minus td:last-child{color:#b4261c}
tr.net td{border-top:2px solid #1d1b16;border-bottom:0;font-size:17px;font-weight:800;padding-top:10px}
.days{font-size:12.5px;color:#5d584c;margin:10px 0 0}
.info{font-size:12px;color:#5d584c;margin-top:8px}
.paid{margin-top:12px;font-size:13px;font-weight:700}
.draft{color:#b4261c}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-top:38px;font-size:12px;color:#5d584c}
.sign span{border-top:1px solid #1d1b16;padding-top:4px;display:block}
.bar{max-width:min(148mm,calc(100% - 24px));margin:12px auto 0;display:flex;gap:8px;justify-content:flex-end}
.bar button{min-height:44px;padding:0 18px;border-radius:10px;border:0;background:#1d1b16;color:#fff;font:inherit;font-weight:700;cursor:pointer}
@media print{body{background:#fff}.slip{margin:0;box-shadow:none;width:auto;min-height:0;padding:0}.bar{display:none}}
</style>
</head>
<body>
<div class="bar"><button type="button" onclick="window.print()">Print payslip</button></div>
<main class="slip">
  <header>
    <div><h1>Payslip</h1><div class="muted"><?= date('F Y', strtotime("$ym-01")) ?></div></div>
    <div style="text-align:right">
      <?php if (!empty($store['store_logo'])): ?><img src="../<?= htmlspecialchars($store['store_logo']) ?>" alt=""><?php endif; ?>
      <div><b><?= htmlspecialchars($store['store_name'] ?? 'Restaurant') ?></b></div>
      <?php if ($branchName): ?><div class="muted"><?= htmlspecialchars($branchName) ?></div><?php endif; ?>
    </div>
  </header>
  <div class="who">
    <div><b>Name</b><?= htmlspecialchars($staff['full_name']) ?><?= $staff['father_name'] ? ' s/o ' . htmlspecialchars($staff['father_name']) : '' ?></div>
    <div><b>Role</b><?= HR_ROLE_LABELS[$staff['role']] ?></div>
    <div><b>CNIC</b><?= maskCnic($staff['cnic']) ?: '—' ?></div>
    <div><b>Joined</b><?= $staff['joined_on'] ? date('j M Y', strtotime($staff['joined_on'])) : '—' ?></div>
  </div>
  <table>
    <tr><td>Monthly salary<?= $l['employed_days'] < $l['days_in_month'] ? ' (' . $l['employed_days'] . ' days employed)' : '' ?></td><td><?= $rs($l['base']) ?></td></tr>
    <?php if ($l['bonus'] > 0): ?><tr><td>Bonus</td><td>+ <?= $rs($l['bonus']) ?></td></tr><?php endif; ?>
    <tr class="minus"><td>Deduction for unpaid days (<?= $l['unpaid'] ?>)</td><td>− <?= $rs($l['deduction']) ?></td></tr>
    <?php if ($l['advances'] > 0): ?><tr class="minus"><td>Advance recovered</td><td>− <?= $rs($l['advances']) ?></td></tr><?php endif; ?>
    <tr class="net"><td>Net pay</td><td><?= $rs($l['net']) ?></td></tr>
  </table>
  <p class="days">Present <?= $l['present'] ?> day<?= $l['present'] === 1 ? '' : 's' ?><?= $l['late_days'] ? ' (' . $l['late_days'] . ' late, ' . $l['late_minutes'] . ' min)' : '' ?> · absent <?= $l['absent'] ?> · leave <?= $l['leave'] ?> · off <?= $l['off'] ?> · paid leave used <?= $l['covered'] ?> of <?= $l['allowance'] ?></p>
  <?php if ($l['commission'] > 0 || $l['tips'] > 0): ?><p class="info">Paid separately this month: <?= $l['commission'] > 0 ? 'commission ' . $rs($l['commission']) : '' ?><?= $l['commission'] > 0 && $l['tips'] > 0 ? ', ' : '' ?><?= $l['tips'] > 0 ? 'tips ' . $rs($l['tips']) : '' ?>.</p><?php endif; ?>
  <?php if ($l['status'] === 'paid'): ?>
    <p class="paid">Paid on <?= date('j M Y', strtotime($l['paid_at'])) ?> by <?= HR_PAY_METHODS[$l['paid_method']] ?? '' ?></p>
  <?php else: ?>
    <p class="paid draft">Not paid yet: this is a preview.</p>
  <?php endif; ?>
  <div class="sign"><span>Received by</span><span>For <?= htmlspecialchars($store['store_name'] ?? 'the restaurant') ?></span></div>
</main>
</body>
</html>
