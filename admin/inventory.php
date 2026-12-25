<?php
$activePage = 'inventory';
require_once '../config/db.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';

// ── ADD ITEM ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_item') {
    $name       = trim($_POST['name']          ?? '');
    $cat        = $_POST['category']           ?? 'ingredients';
    $unit       = trim($_POST['unit']          ?? 'kg');
    $qty        = (float)($_POST['quantity']   ?? 0);
    $minQty     = (float)($_POST['min_qty']    ?? 0);
    $cost       = (float)($_POST['cost']       ?? 0);
    $expiry     = trim($_POST['expiry']        ?? '') ?: null;
    $supplier   = trim($_POST['supplier']      ?? '') ?: null;
    $notes      = trim($_POST['notes']         ?? '') ?: null;
    $menuItemId = ($_POST['menu_item_id'] ?? '') !== '' ? (int)$_POST['menu_item_id'] : null;
    $qtyPerSale = (float)($_POST['qty_per_sale'] ?? 1) ?: 1;

    if ($name && $unit) {
        // Detect new columns
        $invCols   = db()->query('SHOW COLUMNS FROM inventory')->fetchAll(PDO::FETCH_COLUMN);
        $hasLink   = in_array('menu_item_id', $invCols);
        $hasBranch = in_array('branch_id', $invCols);

        // Set branch_id — cashier uses their branch, admin uses selected filter or null
        $newBranchId = null;
        if ($hasBranch) {
            if (!empty($_SESSION['cashier_id'])) {
                $newBranchId = (int)($_SESSION['cashier_branch'] ?? 0) ?: null;
            } elseif (!empty($_GET['branch_id'])) {
                $newBranchId = (int)$_GET['branch_id'] ?: null;
            }
        }

        if ($hasLink && $hasBranch) {
            db()->prepare('INSERT INTO inventory (name,category,unit,quantity,qty_per_sale,min_quantity,cost_per_unit,expiry_date,supplier,notes,menu_item_id,branch_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([$name,$cat,$unit,$qty,$qtyPerSale,$minQty,$cost,$expiry,$supplier,$notes,$menuItemId,$newBranchId]);
        } elseif ($hasLink) {
            db()->prepare('INSERT INTO inventory (name,category,unit,quantity,qty_per_sale,min_quantity,cost_per_unit,expiry_date,supplier,notes,menu_item_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([$name,$cat,$unit,$qty,$qtyPerSale,$minQty,$cost,$expiry,$supplier,$notes,$menuItemId]);
        } else {
            db()->prepare('INSERT INTO inventory (name,category,unit,quantity,min_quantity,cost_per_unit,expiry_date,supplier,notes)
                VALUES (?,?,?,?,?,?,?,?,?)')
               ->execute([$name,$cat,$unit,$qty,$minQty,$cost,$expiry,$supplier,$notes]);
        }

        if ($qty > 0 && $cost > 0) {
            $newId = db()->lastInsertId();
            db()->prepare('INSERT INTO inventory_purchases (inventory_id,item_name,quantity,unit,cost_per_unit,total_cost,supplier,purchase_date)
                VALUES (?,?,?,?,?,?,?,CURDATE())')
               ->execute([$newId,$name,$qty,$unit,$cost,$qty*$cost,$supplier]);
        }
        $msg = 'Item added successfully!'; $msgType = 'ok';
    } else {
        $msg = 'Name and unit are required.'; $msgType = 'err';
    }
}

// ── EDIT ITEM ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_item') {
    $id         = (int)$_POST['id'];
    $name       = trim($_POST['name']         ?? '');
    $cat        = $_POST['category']          ?? 'ingredients';
    $unit       = trim($_POST['unit']         ?? 'kg');
    $qty        = (float)($_POST['quantity']  ?? 0);
    $minQty     = (float)($_POST['min_qty']   ?? 0);
    $cost       = (float)($_POST['cost']      ?? 0);
    $expiry     = trim($_POST['expiry']       ?? '') ?: null;
    $sup        = trim($_POST['supplier']     ?? '') ?: null;
    $notes      = trim($_POST['notes']        ?? '') ?: null;
    $menuItemId = ($_POST['menu_item_id'] ?? '') !== '' ? (int)$_POST['menu_item_id'] : null;
    $qtyPerSale = (float)($_POST['qty_per_sale'] ?? 1) ?: 1;

    $invCols = db()->query('SHOW COLUMNS FROM inventory')->fetchAll(PDO::FETCH_COLUMN);
    $hasLink = in_array('menu_item_id', $invCols);

    if ($hasLink) {
        db()->prepare('UPDATE inventory SET name=?,category=?,unit=?,quantity=?,qty_per_sale=?,min_quantity=?,cost_per_unit=?,expiry_date=?,supplier=?,notes=?,menu_item_id=? WHERE id=?')
           ->execute([$name,$cat,$unit,$qty,$qtyPerSale,$minQty,$cost,$expiry,$sup,$notes,$menuItemId,$id]);
    } else {
        db()->prepare('UPDATE inventory SET name=?,category=?,unit=?,quantity=?,min_quantity=?,cost_per_unit=?,expiry_date=?,supplier=?,notes=? WHERE id=?')
           ->execute([$name,$cat,$unit,$qty,$minQty,$cost,$expiry,$sup,$notes,$id]);
    }

    // ── Sync menu item availability based on new quantity ────
    $linkedId = $menuItemId ?? null;
    if ($hasLink && $linkedId) {
        if ($qty <= 0) {
            // Stock gone — disable menu item
            db()->prepare('UPDATE menu_items SET available = 0 WHERE id = ?')->execute([$linkedId]);
        } else {
            // Stock available — re-enable if all linked inventory rows have stock
            $others = db()->prepare('SELECT COUNT(*) FROM inventory WHERE menu_item_id = ? AND id != ? AND quantity <= 0');
            $others->execute([$linkedId, $id]);
            if ((int)$others->fetchColumn() === 0) {
                db()->prepare('UPDATE menu_items SET available = 1 WHERE id = ? AND (deleted_at IS NULL)')->execute([$linkedId]);
            }
        }
    }

    $msg = 'Item updated!'; $msgType = 'ok';
}

// ── DELETE ITEM ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_item') {
    $id = (int)$_POST['id'];
    db()->prepare('DELETE FROM inventory WHERE id = ?')->execute([$id]);
    $msg = 'Item deleted.'; $msgType = 'ok';
}

// ── LOG PURCHASE ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'log_purchase') {
    $invId  = (int)$_POST['inv_id'];
    $qty    = (float)($_POST['qty']          ?? 0);
    $cost   = (float)($_POST['cost']         ?? 0);
    $date   = trim($_POST['date']            ?? date('Y-m-d'));
    $sup    = trim($_POST['supplier']        ?? '') ?: null;
    $notes  = trim($_POST['notes']           ?? '') ?: null;

    // Get item info
    $item = db()->prepare('SELECT * FROM inventory WHERE id = ?');
    $item->execute([$invId]);
    $inv = $item->fetch();

    if ($inv && $qty > 0) {
        // Update stock
        db()->prepare('UPDATE inventory SET quantity = quantity + ?, cost_per_unit = ?, supplier = COALESCE(?,supplier) WHERE id = ?')
           ->execute([$qty, $cost, $sup, $invId]);
        // Log purchase
        db()->prepare('INSERT INTO inventory_purchases (inventory_id,item_name,quantity,unit,cost_per_unit,total_cost,supplier,purchase_date,notes)
            VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute([$invId, $inv['name'], $qty, $inv['unit'], $cost, $qty*$cost, $sup, $date, $notes]);

        // ── Re-enable linked menu item if it was disabled due to zero stock ──
        if ($hasMenuLink && !empty($inv['menu_item_id'])) {
            // Only re-enable if ALL other inventory items linked to this menu item also have stock
            $otherLinked = db()->prepare('SELECT COUNT(*) FROM inventory WHERE menu_item_id = ? AND id != ? AND quantity <= 0');
            $otherLinked->execute([$inv['menu_item_id'], $invId]);
            $stillOutOfStock = (int)$otherLinked->fetchColumn();
            if ($stillOutOfStock === 0) {
                db()->prepare('UPDATE menu_items SET available = 1 WHERE id = ? AND (deleted_at IS NULL)')->execute([$inv['menu_item_id']]);
            }
        }

        $msg = 'Purchase logged, stock updated' . (!empty($inv['menu_item_id']) ? ' & menu item re-enabled!' : '!'); $msgType = 'ok';
    }
}

// ── LOAD DATA ─────────────────────────────────────────────
$invCols    = db()->query('SHOW COLUMNS FROM inventory')->fetchAll(PDO::FETCH_COLUMN);
$hasMenuLink   = in_array('menu_item_id', $invCols);
$hasQtyPerSale = in_array('qty_per_sale', $invCols);
$hasBranchCol  = in_array('branch_id', $invCols);

// Branch scoping
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
$multiBranch       = false;
try { $multiBranch = isMultiBranchEnabled(); } catch (Exception $e) {}
$cashierBranchId   = !empty($_SESSION['cashier_id']) ? (int)($_SESSION['cashier_branch'] ?? 0) : 0;
$adminBranchFilter = (int)($_GET['branch_id'] ?? 0);

$branchWhereClause = '';
$branchParams      = [];

if ($hasBranchCol && $multiBranch) {
    if (!empty($_SESSION['cashier_id']) && $cashierBranchId) {
        // Cashier: show only their branch inventory
        $branchWhereClause = 'WHERE branch_id = ?';
        $branchParams      = [$cashierBranchId];
    } elseif (!empty($_SESSION['admin_id']) && $adminBranchFilter) {
        // Admin with filter selected
        $branchWhereClause = 'WHERE branch_id = ?';
        $branchParams      = [$adminBranchFilter];
    }
    // Admin with no filter = show all branches
}

$stmt = db()->prepare("SELECT * FROM inventory $branchWhereClause ORDER BY category, name");
$stmt->execute($branchParams);
$items = $stmt->fetchAll();

// Load branches for admin filter dropdown
$allBranches = [];
if (!empty($_SESSION['admin_id'])) {
    try { $allBranches = getActiveBranches(); } catch (Exception $e) {}
}

$menuItems = db()->query("SELECT id, name, emoji FROM menu_items WHERE deleted_at IS NULL ORDER BY name")->fetchAll();
$today    = date('Y-m-d');
$in7days  = date('Y-m-d', strtotime('+7 days'));

// Stats
$totalValue  = array_sum(array_map(fn($i) => $i['quantity'] * $i['cost_per_unit'], $items));
$lowStock    = array_filter($items, fn($i) => $i['quantity'] <= $i['min_quantity']);
$expiringSoon= array_filter($items, fn($i) => $i['expiry_date'] && $i['expiry_date'] <= $in7days && $i['expiry_date'] >= $today);
$expired     = array_filter($items, fn($i) => $i['expiry_date'] && $i['expiry_date'] < $today);

// Spending report — last 30 days
$spending = db()->query("SELECT DATE_FORMAT(purchase_date,'%d %b %Y') as day,
    purchase_date,
    SUM(total_cost) as daily_total,
    COUNT(*) as purchases,
    GROUP_CONCAT(item_name ORDER BY item_name SEPARATOR ', ') as items_bought
    FROM inventory_purchases
    WHERE purchase_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    GROUP BY purchase_date ORDER BY purchase_date DESC")->fetchAll();

$totalSpent30 = array_sum(array_column($spending, 'daily_total'));

// All purchases for table
$allPurchases = db()->query("SELECT p.*, i.unit as item_unit FROM inventory_purchases p
    LEFT JOIN inventory i ON i.id = p.inventory_id
    ORDER BY p.purchase_date DESC, p.created_at DESC LIMIT 50")->fetchAll();

require '_layout.php';

$catLabels  = ['ingredients'=>'Ingredients','packaged'=>'Packaged','packaging'=>'Packaging'];
$catColors  = ['ingredients'=>'var(--primary)','packaged'=>'var(--blue)','packaging'=>'var(--green)'];

function stockStatus($qty, $min, $expiry, $today): array {
    if ($expiry && $expiry < $today) return ['expired','badge-rej','Expired'];
    if ($expiry && $expiry <= date('Y-m-d', strtotime('+7 days'))) return ['expiring','badge-wait','Expiring Soon'];
    if ($qty <= 0)    return ['out','badge-rej','Out of Stock'];
    if ($qty <= $min) return ['low','badge-wait','Low Stock'];
    return ['ok','badge-done','In Stock'];
}
?>

<style>
.inv-tabs{display:flex;gap:2px;background:var(--bg3);border-radius:8px;padding:4px;margin-bottom:20px;width:fit-content}
.inv-tab{padding:8px 18px;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;color:var(--text2);border:none;background:transparent;transition:.2s}
.inv-tab.active{background:var(--bg2);color:var(--text);box-shadow:0 1px 4px rgba(0,0,0,.08)}
.inv-section{display:none}.inv-section.active{display:block}
.alert-row{animation:highlight .8s ease}
@keyframes highlight{0%{background:#fff3cd}100%{background:transparent}}
.sort-th{cursor:pointer;user-select:none;white-space:nowrap}
.sort-th:hover{color:var(--primary)}
.editable-row{display:none}
.editable-row.open{display:table-row}
.fi-sm{padding:6px 9px;border:1.5px solid var(--border);border-radius:6px;font-size:12px;background:var(--bg);outline:none;width:100%}
.fi-sm:focus{border-color:var(--primary)}
.spend-bar{height:6px;border-radius:3px;background:var(--primary);transition:width .6s}
.cat-pill{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:600}
</style>

<!-- Page header -->
<div style="margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
  <div>
    <h2 class="pg-h">Inventory Management</h2>
    <p style="font-size:13px;color:var(--text2);margin-top:3px">Track stock, spending & expiry in one place</p>
    <?php if ($multiBranch && !empty($_SESSION['cashier_id']) && $cashierBranchId): ?>
      <?php $myBranch = getBranch($cashierBranchId); ?>
      <div style="margin-top:5px">
        <span style="font-size:12px;background:var(--bluel);color:var(--blue);padding:3px 10px;border-radius:10px;font-weight:600">
          <?= htmlspecialchars($myBranch['name'] ?? 'Your Branch') ?> — branch inventory only
        </span>
      </div>
    <?php endif; ?>
  </div>
  <div style="display:flex;gap:8px;align-items:center">
    <?php if ($multiBranch && !empty($_SESSION['admin_id']) && !empty($allBranches)): ?>
      <form method="GET" style="display:flex;gap:6px;align-items:center">
        <select name="branch_id" class="fi" style="font-size:12.5px;padding:7px 10px;width:auto" onchange="this.form.submit()">
          <option value="">All Branches</option>
          <?php foreach ($allBranches as $b): ?>
            <option value="<?= $b['id'] ?>" <?= $adminBranchFilter == $b['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($b['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>
    <?php endif; ?>
    <button onclick="showTab('add')" style="background:var(--primary);color:#fff;padding:9px 18px;border-radius:8px;font-size:13px;font-weight:700;border:none;cursor:pointer">+ Add Item</button>
  </div>
</div>

<?php if ($msg): ?>
  <div class="alert <?= $msgType==='ok'?'alert-ok':'alert-err' ?>" style="margin-bottom:16px"><?= $msg ?></div>
<?php endif; ?>

<!-- Alert banners -->
<?php if (!empty($expired)): ?>
  <div style="background:#fdecea;border:1.5px solid #f7c1c1;border-radius:9px;padding:12px 16px;margin-bottom:10px;font-size:13px;color:#a32d2d;font-weight:600">
    <?= count($expired) ?> item(s) <b>EXPIRED</b>:
    <?= implode(', ', array_map(fn($i) => htmlspecialchars($i['name']), $expired)) ?>
  </div>
<?php endif; ?>
<?php if (!empty($expiringSoon)): ?>
  <div style="background:var(--gl);border:1.5px solid var(--tk-rule);border-radius:9px;padding:12px 16px;margin-bottom:10px;font-size:13px;color:#7A5800;font-weight:600">
    <?= count($expiringSoon) ?> item(s) expiring within 7 days:
    <?= implode(', ', array_map(fn($i) => htmlspecialchars($i['name']).' ('.$i['expiry_date'].')', $expiringSoon)) ?>
  </div>
<?php endif; ?>
<?php if (!empty($lowStock)): ?>
  <div style="background:var(--pl);border:1.5px solid #FFDDD0;border-radius:9px;padding:12px 16px;margin-bottom:14px;font-size:13px;color:var(--primary);font-weight:600">
    <?= count($lowStock) ?> item(s) low on stock:
    <?= implode(', ', array_map(fn($i) => htmlspecialchars($i['name']).' ('.$i['quantity'].' '.$i['unit'].')', $lowStock)) ?>
  </div>
<?php endif; ?>

<!-- Summary cards -->
<div class="own-stats">
  <div class="dash-stat hero"><span>Stock value</span><b>Rs <?= number_format($totalValue) ?></b><small>What your stock cost you</small></div>
  <div class="dash-stat"><span>Items tracked</span><b><?= number_format(count($items)) ?></b><small><?= count(array_unique(array_column($items, 'category'))) ?> categories</small></div>
  <div class="dash-stat <?= $lowStock ? 'warn' : '' ?>"><span>Low or out of stock</span><b><?= count($lowStock) ?></b><small><?= $lowStock ? 'Restock soon' : 'Everything is stocked' ?></small></div>
  <div class="dash-stat"><span>Spent, last 30 days</span><b>Rs <?= number_format($totalSpent30) ?></b><small>On stock purchases</small></div>
</div>

<!-- Tabs -->
<div class="inv-tabs">
  <button class="inv-tab active" onclick="showTab('stock')"     id="tab-stock">Stock</button>
  <button class="inv-tab"        onclick="showTab('spending')"  id="tab-spending">Spending</button>
  <button class="inv-tab"        onclick="showTab('purchases')" id="tab-purchases">Purchase Log</button>
  <button class="inv-tab"        onclick="showTab('add')"       id="tab-add">+ Add Item</button>
</div>

<!-- ══ TAB: STOCK ════════════════════════════════════════ -->
<div class="inv-section active" id="sec-stock">
  <!-- Category filter -->
  <div style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap">
    <button onclick="filterCat('all')"         class="cc active" id="cf-all">All (<?= count($items) ?>)</button>
    <button onclick="filterCat('ingredients')" class="cc"        id="cf-ingredients">Ingredients</button>
    <button onclick="filterCat('packaged')"    class="cc"        id="cf-packaged">Packaged</button>
    <button onclick="filterCat('packaging')"   class="cc"        id="cf-packaging">Packaging</button>
    <input id="invSearch" class="fi" style="width:200px;padding:7px 11px;font-size:12.5px" placeholder="Search item...">
  </div>

  <table class="ot" id="stockTable">
    <thead>
      <tr>
        <th class="sort-th" onclick="sortTable(0)">Item ↕</th>
        <th>Category</th>
        <?php if ($multiBranch && $hasBranchCol && empty($_SESSION['cashier_id'])): ?>
        <th>Branch</th>
        <?php endif; ?>
        <th class="sort-th" onclick="sortTable(2)">Quantity ↕</th>
        <th>Min Stock</th>
        <th class="sort-th" onclick="sortTable(4)">Cost/Unit ↕</th>
        <th class="sort-th" onclick="sortTable(5)">Total Value ↕</th>
        <th class="sort-th" onclick="sortTable(6)">Expiry ↕</th>
        <?php if ($hasMenuLink): ?><th>Linked Menu Item</th><?php endif; ?>
        <th>Status</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody data-pager="25" data-pager-fit data-pager-item="tr[data-cat]" data-pager-label="Stock pages">
      <?php
      // Build menu item lookup for display
      $menuItemLookup = [];
      foreach ($menuItems as $mi) { $menuItemLookup[$mi['id']] = $mi; }

      // Build branch name lookup for display
      $branchNameLookup = [];
      $branchColorMap   = ['#E8F4FF','#FFF0E8','#E8FFE8','#F8E8FF','#FFFFE8'];
      $branchTextMap    = ['#1a6ea8','#a85a1a','#1a8a1a','#8a1aa8','#8a8a1a'];
      foreach ($allBranches as $idx => $b) {
          $branchNameLookup[$b['id']] = [
              'name'  => $b['name'],
              'bg'    => $branchColorMap[$idx % count($branchColorMap)],
              'color' => $branchTextMap[$idx % count($branchTextMap)],
          ];
      }

      foreach ($items as $item):
        [$stClass, $badgeClass, $stLabel] = stockStatus($item['quantity'], $item['min_quantity'], $item['expiry_date'], $today);
        $rowBg = $stClass === 'expired' ? 'background:var(--st-bad-soft)' : ($stClass === 'low' || $stClass === 'out' ? 'background:#fffaf5' : ($stClass === 'expiring' ? 'background:#fffef0' : ''));
        $totalVal  = $item['quantity'] * $item['cost_per_unit'];
        $linkedItem = ($hasMenuLink && !empty($item['menu_item_id'])) ? ($menuItemLookup[$item['menu_item_id']] ?? null) : null;
        $itemBranch = ($hasBranchCol && !empty($item['branch_id'])) ? ($branchNameLookup[$item['branch_id']] ?? null) : null;
      ?>
        <tr data-cat="<?= $item['category'] ?>" data-name="<?= strtolower(htmlspecialchars($item['name'])) ?>" style="<?= $rowBg ?>">
          <td>
            <div style="font-weight:600;font-size:13px"><?= htmlspecialchars($item['name']) ?></div>
            <?php if ($item['supplier']): ?><div style="font-size:11px;color:var(--text3)"><?= htmlspecialchars($item['supplier']) ?></div><?php endif; ?>
          </td>
          <td>
            <span class="cat-pill" style="background:<?= $item['category']==='ingredients'?'var(--pl)':($item['category']==='packaged'?'var(--bluel)':'var(--greenl)') ?>;color:<?= $catColors[$item['category']] ?>">
              <?= $catLabels[$item['category']] ?? $item['category'] ?>
            </span>
          </td>
          <?php if ($multiBranch && $hasBranchCol && empty($_SESSION['cashier_id'])): ?>
          <td>
            <?php if ($itemBranch): ?>
              <span style="font-size:11px;font-weight:600;padding:3px 9px;border-radius:10px;white-space:nowrap;background:<?= $itemBranch['bg'] ?>;color:<?= $itemBranch['color'] ?>">
                <?= htmlspecialchars($itemBranch['name']) ?>
              </span>
            <?php else: ?>
              <span style="font-size:11px;color:var(--text3);padding:3px 9px;border-radius:10px;background:var(--bg3)">All Branches</span>
            <?php endif; ?>
          </td>
          <?php endif; ?>
          <td>
            <span style="font-weight:700;font-size:14px;color:<?= $item['quantity'] <= $item['min_quantity'] ? 'var(--primary)' : 'var(--text)' ?>">
              <?= number_format($item['quantity'], 2) ?>
            </span>
            <span style="font-size:11px;color:var(--text3)"> <?= $item['unit'] ?></span>
          </td>
          <td style="font-size:12.5px;color:var(--text2)"><?= number_format($item['min_quantity'], 2) ?> <?= $item['unit'] ?></td>
          <td style="font-size:13px">Rs <?= number_format($item['cost_per_unit'], 2) ?></td>
          <td style="font-weight:600;color:var(--green)">Rs <?= number_format($totalVal) ?></td>
          <td style="font-size:12px;<?= $item['expiry_date'] && $item['expiry_date'] <= $in7days ? 'color:var(--primary);font-weight:600' : 'color:var(--text2)' ?>">
            <?= $item['expiry_date'] ? date('d M Y', strtotime($item['expiry_date'])) : '—' ?>
          </td>
          <?php if ($hasMenuLink): ?>
          <td style="font-size:12px">
            <?php if ($linkedItem): ?>
              <span style="color:var(--blue);font-weight:600"><?= $linkedItem['emoji'] ?> <?= htmlspecialchars($linkedItem['name']) ?></span>
              <?php if ($hasQtyPerSale): ?>
              <div style="font-size:10.5px;color:var(--text3)">−<?= number_format($item['qty_per_sale'],2) ?> per sale</div>
              <?php endif; ?>
            <?php else: ?>
              <span style="color:var(--text3)">Not linked</span>
            <?php endif; ?>
          </td>
          <?php endif; ?>
          <td><span class="badge <?= $badgeClass ?>"><?= $stLabel ?></span></td>
          <td style="white-space:nowrap">
            <button onclick="openEdit(<?= $item['id'] ?>)" style="background:var(--bluel);color:var(--blue);border:1px solid var(--border);padding:5px 10px;border-radius:5px;font-size:11px;font-weight:600;cursor:pointer;margin-right:4px">Edit</button>
            <button onclick="openRestock(<?= $item['id'] ?>, '<?= htmlspecialchars(addslashes($item['name']), ENT_QUOTES) ?>', <?= $item['cost_per_unit'] ?>)" style="background:var(--greenl);color:var(--green);border:1px solid var(--border);padding:5px 10px;border-radius:5px;font-size:11px;font-weight:600;cursor:pointer">+ Restock</button>
          </td>
        </tr>
        <!-- Edit row -->
        <tr class="editable-row" id="edit-<?= $item['id'] ?>">
          <td colspan="9" style="padding:0">
            <form method="POST" style="background:var(--bluel);padding:14px 16px;border-bottom:2px solid var(--blue)">
              <input type="hidden" name="action" value="edit_item">
              <input type="hidden" name="id"     value="<?= $item['id'] ?>">
              <div style="display:grid;grid-template-columns:repeat(5,1fr) auto auto;gap:8px;align-items:end">
                <div><label class="fl">Name</label><input class="fi-sm" name="name"     value="<?= htmlspecialchars($item['name']) ?>" required></div>
                <div><label class="fl">Category</label>
                  <select class="fi-sm" name="category">
                    <option value="ingredients" <?= $item['category']==='ingredients'?'selected':'' ?>>Ingredients</option>
                    <option value="packaged"    <?= $item['category']==='packaged'?'selected':'' ?>>Packaged</option>
                    <option value="packaging"   <?= $item['category']==='packaging'?'selected':'' ?>>Packaging</option>
                  </select>
                </div>
                <div><label class="fl">Qty</label><input class="fi-sm" type="number" step="0.01" name="quantity" value="<?= $item['quantity'] ?>"></div>
                <div><label class="fl">Min Qty</label><input class="fi-sm" type="number" step="0.01" name="min_qty" value="<?= $item['min_quantity'] ?>"></div>
                <div><label class="fl">Cost/Unit (Rs)</label><input class="fi-sm" type="number" step="0.01" name="cost" value="<?= $item['cost_per_unit'] ?>"></div>
                <div><label class="fl">Unit</label><input class="fi-sm" name="unit" value="<?= htmlspecialchars($item['unit']) ?>"></div>
                <div><label class="fl">Expiry</label><input class="fi-sm" type="date" name="expiry" value="<?= $item['expiry_date'] ?? '' ?>"></div>
              </div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px">
                <div><label class="fl">Supplier</label><input class="fi-sm" name="supplier" value="<?= htmlspecialchars($item['supplier'] ?? '') ?>"></div>
                <div><label class="fl">Notes</label><input class="fi-sm" name="notes" value="<?= htmlspecialchars($item['notes'] ?? '') ?>"></div>
              </div>
              <?php if ($hasMenuLink): ?>
              <div style="display:grid;grid-template-columns:2fr 1fr;gap:8px;margin-top:8px;background:#fff;border-radius:6px;padding:8px 10px;border:1px solid var(--border)">
                <div>
                  <label class="fl">Linked Menu Item (auto-deduct on delivery)</label>
                  <select class="fi-sm" name="menu_item_id">
                    <option value="">— Not linked —</option>
                    <?php foreach ($menuItems as $mi): ?>
                      <option value="<?= $mi['id'] ?>" <?= ($item['menu_item_id'] ?? '') == $mi['id'] ? 'selected' : '' ?>><?= $mi['emoji'] ?> <?= htmlspecialchars($mi['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="fl">Qty Deducted per Sale</label>
                  <input class="fi-sm" type="number" step="0.01" min="0.01" name="qty_per_sale" value="<?= number_format($item['qty_per_sale'] ?? 1, 2) ?>">
                </div>
              </div>
              <?php endif; ?>
              <div style="display:flex;gap:8px;margin-top:10px">
                <button type="submit" class="acc-btn">Save Changes</button>
                <button type="button" onclick="closeEdit(<?= $item['id'] ?>)" class="btn-g">Cancel</button>
                <button type="button" class="rej-btn" onclick="submitStandaloneForm('delete_item',{id:<?= $item['id'] ?>},'Delete <?= htmlspecialchars(addslashes($item['name']), ENT_QUOTES) ?>?')">Delete</button>
              </div>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<!-- ══ TAB: SPENDING REPORT ════════════════════════════════ -->
<div class="inv-section" id="sec-spending">
  <div style="font-size:14px;font-weight:700;margin-bottom:14px">
    Daily Spending Report — Last 30 Days
    <span style="font-size:13px;font-weight:400;color:var(--text3);margin-left:8px">Total: <b style="color:var(--primary)">Rs <?= number_format($totalSpent30) ?></b></span>
  </div>

  <?php if (empty($spending)): ?>
    <div style="text-align:center;padding:40px;color:var(--text3);font-size:13px">No purchases in the last 30 days</div>
  <?php else:
    $maxDay = max(array_column($spending, 'daily_total'));
  ?>
    <table class="ot">
      <thead>
        <tr><th>Date</th><th>Items Purchased</th><th># Purchases</th><th>Amount Spent</th><th>Spend Bar</th></tr>
      </thead>
      <tbody data-pager="25" data-pager-fit data-pager-label="Spending pages">
        <?php foreach ($spending as $s): ?>
          <tr>
            <td style="font-weight:600;white-space:nowrap"><?= $s['day'] ?></td>
            <td style="font-size:12px;color:var(--text2);max-width:280px"><?= htmlspecialchars($s['items_bought']) ?></td>
            <td style="text-align:center;color:var(--text3)"><?= $s['purchases'] ?></td>
            <td style="font-weight:700;color:var(--primary)">Rs <?= number_format($s['daily_total']) ?></td>
            <td style="min-width:120px">
              <div style="background:var(--bg3);height:6px;border-radius:3px;overflow:hidden">
                <div class="spend-bar" style="width:<?= round(($s['daily_total']/$maxDay)*100) ?>%"></div>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr style="background:var(--bg3)">
          <td colspan="3" style="font-weight:700;padding:10px 14px">30-Day Total</td>
          <td style="font-weight:700;color:var(--primary);padding:10px 14px">Rs <?= number_format($totalSpent30) ?></td>
          <td></td>
        </tr>
      </tfoot>
    </table>
  <?php endif; ?>
</div>

<!-- ══ TAB: PURCHASE LOG ════════════════════════════════════ -->
<div class="inv-section" id="sec-purchases">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
    <div style="font-size:14px;font-weight:700">Purchase History (Last 50 entries)</div>
    <button onclick="openRestock(0,'')" style="background:var(--primary);color:#fff;padding:7px 14px;border-radius:7px;font-size:12px;font-weight:700;border:none;cursor:pointer">+ Log Purchase</button>
  </div>

  <table class="ot">
    <thead>
      <tr><th>Date</th><th>Item</th><th>Qty</th><th>Cost/Unit</th><th>Total</th><th>Supplier</th><th>Notes</th></tr>
    </thead>
    <tbody data-pager="25" data-pager-fit data-pager-label="Purchase pages">
      <?php foreach ($allPurchases as $p): ?>
        <tr>
          <td style="white-space:nowrap;font-weight:600"><?= date('d M Y', strtotime($p['purchase_date'])) ?></td>
          <td style="font-weight:500"><?= htmlspecialchars($p['item_name']) ?></td>
          <td><?= number_format($p['quantity'],2) ?> <?= htmlspecialchars($p['unit'] ?? '') ?></td>
          <td>Rs <?= number_format($p['cost_per_unit'],2) ?></td>
          <td style="font-weight:700;color:var(--green)">Rs <?= number_format($p['total_cost']) ?></td>
          <td style="font-size:12px;color:var(--text2)"><?= htmlspecialchars($p['supplier'] ?? '—') ?></td>
          <td style="font-size:12px;color:var(--text3)"><?= htmlspecialchars($p['notes'] ?? '—') ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<!-- ══ TAB: ADD ITEM ════════════════════════════════════════ -->
<div class="inv-section" id="sec-add">
  <div style="max-width:700px">
    <div style="font-size:15px;font-weight:700;margin-bottom:16px">Add New Inventory Item</div>
    <div style="background:var(--bg2);border:1px solid var(--border);border-radius:10px;padding:20px">
      <form method="POST">
        <input type="hidden" name="action" value="add_item">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="fg"><label class="fl">Item Name *</label><input class="fi" name="name" placeholder="e.g. Chicken Breast" required></div>
          <div class="fg"><label class="fl">Category *</label>
            <select class="fi" name="category">
              <option value="ingredients">Ingredients</option>
              <option value="packaged">Packaged Items</option>
              <option value="packaging">Packaging Materials</option>
            </select>
          </div>
          <div class="fg"><label class="fl">Unit *</label>
            <select class="fi" name="unit">
              <option value="kg">kg</option><option value="g">g</option><option value="ltr">ltr</option>
              <option value="ml">ml</option><option value="pcs">pcs</option><option value="btl">bottles</option>
              <option value="cans">cans</option><option value="pkt">packets</option><option value="dz">dozen</option>
            </select>
          </div>
          <div class="fg"><label class="fl">Current Quantity</label><input class="fi" type="number" step="0.01" name="quantity" placeholder="0" value="0"></div>
          <div class="fg"><label class="fl">Minimum Stock (alert level)</label><input class="fi" type="number" step="0.01" name="min_qty" placeholder="0" value="0"></div>
          <div class="fg"><label class="fl">Cost per Unit (Rs)</label><input class="fi" type="number" step="0.01" name="cost" placeholder="0.00"></div>
          <div class="fg"><label class="fl">Expiry Date</label><input class="fi" type="date" name="expiry"></div>
          <div class="fg"><label class="fl">Supplier</label><input class="fi" name="supplier" placeholder="e.g. Al-Fatah Meats"></div>
        </div>
        <div class="fg"><label class="fl">Notes</label><input class="fi" name="notes" placeholder="Any additional notes..."></div>

        <?php if ($hasMenuLink): ?>
        <div style="background:var(--bluel);border:1px solid var(--border);border-radius:8px;padding:12px;margin-bottom:12px">
          <div style="font-size:13px;font-weight:700;margin-bottom:8px">Auto-Deduct on Order Delivery</div>
          <p style="font-size:11.5px;color:var(--text2);margin-bottom:10px">Link this inventory item to a menu product. When that product is delivered, stock will automatically decrease.</p>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
            <div class="fg" style="margin-bottom:0">
              <label class="fl">Linked Menu Item</label>
              <select class="fi" name="menu_item_id">
                <option value="">— Not linked —</option>
                <?php foreach ($menuItems as $mi): ?>
                  <option value="<?= $mi['id'] ?>"><?= $mi['emoji'] ?> <?= htmlspecialchars($mi['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="fg" style="margin-bottom:0">
              <label class="fl">Qty to Deduct per Sale</label>
              <input class="fi" type="number" step="0.01" min="0.01" name="qty_per_sale" value="1" placeholder="1">
              <div style="font-size:11px;color:var(--text3);margin-top:4px">e.g. 1 bottle per sandwich sold</div>
            </div>
          </div>
        </div>
        <?php else: ?>
        <div style="background:var(--gl);border:1px solid var(--tk-rule);border-radius:8px;padding:10px;margin-bottom:12px;font-size:12px;color:var(--gold)">
          Run <code>inventory_link.sql</code> to enable auto-deduction linking.
        </div>
        <?php endif; ?>

        <button type="submit" class="btn-p" style="margin-top:4px">Add to Inventory</button>
      </form>
    </div>
  </div>
</div>

<!-- ══ RESTOCK MODAL ════════════════════════════════════════ -->
<div class="modal-ov" id="restockMod">
  <div class="modal" style="text-align:left;max-width:440px">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:4px">Log Purchase / Restock</h3>
    <p style="font-size:12.5px;color:var(--text2);margin-bottom:16px" id="restockSubtitle">Adding stock</p>
    <form method="POST">
      <input type="hidden" name="action" value="log_purchase">
      <input type="hidden" name="inv_id" id="restockId">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div class="fg"><label class="fl">Quantity Received *</label><input class="fi" type="number" step="0.01" name="qty" id="restockQty" placeholder="e.g. 10" required></div>
        <div class="fg"><label class="fl">Cost per Unit (Rs) *</label><input class="fi" type="number" step="0.01" name="cost" id="restockCost" placeholder="0.00" required></div>
        <div class="fg"><label class="fl">Purchase Date</label><input class="fi" type="date" name="date" value="<?= date('Y-m-d') ?>"></div>
        <div class="fg"><label class="fl">Supplier</label><input class="fi" name="supplier" id="restockSup" placeholder="Supplier name"></div>
      </div>
      <div class="fg"><label class="fl">Notes</label><input class="fi" name="notes" placeholder="Optional notes..."></div>
      <div style="display:flex;gap:8px;margin-top:6px">
        <button type="submit" class="btn-p" style="flex:1">Save Purchase</button>
        <button type="button" class="btn-g" onclick="document.getElementById('restockMod').classList.remove('open')">Cancel</button>
      </div>
    </form>
  </div>
</div>

<script src="../js/app.js"></script>
<script>
async function submitStandaloneForm(action, params, confirmMsg) {
  if (confirmMsg && !(await ffConfirm(confirmMsg, { danger: /remove|delete|deactivate|reject|cancel|reset|clear/i.test(confirmMsg) }))) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.style.display = 'none';
  const a = document.createElement('input'); a.name='action'; a.value=action; form.appendChild(a);
  for (const [k,v] of Object.entries(params)) {
    const inp = document.createElement('input'); inp.name=k; inp.value=v; form.appendChild(inp);
  }
  document.body.appendChild(form);
  form.submit();
}

// ── Tab switching ─────────────────────────────────────────
function showTab(name) {
  document.querySelectorAll('.inv-section').forEach(s => s.classList.remove('active'));
  document.querySelectorAll('.inv-tab').forEach(t => t.classList.remove('active'));
  document.getElementById('sec-' + name).classList.add('active');
  document.getElementById('tab-' + name).classList.add('active');
}

// ── Category filter ───────────────────────────────────────
function filterCat(cat) {
  document.querySelectorAll('[id^="cf-"]').forEach(b => b.classList.remove('active'));
  document.getElementById('cf-' + cat).classList.add('active');
  document.querySelectorAll('#stockTable tbody tr[data-cat]').forEach(tr => {
    tr.style.display = (cat === 'all' || tr.dataset.cat === cat) ? '' : 'none';
    // Hide associated edit row too
    const editRow = document.getElementById('edit-' + tr.querySelector('button[onclick*="openEdit"]')?.getAttribute('onclick')?.match(/\d+/)?.[0]);
    if (editRow) editRow.style.display = 'none';
  });
}

// ── Search ────────────────────────────────────────────────
document.getElementById('invSearch')?.addEventListener('input', function() {
  const q = this.value.toLowerCase();
  document.querySelectorAll('#stockTable tbody tr[data-cat]').forEach(tr => {
    tr.style.display = tr.dataset.name.includes(q) ? '' : 'none';
  });
});

// ── Sort table ────────────────────────────────────────────
let sortDir = {};
function sortTable(col) {
  const tbody = document.querySelector('#stockTable tbody');
  const rows  = Array.from(tbody.querySelectorAll('tr[data-cat]'));
  sortDir[col] = !sortDir[col];
  rows.sort((a, b) => {
    const av = a.cells[col]?.textContent.replace(/^\s*Rs|[,\s]/g,'').trim() || '';
    const bv = b.cells[col]?.textContent.replace(/^\s*Rs|[,\s]/g,'').trim() || '';
    const an = parseFloat(av), bn = parseFloat(bv);
    const cmp = isNaN(an) ? av.localeCompare(bv) : an - bn;
    return sortDir[col] ? cmp : -cmp;
  });
  rows.forEach(r => tbody.appendChild(r));
}

// ── Edit row ──────────────────────────────────────────────
function openEdit(id) {
  document.querySelectorAll('.editable-row').forEach(r => r.classList.remove('open'));
  document.getElementById('edit-' + id).classList.add('open');
}
function closeEdit(id) {
  document.getElementById('edit-' + id).classList.remove('open');
}

// ── Restock modal ─────────────────────────────────────────
function openRestock(id, name, cost) {
  document.getElementById('restockId').value       = id;
  document.getElementById('restockSubtitle').textContent = name ? 'Restocking: ' + name : 'Log a new purchase';
  document.getElementById('restockCost').value     = cost || '';
  document.getElementById('restockMod').classList.add('open');
}
document.getElementById('restockMod').addEventListener('click', function(e){
  if (e.target === this) this.classList.remove('open');
});
</script>
<script src="../js/pager.js?v=<?= filemtime(__DIR__ . '/../js/pager.js') ?>" defer></script>
</body>
</html>
