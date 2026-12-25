<?php
// admin/salesmen.php — Floor staff: waiters (tables) and roadside salesmen (Car orders).
// Their sales, tips, commission and (salesmen only) cash held. Waiters can get a phone login with a 4-digit PIN.
$activePage = 'salesmen';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
require_once '../config/site_state.php';
require_once '../config/hr_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        $id     = (int)($_POST['id'] ?? 0);
        $name   = trim((string)($_POST['name'] ?? ''));
        $phone  = trim((string)($_POST['phone'] ?? ''));
        $branch = (int)($_POST['branch_id'] ?? 0) ?: null;
        $kind   = ($_POST['staff_type'] ?? '') === 'waiter' ? 'waiter' : 'salesman';
        $type   = in_array($_POST['commission_type'] ?? '', ['none', 'percent', 'fixed'], true) ? $_POST['commission_type'] : 'none';
        $value  = $type === 'none' ? 0 : max(0, round((float)($_POST['commission_value'] ?? 0), 2));
        $login  = !empty($_POST['phone_login']) ? 1 : 0;
        $pin    = trim((string)($_POST['pin'] ?? ''));
        $hadPin = false;
        if ($id) {
            $q = db()->prepare('SELECT pin_hash FROM salesmen WHERE id = ?');
            $q->execute([$id]);
            $hadPin = (bool)$q->fetchColumn();
        }
        if ($name === '') {
            $msg = 'Enter the name.'; $msgType = 'err';
        } elseif ($phone !== '' && floorPhoneTaken($phone, $id)) {
            $msg = 'Someone on your floor staff already has this phone number. Edit them instead of adding them again.'; $msgType = 'err';
        } elseif ($type === 'percent' && $value > 50) {
            $msg = 'Commission can be at most 50%.'; $msgType = 'err';
        } elseif ($login && $phone === '') {
            $msg = 'A phone login needs their phone number.'; $msgType = 'err';
        } elseif ($pin !== '' && !preg_match('/^\d{4}$/', $pin)) {
            $msg = 'The PIN must be exactly 4 digits.'; $msgType = 'err';
        } elseif ($login && $pin === '' && !$hadPin) {
            $msg = 'Set a 4-digit PIN for their phone login.'; $msgType = 'err';
        } else {
            $hash = $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : null;
            if ($id) {
                db()->prepare('UPDATE salesmen SET name=?, phone=?, branch_id=?, staff_type=?, commission_type=?, commission_value=?, phone_login=?, pin_hash=COALESCE(?, pin_hash) WHERE id=?')
                   ->execute([$name, $phone, $branch, $kind, $type, $value, $login, $hash, $id]);
            } else {
                db()->prepare('INSERT INTO salesmen (name, phone, branch_id, staff_type, commission_type, commission_value, phone_login, pin_hash) VALUES (?,?,?,?,?,?,?,?)')
                   ->execute([$name, $phone, $branch, $kind, $type, $value, $login, $hash]);
                $id = (int)db()->lastInsertId();
            }
            staffFollowLogin('salesman', $id);
            header('Location: salesmen.php?saved=1'); exit;
        }
    } elseif ($action === 'toggle') {
        db()->prepare('UPDATE salesmen SET active = NOT active WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
        header('Location: salesmen.php'); exit;
    } elseif ($action === 'waiter_commission') {
        saveSetting('waiter_commission_enabled', dineSetting('waiter_commission_enabled', '0') === '1' ? '0' : '1');
        header('Location: salesmen.php'); exit;
    }
}
if (isset($_GET['saved'])) { $msg = 'Saved.'; $msgType = 'ok'; }

$periods = ['today' => 'Today', 'week' => 'This week', 'month' => 'This month'];
$period  = isset($periods[$_GET['p'] ?? '']) ? $_GET['p'] : 'today';
$from    = ['today' => date('Y-m-d 00:00:00'), 'week' => date('Y-m-d 00:00:00', strtotime('monday this week')), 'month' => date('Y-m-01 00:00:00')][$period];
$to      = date('Y-m-d 23:59:59');
$waiterPay = dineSetting('waiter_commission_enabled', '0') === '1';

