<?php
// admin/hr_salary.php — HR › Salary (owner only): the month's salary sheet, advances, marking paid, payslips.
$activePage = 'hr';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
require_once '../config/hr_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$ym     = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['m'] ?? $_POST['m'] ?? '')) ? (string)($_GET['m'] ?? $_POST['m']) : date('Y-m');
$branch = (int)($_GET['branch'] ?? $_POST['branch'] ?? 0) ?: null;
$back   = 'hr_salary.php?m=' . $ym . ($branch ? '&branch=' . $branch : '');
$msg = ''; $msgType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $sid = (int)($_POST['staff_id'] ?? 0);
    try {
        if ($action === 'save' || $action === 'pay') {
            $ded = trim((string)($_POST['deduction'] ?? ''));
            saveSalaryMonth($sid, $ym, (float)($_POST['bonus'] ?? 0), $ded === '' ? null : (float)$ded);
            if ($action === 'pay') markSalaryPaid($sid, $ym, (string)($_POST['method'] ?? ''), 'owner', date('Y-m-d H:i:s'));
        } elseif ($action === 'reopen') {
            reopenSalary($sid, $ym, (string)($_POST['reason'] ?? ''), 'owner');
        } elseif ($action === 'delete_advance') {
            deleteAdvance((int)($_POST['advance_id'] ?? 0), 'owner');
        } elseif ($action === 'advance') {
            addAdvance($sid, (float)($_POST['amount'] ?? 0), (string)($_POST['given_on'] ?? ''), (string)($_POST['note'] ?? ''), (int)($_POST['months'] ?? 1), 'owner');
        }
        header('Location: ' . $back . '&saved=' . urlencode($action)); exit;
    } catch (HrError $e) { $msg = $e->getMessage(); $msgType = 'err'; }
}
if (isset($_GET['saved'])) { $msg = ['pay' => 'Marked as paid.', 'reopen' => 'Month reopened.', 'advance' => 'Advance saved.', 'delete_advance' => 'Advance removed.'][$_GET['saved']] ?? 'Saved.'; $msgType = 'ok'; }

$now      = date('Y-m-d H:i:s');
$sheet    = salarySheet($ym, $branch, $now);
$branches = getActiveBranches();
$rs = fn($n) => 'Rs ' . number_format((float)$n);
$totNet = array_sum(array_map(fn($r) => $r['line']['net'], $sheet));
$totPaid = array_sum(array_map(fn($r) => $r['line']['status'] === 'paid' ? $r['line']['net'] : 0, $sheet));
$prev = date('Y-m', strtotime("$ym-01 -1 month"));
$next = date('Y-m', strtotime("$ym-01 +1 month"));
$q = fn(string $m) => 'hr_salary.php?m=' . $m . ($branch ? '&branch=' . $branch : '');
require '_layout.php';
?>
<h2 class="pg-h">HR</h2>
<nav class="hr-tabs" aria-label="HR sections">
  <a class="settings-tab" href="hr.php">Staff</a>
  <a class="settings-tab" href="hr_attendance.php?m=<?= $ym ?>">Attendance</a>
  <a class="settings-tab active" href="hr_salary.php" aria-current="page">Salary</a>
</nav>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin:0 0 14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<form class="hr-filter" method="get">
  <a class="btn-g" href="<?= $q($prev) ?>" aria-label="Previous month">‹</a>
  <input class="fi" type="month" name="m" value="<?= $ym ?>" aria-label="Month">
  <a class="btn-g" href="<?= $q($next) ?>" aria-label="Next month">›</a>
  <?php if ($branches): ?><select class="fi" name="branch" aria-label="Branch"><option value="">All branches</option><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $branch === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
  <button class="btn-g" type="submit">Show</button>
</form>

<div class="sal-tiles">
  <div class="set-card"><small>Salaries this month</small><b><?= $rs($totNet) ?></b></div>
  <div class="set-card"><small>Paid so far</small><b><?= $rs($totPaid) ?></b></div>
  <div class="set-card"><small>Still to pay</small><b><?= $rs($totNet - $totPaid) ?></b></div>
</div>
<p class="sal-note">Days not worked use each person's paid leave first. The suggested deduction is salary ÷ 30 for each day beyond it. Change it if you want, then mark paid.</p>

<?php if (!$sheet): ?>
  <div class="set-card" style="color:var(--text2)">Nobody worked here this month.</div>
