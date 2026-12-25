<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/hr_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';
$multiBranch = isMultiBranchEnabled();

// ── ADD / UPDATE CASHIER ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_cashier') {
    $id        = (int)($_POST['id'] ?? 0);
    $name      = trim($_POST['name']     ?? '');
    $username  = trim($_POST['username'] ?? '');
    $password  = trim($_POST['password'] ?? '');
    $branchId  = (int)($_POST['branch_id'] ?? 0) ?: null;

    if (!$name || !$username) {
        $msg = 'Name and username are required.'; $msgType = 'err';
    } else {
        $chk = db()->prepare('SELECT id FROM cashiers WHERE username = ? AND id != ?');
        $chk->execute([$username, $id]);
        if ($chk->fetch()) {
            $msg = 'Username already taken.'; $msgType = 'err';
        } elseif ($id === 0) {
            if (!$password || strlen($password) < 6) {
                $msg = 'Password must be at least 6 characters.'; $msgType = 'err';
            } else {
                db()->prepare('INSERT INTO cashiers (name,username,password,branch_id) VALUES (?,?,?,?)')
                   ->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $branchId]);
                $newId = (int)db()->lastInsertId();
                db()->prepare('UPDATE cashiers SET can_setup_clock = ? WHERE id = ?')->execute([empty($_POST['can_setup_clock']) ? 0 : 1, $newId]);
                staffFollowLogin('cashier', $newId);
                $msg = 'Cashier account created!'; $msgType = 'ok';
            }
        } else {
            if ($password) {
                db()->prepare('UPDATE cashiers SET name=?,username=?,password=?,branch_id=? WHERE id=?')
                   ->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $branchId, $id]);
            } else {
                db()->prepare('UPDATE cashiers SET name=?,username=?,branch_id=? WHERE id=?')
                   ->execute([$name, $username, $branchId, $id]);
            }
            db()->prepare('UPDATE cashiers SET can_setup_clock = ? WHERE id = ?')->execute([empty($_POST['can_setup_clock']) ? 0 : 1, $id]);
            staffFollowLogin('cashier', $id);
            $msg = 'Cashier updated!'; $msgType = 'ok';
        }
    }
}

// ── TOGGLE ACTIVE ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_cashier') {
    db()->prepare('UPDATE cashiers SET active = NOT active WHERE id = ?')->execute([(int)$_POST['id']]);
    header('Location: cashiers.php'); exit;
}

// ── DELETE ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_cashier') {
    db()->prepare('DELETE FROM cashiers WHERE id = ?')->execute([(int)$_POST['id']]);
    header('Location: cashiers.php'); exit;
}