$branches = getActiveBranches();
$names    = array_column($branches, 'name', 'id');
$salesmen = []; $waiters = [];
foreach (db()->query('SELECT * FROM salesmen ORDER BY active DESC, name') as $sm) {
    if ($sm['staff_type'] === 'waiter') {
        $s = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(subtotal - discount), 0) t FROM table_visits WHERE waiter_id = ? AND status = 'closed' AND closed_at BETWEEN ? AND ?");
        $s->execute([$sm['id'], $from, $to]);
        $v = $s->fetch();
        $waiters[] = $sm + ['visits' => (int)$v['n'], 'sales' => (float)$v['t'], 'tips' => waiterTips((int)$sm['id'], $from, $to), 'commission' => waiterCommission($sm, $from, $to)];
    } else {
        $s = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t FROM orders WHERE salesman_id = ? AND order_source = 'car' AND status <> 'rejected' AND placed_at BETWEEN ? AND ?");
        $s->execute([$sm['id'], $from, $to]);
        $sold = $s->fetch();
        $salesmen[] = $sm + ['orders' => (int)$sold['n'], 'sales' => (float)$sold['t'], 'commission' => salesmanCommission($sm, $from, $to), 'cash' => salesmanCash((int)$sm['id'])];
    }
}
$rs = fn($n) => 'Rs ' . number_format((float)$n);
$edit = null;
if (isset($_GET['edit'])) foreach (array_merge($waiters, $salesmen) as $r) if ((int)$r['id'] === (int)$_GET['edit']) $edit = $r;
$newType = $edit['staff_type'] ?? (($_GET['new'] ?? '') === 'salesman' ? 'salesman' : 'waiter');
$commText = fn($r) => $r['commission_type'] === 'percent' ? (float)$r['commission_value'] . '% of sales' : $rs($r['commission_value']) . ' per ' . ($r['staff_type'] === 'waiter' ? 'table' : 'order');
$staffLine = fn($r) => '<b>' . htmlspecialchars($r['name']) . '</b>' . ($r['active'] ? '' : ' <small>(inactive)</small>') . '<br><small style="color:var(--text3)">' . htmlspecialchars($r['phone'] ?: '—')
    . ($r['branch_id'] && isset($names[$r['branch_id']]) ? ' · ' . htmlspecialchars($names[$r['branch_id']]) : '') . ($r['phone_login'] ? ' · phone login' : '') . '</small>';