<?php else: ?>
<div class="set-card sal-wrap">
  <table class="ot sal-table">
    <thead><tr><th>Name</th><th>Salary</th><th>Days</th><th>Not worked</th><th>Advances</th><th>Bonus</th><th>Deduction</th><th>Net pay</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($sheet as $r): $s = $r['staff']; $l = $r['line']; $sid = (int)$s['id']; $paid = $l['status'] === 'paid'; ?>
      <tr class="<?= $paid ? 'is-paid' : '' ?>">
        <td><a href="hr.php?edit=<?= $sid ?>"><b><?= htmlspecialchars($s['full_name']) ?></b></a><small><?= HR_ROLE_LABELS[$s['role']] ?></small>
          <?php if ($l['commission'] > 0 || $l['tips'] > 0): ?><small class="sal-info">Earned separately: <?= $l['commission'] > 0 ? 'commission ' . $rs($l['commission']) : '' ?><?= $l['commission'] > 0 && $l['tips'] > 0 ? ', ' : '' ?><?= $l['tips'] > 0 ? 'tips ' . $rs($l['tips']) : '' ?></small><?php endif; ?></td>
        <td><?= $rs($l['base']) ?><?php if ($l['employed_days'] < $l['days_in_month']): ?><small><?= $l['employed_days'] ?> days employed</small><?php endif; ?></td>
        <td><?= $l['present'] ?> present<?php if ($l['late_minutes']): ?><small><?= $l['late_days'] ?> late · <?= $l['late_minutes'] ?> min</small><?php endif; ?></td>
        <td><?= $l['absent'] ?> absent · <?= $l['leave'] ?> leave<small><?= $l['covered'] ?> of <?= $l['allowance'] ?> paid leave used<?= $l['unpaid'] ? ' · <b class="sal-unpaid">' . $l['unpaid'] . ' unpaid</b>' : '' ?></small></td>
        <td><?= $l['advances'] ? $rs($l['advances']) : '—' ?></td>
        <?php if ($paid): ?>
          <td><?= $rs($l['bonus']) ?></td><td><?= $rs($l['deduction']) ?></td>
          <td><b><?= $rs($l['net']) ?></b><small class="sal-paid">Paid <?= date('j M', strtotime($l['paid_at'])) ?> · <?= HR_PAY_METHODS[$l['paid_method']] ?? '' ?></small></td>
          <td class="sal-act">
            <a class="btn-g" href="hr_payslip.php?staff=<?= $sid ?>&ym=<?= $ym ?>" target="_blank" rel="noopener">Payslip</a>
            <form method="post" class="sal-reopen">
              <input type="hidden" name="m" value="<?= $ym ?>"><input type="hidden" name="branch" value="<?= (int)$branch ?>"><input type="hidden" name="staff_id" value="<?= $sid ?>"><input type="hidden" name="action" value="reopen">
              <input class="fi" name="reason" required maxlength="120" placeholder="Why reopen?" aria-label="Why reopen <?= htmlspecialchars($s['full_name']) ?>'s salary">
              <button class="btn-g" type="submit">Reopen</button>
            </form>
          </td>
        <?php else: ?>
          <td><input class="fi sal-in" form="sf<?= $sid ?>" name="bonus" type="number" min="0" step="50" value="<?= (float)$l['bonus'] ?: '' ?>" placeholder="0" aria-label="Bonus for <?= htmlspecialchars($s['full_name']) ?>"></td>
          <td><input class="fi sal-in" form="sf<?= $sid ?>" name="deduction" type="number" min="0" step="50" value="<?= $l['deduction_set'] ? (float)$l['deduction'] : '' ?>" placeholder="<?= (float)$l['suggested'] ?>" aria-label="Deduction for <?= htmlspecialchars($s['full_name']) ?>">
            <small>Suggested <?= $rs($l['suggested']) ?></small></td>
          <td><b><?= $rs($l['net']) ?></b></td>
          <td class="sal-act">
            <form method="post" id="sf<?= $sid ?>" data-confirm="Paying <?= htmlspecialchars($s['full_name']) ?> <?= $rs($l['net']) ?> for <?= date('F Y', strtotime("$ym-01")) ?>. The month is then locked." data-confirm-title="Mark as paid?" data-confirm-ok="Mark paid">
              <input type="hidden" name="m" value="<?= $ym ?>"><input type="hidden" name="branch" value="<?= (int)$branch ?>"><input type="hidden" name="staff_id" value="<?= $sid ?>">
              <button class="btn-g" type="submit" name="action" value="save" data-confirm="">Save</button>
              <select class="fi" name="method" aria-label="Paid by"><?php foreach (HR_PAY_METHODS as $k => $label): ?><option value="<?= $k ?>"><?= $label ?></option><?php endforeach; ?></select>
              <button class="btn-p" type="submit" name="action" value="pay">Mark paid</button>
            </form>
            <a class="sal-slip" href="hr_payslip.php?staff=<?= $sid ?>&ym=<?= $ym ?>" target="_blank" rel="noopener">Preview payslip</a>
          </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<section class="set-card sal-adv">
  <h3>Give an advance</h3>
  <form method="post" class="hr-filter">
    <input type="hidden" name="action" value="advance"><input type="hidden" name="m" value="<?= $ym ?>"><input type="hidden" name="branch" value="<?= (int)$branch ?>">
    <select class="fi" name="staff_id" required aria-label="Who"><option value="">Who?</option><?php foreach ($sheet as $r): ?><option value="<?= (int)$r['staff']['id'] ?>"><?= htmlspecialchars($r['staff']['full_name']) ?></option><?php endforeach; ?></select>
    <input class="fi" name="amount" type="number" min="1" step="50" required placeholder="Amount (Rs)" aria-label="Amount">
    <input class="fi" name="given_on" type="date" required value="<?= date('Y-m-d') ?>" aria-label="Date given">
    <select class="fi" name="months" aria-label="Take back over"><?php foreach ([1, 2, 3, 4, 6, 12] as $n): ?><option value="<?= $n ?>"><?= $n === 1 ? 'Take back this month' : "Over $n months" ?></option><?php endforeach; ?></select>
    <input class="fi" name="note" maxlength="160" placeholder="Note (optional)" aria-label="Note">
    <button class="btn-p" type="submit">Save advance</button>
  </form>
  <small class="sal-note">Advances are not taken from the till drawer. If you pay one from the till, record it in Cash as a payout.</small>
  <?php $monthAdv = monthAdvances($ym); if ($monthAdv): ?>
  <h3 style="margin-top:14px">Advances taken back in <?= date('F', strtotime("$ym-01")) ?></h3>
  <ul class="sal-advlist">
    <?php foreach ($monthAdv as $a): ?>
      <li><span><b><?= htmlspecialchars($a['full_name']) ?></b> · <?= $rs($a['amount']) ?> given <?= date('j M', strtotime($a['given_on'])) ?><?= (int)$a['months'] > 1 ? ' · part ' . $a['part'] . ' of ' . (int)$a['months'] : '' ?><?= $a['note'] ? ' · ' . htmlspecialchars($a['note']) : '' ?></span>
        <b><?= $rs($a['share']) ?></b>
        <form method="post" data-confirm="It stops being taken from their salary." data-confirm-title="Remove this advance?" data-confirm-ok="Remove" data-danger>
          <input type="hidden" name="action" value="delete_advance"><input type="hidden" name="advance_id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="m" value="<?= $ym ?>"><input type="hidden" name="branch" value="<?= (int)$branch ?>">
          <button class="btn-g" type="submit">Remove</button></form></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php endif; ?>

