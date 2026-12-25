<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';

// ── ADD / UPDATE BRANCH ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_branch') {
    $id     = (int)($_POST['branch_id'] ?? 0);
    $name   = trim($_POST['name'] ?? '');
    $addr   = trim($_POST['address'] ?? '');
    $phone  = trim($_POST['phone'] ?? '') ?: null;
    $lat    = trim($_POST['lat'] ?? '');
    $lng    = trim($_POST['lng'] ?? '');
    $open   = $_POST['opening_time'] ?? '11:00';
    $close  = $_POST['closing_time'] ?? '23:00';
    $radius = (float)($_POST['delivery_radius_km'] ?? 8);
    $tier1Km  = (float)($_POST['dc_tier1_km'] ?? 5);
    $tier1Fee = (float)($_POST['dc_tier1_fee'] ?? 80);
    $tier2Fee = (float)($_POST['dc_tier2_fee'] ?? 150);
    $freeAbove = trim($_POST['free_delivery_above'] ?? '') !== '' ? (float)$_POST['free_delivery_above'] : null;
    $prepTime  = (int)($_POST['prep_time_mins'] ?? 25);
    $active    = isset($_POST['active']) ? 1 : 0;
    $sortOrder = (int)($_POST['sort_order'] ?? 0);

    if (!$name || !$addr || $lat === '' || $lng === '') {
        $msg = 'Name, address, and coordinates are required.'; $msgType = 'err';
    } elseif (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
        $msg = 'Invalid latitude/longitude. Lat must be -90 to 90, Lng must be -180 to 180.'; $msgType = 'err';
    } else {
        if ($id > 0) {
            db()->prepare('UPDATE branches SET name=?,address=?,phone=?,lat=?,lng=?,opening_time=?,closing_time=?,delivery_radius_km=?,dc_tier1_km=?,dc_tier1_fee=?,dc_tier2_fee=?,free_delivery_above=?,prep_time_mins=?,active=?,sort_order=? WHERE id=?')
               ->execute([$name,$addr,$phone,$lat,$lng,$open,$close,$radius,$tier1Km,$tier1Fee,$tier2Fee,$freeAbove,$prepTime,$active,$sortOrder,$id]);
            $msg = 'Branch updated!'; $msgType = 'ok';
        } else {
            db()->prepare('INSERT INTO branches (name,address,phone,lat,lng,opening_time,closing_time,delivery_radius_km,dc_tier1_km,dc_tier1_fee,dc_tier2_fee,free_delivery_above,prep_time_mins,active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([$name,$addr,$phone,$lat,$lng,$open,$close,$radius,$tier1Km,$tier1Fee,$tier2Fee,$freeAbove,$prepTime,$active,$sortOrder]);
            $msg = 'Branch added!'; $msgType = 'ok';
        }
    }
}

// ── TOGGLE ACTIVE ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_branch') {
    db()->prepare('UPDATE branches SET active = NOT active WHERE id = ?')->execute([(int)$_POST['id']]);
    header('Location: branches.php'); exit;
}

// ── DELETE BRANCH ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_branch') {
    $id = (int)$_POST['id'];
    $cnt = db()->query('SELECT COUNT(*) FROM branches')->fetchColumn();
    if ($cnt <= 1) {
        $msg = 'Cannot delete the last remaining branch.'; $msgType = 'err';
    } else {
        db()->prepare('DELETE FROM branches WHERE id = ?')->execute([$id]);
        header('Location: branches.php'); exit;
    }
}

// ── TOGGLE MULTI-BRANCH MODE ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_multi_branch') {
    $val = isset($_POST['enabled']) && $_POST['enabled'] === '1' ? '1' : '0';
    db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES ("multi_branch_enabled",?) ON DUPLICATE KEY UPDATE setting_value=?')
       ->execute([$val, $val]);
    header('Location: branches.php'); exit;
}

