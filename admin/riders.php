<?php
$activePage = 'riders';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/hr_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$s = settings();
$riderEnabled = ($s['rider_management_enabled'] ?? '0') === '1';
$ratePerDelivery = (float)($s['rider_per_delivery_rate'] ?? 100);
$msg = ''; $msgType = '';

// ── SAVE RIDER ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_rider') {
    $id      = (int)($_POST['rider_id'] ?? 0);
    $name    = trim($_POST['name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $cnic    = trim($_POST['cnic'] ?? '') ?: null;
    $vehicle = trim($_POST['vehicle_type'] ?? '') ?: null;
    $vnum    = trim($_POST['vehicle_number'] ?? '') ?: null;
    $branch  = (int)($_POST['branch_id'] ?? 0) ?: null;
    $pin     = trim($_POST['pin'] ?? '');
    $active  = isset($_POST['active']) ? 1 : 0;

    if (!$name || !$phone) {
        $msg = 'Name and phone are required.'; $msgType = 'err';
    } elseif ($id === 0 && (strlen($pin) !== 4 || !ctype_digit($pin))) {
        $msg = 'PIN must be exactly 4 digits.'; $msgType = 'err';
    } else {
        if ($id > 0) {
            if ($pin && strlen($pin) === 4 && ctype_digit($pin)) {
                db()->prepare('UPDATE riders SET name=?,phone=?,cnic=?,vehicle_type=?,vehicle_number=?,branch_id=?,active=?,pin_hash=? WHERE id=?')
                   ->execute([$name,$phone,$cnic,$vehicle,$vnum,$branch,$active,password_hash($pin,PASSWORD_DEFAULT),$id]);
            } else {
                db()->prepare('UPDATE riders SET name=?,phone=?,cnic=?,vehicle_type=?,vehicle_number=?,branch_id=?,active=? WHERE id=?')
                   ->execute([$name,$phone,$cnic,$vehicle,$vnum,$branch,$active,$id]);
            }
            staffFollowLogin('rider', $id);
            $msg = 'Rider updated!'; $msgType = 'ok';
        } else {
            db()->prepare('INSERT INTO riders (name,phone,cnic,vehicle_type,vehicle_number,branch_id,active,pin_hash) VALUES (?,?,?,?,?,?,?,?)')
               ->execute([$name,$phone,$cnic,$vehicle,$vnum,$branch,$active,password_hash($pin,PASSWORD_DEFAULT)]);
            staffFollowLogin('rider', (int)db()->lastInsertId());
            $msg = 'Rider added!'; $msgType = 'ok';
        }
    }
}

// ── DELETE RIDER ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_rider') {
    db()->prepare('DELETE FROM riders WHERE id=?')->execute([(int)$_POST['id']]);
    header('Location: riders.php'); exit;
}

// ── TOGGLE ACTIVE ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_rider') {
    db()->prepare('UPDATE riders SET active = NOT active WHERE id=?')->execute([(int)$_POST['id']]);
    header('Location: riders.php'); exit;
}

// ── TOGGLE RIDER MANAGEMENT ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_module') {
    $val = $riderEnabled ? '0' : '1';
    db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES ("rider_management_enabled",?) ON DUPLICATE KEY UPDATE setting_value=?')
       ->execute([$val,$val]);
    header('Location: riders.php'); exit;
}

// ── SAVE RATE ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_rate') {
    $rate = max(0, (float)($_POST['rate'] ?? 100));
    db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES ("rider_per_delivery_rate",?) ON DUPLICATE KEY UPDATE setting_value=?')
       ->execute([$rate,$rate]);
    header('Location: riders.php'); exit;
}