// Load cashiers with branch name
try {
    $cols = db()->query('SHOW COLUMNS FROM cashiers')->fetchAll(PDO::FETCH_COLUMN);
    $hasBranch = in_array('branch_id', $cols);
    $hasLastLogin = in_array('last_login_at', $cols);

    if ($hasBranch) {
        $cashiers = db()->query("
            SELECT c.*, b.name AS branch_name
            FROM cashiers c
            LEFT JOIN branches b ON b.id = c.branch_id
            ORDER BY c.created_at DESC
        ")->fetchAll();
    } else {
        $cashiers = db()->query('SELECT * FROM cashiers ORDER BY created_at DESC')->fetchAll();
    }
} catch (Exception $e) {
    $cashiers = [];
    $hasBranch = false; $hasLastLogin = false;
    $msg = 'Run cashier.sql first to create the cashiers table.'; $msgType = 'err';
}

// Load branches for dropdown
$branches = [];
try { $branches = db()->query('SELECT id,name FROM branches WHERE active=1 ORDER BY sort_order')->fetchAll(); } catch (Exception $e) {}

// Login history for a specific cashier (if requested)
$viewHistoryFor = (int)($_GET['history'] ?? 0);
$loginHistory = [];
if ($viewHistoryFor) {
    try {
        $stmt = db()->prepare('SELECT * FROM cashier_login_log WHERE cashier_id = ? ORDER BY logged_in_at DESC LIMIT 30');
        $stmt->execute([$viewHistoryFor]);
        $loginHistory = $stmt->fetchAll();
    } catch (Exception $e) {}
}

$activePage = 'cashiers';
require '_layout.php';
?>

<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px">
  <div>
    <h2 class="pg-h">Cashier Accounts</h2>
    <div style="font-size:13px;color:var(--text3)">Manage staff who can access the POS terminal</div>
  </div>
  <a href="../cashier/pos.php" target="_blank"
     style="padding:9px 18px;background:var(--primary);color:#fff;border-radius:8px;font-size:13px;font-weight:600;text-decoration:none;white-space:nowrap">
    Open POS →
  </a>
</div>

<?php if ($msg): ?>
  <div class="alert <?= $msgType==='ok'?'alert-ok':'alert-err' ?>" style="margin-bottom:16px"><?= $msg ?></div>
<?php endif; ?>

<?php if ($viewHistoryFor && !empty($loginHistory)): ?>
  <div class="set-card" style="margin-bottom:16px">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
      <h3 style="margin-bottom:0">Login History</h3>
      <a href="cashiers.php" style="font-size:12px;color:var(--text3)">✕ Close</a>
    </div>
    <table class="ct">
      <thead><tr><th>Date & Time</th><th>IP Address</th></tr></thead>
      <tbody>
        <?php foreach ($loginHistory as $h): ?>
          <tr>
            <td style="font-size:12.5px"><?= date('d M Y, g:i A', strtotime($h['logged_in_at'])) ?></td>
            <td style="font-size:12px;font-family:monospace;color:var(--text3)"><?= htmlspecialchars($h['ip_address'] ?? '—') ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 360px;gap:20px;align-items:start">

  <!-- Cashier list -->
  <div>
    <?php if (empty($cashiers)): ?>
      <div class="set-card" style="text-align:center;color:var(--text3);padding:40px">
        No cashier accounts yet. Create one →
      </div>
    <?php else: ?>
      <table class="ct">
        <thead><tr><th>Name</th><th>Username</th><?php if ($hasBranch && $multiBranch): ?><th>Branch</th><?php endif; ?><th>Status</th><th>Last Login</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($cashiers as $c): ?>
            <tr>
              <td style="font-weight:600"><?= htmlspecialchars($c['name']) ?></td>
              <td style="font-family:monospace;color:var(--blue)"><?= htmlspecialchars($c['username']) ?></td>
              <?php if ($hasBranch && $multiBranch): ?>
                <td style="font-size:12px">
                  <?php if (!empty($c['branch_name'])): ?>
                    <span class="badge" style="background:var(--bluel);color:var(--blue)">🏢 <?= htmlspecialchars($c['branch_name']) ?></span>
                  <?php else: ?>
                    <span style="color:var(--text3);font-size:11.5px">Unassigned</span>
                  <?php endif; ?>
                </td>
              <?php endif; ?>
              <td>
                <span class="badge <?= $c['active'] ? 'badge-done' : 'badge-rej' ?>">
                  <?= $c['active'] ? 'Active' : '✕ Disabled' ?>
                </span>
              </td>
              <td style="font-size:11.5px;color:var(--text2)">
                <?php if ($hasLastLogin && !empty($c['last_login_at'])): ?>
                  <?= date('d M, g:i A', strtotime($c['last_login_at'])) ?>
                  <a href="?history=<?= $c['id'] ?>" style="display:block;font-size:10.5px;color:var(--blue)">View history →</a>
                <?php else: ?>
                  <span style="color:var(--text3)">Never logged in</span>
                <?php endif; ?>
              </td>
              <td>
                <div style="display:flex;gap:6px">
                  <button class="btn-g" style="font-size:11.5px"
                    onclick="openEditCashier(<?= htmlspecialchars(json_encode($c)) ?>)">Edit</button>
                  <button class="<?= $c['active'] ? 'rej-btn' : 'acc-btn' ?>" style="font-size:11.5px"
                    onclick="submitStandaloneForm('toggle_cashier',{id:<?= $c['id'] ?>},'<?= $c['active']?'Disable':'Enable' ?> <?= htmlspecialchars(addslashes($c['name']), ENT_QUOTES) ?>?')">
                    <?= $c['active'] ? 'Disable' : 'Enable' ?>
                  </button>
                  <button class="rej-btn" style="font-size:11.5px"
                    onclick="submitStandaloneForm('delete_cashier',{id:<?= $c['id'] ?>},'Delete cashier <?= htmlspecialchars(addslashes($c['name']), ENT_QUOTES) ?>? This cannot be undone.')">
                    Delete
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <!-- Add / Edit form -->
  <div class="set-card" id="cashierForm">
    <h3 id="cashierFormTitle">Add Cashier</h3>
    <form method="POST" id="cashierFormEl">
      <input type="hidden" name="action" value="save_cashier">
      <input type="hidden" name="id" id="cashierEditId" value="0">
      <div class="fg"><label class="fl">Full Name *</label>
        <input class="fi" name="name" id="cashierName" placeholder="e.g. Ahmed Raza" required></div>
      <div class="fg"><label class="fl">Username *</label>
        <input class="fi" name="username" id="cashierUsername" placeholder="e.g. ahmed_cashier" autocomplete="off" required></div>
      <?php if (!empty($branches) && $multiBranch): ?>
      <div class="fg"><label class="fl">Assigned Branch</label>
        <select class="fi" name="branch_id" id="cashierBranch">
          <option value="">— Not assigned —</option>
          <?php foreach ($branches as $b): ?>
            <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <div style="font-size:11px;color:var(--text3);margin-top:3px">This cashier's POS will be scoped to this branch only.</div>
      </div>
      <?php endif; ?>
      <div class="fg">
        <label class="fl">Password <span id="passHint" style="color:var(--text3);font-size:11px">(required for new accounts)</span></label>
        <input class="fi" type="password" name="password" id="cashierPassword" placeholder="Min 6 characters" autocomplete="new-password">
      </div>
      <label class="fg" style="display:flex;gap:8px;align-items:flex-start;cursor:pointer">
        <input type="checkbox" name="can_setup_clock" value="1" id="cashierClock" style="margin-top:4px;width:18px;height:18px">
        <span><b>Can set up clock-in screens</b><span style="display:block;font-size:12.5px;color:var(--text3)">For a branch manager: they can turn a counter tablet into a clock-in screen for their own branch.</span></span>
      </label>
      <div style="display:flex;gap:8px;margin-top:4px">
        <button type="submit" class="btn-p" style="flex:1">Save</button>
        <button type="button" class="btn-g" onclick="resetCashierForm()" style="flex:1">Cancel</button>
      </div>
    </form>
  </div>

</div>

<script>
async function submitStandaloneForm(action, params, confirmMsg) {
  if (confirmMsg && !(await ffConfirm(confirmMsg, { danger: /remove|delete|deactivate|reject|cancel|reset|clear/i.test(confirmMsg) }))) return;
  const form = document.createElement('form'); form.method='POST'; form.style.display='none';
  const a=document.createElement('input'); a.name='action'; a.value=action; form.appendChild(a);
  for(const [k,v] of Object.entries(params)){const i=document.createElement('input');i.name=k;i.value=v;form.appendChild(i);}
  document.body.appendChild(form); form.submit();
}

function openEditCashier(c) {
  document.getElementById('cashierFormTitle').textContent = 'Edit Cashier';
  document.getElementById('cashierEditId').value    = c.id;
  document.getElementById('cashierName').value      = c.name;
  document.getElementById('cashierUsername').value  = c.username;
  document.getElementById('cashierPassword').value  = '';
  document.getElementById('passHint').textContent   = '(leave blank to keep current)';
  const branchEl = document.getElementById('cashierBranch');
  if (branchEl) branchEl.value = c.branch_id || '';
  document.getElementById('cashierClock').checked = +c.can_setup_clock === 1;
  document.getElementById('cashierForm').scrollIntoView({behavior:'smooth'});
}

function resetCashierForm() {
  document.getElementById('cashierFormTitle').textContent = 'Add Cashier';
  document.getElementById('cashierEditId').value   = '0';
  document.getElementById('cashierName').value     = '';
  document.getElementById('cashierUsername').value = '';
  document.getElementById('cashierPassword').value = '';
  document.getElementById('passHint').textContent  = '(required for new accounts)';
  const branchEl = document.getElementById('cashierBranch');
  if (branchEl) branchEl.value = '';
  document.getElementById('cashierClock').checked = false;
}
</script>
<?php require '_layout_end.php'; ?>