$actions = fn($r) => '<a class="btn-g" href="?edit=' . (int)$r['id'] . '&p=' . $period . '">Edit</a> <form method="post" style="display:inline"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn-g" type="submit">' . ($r['active'] ? 'Deactivate' : 'Activate') . '</button></form>';
require '_layout.php';
?>
<h2 class="pg-h">Floor staff</h2>
<p style="margin:-6px 0 16px;color:var(--text2)">Waiters who look after tables, and salesmen who take Car orders at the roadside.</p>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin-bottom:14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<div class="sm-grid">
  <section>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin-bottom:12px">
      <div class="rv-tabs" role="tablist" style="display:flex;gap:6px;flex-wrap:wrap">
        <?php foreach ($periods as $k => $label): ?>
          <a class="settings-tab <?= $period === $k ? 'active' : '' ?>" href="?p=<?= $k ?>" role="tab" aria-selected="<?= $period === $k ? 'true' : 'false' ?>" style="text-decoration:none"><?= $label ?></a>
        <?php endforeach; ?>
      </div>
      <form method="post"><input type="hidden" name="action" value="waiter_commission">
        <button class="btn-g" type="submit" role="switch" aria-checked="<?= $waiterPay ? 'true' : 'false' ?>">Pay waiters commission: <b><?= $waiterPay ? 'On' : 'Off' ?></b></button></form>
    </div>

    <h3 style="margin:0 0 8px">Waiters</h3>
    <?php if (!$waiters): ?>
      <div class="set-card" style="color:var(--text2);margin-bottom:18px">No waiters yet. Add them with the form; switch on phone login if they take orders on their own phones.</div>
    <?php else: ?>
      <div class="set-card" style="padding:0;overflow-x:auto;margin-bottom:18px">
        <table class="ot" style="min-width:620px">
          <thead><tr><th>Waiter</th><th>Tables served</th><th>Sales</th><th>Tips</th><th><?= $waiterPay ? 'Commission' : 'Commission (off)' ?></th><th></th></tr></thead>
          <tbody data-pager="15" data-pager-label="Waiter pages">
          <?php foreach ($waiters as $r): ?>
            <tr style="<?= $r['active'] ? '' : 'opacity:.55' ?>">
              <td><?= $staffLine($r) ?></td><td><?= $r['visits'] ?></td><td><?= $rs($r['sales']) ?></td><td><?= $rs($r['tips']) ?></td>
              <td><?= !$waiterPay ? '<span style="color:var(--text3)">—</span>' : ($r['commission_type'] === 'none' ? '<span style="color:var(--text3)">None</span>' : $rs($r['commission']) . '<br><small style="color:var(--text3)">' . $commText($r) . '</small>') ?></td>
              <td style="white-space:nowrap"><?= $actions($r) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <h3 style="margin:0 0 8px">Salesmen</h3>
    <?php if (!$salesmen): ?>
      <div class="set-card" style="color:var(--text2)">No salesmen yet. The cashier picks them on Car orders; their cash stays with them until they hand it in.</div>
    <?php else: ?>
      <div class="set-card" style="padding:0;overflow-x:auto">
        <table class="ot" style="min-width:620px">
          <thead><tr><th>Salesman</th><th>Car orders</th><th>Sales</th><th>Commission</th><th>Cash with him</th><th></th></tr></thead>
          <tbody data-pager="15" data-pager-label="Salesmen pages">
          <?php foreach ($salesmen as $r): ?>
            <tr style="<?= $r['active'] ? '' : 'opacity:.55' ?>">
              <td><?= $staffLine($r) ?></td><td><?= $r['orders'] ?></td><td><?= $rs($r['sales']) ?></td>
              <td><?= $r['commission_type'] === 'none' ? '<span style="color:var(--text3)">None</span>' : $rs($r['commission']) . '<br><small style="color:var(--text3)">' . $commText($r) . '</small>' ?></td>
              <td><b style="color:<?= $r['cash'] > 0 ? 'var(--st-warn)' : 'inherit' ?>"><?= $rs($r['cash']) ?></b></td>
              <td style="white-space:nowrap"><?= $actions($r) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <form method="post" class="set-card" id="staffForm">
    <h3 style="margin-bottom:14px"><?= $edit ? 'Edit ' . htmlspecialchars($edit['name']) : 'Add floor staff' ?></h3>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <fieldset class="fg" style="border:0;padding:0;margin:0 0 12px"><legend class="fl">Works as</legend>
      <label style="margin-right:14px"><input type="radio" name="staff_type" value="waiter" <?= $newType === 'waiter' ? 'checked' : '' ?>> Waiter</label>
      <label><input type="radio" name="staff_type" value="salesman" <?= $newType === 'salesman' ? 'checked' : '' ?>> Salesman (Car orders)</label>
    </fieldset>
    <div class="fg"><label class="fl" for="smName">Name *</label><input class="fi" id="smName" name="name" required maxlength="80" value="<?= htmlspecialchars($edit['name'] ?? '') ?>"></div>
    <div class="fg"><label class="fl" for="smPhone">Phone</label><input class="fi" id="smPhone" name="phone" type="tel" maxlength="20" value="<?= htmlspecialchars($edit['phone'] ?? '') ?>"></div>
    <?php if ($branches): ?>
    <div class="fg"><label class="fl" for="smBranch">Branch</label>
      <select class="fi" id="smBranch" name="branch_id"><option value="">All branches</option>
        <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)($edit['branch_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
      </select></div>
    <?php endif; ?>
    <div>
      <label class="fg" style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="phone_login" value="1" <?= ($edit ? !empty($edit['phone_login']) : true) ? 'checked' : '' ?>> Takes orders on their own phone (signs in at /waiter with phone + PIN)</label>
      <div class="fg"><label class="fl" for="smPin">4-digit PIN<?= !empty($edit['pin_hash']) ? ' (leave empty to keep)' : '' ?></label><input class="fi" id="smPin" name="pin" inputmode="numeric" pattern="\d{4}" maxlength="4" autocomplete="off"><small style="color:var(--text3)">They sign in at <?= htmlspecialchars($_SERVER['HTTP_HOST'] ?? '') ?>/waiter with their phone number and this PIN.</small></div>
    </div>
    <div class="fg"><label class="fl" for="smType">Commission</label>
      <select class="fi" id="smType" name="commission_type">
        <?php foreach (['none' => 'No commission', 'percent' => '% of sales', 'fixed' => 'Fixed Rs per order or table'] as $k => $label): ?><option value="<?= $k ?>" <?= ($edit['commission_type'] ?? 'none') === $k ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
      </select></div>
    <div class="fg"><label class="fl" for="smValue">Commission amount</label><input class="fi" id="smValue" name="commission_value" type="number" min="0" step="0.5" value="<?= htmlspecialchars((string)(float)($edit['commission_value'] ?? 0)) ?>"><small style="color:var(--text3)">Worked out on sales after discounts, without tax or tips. Waiters' commission only counts while "Pay waiters commission" is on.</small></div>
    <button class="btn-p" type="submit"><?= $edit ? 'Save changes' : 'Add' ?></button>
    <?php if ($edit): ?><a href="salesmen.php" class="btn-g" style="margin-left:8px">Cancel</a><?php endif; ?>
  </form>
</div>
<style>
.sm-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:18px;align-items:start}
@media (max-width:980px){.sm-grid{grid-template-columns:minmax(0,1fr)}}
</style>
<?php require '_layout_end.php'; ?>