// ── LOAD RIDERS ───────────────────────────────────────────
$riders = [];
try {
    $riders = db()->query("
        SELECT r.*,
               b.name AS branch_name,
               (SELECT COUNT(*) FROM orders o WHERE o.rider_id=r.id AND o.status='delivered') AS delivered_count,
               (SELECT COUNT(*) FROM orders o WHERE o.rider_id=r.id AND DATE(o.placed_at)=CURDATE() AND o.status='delivered') AS today_count
        FROM riders r
        LEFT JOIN branches b ON b.id=r.branch_id
        ORDER BY r.active DESC, r.name
    ")->fetchAll();
} catch (Exception $e) {
    $msg = 'Run riders.sql first.'; $msgType = 'err';
}

$branches = [];
try { $branches = db()->query('SELECT id,name FROM branches WHERE active=1 ORDER BY name')->fetchAll(); } catch (Exception $e) {}

require '_layout.php';
?>

<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px">
  <div>
    <h2 class="pg-h">Rider Management</h2>
    <div style="font-size:13px;color:var(--text3)">Manage delivery riders, track performance, assign to orders</div>
  </div>
  <div style="display:flex;gap:8px;align-items:center">
    <!-- Rate setting -->
    <form method="POST" style="display:flex;gap:6px;align-items:center">
      <input type="hidden" name="action" value="save_rate">
      <label style="font-size:12px;color:var(--text2);white-space:nowrap">Rs per delivery:</label>
      <input type="number" name="rate" value="<?= $ratePerDelivery ?>" min="0" step="10"
        style="width:80px;padding:6px 8px;border:1.5px solid var(--border);border-radius:7px;font-size:13px">
      <button type="submit" class="btn-g" style="padding:7px 12px;font-size:12px">Save</button>
    </form>
    <!-- Earnings Report link -->
    <a href="rider_earnings.php" class="btn-g" style="font-size:12.5px;padding:8px 16px;text-decoration:none;white-space:nowrap">Earnings Report</a>
    <!-- Module toggle -->
    <form method="POST">
      <input type="hidden" name="action" value="toggle_module">
      <button type="submit" class="btn-p" style="font-size:12.5px;padding:8px 16px;background:<?= $riderEnabled?'#666':'var(--primary)' ?>">
        <?= $riderEnabled ? 'Disable Module' : 'Enable Module' ?>
      </button>
    </form>
  </div>
</div>

<?php if (!$riderEnabled): ?>
<div style="background:var(--gl);border:1px solid var(--tk-rule);border-radius:10px;padding:14px 18px;margin-bottom:16px;font-size:13px;color:#7a5c00">
  Rider Management is <b>disabled</b>. Enable it above to activate rider assignment on delivery orders.
</div>
<?php endif; ?>

<?php if ($msg): ?>
  <div class="alert <?= $msgType==='ok'?'alert-ok':'alert-err' ?>" style="margin-bottom:14px"><?= $msg ?></div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 380px;gap:18px;align-items:start">

  <!-- Rider profile cards -->
  <div>
    <?php if (empty($riders)): ?>
      <div class="set-card" style="text-align:center;padding:40px;color:var(--text3)">
        <div style="font-size:36px;margin-bottom:10px"></div>
        <div style="font-size:14px;font-weight:600;color:var(--text2)">No riders yet</div>
        <div style="font-size:12.5px;margin-top:4px">Add your first rider using the form →</div>
      </div>
    <?php else: ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px">
        <?php foreach ($riders as $r):
          $earnings = $r['delivered_count'] * $ratePerDelivery;
          $todayEarnings = $r['today_count'] * $ratePerDelivery;
          $statusColors = ['available'=>['#e8fff1','var(--st-good)','Available'],'on_delivery'=>['#fff0e8','#e87020','On Delivery'],'off_duty'=>['#f0f0f0','#888','Off Duty']];
          [$stBg,$stColor,$stLabel] = $statusColors[$r['status']] ?? ['#f0f0f0','#888','Unknown'];
        ?>
        <div class="set-card" style="<?= !$r['active']?'opacity:.55':'' ?>">
          <!-- Header -->
          <div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:12px">
            <div style="display:flex;align-items:center;gap:10px">
              <div style="width:46px;height:46px;background:var(--primary);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:20px;color:#fff;font-weight:700;flex-shrink:0">
                <?= strtoupper(substr($r['name'],0,1)) ?>
              </div>
              <div>
                <div style="font-size:14px;font-weight:700"><?= htmlspecialchars($r['name']) ?></div>
                <div style="font-size:12px;color:var(--text3)"><?= htmlspecialchars($r['phone']) ?></div>
              </div>
            </div>
            <span style="font-size:10.5px;font-weight:700;padding:3px 9px;border-radius:10px;background:<?= $stBg ?>;color:<?= $stColor ?>"><?= $stLabel ?></span>
          </div>

          <!-- Info grid -->
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-bottom:12px;font-size:12px">
            <?php if ($r['cnic']): ?><div style="color:var(--text3)">CNIC: <b><?= htmlspecialchars($r['cnic']) ?></b></div><?php endif; ?>
            <?php if ($r['vehicle_type']): ?><div style="color:var(--text3)"><?= htmlspecialchars($r['vehicle_type']) ?><?= $r['vehicle_number']?' ('.$r['vehicle_number'].')':'' ?></div><?php endif; ?>
            <?php if ($r['branch_name']): ?><div style="color:var(--text3)"><?= htmlspecialchars($r['branch_name']) ?></div><?php endif; ?>
          </div>

          <!-- Stats -->
          <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-bottom:12px">
            <div style="background:var(--bg3);border-radius:8px;padding:8px;text-align:center">
              <div style="font-size:18px;font-weight:700;color:var(--primary)"><?= $r['today_count'] ?></div>
              <div style="font-size:10px;color:var(--text3)">Today</div>
            </div>
            <div style="background:var(--bg3);border-radius:8px;padding:8px;text-align:center">
              <div style="font-size:18px;font-weight:700"><?= $r['delivered_count'] ?></div>
              <div style="font-size:10px;color:var(--text3)">Total</div>
            </div>
            <div style="background:var(--greenl);border-radius:8px;padding:8px;text-align:center">
              <div style="font-size:13px;font-weight:700;color:var(--green)">Rs <?= number_format($todayEarnings) ?></div>
              <div style="font-size:10px;color:var(--green)">Today's Pay</div>
            </div>
          </div>

          <!-- Total earnings -->
          <div style="background:var(--bg3);border-radius:8px;padding:8px 12px;margin-bottom:12px;display:flex;justify-content:space-between;font-size:12.5px">
            <span style="color:var(--text2)">Total Earnings</span>
            <span style="font-weight:700;color:var(--primary)">Rs <?= number_format($earnings) ?></span>
          </div>

          <!-- Actions -->
          <div style="display:flex;gap:6px">
            <button class="btn-g" style="flex:1;font-size:12px" onclick="openEditRider(<?= htmlspecialchars(json_encode($r)) ?>)">Edit</button>
            <button class="<?= $r['active']?'rej-btn':'acc-btn' ?>" style="font-size:12px"
              onclick="submitForm('toggle_rider',{id:<?= $r['id'] ?>},'<?= $r['active']?'Deactivate':'Activate' ?> <?= htmlspecialchars(addslashes($r['name']), ENT_QUOTES) ?>?')">
              <?= $r['active']?'Disable':'Enable' ?>
            </button>
            <button class="rej-btn" style="font-size:12px"
              onclick="submitForm('delete_rider',{id:<?= $r['id'] ?>},'Delete <?= htmlspecialchars(addslashes($r['name']), ENT_QUOTES) ?>? Cannot be undone.')">
              Delete
            </button>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Add/Edit Form -->
  <div class="set-card" id="riderFormCard">
    <h3 id="riderFormTitle" style="margin-bottom:14px">Add Rider</h3>
    <form method="POST" id="riderFormEl">
      <input type="hidden" name="action" value="save_rider">
      <input type="hidden" name="rider_id" id="riderEditId" value="0">

      <div class="fg"><label class="fl">Full Name *</label>
        <input class="fi" name="name" id="riderName" placeholder="e.g. Ahmed Raza" required></div>

      <div class="fg"><label class="fl">Phone Number *</label>
        <input class="fi" name="phone" id="riderPhone" placeholder="+92 300 1234567" type="tel" required></div>

      <div class="fg"><label class="fl">CNIC</label>
        <input class="fi" name="cnic" id="riderCnic" placeholder="35202-1234567-1"></div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div class="fg"><label class="fl">Vehicle Type</label>
          <input class="fi" name="vehicle_type" id="riderVehicle" placeholder="e.g. Honda 125"></div>
        <div class="fg"><label class="fl">Plate Number</label>
          <input class="fi" name="vehicle_number" id="riderVNum" placeholder="e.g. LHR-1234"></div>
      </div>

      <?php if (!empty($branches)): ?>
      <div class="fg"><label class="fl">Assigned Branch</label>
        <select class="fi" name="branch_id" id="riderBranch">
          <option value="">— Not assigned —</option>
          <?php foreach ($branches as $b): ?>
            <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <?php endif; ?>

      <div class="fg">
        <label class="fl">4-Digit PIN <span id="pinHint" style="color:var(--text3);font-size:11px">(required for new rider)</span></label>
        <input class="fi" type="password" name="pin" id="riderPin" placeholder="e.g. 1234" maxlength="4" inputmode="numeric">
      </div>

      <div style="margin-bottom:14px">
        <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;cursor:pointer">
          <input type="checkbox" name="active" id="riderActive" checked style="accent-color:var(--primary);width:16px;height:16px"> Active
        </label>
      </div>

      <div style="display:flex;gap:8px">
        <button type="submit" class="btn-p" style="flex:1">Save Rider</button>
        <button type="button" class="btn-g" onclick="resetRiderForm()" style="flex:1">Cancel</button>
      </div>
    </form>
  </div>

</div>

<script>
async function submitForm(action, params, confirmMsg) {
  if (confirmMsg && !(await ffConfirm(confirmMsg, { danger: /remove|delete|deactivate|reject|cancel|reset|clear/i.test(confirmMsg) }))) return;
  const f = document.createElement('form'); f.method='POST'; f.style.display='none';
  const a = document.createElement('input'); a.name='action'; a.value=action; f.appendChild(a);
  for(const [k,v] of Object.entries(params)){const i=document.createElement('input');i.name=k;i.value=v;f.appendChild(i);}
  document.body.appendChild(f); f.submit();
}

function openEditRider(r) {
  document.getElementById('riderFormTitle').textContent = 'Edit Rider';
  document.getElementById('riderEditId').value   = r.id;
  document.getElementById('riderName').value     = r.name;
  document.getElementById('riderPhone').value    = r.phone;
  document.getElementById('riderCnic').value     = r.cnic || '';
  document.getElementById('riderVehicle').value  = r.vehicle_type || '';
  document.getElementById('riderVNum').value     = r.vehicle_number || '';
  document.getElementById('riderPin').value      = '';
  document.getElementById('pinHint').textContent = '(leave blank to keep current PIN)';
  document.getElementById('riderActive').checked = r.active == 1;
  const br = document.getElementById('riderBranch');
  if (br) br.value = r.branch_id || '';
  document.getElementById('riderFormCard').scrollIntoView({behavior:'smooth'});
}

function resetRiderForm() {
  document.getElementById('riderFormTitle').textContent = 'Add Rider';
  document.getElementById('riderEditId').value = '0';
  document.getElementById('riderFormEl').reset();
  document.getElementById('riderActive').checked = true;
  document.getElementById('pinHint').textContent = '(required for new rider)';
}
</script>
<?php require '_layout_end.php'; ?>
