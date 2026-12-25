<?php
// admin/hr.php — HR (owner only): every staff member's profile, pictures, login and clock-in PIN.
// Attendance and Salary are the other two HR tabs (hr_attendance.php, hr_salary.php).
$activePage = 'hr';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/hr_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';
$form = null;   // what the owner typed, shown again when a save is refused
$pinRoleKind = fn(string $role) => $role === 'rider' ? 'rider' : (in_array($role, ['waiter', 'salesman'], true) ? 'floor' : 'staff');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'save') {
            $form = $_POST;
            db()->beginTransaction();
            $id   = saveStaff($_POST, $id ?: null);
            $p    = getStaff($id);
            $pin  = trim((string)($_POST['pin'] ?? ''));
            $kind = $pinRoleKind($p['role']);
            if ($kind === 'rider') {
                linkLogin($id, ['kind' => 'rider', 'pin' => $pin, 'vehicle_type' => $_POST['vehicle_type'] ?? '', 'vehicle_number' => $_POST['vehicle_number'] ?? '']);
            } elseif ($kind === 'floor') {
                linkLogin($id, ['kind' => 'floor', 'phone_login' => !empty($_POST['phone_login']), 'pin' => $pin]);
            } elseif ($pin !== '') {
                setStaffPin($id, $pin);
            }
            if (in_array($p['role'], ['cashier', 'manager'], true) && (!empty($_POST['till_login']) || $p['cashier_id'])) {
                linkLogin($id, ['kind' => 'cashier', 'username' => $_POST['username'] ?? '', 'password' => $_POST['password'] ?? '']);
            }
            db()->commit();
            // Pictures last: a refused picture never undoes the profile
            foreach (['photo', 'cnic_front', 'cnic_back'] as $f) {
                $up = $_FILES[$f] ?? null;
                if (!$up || $up['error'] === UPLOAD_ERR_NO_FILE) continue;
                if ($up['error'] !== UPLOAD_ERR_OK) throw new HrError('A picture did not upload. Pictures must be under 5 MB.');
                $name = hrStoreImage($up['tmp_name'], (string)$up['name'], (int)$up['size']);
                hrDeleteImage(getStaff($id)[$f]);
                db()->prepare("UPDATE staff SET $f = ? WHERE id = ?")->execute([$name, $id]);
            }
            hrLog(($_POST['id'] ? 'Edited: ' : 'Added: ') . $p['full_name'], 'owner');
            header('Location: hr.php?edit=' . $id . '&saved=1'); exit;
        }
        if ($action === 'left') {
            staffLeft($id, (string)($_POST['left_on'] ?? ''), (string)($_POST['left_reason'] ?? ''));
            header('Location: hr.php?edit=' . $id . '&saved=1'); exit;
        }
        if ($action === 'rejoin') {
            db()->prepare("UPDATE staff SET status = 'active', left_on = NULL, left_reason = NULL WHERE id = ?")->execute([$id]);
            hrLog('Rejoined: ' . (getStaff($id)['full_name'] ?? $id), 'owner');
            header('Location: hr.php?edit=' . $id . '&saved=1'); exit;
        }
        if ($action === 'merge') {
            mergeStaff((int)($_POST['keep_id'] ?? 0), $id);
            header('Location: hr.php?edit=' . (int)$_POST['keep_id'] . '&saved=1'); exit;
        }
        if ($action === 'delete') {
            deleteStaff($id, 'owner');
            header('Location: hr.php?deleted=1'); exit;
        }
        if ($action === 'device_rename') {
            renameClockDevice((int)($_POST['device_id'] ?? 0), (string)($_POST['name'] ?? ''));
            header('Location: hr.php?saved=1#clockScreens'); exit;
        }
        if ($action === 'device_remove') {
            removeClockDevice((int)($_POST['device_id'] ?? 0));
            hrLog('Clock-in screen removed', 'owner');
            header('Location: hr.php?saved=1#clockScreens'); exit;
        }
        if ($action === 'remove_files') {
            removePersonalFiles($id);
            header('Location: hr.php?edit=' . $id . '&saved=1'); exit;
        }
    } catch (HrError $e) {
        if (db()->inTransaction()) db()->rollBack();
        $msg = $e->getMessage(); $msgType = 'err';
        if ($action === 'save' && !empty($id) && getStaff($id)) $_GET['edit'] = $id;
        elseif ($action === 'save') $_GET['new'] = 1;
        else $_GET['edit'] = $id;
    }
}
if (isset($_GET['saved'])) { $msg = 'Saved.'; $msgType = 'ok'; }
if (isset($_GET['deleted'])) { $msg = 'Deleted.'; $msgType = 'ok'; }