// Load branches with cashier counts
$branches = [];
try {
    $branches = db()->query("
        SELECT b.*, (SELECT COUNT(*) FROM cashiers c WHERE c.branch_id = b.id AND c.active = 1) AS cashier_count
        FROM branches b ORDER BY b.sort_order, b.id
    ")->fetchAll();
} catch (Exception $e) {
    $msg = 'Run branches.sql first to create the branches table.'; $msgType = 'err';
}

$multiBranchEnabled = isMultiBranchEnabled();
$activePage = 'branches';
require '_layout.php';
?>

<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px">
  <div>
    <h2 class="pg-h">Branches</h2>
    <div style="font-size:13px;color:var(--text3)">Manage physical locations, delivery zones, and pricing</div>
  </div>
</div>

<?php if ($msg): ?>
  <div class="alert <?= $msgType==='ok'?'alert-ok':'alert-err' ?>" style="margin-bottom:16px"><?= $msg ?></div>
<?php endif; ?>

<!-- Multi-Branch Master Toggle -->
<div class="set-card" style="margin-bottom:20px;background:<?= $multiBranchEnabled ? 'var(--greenl)' : 'var(--bg2)' ?>;border-color:<?= $multiBranchEnabled ? 'var(--border)' : 'var(--border)' ?>">
  <div style="display:flex;align-items:center;justify-content:space-between">
    <div>
      <h3 style="margin-bottom:4px">Multi-Branch Mode</h3>
      <p style="font-size:12.5px;color:var(--text2)">
        <?php if ($multiBranchEnabled): ?>
          <b style="color:var(--green)">Enabled</b> — customers select a branch via geolocation, delivery fee varies by distance, menu/inventory can differ per branch.
        <?php else: ?>
          <b>Disabled</b> — site behaves as a single shop. All customers see the same menu and flat delivery fee, as it does today.
        <?php endif; ?>
      </p>
    </div>
    <form method="POST">
      <input type="hidden" name="action" value="toggle_multi_branch">
      <input type="hidden" name="enabled" value="<?= $multiBranchEnabled ? '0' : '1' ?>">
      <button type="submit" class="btn-p" style="width:auto;padding:10px 20px;<?= $multiBranchEnabled ? 'background:var(--text3)' : '' ?>">
        <?= $multiBranchEnabled ? 'Disable Multi-Branch' : 'Enable Multi-Branch' ?>
      </button>
    </form>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 420px;gap:20px;align-items:start">

  <!-- Branch list -->
  <div>
    <?php if (empty($branches)): ?>
      <div class="set-card" style="text-align:center;color:var(--text3);padding:40px">No branches yet. Add one →</div>
    <?php else: ?>
      <?php foreach ($branches as $b): ?>
        <div class="set-card" style="margin-bottom:12px;<?= !$b['active'] ? 'opacity:.6' : '' ?>">
          <div style="display:flex;align-items:flex-start;justify-content:space-between">
            <div style="flex:1">
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
                <h3 style="margin-bottom:0"><?= htmlspecialchars($b['name']) ?></h3>
                <span class="badge <?= $b['active'] ? 'badge-done' : 'badge-rej' ?>"><?= $b['active'] ? '✓ Active' : 'Disabled' ?></span>
                <span class="badge" style="background:var(--bluel);color:var(--blue)">👥 <?= $b['cashier_count'] ?> cashier<?= $b['cashier_count']!=1?'s':'' ?></span>
              </div>
              <div style="font-size:12.5px;color:var(--text2);margin-bottom:6px"><?= htmlspecialchars($b['address']) ?></div>
              <?php if ($b['phone']): ?><div style="font-size:12px;color:var(--text3);margin-bottom:6px"><?= htmlspecialchars($b['phone']) ?></div><?php endif; ?>

              <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px">
                <span style="font-size:11px;background:var(--bg3);padding:3px 9px;border-radius:10px;color:var(--text2)">
                  <?= substr($b['opening_time'],0,5) ?> – <?= substr($b['closing_time'],0,5) ?>
                </span>
                <span style="font-size:11px;background:var(--bg3);padding:3px 9px;border-radius:10px;color:var(--text2)">
                  <?= $b['delivery_radius_km'] ?>km radius
                </span>
                <span style="font-size:11px;background:var(--bg3);padding:3px 9px;border-radius:10px;color:var(--text2)">
                  ≤<?= $b['dc_tier1_km'] ?>km: Rs <?= number_format($b['dc_tier1_fee']) ?> · &gt;<?= $b['dc_tier1_km'] ?>km: Rs <?= number_format($b['dc_tier2_fee']) ?>
                </span>
                <?php if ($b['free_delivery_above']): ?>
                  <span style="font-size:11px;background:var(--greenl);padding:3px 9px;border-radius:10px;color:var(--green)">
                    Free above Rs <?= number_format($b['free_delivery_above']) ?>
                  </span>
                <?php endif; ?>
                <span style="font-size:11px;background:var(--bg3);padding:3px 9px;border-radius:10px;color:var(--text2)">
                  ~<?= $b['prep_time_mins'] ?>min prep
                </span>
              </div>
            </div>
          </div>
          <div style="display:flex;gap:6px;margin-top:12px;padding-top:12px;border-top:1px solid var(--border)">
            <button type="button" class="btn-g" style="font-size:11.5px" onclick="openEditBranch(<?= htmlspecialchars(json_encode($b)) ?>)">Edit</button>
            <button type="button" class="<?= $b['active']?'rej-btn':'acc-btn' ?>" style="font-size:11.5px"
              onclick="submitStandaloneForm('toggle_branch',{id:<?= $b['id'] ?>},'<?= $b['active']?'Disable':'Enable' ?> <?= htmlspecialchars(addslashes($b['name']), ENT_QUOTES) ?>?')">
              <?= $b['active']?'Disable':'Enable' ?>
            </button>
            <button type="button" class="rej-btn" style="font-size:11.5px"
              onclick="submitStandaloneForm('delete_branch',{id:<?= $b['id'] ?>},'Delete <?= htmlspecialchars(addslashes($b['name']), ENT_QUOTES) ?>? This cannot be undone.')">Delete</button>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- Add / Edit form -->
  <div class="set-card" id="branchFormCard">
    <h3 id="branchFormTitle">Add Branch</h3>
    <form method="POST" id="branchFormEl">
      <input type="hidden" name="action" value="save_branch">
      <input type="hidden" name="branch_id" id="branchEditId" value="0">

      <div class="fg"><label class="fl">Branch Name *</label>
        <input class="fi" name="name" id="branchName" placeholder="e.g. DHA Branch" required></div>

      <div class="fg"><label class="fl">Full Address *</label>
        <input class="fi" name="address" id="branchAddress" placeholder="e.g. Plot 5, Phase 5, DHA, Lahore" required></div>

      <div class="fg"><label class="fl">Phone</label>
        <input class="fi" name="phone" id="branchPhone" placeholder="+92 300 1234567"></div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div class="fg"><label class="fl">Latitude *</label>
          <input class="fi" name="lat" id="branchLat" placeholder="e.g. 31.4697" required></div>
        <div class="fg"><label class="fl">Longitude *</label>
          <input class="fi" name="lng" id="branchLng" placeholder="e.g. 74.4127" required></div>
      </div>
      <div style="font-size:11px;color:var(--text3);margin-top:-8px;margin-bottom:12px">
        Find coordinates: right-click the location on <a href="https://maps.google.com" target="_blank" style="color:var(--blue)">Google Maps</a> → click the lat/lng numbers to copy.
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div class="fg"><label class="fl">Opening Time</label>
          <input class="fi" type="time" name="opening_time" id="branchOpen" value="11:00"></div>
        <div class="fg"><label class="fl">Closing Time</label>
          <input class="fi" type="time" name="closing_time" id="branchClose" value="23:00"></div>
      </div>

      <div class="fg"><label class="fl">Avg Prep Time (minutes)</label>
        <input class="fi" type="number" name="prep_time_mins" id="branchPrepTime" value="25" min="5"></div>

      <div style="background:var(--bg3);border-radius:8px;padding:12px;margin-bottom:12px">
        <div style="font-size:12.5px;font-weight:700;margin-bottom:8px">Delivery Pricing</div>
        <div class="fg"><label class="fl">Max Delivery Radius (km)</label>
          <input class="fi" type="number" step="0.5" name="delivery_radius_km" id="branchRadius" value="8" min="1"></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
          <div class="fg"><label class="fl">Tier 1 — Up to (km)</label>
            <input class="fi" type="number" step="0.5" name="dc_tier1_km" id="branchTier1Km" value="5" min="0.5"></div>
          <div class="fg"><label class="fl">Tier 1 Fee (Rs)</label>
            <input class="fi" type="number" name="dc_tier1_fee" id="branchTier1Fee" value="80" min="0"></div>
        </div>
        <div class="fg"><label class="fl">Tier 2 Fee — beyond Tier 1, within radius (Rs)</label>
          <input class="fi" type="number" name="dc_tier2_fee" id="branchTier2Fee" value="150" min="0"></div>
        <div class="fg"><label class="fl">Free Delivery Above (Rs) <span style="color:var(--text3);font-size:11px">optional</span></label>
          <input class="fi" type="number" name="free_delivery_above" id="branchFreeAbove" placeholder="Leave blank to disable"></div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px">
        <div class="fg" style="margin-bottom:0"><label class="fl">Sort Order</label>
          <input class="fi" type="number" name="sort_order" id="branchSort" value="0"></div>
        <div style="display:flex;align-items:flex-end;padding-bottom:10px">
          <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;cursor:pointer">
            <input type="checkbox" name="active" id="branchActive" checked style="accent-color:var(--primary);width:16px;height:16px"> Active
          </label>
        </div>
      </div>

      <div style="display:flex;gap:8px">
        <button type="submit" class="btn-p" style="flex:1">Save Branch</button>
        <button type="button" class="btn-g" onclick="resetBranchForm()" style="flex:1">Cancel</button>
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

function openEditBranch(b) {
  document.getElementById('branchFormTitle').textContent = 'Edit Branch';
  document.getElementById('branchEditId').value      = b.id;
  document.getElementById('branchName').value        = b.name;
  document.getElementById('branchAddress').value     = b.address;
  document.getElementById('branchPhone').value       = b.phone || '';
  document.getElementById('branchLat').value         = b.lat;
  document.getElementById('branchLng').value         = b.lng;
  document.getElementById('branchOpen').value        = (b.opening_time||'11:00:00').substring(0,5);
  document.getElementById('branchClose').value       = (b.closing_time||'23:00:00').substring(0,5);
  document.getElementById('branchPrepTime').value    = b.prep_time_mins;
  document.getElementById('branchRadius').value      = b.delivery_radius_km;
  document.getElementById('branchTier1Km').value     = b.dc_tier1_km;
  document.getElementById('branchTier1Fee').value    = b.dc_tier1_fee;
  document.getElementById('branchTier2Fee').value    = b.dc_tier2_fee;
  document.getElementById('branchFreeAbove').value   = b.free_delivery_above || '';
  document.getElementById('branchSort').value        = b.sort_order;
  document.getElementById('branchActive').checked    = b.active == 1;
  document.getElementById('branchFormCard').scrollIntoView({behavior:'smooth'});
}

function resetBranchForm() {
  document.getElementById('branchFormTitle').textContent = 'Add Branch';
  document.getElementById('branchEditId').value = '0';
  document.getElementById('branchFormEl').reset();
  document.getElementById('branchActive').checked = true;
}
</script>

<?php require '_layout_end.php'; ?>
