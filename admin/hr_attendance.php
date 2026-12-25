<?php
// admin/hr_attendance.php — HR › Attendance (owner only): a month grid of everyone's days, and fixing a day.
$activePage = 'hr';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/hr_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$ym     = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['m'] ?? $_POST['m'] ?? '')) ? (string)($_GET['m'] ?? $_POST['m']) : date('Y-m');
$branch = (int)($_GET['branch'] ?? $_POST['branch'] ?? 0) ?: null;
$msg = ''; $msgType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'day') {
    try {
        setAttendanceDay((int)$_POST['staff_id'], (string)$_POST['date'], (string)$_POST['status'], trim((string)($_POST['in'] ?? '')) ?: null,
                         trim((string)($_POST['out'] ?? '')) ?: null, (string)($_POST['reason'] ?? ''), 'owner');
        header('Location: hr_attendance.php?m=' . $ym . ($branch ? '&branch=' . $branch : '') . '&saved=1'); exit;
    } catch (HrError $e) { $msg = $e->getMessage(); $msgType = 'err'; }
}
if (isset($_GET['saved'])) { $msg = 'Day saved.'; $msgType = 'ok'; }

$now      = date('Y-m-d H:i:s');
$month    = attendanceMonth($ym, $branch, $now);
$branches = getActiveBranches();
$days     = $month ? array_keys($month[0]['days']) : array_map(fn($d) => sprintf('%s-%02d', $ym, $d), range(1, (int)date('t', strtotime("$ym-01"))));
$CELL = ['present' => ['P', 'Present'], 'late' => ['L', 'Late'], 'leave' => ['V', 'Leave'], 'absent' => ['A', 'Absent'], 'off' => ['O', 'Off'],
         'not_yet' => ['·', 'Not yet'], 'not_employed' => ['', 'Not working here']];
$prev = date('Y-m', strtotime("$ym-01 -1 month"));
$next = date('Y-m', strtotime("$ym-01 +1 month"));
$q = fn(string $m) => 'hr_attendance.php?m=' . $m . ($branch ? '&branch=' . $branch : '');
require '_layout.php';
?>
<h2 class="pg-h">HR</h2>
<nav class="hr-tabs" aria-label="HR sections">
  <a class="settings-tab" href="hr.php">Staff</a>
  <a class="settings-tab active" href="hr_attendance.php" aria-current="page">Attendance</a>
  <a class="settings-tab" href="hr_salary.php?m=<?= $ym ?>">Salary</a>
</nav>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin:0 0 14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<form class="hr-filter" method="get">
  <a class="btn-g" href="<?= $q($prev) ?>" aria-label="Previous month">‹</a>
  <input class="fi" type="month" name="m" value="<?= $ym ?>" aria-label="Month">
  <a class="btn-g" href="<?= $q($next) ?>" aria-label="Next month">›</a>
  <?php if ($branches): ?><select class="fi" name="branch" aria-label="Branch"><option value="">All branches</option><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $branch === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
  <button class="btn-g" type="submit">Show</button>
</form>

<p class="at-legend" aria-label="Legend">
  <?php foreach (['present', 'late', 'leave', 'absent', 'off', 'not_yet'] as $k): ?><span class="at-c at-<?= $k ?>"><?= $CELL[$k][0] ?></span> <?= $CELL[$k][1] ?><?php endforeach; ?>
  <span class="at-tip">Tap a day to fix it. Staff clock in at the till.</span>
</p>

<?php if (!$month): ?>
  <div class="set-card" style="color:var(--text2)">Nobody worked here this month. Add staff on the Staff tab.</div>