$branches = getActiveBranches();
$bNames   = array_column($branches, 'name', 'id');
$img = fn(?string $f) => $f ? 'hr_file.php?f=' . rawurlencode($f) : '';
$initials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim(preg_replace('/[^\p{L}\s]/u', '', $n))), 0, 2)))) ?: '?';
$rs = fn($n) => 'Rs ' . number_format((float)$n);
$editing = isset($_GET['edit']) ? getStaff((int)$_GET['edit']) : null;
$isNew   = !$editing && isset($_GET['new']);
require '_layout.php';
?>
<h2 class="pg-h">HR</h2>
<nav class="hr-tabs" aria-label="HR sections">
  <a class="settings-tab active" href="hr.php" aria-current="page">Staff</a>
  <a class="settings-tab" href="hr_attendance.php">Attendance</a>
  <a class="settings-tab" href="hr_salary.php">Salary</a>
</nav>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin:0 0 14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<?php if ($editing || $isNew):
    $p = $editing ?: [];
    $v = fn(string $k, $d = '') => htmlspecialchars((string)($form[$k] ?? $p[$k] ?? $d));
    $role = (string)($form['role'] ?? $p['role'] ?? 'chef');
    $rider = !empty($p['rider_id']) ? db()->query('SELECT * FROM riders WHERE id = ' . (int)$p['rider_id'])->fetch() : null;
    $floor = !empty($p['salesman_id']) ? db()->query('SELECT * FROM salesmen WHERE id = ' . (int)$p['salesman_id'])->fetch() : null;
    $till  = !empty($p['cashier_id']) ? db()->query('SELECT * FROM cashiers WHERE id = ' . (int)$p['cashier_id'])->fetch() : null;
    $hasPin = !empty($p['pin_hash']) || !empty($rider['pin_hash']) || !empty($floor['pin_hash']);
