<?php
// admin/tables.php — The owner sets up seating: areas (floors, rooftop…), tables with seats, and their QR cards.
$activePage = 'tables';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_area') {
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 60) throw new DineError('Give the area a name (up to 60 characters).');
            $id = (int)($_POST['id'] ?? 0);
            $branch = (int)($_POST['branch_id'] ?? 0) ?: null;
            if ($id) db()->prepare('UPDATE dine_areas SET name = ?, branch_id = ?, sort_order = ? WHERE id = ?')->execute([$name, $branch, (int)($_POST['sort_order'] ?? 0), $id]);
            else db()->prepare('INSERT INTO dine_areas (name, branch_id, sort_order) VALUES (?,?,?)')->execute([$name, $branch, (int)($_POST['sort_order'] ?? 0)]);
            header('Location: tables.php?saved=area'); exit;
        }
        if ($action === 'toggle_area') {
            db()->prepare('UPDATE dine_areas SET active = NOT active WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            header('Location: tables.php'); exit;
        }
        if ($action === 'save_table') {
            $id = (int)($_POST['id'] ?? 0) ?: null;
            saveTable($_POST + ['active' => $id ? (int)(getTable($id)['active'] ?? 1) : 1], $id);
            header('Location: tables.php?saved=table'); exit;
        }
        if ($action === 'toggle_table') {
            db()->prepare('UPDATE dine_tables SET active = NOT active WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            header('Location: tables.php'); exit;
        }
        if ($action === 'reprint') {
            reprintTable((int)($_POST['id'] ?? 0));
            header('Location: tables.php?saved=reprint'); exit;
        }
        if ($action === 'qr_switch') {
            saveSetting('qr_orders_need_accept', dineSetting('qr_orders_need_accept', '1') === '1' ? '0' : '1');
            header('Location: tables.php'); exit;
        }
    } catch (DineError $e) {
        $msg = $e->getMessage(); $msgType = 'err';
    }
}
$saved = ['area' => 'Area saved.', 'table' => 'Table saved.', 'reprint' => 'New card made. Print it and replace the old one: the old QR code no longer works.'];
if (isset($saved[$_GET['saved'] ?? ''])) { $msg = $saved[$_GET['saved']]; $msgType = 'ok'; }

$multi    = isMultiBranchEnabled();
$branches = getActiveBranches();
$bNames   = array_column($branches, 'name', 'id');
$areas    = db()->query('SELECT * FROM dine_areas ORDER BY active DESC, sort_order, name')->fetchAll();
$tables   = db()->query('SELECT t.*, a.name AS area_name FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id ORDER BY t.active DESC, a.sort_order, a.name, t.sort_order, t.id')->fetchAll();
$needAccept = dineSetting('qr_orders_need_accept', '1') === '1';
$editT = null; $editA = null;
foreach ($tables as $t) if ((int)($_GET['edit'] ?? 0) === (int)$t['id']) $editT = $t;
foreach ($areas as $a) if ((int)($_GET['area'] ?? 0) === (int)$a['id']) $editA = $a;
$seatsTotal = array_sum(array_map(fn($t) => $t['active'] ? (int)$t['seats'] : 0, $tables));
$today = dineToday(null, date('Y-m-d'));
$rs = fn($n) => 'Rs ' . number_format((float)$n);
require '_layout.php';
?>
<div style="display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:14px">
  <div>
    <h2 class="pg-h">Tables</h2>
    <p style="margin:0;color:var(--text2)">Your seating: areas, tables and seats. Each table gets a QR card customers scan to order.</p>
  </div>
  <?php if ($tables): ?><a class="btn-p" href="table_cards.php" target="_blank" rel="noopener">Print all QR cards</a><?php endif; ?>
</div>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin-bottom:14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<div class="own-stats" style="margin-bottom:16px">
  <div class="dash-stat hero"><span>Tables</span><b><?= count(array_filter($tables, fn($t) => $t['active'])) ?></b><small><?= $seatsTotal ?> seats in all</small></div>
  <div class="dash-stat"><span>Areas</span><b><?= count(array_filter($areas, fn($a) => $a['active'])) ?></b><small>Floors, rooftop and so on</small></div>
  <form method="post" class="dash-stat <?= $needAccept ? '' : 'warn' ?>" style="margin:0">
    <input type="hidden" name="action" value="qr_switch">
    <span>QR orders</span>
    <b style="font-size:20px"><?= $needAccept ? 'Staff accept first' : 'Straight to kitchen' ?></b>
    <button class="btn-g" type="submit" style="margin-top:6px"><?= $needAccept ? 'Send straight to kitchen' : 'Require staff to accept' ?></button>
  </form>
</div>