<?php else: ?>
<div class="set-card at-wrap">
  <table class="at-grid">
    <thead><tr><th scope="col" class="at-name">Name</th>
      <?php foreach ($days as $d): $ts = strtotime($d); ?><th scope="col" class="<?= date('N', $ts) == 7 ? 'at-sun' : '' ?><?= $d === date('Y-m-d') ? ' at-today' : '' ?>"><?= date('j', $ts) ?><small><?= substr(date('D', $ts), 0, 2) ?></small></th><?php endforeach; ?>
      <th scope="col" title="Present">P</th><th scope="col" title="Late days">L</th><th scope="col" title="Absent">A</th><th scope="col" title="Leave">V</th>
    </tr></thead>
    <tbody>
    <?php foreach ($month as $r): $s = $r['staff']; $c = array_count_values(array_column($r['days'], 'status')); ?>
      <tr>
        <th scope="row" class="at-name"><a href="hr.php?edit=<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['full_name']) ?></a><small><?= HR_ROLE_LABELS[$s['role']] ?> · <?= substr($s['duty_start'], 0, 5) ?></small></th>
        <?php foreach ($r['days'] as $d => $x): $st = $x['status']; ?>
          <td><?php if ($st === 'not_employed'): ?><span class="at-c at-none"></span><?php else: ?>
            <button type="button" class="at-c at-<?= $st ?>" data-day='<?= htmlspecialchars(json_encode(['staff_id' => (int)$s['id'], 'name' => $s['full_name'], 'date' => $d, 'status' => $st, 'in' => $x['in'], 'out' => $x['out']]), ENT_QUOTES) ?>'
              title="<?= htmlspecialchars($s['full_name'] . ' · ' . date('j M', strtotime($d)) . ' · ' . $CELL[$st][1] . ($x['in'] ? ' · in ' . $x['in'] : '') . ($x['out'] ? ' · out ' . $x['out'] : '') . ($x['late'] ? ' · ' . $x['late'] . ' min late' : '') . ($x['note'] ? ' · ' . $x['note'] : '')) ?>"><?= $CELL[$st][0] ?></button>
          <?php endif; ?></td>
        <?php endforeach; ?>
        <td class="at-sum"><?= ($c['present'] ?? 0) + ($c['late'] ?? 0) ?></td><td class="at-sum"><?= $c['late'] ?? 0 ?></td><td class="at-sum"><?= $c['absent'] ?? 0 ?></td><td class="at-sum"><?= $c['leave'] ?? 0 ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<dialog class="ffd at-dlg" id="atDlg" aria-labelledby="atTitle">
  <form method="post">
    <h2 class="ffd-title" id="atTitle">Fix a day</h2>
    <p class="ffd-body" id="atWho"></p>
    <input type="hidden" name="action" value="day"><input type="hidden" name="m" value="<?= $ym ?>"><input type="hidden" name="branch" value="<?= (int)$branch ?>">
    <input type="hidden" name="staff_id" id="atStaff"><input type="hidden" name="date" id="atDate">
    <fieldset class="at-status"><legend class="fl">The day was</legend>
      <?php foreach (['present' => 'Present', 'leave' => 'Leave', 'absent' => 'Absent', 'off' => 'Off'] as $k => $label): ?><label><input type="radio" name="status" value="<?= $k ?>"> <?= $label ?></label><?php endforeach; ?>
    </fieldset>
    <div class="at-times"><label class="fl">In <input class="fi" type="time" name="in" id="atIn"></label><label class="fl">Out <input class="fi" type="time" name="out" id="atOut"></label></div>
    <label class="fl" for="atReason">Reason (kept in the log) *</label>
    <input class="fi" id="atReason" name="reason" required maxlength="160" placeholder="For example: forgot to clock in">
    <div class="ffd-actions"><button type="button" class="ffd-btn ffd-cancel" id="atCancel">Cancel</button><button class="ffd-btn ffd-ok" type="submit">Save day</button></div>
  </form>
</dialog>