?>
<p style="margin:0 0 14px"><a href="hr.php" class="btn-g" style="display:inline-flex;align-items:center">← All staff</a></p>
<form method="post" enctype="multipart/form-data" class="hr-form" id="hrForm" data-role="<?= htmlspecialchars($role) ?>">
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= (int)($p['id'] ?? 0) ?>">
  <section class="set-card">
    <h3><?= $editing ? htmlspecialchars($p['full_name']) : 'Add a staff member' ?><?= ($p['status'] ?? '') === 'left' ? ' <span class="hr-left">Left ' . htmlspecialchars((string)$p['left_on']) . '</span>' : '' ?></h3>
    <div class="hr-cols">
      <div class="fg"><label class="fl" for="hrName">Full name *</label><input class="fi" id="hrName" name="full_name" required maxlength="80" value="<?= $v('full_name') ?>"></div>
      <div class="fg"><label class="fl" for="hrFather">Father's name</label><input class="fi" id="hrFather" name="father_name" maxlength="80" value="<?= $v('father_name') ?>"></div>
      <div class="fg"><label class="fl" for="hrRole">Role *</label>
        <select class="fi" id="hrRole" name="role"><?php foreach (HR_ROLE_LABELS as $k => $label): ?><option value="<?= $k ?>" <?= $role === $k ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
      <?php if ($branches): ?>
      <div class="fg"><label class="fl" for="hrBranch">Branch</label>
        <select class="fi" id="hrBranch" name="branch_id"><option value="">All branches</option>
          <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)($form['branch_id'] ?? $p['branch_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
        </select></div>
      <?php endif; ?>
      <div class="fg"><label class="fl" for="hrPhone">Phone</label><input class="fi" id="hrPhone" name="phone" type="tel" maxlength="20" placeholder="0300 1234567" value="<?= $v('phone') ?>"></div>
      <div class="fg"><label class="fl" for="hrCnic">CNIC number</label><input class="fi" id="hrCnic" name="cnic" inputmode="numeric" maxlength="15" placeholder="35202-1234567-1" value="<?= $v('cnic') ?>"></div>
      <div class="fg"><label class="fl" for="hrJoined">Joining date</label><input class="fi" id="hrJoined" name="joined_on" type="date" value="<?= $v('joined_on') ?>"></div>
      <div class="fg"><label class="fl" for="hrAddress">Address</label><input class="fi" id="hrAddress" name="address" maxlength="255" value="<?= $v('address') ?>"></div>
      <div class="fg"><label class="fl" for="hrEmName">Emergency contact</label><input class="fi" id="hrEmName" name="emergency_name" maxlength="80" placeholder="Name" value="<?= $v('emergency_name') ?>"></div>
      <div class="fg"><label class="fl" for="hrEmPhone">Emergency phone</label><input class="fi" id="hrEmPhone" name="emergency_phone" type="tel" maxlength="20" value="<?= $v('emergency_phone') ?>"></div>
    </div>
  </section>

  <section class="set-card">
    <h3>Pay and duty</h3>
    <div class="hr-cols">
      <div class="fg"><label class="fl" for="hrSalary">Monthly salary (Rs)</label><input class="fi" id="hrSalary" name="monthly_salary" type="number" min="0" step="100" value="<?= $v('monthly_salary', '0') ?>"></div>
      <div class="fg"><label class="fl" for="hrLeave">Paid leave days a month</label><input class="fi" id="hrLeave" name="paid_leave_days" type="number" min="0" max="31" value="<?= $v('paid_leave_days', '4') ?>"><small class="hr-hint">Days off within this are never cut from salary.</small></div>
      <div class="fg"><label class="fl" for="hrDuty">Duty starts</label><input class="fi" id="hrDuty" name="duty_start" type="time" value="<?= htmlspecialchars(substr((string)($form['duty_start'] ?? $p['duty_start'] ?? '12:00'), 0, 5)) ?>"><small class="hr-hint">Late after 10 minutes.</small></div>
      <div class="fg"><label class="fl" for="hrHours">Duty hours</label><input class="fi" id="hrHours" name="duty_hours" type="number" min="1" max="16" value="<?= $v('duty_hours', '8') ?>"></div>
    </div>
  </section>

  <section class="set-card">
    <h3>Login and clock-in PIN</h3>
    <div class="hr-cols">
      <div class="fg"><label class="fl" for="hrPin">4-digit PIN<?= $hasPin ? ' (leave empty to keep)' : '' ?></label>
        <input class="fi" id="hrPin" name="pin" inputmode="numeric" pattern="\d{4}" maxlength="4" autocomplete="off">
        <small class="hr-hint only-staff">For clocking in and out at the till.</small>
        <small class="hr-hint only-rider">For the rider app and for clocking in at the till.</small>
        <small class="hr-hint only-floor">For clocking in at the till, and phone login if switched on.</small></div>
      <div class="only-rider fg"><label class="fl" for="hrVt">Vehicle</label><input class="fi" id="hrVt" name="vehicle_type" maxlength="50" placeholder="Bike" value="<?= htmlspecialchars((string)($form['vehicle_type'] ?? $rider['vehicle_type'] ?? '')) ?>"></div>
      <div class="only-rider fg"><label class="fl" for="hrVn">Vehicle number</label><input class="fi" id="hrVn" name="vehicle_number" maxlength="20" value="<?= htmlspecialchars((string)($form['vehicle_number'] ?? $rider['vehicle_number'] ?? '')) ?>"></div>
      <label class="only-floor fg hr-check"><input type="checkbox" name="phone_login" value="1" <?= !empty($form['phone_login'] ?? $floor['phone_login'] ?? 0) ? 'checked' : '' ?>> Takes orders on their own phone (<?= htmlspecialchars($_SERVER['HTTP_HOST'] ?? '') ?>/waiter)</label>
      <div class="only-till">
        <label class="fg hr-check"><input type="checkbox" name="till_login" value="1" id="hrTill" <?= $till || !empty($form['till_login']) ? 'checked' : '' ?>> Signs in to the till</label>
        <div class="fg"><label class="fl" for="hrUser">Till username</label><input class="fi" id="hrUser" name="username" maxlength="40" autocomplete="off" value="<?= htmlspecialchars((string)($form['username'] ?? $till['username'] ?? '')) ?>"></div>
        <div class="fg"><label class="fl" for="hrPass">Till password<?= $till ? ' (leave empty to keep)' : '' ?></label><input class="fi" id="hrPass" name="password" type="password" minlength="8" autocomplete="new-password"></div>
      </div>
    </div>
  </section>

  <section class="set-card">
    <h3>Pictures <small class="hr-hint">only you can see these</small></h3>
    <div class="hr-pics">
      <?php foreach (['photo' => 'Photo', 'cnic_front' => 'CNIC front', 'cnic_back' => 'CNIC back'] as $f => $label): ?>
        <label class="hr-pic">
          <span class="fl"><?= $label ?></span>
          <?php if (!empty($p[$f])): ?><a href="<?= $img($p[$f]) ?>" target="_blank" rel="noopener"><img src="<?= $img($p[$f]) ?>" alt="<?= $label ?> of <?= htmlspecialchars($p['full_name']) ?>"></a>
          <?php else: ?><span class="hr-pic-empty">No picture</span><?php endif; ?>
          <input type="file" name="<?= $f ?>" accept="image/jpeg,image/png,image/webp">
        </label>
      <?php endforeach; ?>
    </div>
    <div class="fg"><label class="fl" for="hrNotes">Notes</label><textarea class="fi" id="hrNotes" name="notes" rows="2" maxlength="2000"><?= $v('notes') ?></textarea></div>
  </section>
  <div class="hr-save"><button class="btn-p" type="submit"><?= $editing ? 'Save changes' : 'Add staff member' ?></button> <a href="hr.php" class="btn-g">Cancel</a></div>
</form>

<?php if ($editing): ?>
<section class="set-card hr-danger">
  <?php if ($p['status'] === 'active'): ?>
    <form method="post" class="hr-inline" data-confirm="Their logins stop working at once. Their records stay." data-confirm-title="Mark <?= htmlspecialchars($p['full_name']) ?> as left?" data-confirm-ok="Mark as left" data-danger>
      <input type="hidden" name="action" value="left"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
      <div class="fg"><label class="fl" for="hrLeftOn">Left on</label><input class="fi" id="hrLeftOn" name="left_on" type="date" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"><small class="hr-hint">Their last day. Logins stop at once.</small></div>
      <div class="fg"><label class="fl" for="hrLeftWhy">Reason</label><input class="fi" id="hrLeftWhy" name="left_reason" maxlength="160"></div>
      <button class="btn-g" type="submit">Mark as left</button>
    </form>
  <?php else: ?>
    <form method="post" class="hr-inline"><input type="hidden" name="action" value="rejoin"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn-g" type="submit">Working here again</button></form>
    <?php if ($p['photo'] || $p['cnic_front'] || $p['cnic_back']): ?>
    <form method="post" class="hr-inline" data-confirm="Their photo and CNIC pictures are deleted. Name, attendance and salary history stay." data-confirm-title="Remove personal files?" data-confirm-ok="Remove" data-danger>
      <input type="hidden" name="action" value="remove_files"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn-g" type="submit">Remove personal files</button></form>
    <?php endif; ?>
  <?php endif; ?>
  <?php $history = staffHistory((int)$p['id']); ?>
  <?php if (!$history): ?>
  <form method="post" class="hr-inline" data-confirm="Their profile, login and pictures are removed for good. Use this for someone added by mistake or twice." data-confirm-title="Delete <?= htmlspecialchars($p['full_name']) ?>?" data-confirm-ok="Delete" data-danger>
    <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn-g hr-del" type="submit">Delete employee</button></form>
  <?php else: ?>
  <p class="hr-hint" style="flex-basis:100%;margin:0">Has <?= htmlspecialchars(implode(', ', $history)) ?> on record, so it can't be deleted. Mark them as left instead; their records stay correct.</p>
  <?php endif; ?>
  <form method="post" class="hr-inline" data-confirm="Logins, attendance, advances and salary move to the person you pick, and this profile is removed." data-confirm-title="Merge this profile?" data-confirm-ok="Merge" data-danger>
    <input type="hidden" name="action" value="merge"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
    <div class="fg"><label class="fl" for="hrMerge">Same person as</label>
      <select class="fi" id="hrMerge" name="keep_id" required><option value="">Pick…</option>
        <?php foreach (listStaff(['status' => 'all']) as $o): if ((int)$o['id'] === (int)$p['id']) continue; ?><option value="<?= (int)$o['id'] ?>"><?= htmlspecialchars($o['full_name'] . ' · ' . HR_ROLE_LABELS[$o['role']]) ?></option><?php endforeach; ?>
      </select></div>
    <button class="btn-g" type="submit">Merge into them</button>
  </form>
</section>
<?php endif; ?>

<?php else:
    $filter = ['q' => (string)($_GET['q'] ?? ''), 'role' => (string)($_GET['role'] ?? ''), 'branch' => (int)($_GET['branch'] ?? 0), 'status' => in_array($_GET['status'] ?? '', ['left', 'all'], true) ? $_GET['status'] : 'active'];
    $people = listStaff($filter);
    $today  = function_exists('hrTodayLabel') ? 'hrTodayLabel' : null;
?>
<form class="hr-filter" method="get" role="search">
  <input class="fi" name="q" type="search" placeholder="Search name, phone or CNIC" value="<?= htmlspecialchars($filter['q']) ?>" aria-label="Search staff">
  <select class="fi" name="role" aria-label="Role"><option value="">All roles</option><?php foreach (HR_ROLE_LABELS as $k => $label): ?><option value="<?= $k ?>" <?= $filter['role'] === $k ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
  <?php if ($branches): ?><select class="fi" name="branch" aria-label="Branch"><option value="">All branches</option><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $filter['branch'] === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
  <select class="fi" name="status" aria-label="Status"><option value="active">Working</option><option value="left" <?= $filter['status'] === 'left' ? 'selected' : '' ?>>Left</option><option value="all" <?= $filter['status'] === 'all' ? 'selected' : '' ?>>Everyone</option></select>
  <button class="btn-g" type="submit">Show</button>
  <a class="btn-p" href="hr.php?new=1">+ Add staff</a>
</form>
<?php if (!$people): ?>
  <div class="set-card" style="color:var(--text2)">Nobody here yet. Add your staff: chefs, waiters, riders, cashiers, cleaners, everyone.</div>
<?php else: ?>
<ul class="hr-grid" data-pager="24" data-pager-label="Staff pages">
  <?php foreach ($people as $s): ?>
  <li><a class="hr-card <?= $s['status'] === 'left' ? 'is-left' : '' ?>" href="hr.php?edit=<?= (int)$s['id'] ?>">
    <?php if ($s['photo']): ?><img class="hr-av" src="<?= $img($s['photo']) ?>" alt="" loading="lazy"><?php else: ?><span class="hr-av" aria-hidden="true"><?= htmlspecialchars($initials($s['full_name'])) ?></span><?php endif; ?>
    <span class="hr-who"><b><?= htmlspecialchars($s['full_name']) ?></b>
      <span><?= HR_ROLE_LABELS[$s['role']] ?><?= $s['branch_id'] && isset($bNames[$s['branch_id']]) ? ' · ' . htmlspecialchars($bNames[$s['branch_id']]) : '' ?><?= $s['status'] === 'left' ? ' · Left' : '' ?></span>
      <span class="hr-meta"><?= htmlspecialchars($s['phone'] ?: 'No phone') ?><?= maskCnic($s['cnic']) !== '' ? ' · ' . maskCnic($s['cnic']) : '' ?></span>
      <span class="hr-meta"><?= (float)$s['monthly_salary'] > 0 ? $rs($s['monthly_salary']) . ' a month' : 'Salary not set' ?><?= $today ? ' · ' . htmlspecialchars($today($s)) : '' ?></span>
    </span>
  </a></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>
<?php $devices = listClockDevices(); ?>
<section class="set-card hr-devices" id="clockScreens" aria-labelledby="clockScreensH">
  <div class="hr-dev-head">
    <div><h3 id="clockScreensH" style="margin:0">Clock-in screens</h3>
      <p>Tablets or phones at the counter where staff clock in with their PIN, even when no cashier is signed in. To add one, open <b>/clock</b> on that device while signed in as owner (or as a cashier you allow on the Cashiers page).</p></div>
    <a class="btn-g" href="../cashier/clock-screen.php">Set up this device</a>
  </div>
  <?php if (!$devices): ?><p class="hr-hint" style="margin:0">No clock-in screens yet.</p><?php endif; ?>
  <?php foreach ($devices as $d): ?>
  <div class="hr-dev">
    <form method="post" class="hr-inline">
      <input type="hidden" name="action" value="device_rename"><input type="hidden" name="device_id" value="<?= (int)$d['id'] ?>">
      <label class="fg"><span class="fl">Name</span><input class="fi" name="name" value="<?= htmlspecialchars($d['name']) ?>" maxlength="60" required></label>
      <button class="btn-g" type="submit">Rename</button>
    </form>
    <span class="hr-meta"><?= $d['branch_name'] ? htmlspecialchars($d['branch_name']) . ' · ' : '' ?>Set up <?= htmlspecialchars(date('j M Y', strtotime($d['created_at']))) ?><?= $d['last_used_at'] ? ' · last used ' . htmlspecialchars(date('j M, g:i a', strtotime($d['last_used_at']))) : '' ?></span>
    <form method="post" data-confirm="Staff can no longer clock in on that device until it is set up again." data-confirm-title="Remove <?= htmlspecialchars($d['name']) ?>?" data-confirm-ok="Remove" data-danger>
      <input type="hidden" name="action" value="device_remove"><input type="hidden" name="device_id" value="<?= (int)$d['id'] ?>">
      <button class="btn-g hr-del" type="submit">Remove</button>
    </form>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<style>
.hr-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:12px 0 16px}
.hr-tabs a{text-decoration:none}
.hr-filter{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;align-items:center}
.hr-filter .fi{width:auto;flex:1 1 150px;min-width:0}
.hr-filter input[type=search]{flex:2 1 220px}
.hr-filter .btn-p,.hr-filter .btn-g{flex:none;width:auto}
.hr-grid{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:12px}
.hr-card{display:flex;gap:12px;align-items:center;padding:12px;border-radius:14px;background:var(--bg2);border:1px solid var(--border);color:inherit;text-decoration:none;min-height:88px}
.hr-card:hover,.hr-card:focus-visible{border-color:var(--brand-ink);box-shadow:0 4px 14px rgba(0,0,0,.08)}
.hr-card.is-left{opacity:.6}
.hr-av{flex:none;width:58px;height:58px;border-radius:50%;object-fit:cover;display:grid;place-items:center;background:var(--brand-soft,var(--bg3));color:var(--brand-ink);font-weight:800;font-size:19px}
.hr-who{display:flex;flex-direction:column;gap:2px;min-width:0}
.hr-who b{font-size:16px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hr-who span{color:var(--text2);font-size:13.5px}
.hr-meta{color:var(--text3)!important;font-size:12.5px!important}
.hr-form{display:grid;gap:14px;margin-bottom:14px}
.hr-form .set-card h3{margin:0 0 12px}
.hr-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:4px 14px}
.hr-hint{display:block;color:var(--text3);font-size:12.5px;font-weight:400;margin-top:3px}
h3 .hr-hint{display:inline;margin-left:6px}
.hr-check{display:flex;gap:8px;align-items:center}
.hr-left{font-size:13px;background:var(--st-bad-soft);color:var(--st-bad);border-radius:999px;padding:2px 10px;vertical-align:middle}
.hr-pics{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:10px}
.hr-pic{display:flex;flex-direction:column;gap:6px}
.hr-pic img{width:100%;height:130px;object-fit:cover;border-radius:10px;border:1px solid var(--border)}
.hr-pic-empty{height:130px;border-radius:10px;border:2px dashed var(--border);display:grid;place-items:center;color:var(--text3);font-size:13px}
.hr-pic input{font-size:13px;max-width:100%}
.hr-save{display:flex;gap:8px;align-items:center}
.hr-danger{display:flex;flex-wrap:wrap;gap:18px;align-items:flex-end}
.hr-inline{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end}
.hr-inline .fg{margin:0}
.hr-del{color:var(--st-bad)!important;border-color:var(--st-bad)!important}
.hr-devices{margin-top:18px}.hr-dev-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap;margin-bottom:10px}
.hr-dev-head p{margin:4px 0 0;color:var(--text2);font-size:14px;max-width:640px}.hr-dev-head .btn-g{width:auto;flex:none}
.hr-dev{display:flex;flex-wrap:wrap;gap:10px 16px;align-items:flex-end;justify-content:space-between;padding:10px 0;border-top:1px solid var(--border)}
.hr-dev .btn-g{width:auto}
#hrForm .only-rider,#hrForm .only-floor,#hrForm .only-till,#hrForm .only-staff{display:none}
#hrForm[data-role=rider] .only-rider,#hrForm[data-role=waiter] .only-floor,#hrForm[data-role=salesman] .only-floor,
#hrForm[data-role=cashier] .only-till,#hrForm[data-role=manager] .only-till{display:block}
#hrForm:not([data-role=rider]):not([data-role=waiter]):not([data-role=salesman]) small.only-staff{display:block}
#hrForm[data-role=waiter] label.only-floor,#hrForm[data-role=salesman] label.only-floor{display:flex}
</style>
<script>
document.getElementById('hrRole')?.addEventListener('change', e => { document.getElementById('hrForm').dataset.role = e.target.value; });
</script>
<?php require '_layout_end.php'; ?>