<style>
.hr-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:12px 0 16px}
.hr-tabs a{text-decoration:none}
.hr-filter{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;align-items:center}
.hr-filter .fi{width:auto;flex:0 1 190px}
.sal-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:10px}
.sal-tiles small{display:block;color:var(--text2)}
.sal-tiles b{font-family:var(--disp);font-weight:400;font-size:28px}
.sal-note{color:var(--text3);font-size:13px;margin:0 0 12px;display:block}
.sal-wrap{padding:0;overflow-x:auto}
.sal-table{min-width:1080px}
.sal-table td{vertical-align:top}
.sal-table td small{display:block;color:var(--text3);font-size:12px;margin-top:2px}
.sal-table td a{color:inherit;text-decoration:none}
.sal-table tr.is-paid{background:color-mix(in srgb,var(--st-good-soft) 45%,transparent)}
.sal-info{color:var(--text2)!important}
.sal-unpaid{color:var(--st-bad)}
.sal-paid{color:var(--st-good)!important;font-weight:700}
.sal-in{width:100px;min-height:40px}
.sal-act form{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.sal-act .fi{width:auto;min-height:40px}
.sal-slip{display:inline-block;margin-top:6px;font-size:13px;color:var(--text2)!important;text-decoration:underline!important}
.sal-reopen{margin-top:6px}
.sal-reopen .fi{width:140px}
.sal-adv{margin-top:14px}
.sal-adv h3{margin:0 0 10px}
.sal-advlist{list-style:none;margin:0;padding:0}
.sal-advlist li{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;padding:8px 0;border-top:1px solid var(--border)}
.sal-advlist li span{flex:1 1 240px}
</style>
<?php require '_layout_end.php'; ?>