<style>
.hr-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:12px 0 16px}
.hr-tabs a{text-decoration:none}
.hr-filter{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;align-items:center}
.hr-filter .fi{width:auto;flex:0 1 200px}
.at-legend{display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:0 0 12px;color:var(--text2);font-size:13.5px}
.at-tip{color:var(--text3)}
.at-wrap{padding:0;overflow:auto;max-height:70vh}
.at-grid{border-collapse:separate;border-spacing:0;font-size:13px;min-width:100%}
.at-grid th,.at-grid td{padding:3px 2px;text-align:center;border-bottom:1px solid var(--border);background:var(--bg2)}
.at-grid thead th{position:sticky;top:0;z-index:2;font-weight:800;min-width:30px;line-height:1.1}
.at-grid thead th small{display:block;font-weight:400;color:var(--text3);font-size:10.5px}
.at-grid .at-sun{color:var(--st-bad)}
.at-grid .at-today{box-shadow:inset 0 -3px 0 var(--accent)}
.at-name{position:sticky;left:0;z-index:1;text-align:left!important;padding:6px 10px!important;min-width:150px;max-width:190px;border-right:1px solid var(--border)}
thead .at-name{z-index:3}
.at-name a{font-weight:800;color:inherit;text-decoration:none;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.at-name small{display:block;color:var(--text3);font-weight:400}
.at-c{display:inline-grid;place-items:center;width:26px;height:26px;border-radius:7px;border:0;font:inherit;font-weight:800;font-size:12.5px;padding:0;cursor:pointer;color:var(--text)}
span.at-c{cursor:default}
.at-present{background:var(--st-good-soft);color:var(--st-good)}
.at-late{background:var(--st-warn-soft);color:var(--st-warn)}
.at-leave{background:var(--brand-soft,#e6eef5);color:var(--brand-ink)}
.at-absent{background:var(--st-bad-soft);color:var(--st-bad)}
.at-off{background:var(--bg3);color:var(--text2)}
.at-not_yet{background:transparent;color:var(--text3);border:1px dashed var(--border)}
.at-none{background:repeating-linear-gradient(45deg,transparent 0 4px,var(--bg3) 4px 6px);cursor:default}
.at-c:focus-visible{outline:3px solid var(--brand-ink);outline-offset:1px}
.at-sum{font-weight:800;min-width:30px}
.at-dlg{border:0;padding:22px;max-width:min(420px,calc(100vw - 32px))}
.at-dlg::backdrop{background:color-mix(in srgb,var(--night) 62%,transparent)}
.at-status{border:0;padding:0;margin:12px 0;display:flex;flex-wrap:wrap;gap:6px 16px}
.at-status label{display:flex;gap:6px;align-items:center;min-height:36px}
.at-times{display:flex;gap:10px;margin-bottom:10px}
.at-times label{flex:1}
</style>
<script>
(function () {
  const dlg = document.getElementById('atDlg');
  const times = () => { const p = dlg.querySelector('input[name=status]:checked')?.value === 'present'; dlg.querySelector('.at-times').hidden = !p; document.getElementById('atIn').required = p; };
  document.querySelector('.at-grid')?.addEventListener('click', e => {
    const b = e.target.closest('[data-day]');
    if (!b) return;
    const d = JSON.parse(b.dataset.day);
    document.getElementById('atStaff').value = d.staff_id;
    document.getElementById('atDate').value = d.date;
    document.getElementById('atWho').textContent = d.name + ' · ' + new Date(d.date + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' });
    const st = ['present', 'late'].includes(d.status) || d.status === 'not_yet' ? 'present' : d.status;
    dlg.querySelector(`input[name=status][value=${st === 'absent' ? 'absent' : st}]`).checked = true;
    document.getElementById('atIn').value = d.in || '';
    document.getElementById('atOut').value = d.out || '';
    document.getElementById('atReason').value = '';
    times();
    dlg.showModal();
  });
  dlg.addEventListener('change', times);
  document.getElementById('atCancel').addEventListener('click', () => dlg.close());
})();
</script>
<?php require '_layout_end.php'; ?>