<?php if ($tables): ?>
<div class="set-card" style="margin-bottom:16px">
  <h3 style="margin:0 0 10px">Today at your tables</h3>
  <div class="own-stats" style="margin:0">
    <div class="dash-stat hero"><span>Dine-in sales</span><b><?= $rs($today['sales']) ?></b><small><?= $today['visits'] ?> table<?= $today['visits'] === 1 ? '' : 's' ?> paid · food after deals</small></div>
    <div class="dash-stat"><span>Average stay</span><b><?= $today['avg_minutes'] ?> min</b><small>From first order to paying</small></div>
    <div class="dash-stat"><span>Tips</span><b><?= $rs($today['tips']) ?></b><small>Per waiter on Floor staff</small></div>
    <div class="dash-stat"><span>Busiest</span><b style="font-size:20px"><?= htmlspecialchars((string)(array_key_first($today['by_table']) ?? '—')) ?></b><small><?= $today['by_area'] ? htmlspecialchars(implode(' · ', array_map(fn($a, $v) => "$a " . $rs($v), array_keys($today['by_area']), $today['by_area']))) : 'No tables paid yet' ?></small></div>
  </div>
</div>
<?php endif; ?>

<?php if ($tables || $areas): ?>
<section class="set-card fl-card" id="floorPlan" aria-labelledby="floorH" style="margin-bottom:16px">
  <div class="fl-head">
    <div><h3 id="floorH" style="margin:0">Floor plan</h3><p style="margin:2px 0 0;color:var(--text2);font-size:14px">Who is where right now, and today's bookings. Drag a booking onto a free table to seat it.</p></div>
    <div class="fl-tools">
      <?php if ($multi && count($branches) > 1): ?>
      <label class="fl" for="flBranch" style="margin:0">Branch</label>
      <select class="fi" id="flBranch" style="width:auto"><option value="0">All branches</option><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select>
      <?php endif; ?>
      <button type="button" class="btn-g" id="flEdit" aria-pressed="false">Edit layout</button>
    </div>
  </div>
  <div id="floor" class="fl-floor"></div>
</section>
<link rel="stylesheet" href="../css/floor.css?v=<?= filemtime(__DIR__ . '/../css/floor.css') ?>">
<script src="../js/ff-floor.js?v=<?= filemtime(__DIR__ . '/../js/ff-floor.js') ?>"></script>
<script>
(function () {
  const el = document.getElementById('floor'), edit = document.getElementById('flEdit'), br = document.getElementById('flBranch');
  let fl = FFFloor.mount(el, { mode: 'live', api: 'floor_api.php', branch: br ? br.value : 0 });
  edit.addEventListener('click', () => {
    const on = fl.mode !== 'edit';
    fl.setMode(on ? 'edit' : 'live');
    edit.textContent = on ? 'Done editing' : 'Edit layout';
    edit.setAttribute('aria-pressed', on);
  });
  if (br) br.addEventListener('change', () => { fl.destroy(); el.innerHTML = ''; el.className = 'fl-floor'; fl = FFFloor.mount(el, { mode: edit.getAttribute('aria-pressed') === 'true' ? 'edit' : 'live', api: 'floor_api.php', branch: br.value }); });
})();
</script>
<?php endif; ?>

<div class="tb-grid">
  <section>
    <?php if (!$tables): ?>
      <div class="set-card" style="color:var(--text2)">No tables yet. Add your areas (optional) and tables with the forms. A small café can skip areas.</div>
    <?php else:
      $byArea = [];
      foreach ($tables as $t) $byArea[$t['area_name'] ?? ''][] = $t;
      foreach ($byArea as $areaName => $list): ?>
        <h3 style="margin:14px 0 8px"><?= htmlspecialchars($areaName ?: 'No area') ?></h3>
        <div class="tb-list">
          <?php foreach ($list as $t): ?>
            <div class="set-card tb-card" style="<?= $t['active'] ? '' : 'opacity:.55' ?>">
              <div class="tb-name"><b><?= htmlspecialchars($t['name']) ?></b><span><?= (int)$t['seats'] ?> seats<?= $multi && $t['branch_id'] ? ' · ' . htmlspecialchars($bNames[$t['branch_id']] ?? '') : '' ?><?= $t['active'] ? '' : ' · off' ?></span></div>
              <div class="tb-acts">
                <a class="btn-g" href="?edit=<?= (int)$t['id'] ?>">Edit</a>
                <a class="btn-g" href="table_cards.php?ids=<?= (int)$t['id'] ?>" target="_blank" rel="noopener">Print card</a>
                <form method="post" data-confirm="The old QR code on this table stops working." data-confirm-title="New card for <?= htmlspecialchars($t['name']) ?>?" data-confirm-ok="Make new card" data-danger><input type="hidden" name="action" value="reprint"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn-g" type="submit">New card</button></form>
                <form method="post"><input type="hidden" name="action" value="toggle_table"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn-g" type="submit"><?= $t['active'] ? 'Switch off' : 'Switch on' ?></button></form>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
    <?php endforeach; endif; ?>
  </section>

  <aside>
    <form method="post" class="set-card" style="margin-bottom:14px">
      <h3 style="margin-bottom:12px"><?= $editT ? 'Edit ' . htmlspecialchars($editT['name']) : 'Add a table' ?></h3>
      <input type="hidden" name="action" value="save_table"><input type="hidden" name="id" value="<?= (int)($editT['id'] ?? 0) ?>">
      <div class="fg"><label class="fl" for="tbName">Name or number *</label><input class="fi" id="tbName" name="name" required maxlength="30" placeholder="e.g. Table 3" value="<?= htmlspecialchars($editT['name'] ?? '') ?>"></div>
      <div class="fg"><label class="fl" for="tbSeats">Seats *</label><input class="fi" id="tbSeats" name="seats" type="number" min="1" max="30" required value="<?= (int)($editT['seats'] ?? 4) ?>"></div>
      <?php if ($areas): ?>
      <div class="fg"><label class="fl" for="tbArea">Area</label><select class="fi" id="tbArea" name="area_id"><option value="">No area</option>
        <?php foreach ($areas as $a) if ($a['active'] || (int)($editT['area_id'] ?? 0) === (int)$a['id']): ?><option value="<?= (int)$a['id'] ?>" <?= (int)($editT['area_id'] ?? 0) === (int)$a['id'] ? 'selected' : '' ?>><?= htmlspecialchars($a['name']) ?></option><?php endif; ?>
      </select></div>
      <?php endif; ?>
      <?php if ($multi && $branches): ?>
      <div class="fg"><label class="fl" for="tbBranch">Branch</label><select class="fi" id="tbBranch" name="branch_id"><option value="">Main</option>
        <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)($editT['branch_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
      </select></div>
      <?php endif; ?>
      <button class="btn-p" type="submit"><?= $editT ? 'Save table' : 'Add table' ?></button>
      <?php if ($editT): ?><a class="btn-g" href="tables.php" style="margin-left:8px">Cancel</a><?php endif; ?>
    </form>

    <div class="set-card">
      <h3 style="margin-bottom:6px">Areas</h3>
      <p style="margin:0 0 10px;font-size:14px;color:var(--text2)">Optional: "Ground floor", "First floor", "Rooftop".</p>
      <?php foreach ($areas as $a): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:1px solid var(--border);<?= $a['active'] ? '' : 'opacity:.55' ?>">
          <span><?= htmlspecialchars($a['name']) ?><?= $a['active'] ? '' : ' (off)' ?></span>
          <span style="display:flex;gap:6px"><a class="btn-g" href="?area=<?= (int)$a['id'] ?>">Rename</a>
            <form method="post"><input type="hidden" name="action" value="toggle_area"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="btn-g" type="submit"><?= $a['active'] ? 'Off' : 'On' ?></button></form></span>
        </div>
      <?php endforeach; ?>
      <form method="post" style="margin-top:10px">
        <input type="hidden" name="action" value="save_area"><input type="hidden" name="id" value="<?= (int)($editA['id'] ?? 0) ?>">
        <div class="fg"><label class="fl" for="arName"><?= $editA ? 'Rename area' : 'New area' ?></label><input class="fi" id="arName" name="name" required maxlength="60" value="<?= htmlspecialchars($editA['name'] ?? '') ?>" placeholder="e.g. Ground floor"></div>
        <div class="fg"><label class="fl" for="arSort">Order</label><input class="fi" id="arSort" name="sort_order" type="number" value="<?= (int)($editA['sort_order'] ?? 0) ?>"></div>
        <?php if ($multi && $branches): ?>
        <div class="fg"><label class="fl" for="arBranch">Branch</label><select class="fi" id="arBranch" name="branch_id"><option value="">Main</option>
          <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)($editA['branch_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
        </select></div>
        <?php endif; ?>
        <button class="btn-p" type="submit"><?= $editA ? 'Save' : 'Add area' ?></button>
      </form>
    </div>
  </aside>
</div>
<style>
.tb-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:18px;align-items:start}
@media (max-width:980px){.tb-grid{grid-template-columns:minmax(0,1fr)}}
.tb-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px}
.tb-card{display:flex;flex-direction:column;gap:10px;margin:0}
.tb-name{display:flex;justify-content:space-between;align-items:baseline;gap:8px}.tb-name b{font-size:18px}.tb-name span{color:var(--text2);font-size:14px}
.tb-acts{display:flex;flex-wrap:wrap;gap:6px}.tb-acts form{margin:0}
.fl-card{padding:14px}
.fl-head{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap;margin-bottom:12px}
.fl-tools{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.fl-floor{height:min(78vh,820px)}
@media (max-width:767px){.fl-floor{height:auto;min-height:70vh}}
</style>
<?php require '_layout_end.php'; ?>
