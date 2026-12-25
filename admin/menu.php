<?php
// admin/menu.php  —  Menu Management (categories, soft delete, add-ons)
$activePage = 'menu';
require_once '../config/db.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';

// ── Detect schema support ─────────────────────────────────
$miCols    = db()->query('SHOW COLUMNS FROM menu_items')->fetchAll(PDO::FETCH_COLUMN);
$hasDeleted = in_array('deleted_at', $miCols);
$hasCatTable = false;
try { db()->query('SELECT 1 FROM menu_categories LIMIT 1'); $hasCatTable = true; } catch (Exception $e) {}
$hasAddonTpl = false;
try { db()->query('SELECT 1 FROM addon_templates LIMIT 1'); $hasAddonTpl = true; } catch (Exception $e) {}
$hasImage = in_array('image', $miCols);

// ── TOGGLE AVAILABILITY ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_id'])) {
    $id  = (int)$_POST['toggle_id'];
    $cur = db()->prepare('SELECT available FROM menu_items WHERE id = ?');
    $cur->execute([$id]);
    $row = $cur->fetch();
    if ($row) {
        db()->prepare('UPDATE menu_items SET available = ? WHERE id = ?')->execute([!$row['available'], $id]);
    }
    header('Location: menu.php'); exit;
}

// ── SOFT DELETE ITEM ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_item') {
    $id = (int)$_POST['id'];
    if ($hasDeleted) {
        db()->prepare('UPDATE menu_items SET deleted_at = NOW(), available = 0 WHERE id = ?')->execute([$id]);
        $msg = 'Item moved to trash (order history preserved).'; $msgType = 'ok';
    } else {
        db()->prepare('DELETE FROM menu_items WHERE id = ?')->execute([$id]);
        $msg = 'Item deleted.'; $msgType = 'ok';
    }
    header('Location: menu.php'); exit;
}

// ── RESTORE ITEM ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore_item') {
    $id = (int)$_POST['id'];
    db()->prepare('UPDATE menu_items SET deleted_at = NULL WHERE id = ?')->execute([$id]);
    $msg = 'Item restored.'; $msgType = 'ok';
    header('Location: menu.php'); exit;
}

// ── UPDATE ITEM IMAGE ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_image') {
    $id = (int)$_POST['id'];
    if ($hasImage && !empty($_FILES['product_image']['tmp_name'])) {
        $ext = strtolower(pathinfo($_FILES['product_image']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg','jpeg','png','webp'])) {
            $uploadDir = '../uploads/products/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
            $filename = 'product_' . time() . '_' . mt_rand(1000,9999) . '.' . $ext;
            if (move_uploaded_file($_FILES['product_image']['tmp_name'], $uploadDir . $filename)) {
                // delete old image
                $old = db()->prepare('SELECT image FROM menu_items WHERE id = ?');
                $old->execute([$id]);
                $oldImg = $old->fetchColumn();
                if ($oldImg && file_exists('../'.$oldImg)) @unlink('../'.$oldImg);

                db()->prepare('UPDATE menu_items SET image = ? WHERE id = ?')->execute(['uploads/products/'.$filename, $id]);
                $msg = 'Photo updated!'; $msgType = 'ok';
            } else {
                $msg = 'Upload failed.'; $msgType = 'err';
            }
        } else {
            $msg = 'Only JPG, PNG, WEBP allowed.'; $msgType = 'err';
        }
    }
    header('Location: menu.php'); exit;
}

// ── EDIT ITEM (full details) ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_item') {
    $id        = (int)$_POST['id'];
    $name      = trim($_POST['name'] ?? '');
    $desc      = trim($_POST['description'] ?? '');
    $price     = (float)($_POST['price'] ?? 0);
    $salePrice = trim($_POST['sale_price'] ?? '') !== '' ? (float)$_POST['sale_price'] : null;
    if ($salePrice !== null && $salePrice <= 0) $salePrice = null;
    if ($salePrice !== null && $salePrice >= $price) $salePrice = null; // must be less than regular
    $emoji = trim($_POST['emoji'] ?? '🍽') ?: '🍽';
    $cat   = $_POST['category'] ?? 'sides';
    $badge = $_POST['badge'] ?? '';

    // Check if sale_price column exists
    $miCols   = db()->query('SHOW COLUMNS FROM menu_items')->fetchAll(PDO::FETCH_COLUMN);
    $hasSaleP = in_array('sale_price', $miCols);

    if ($name && $price > 0) {
        if ($hasImage && !empty($_FILES['edit_image']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['edit_image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg','jpeg','png','webp'])) {
                $uploadDir = '../uploads/products/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                $filename = 'product_' . time() . '_' . mt_rand(1000,9999) . '.' . $ext;
                if (move_uploaded_file($_FILES['edit_image']['tmp_name'], $uploadDir . $filename)) {
                    $old = db()->prepare('SELECT image FROM menu_items WHERE id = ?');
                    $old->execute([$id]);
                    $oldImg = $old->fetchColumn();
                    if ($oldImg && file_exists('../'.$oldImg)) @unlink('../'.$oldImg);
                    db()->prepare('UPDATE menu_items SET image = ? WHERE id = ?')->execute(['uploads/products/'.$filename, $id]);
                }
            }
        }

        if ($hasSaleP) {
            db()->prepare('UPDATE menu_items SET name=?,description=?,price=?,sale_price=?,emoji=?,category=?,badge=? WHERE id=?')
               ->execute([$name,$desc,$price,$salePrice,$emoji,$cat,$badge,$id]);
        } else {
            db()->prepare('UPDATE menu_items SET name=?,description=?,price=?,emoji=?,category=?,badge=? WHERE id=?')
               ->execute([$name,$desc,$price,$emoji,$cat,$badge,$id]);
        }
        $msg = 'Item updated!'; $msgType = 'ok';
    } else {
        $msg = 'Name and price are required.'; $msgType = 'err';
    }
    header('Location: menu.php'); exit;
}

// ── ADD NEW CATEGORY ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_category') {
    $label = trim($_POST['cat_label'] ?? '');
    $emoji = trim($_POST['cat_emoji'] ?? '🍽') ?: '🍽';
    if ($label && $hasCatTable) {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/', '_', $label));
        $slug = trim($slug, '_');
        $maxOrder = (int)db()->query('SELECT COALESCE(MAX(sort_order),0) FROM menu_categories')->fetchColumn();
        db()->prepare('INSERT INTO menu_categories (slug,label,emoji,sort_order) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE label=VALUES(label), emoji=VALUES(emoji)')
           ->execute([$slug, $label, $emoji, $maxOrder + 1]);
        $msg = "Category '$label' added!"; $msgType = 'ok';
    }
    header('Location: menu.php'); exit;
}

// ── UPDATE CATEGORY HIERARCHY (order numbers, blank = hidden) ─
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_hierarchy') {
    if ($hasCatTable) {
        $orders = $_POST['order'] ?? []; // [category_id => '' or number]
        $upd = db()->prepare('UPDATE menu_categories SET sort_order = ? WHERE id = ?');
        foreach ($orders as $catId => $val) {
            $val = trim($val);
            $sortOrder = ($val === '') ? null : (int)$val;
            $upd->execute([$sortOrder, (int)$catId]);
        }
        $msg = 'Category order updated!'; $msgType = 'ok';
    }
    header('Location: menu.php'); exit;
}

// ── DELETE CATEGORY ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_category') {
    if ($hasCatTable) {
        $id = (int)$_POST['id'];
        // Check if any menu items use this category
        $cat = db()->prepare('SELECT slug, label FROM menu_categories WHERE id = ?');
        $cat->execute([$id]);
        $c = $cat->fetch();
        if ($c) {
            $check = db()->prepare('SELECT COUNT(*) FROM menu_items WHERE category = ?');
            $check->execute([$c['slug']]);
            $inUse = (int)$check->fetchColumn();
            if ($inUse > 0) {
                $msg = "Cannot delete '{$c['label']}' — $inUse item(s) still use this category. Move or delete those items first.";
                $msgType = 'err';
            } else {
                db()->prepare('DELETE FROM menu_categories WHERE id = ?')->execute([$id]);
                $msg = "Category '{$c['label']}' deleted."; $msgType = 'ok';
            }
        }
    }
    header('Location: menu.php'); exit;
}

// ── ADD ADDON TEMPLATE (reusable group) ───────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_template') {
    $name     = trim($_POST['tpl_name'] ?? '');
    $type     = $_POST['tpl_type'] ?? 'radio';
    $required = isset($_POST['tpl_required']) ? 1 : 0;
    $optNames  = $_POST['opt_name']  ?? [];
    $optPrices = $_POST['opt_price'] ?? [];
    $optDefault= (int)($_POST['opt_default'] ?? -1);

    if ($name && $hasAddonTpl) {
        db()->prepare('INSERT INTO addon_templates (name,type,required) VALUES (?,?,?)')
           ->execute([$name, $type, $required]);
        $tplId = db()->lastInsertId();

        foreach ($optNames as $i => $on) {
            $on = trim($on);
            if ($on === '') continue;
            $price = (float)($optPrices[$i] ?? 0);
            $isDef = ($i == $optDefault) ? 1 : 0;
            db()->prepare('INSERT INTO addon_template_options (template_id,name,price_add,is_default) VALUES (?,?,?,?)')
               ->execute([$tplId, $on, $price, $isDef]);
        }
        $msg = "Add-on group '$name' created!"; $msgType = 'ok';
    }
    header('Location: menu.php'); exit;
}

// ── DELETE ADDON TEMPLATE ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_template') {
    db()->prepare('DELETE FROM addon_templates WHERE id = ?')->execute([(int)$_POST['id']]);
    $msg = 'Add-on group deleted.'; $msgType = 'ok';
    header('Location: menu.php'); exit;
}

// ── ADD NEW ITEM (with optional add-ons) ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_item'])) {
    $name      = trim($_POST['name'] ?? '');
    $desc      = trim($_POST['description'] ?? '');
    $price     = (float)($_POST['price'] ?? 0);
    $salePrice = trim($_POST['sale_price'] ?? '') !== '' ? (float)$_POST['sale_price'] : null;
    if ($salePrice !== null && $salePrice <= 0) $salePrice = null;
    if ($salePrice !== null && $salePrice >= $price) $salePrice = null;
    $emoji = trim($_POST['emoji'] ?? '🍽') ?: '🍽';
    $cat   = $_POST['category'] ?? 'sides';
    $badge = $_POST['badge'] ?? '';

    // Check sale_price column
    $miCols   = db()->query('SHOW COLUMNS FROM menu_items')->fetchAll(PDO::FETCH_COLUMN);
    $hasSaleP = in_array('sale_price', $miCols);

    if ($name && $price > 0) {
        // Handle image upload
        $imagePath = null;
        if ($hasImage && !empty($_FILES['product_image']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['product_image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg','jpeg','png','webp'])) {
                $uploadDir = '../uploads/products/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                $filename = 'product_' . time() . '_' . mt_rand(1000,9999) . '.' . $ext;
                if (move_uploaded_file($_FILES['product_image']['tmp_name'], $uploadDir . $filename)) {
                    $imagePath = 'uploads/products/' . $filename;
                }
            }
        }

        if ($hasImage && $hasSaleP) {
            db()->prepare('INSERT INTO menu_items (name,description,price,sale_price,emoji,image,category,badge,available) VALUES (?,?,?,?,?,?,?,?,1)')
               ->execute([$name,$desc,$price,$salePrice,$emoji,$imagePath,$cat,$badge]);
        } elseif ($hasImage) {
            db()->prepare('INSERT INTO menu_items (name,description,price,emoji,image,category,badge,available) VALUES (?,?,?,?,?,?,?,1)')
               ->execute([$name,$desc,$price,$emoji,$imagePath,$cat,$badge]);
        } elseif ($hasSaleP) {
            db()->prepare('INSERT INTO menu_items (name,description,price,sale_price,emoji,category,badge,available) VALUES (?,?,?,?,?,?,?,1)')
               ->execute([$name,$desc,$price,$salePrice,$emoji,$cat,$badge]);
        } else {
            db()->prepare('INSERT INTO menu_items (name,description,price,emoji,category,badge,available) VALUES (?,?,?,?,?,?,1)')
               ->execute([$name,$desc,$price,$emoji,$cat,$badge]);
        }
        $itemId = db()->lastInsertId();

        // Attach selected reusable add-on templates
        $selectedTemplates = $_POST['addon_templates'] ?? [];
        $sortOrder = 1;
        foreach ($selectedTemplates as $tplId) {
            $tplId = (int)$tplId;
            $tpl = db()->prepare('SELECT * FROM addon_templates WHERE id = ?');
            $tpl->execute([$tplId]);
            $t = $tpl->fetch();
            if (!$t) continue;

            db()->prepare('INSERT INTO variant_groups (menu_item_id,name,type,required,sort_order,template_id) VALUES (?,?,?,?,?,?)')
               ->execute([$itemId, $t['name'], $t['type'], $t['required'], $sortOrder++, $tplId]);
            $groupId = db()->lastInsertId();

            $opts = db()->prepare('SELECT * FROM addon_template_options WHERE template_id = ?');
            $opts->execute([$tplId]);
            foreach ($opts->fetchAll() as $o) {
                db()->prepare('INSERT INTO variant_options (group_id,name,price_add,is_default) VALUES (?,?,?,?)')
                   ->execute([$groupId, $o['name'], $o['price_add'], $o['is_default']]);
            }
        }

        // Custom one-off add-on group for this item
        $customName = trim($_POST['custom_addon_name'] ?? '');
        if ($customName) {
            $customType = $_POST['custom_addon_type'] ?? 'checkbox';
            db()->prepare('INSERT INTO variant_groups (menu_item_id,name,type,required,sort_order) VALUES (?,?,?,?,?)')
               ->execute([$itemId, $customName, $customType, 0, $sortOrder++]);
            $groupId = db()->lastInsertId();

            $cNames  = $_POST['custom_opt_name']  ?? [];
            $cPrices = $_POST['custom_opt_price'] ?? [];
            foreach ($cNames as $i => $cn) {
                $cn = trim($cn);
                if ($cn === '') continue;
                $cp = (float)($cPrices[$i] ?? 0);
                db()->prepare('INSERT INTO variant_options (group_id,name,price_add,is_default) VALUES (?,?,?,0)')
                   ->execute([$groupId, $cn, $cp]);
            }
        }

        $msg = 'Item added successfully!'; $msgType = 'ok';
    } else {
        $msg = 'Name and price are required.'; $msgType = 'err';
    }
    header('Location: menu.php'); exit;
}

// ── LOAD DATA ──────────────────────────────────────────────
$whereDeleted = $hasDeleted ? 'WHERE deleted_at IS NULL' : '';
$items   = db()->query("SELECT * FROM menu_items $whereDeleted ORDER BY category, id")->fetchAll();
$trashed = $hasDeleted ? db()->query('SELECT * FROM menu_items WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC')->fetchAll() : [];

$hasCatSort = false;
if ($hasCatTable) {
    $catCols = db()->query('SHOW COLUMNS FROM menu_categories')->fetchAll(PDO::FETCH_COLUMN);
    $hasCatSort = in_array('sort_order', $catCols);
    if ($hasCatSort) {
        $categories = db()->query('SELECT * FROM menu_categories ORDER BY (sort_order IS NULL), sort_order, id')->fetchAll();
    } else {
        $categories = db()->query('SELECT * FROM menu_categories ORDER BY sort_order, id')->fetchAll();
    }
} else {
    $categories = array_map(fn($c) => ['slug'=>$c,'label'=>ucfirst($c),'emoji'=>'🍽','sort_order'=>null], ['burgers','pizza','wraps','sides','drinks','desserts','sandwiches']);
}

$addonTemplates = $hasAddonTpl ? db()->query('SELECT * FROM addon_templates ORDER BY id')->fetchAll() : [];
foreach ($addonTemplates as &$t) {
    $o = db()->prepare('SELECT * FROM addon_template_options WHERE template_id = ?');
    $o->execute([$t['id']]);
    $t['options'] = $o->fetchAll();
}
unset($t);

require '_layout.php';
?>

<style>
.menu-tabs{display:flex;gap:2px;background:var(--bg3);border-radius:8px;padding:4px;margin-bottom:18px;width:fit-content}
.menu-tab{padding:8px 18px;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;color:var(--text2);border:none;background:transparent;transition:.2s}
.menu-tab.active{background:var(--bg2);color:var(--text);box-shadow:0 1px 4px rgba(0,0,0,.08)}
.menu-section{display:none}.menu-section.active{display:block}
.set-card{background:var(--bg2);border:1px solid var(--border);border-radius:10px;padding:18px 20px;margin-bottom:16px}
.tpl-card{border:1px solid var(--border);border-radius:8px;padding:12px 14px;margin-bottom:10px;background:#fff}
.opt-row{display:grid;grid-template-columns:1fr 110px 70px auto;gap:8px;align-items:center;margin-bottom:6px}
.cat-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:20px;font-size:12.5px;font-weight:600;border:1.5px solid var(--border);background:#fff;cursor:pointer}
.cat-chip.active{background:var(--pl);border-color:var(--primary);color:var(--primary)}
.addon-pick{border:1.5px solid var(--border);border-radius:8px;padding:10px 12px;margin-bottom:8px;cursor:pointer;transition:.2s}
.addon-pick.selected{border-color:var(--primary);background:var(--pl)}
.addon-pick label{cursor:pointer;display:flex;align-items:center;gap:8px;font-weight:600;font-size:13px}
.addon-pick .opts-preview{font-size:11px;color:var(--text3);margin-top:4px;margin-left:24px}
</style>

<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:10px">
  <div>
    <h2 class="pg-h">Menu Management</h2>
    <p style="font-size:13px;color:var(--text2);margin-top:3px">Items, categories & add-on groups</p>
  </div>
</div>

<?php if ($msg): ?>
  <div class="alert <?= $msgType==='ok'?'alert-ok':'alert-err' ?>"><?= $msg ?></div>
<?php endif; ?>

<!-- Tabs -->
<div class="menu-tabs">
  <button class="menu-tab active" onclick="showMTab('items')"     id="mt-items">Items</button>
  <button class="menu-tab"        onclick="showMTab('add')"       id="mt-add">+ Add Item</button>
  <button class="menu-tab"        onclick="showMTab('categories')" id="mt-categories">Categories</button>
  <button class="menu-tab"        onclick="showMTab('addons')"    id="mt-addons">Add-on Groups</button>
  <?php if (!empty($_SESSION['admin_id'])): ?><a class="menu-tab" href="menu_import.php" style="text-decoration:none">Upload spreadsheet</a><?php endif; ?>
  <?php if (!empty($trashed)): ?>
    <button class="menu-tab" onclick="showMTab('trash')" id="mt-trash">Trash (<?= count($trashed) ?>)</button>
  <?php endif; ?>
</div>

<!-- ══ ITEMS TAB ════════════════════════════════════════ -->
<div class="menu-section active" id="ms-items">
  <table class="ct">
    <thead><tr><th>Item</th><th>Category</th><th>Price</th><th>Add-ons</th><th>Badge</th><th>Available</th><th>Actions</th></tr></thead>
    <tbody data-pager="25" data-pager-fit data-pager-label="Menu item pages">
      <?php foreach ($items as $item):
        $vg = db()->prepare('SELECT COUNT(*) FROM variant_groups WHERE menu_item_id=?');
        $vg->execute([$item['id']]);
        $addonCount = (int)$vg->fetchColumn();
        $catLabel = $item['category'];
        foreach ($categories as $c) { if ($c['slug'] === $item['category']) { $catLabel = $c['emoji'].' '.$c['label']; break; } }
      ?>
        <tr>
          <td>
            <div style="display:flex;align-items:center;gap:8px">
              <?php if ($hasImage): ?>
                <label for="img-<?= $item['id'] ?>" style="cursor:pointer;position:relative;display:block" title="Click to change photo">
                  <div style="width:42px;height:42px;border-radius:8px;overflow:hidden;display:flex;align-items:center;justify-content:center;background:var(--bg3);border:1px solid var(--border)">
                    <?php if (!empty($item['image'])): ?>
                      <img src="../<?= htmlspecialchars($item['image']) ?>" style="width:100%;height:100%;object-fit:cover">
                    <?php else: ?>
                      <span style="font-size:20px"><?= $item['emoji'] ?></span>
                    <?php endif; ?>
                  </div>
                  <div style="position:absolute;bottom:-2px;right:-2px;background:var(--blue);color:#fff;border-radius:50%;width:16px;height:16px;display:flex;align-items:center;justify-content:center;font-size:9px" aria-hidden="true"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg></div>
                </label>
                <input type="file" id="img-<?= $item['id'] ?>" accept="image/jpeg,image/png,image/webp" style="display:none" onchange="uploadItemImage(this, <?= $item['id'] ?>)">
              <?php else: ?>
                <span style="font-size:20px"><?= $item['emoji'] ?></span>
              <?php endif; ?>
              <div>
                <div style="font-weight:600;font-size:13px"><?= htmlspecialchars($item['name']) ?></div>
                <div style="font-size:11px;color:var(--text3);max-width:260px"><?= htmlspecialchars($item['description']) ?></div>
              </div>
            </div>
          </td>
          <td style="font-size:12.5px;white-space:nowrap"><?= $catLabel ?></td>
          <td style="font-weight:600;color:var(--primary)">
            <?php if (!empty($item['sale_price'])): ?>
              <span style="text-decoration:line-through;color:var(--text3);font-weight:400;font-size:11.5px">Rs <?= number_format($item['price']) ?></span>
              <span style="color:var(--primary)"> Rs <?= number_format($item['sale_price']) ?></span>
            <?php else: ?>
              Rs <?= number_format($item['price']) ?>
            <?php endif; ?>
          </td>
          <td style="font-size:12px;color:var(--text2)"><?= $addonCount > 0 ? "$addonCount group(s)" : '—' ?></td>
          <td>
            <?php if ($item['badge']): ?>
              <span class="badge <?= $item['badge'] === 'hot' ? 'badge-way' : 'badge-done' ?>"><?= $item['badge'] ?></span>
            <?php else: ?><span style="color:var(--text3);font-size:12px">—</span><?php endif; ?>
          </td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="toggle_id" value="<?= $item['id'] ?>">
              <button type="submit" style="width:38px;height:22px;border-radius:11px;background:<?= $item['available'] ? 'var(--green)' : 'var(--border2)' ?>;position:relative;cursor:pointer;transition:.2s;border:none;padding:0">
                <div style="position:absolute;width:16px;height:16px;background:#fff;border-radius:50%;top:3px;<?= $item['available'] ? 'right:3px' : 'left:3px' ?>;transition:.2s"></div>
              </button>
            </form>
          </td>
          <td style="white-space:nowrap">
            <button type="button" class="acc-btn" style="font-size:11px;background:var(--bluel);color:var(--blue);border-color:var(--border)" onclick='openEditModal(<?= json_encode([
              "id"=>$item["id"],"name"=>$item["name"],"description"=>$item["description"],
              "price"=>$item["price"],"sale_price"=>$item["sale_price"]??null,
              "emoji"=>$item["emoji"],"category"=>$item["category"],
              "badge"=>$item["badge"],"image"=>$item["image"]??null
            ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
            <button type="button" class="rej-btn" style="font-size:11px" onclick="confirmDelete(<?= $item['id'] ?>, '<?= htmlspecialchars(addslashes($item['name']), ENT_QUOTES) ?>')">Delete</button>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (empty($items)): ?>
        <tr><td colspan="7" style="text-align:center;color:var(--text3);padding:24px">No menu items yet. Click "+ Add Item" to create one.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- ══ EDIT ITEM MODAL ═════════════════════════════════════ -->
<div class="modal-ov" id="editItemMod">
  <div class="modal" style="text-align:left;max-width:520px;max-height:88vh;overflow-y:auto">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
      <h3 style="font-size:17px;font-weight:700">Edit Item</h3>
      <button type="button" onclick="closeEditModal()" style="background:var(--bg3);border:none;border-radius:7px;width:30px;height:30px;font-size:15px;cursor:pointer">✕</button>
    </div>
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="action" value="edit_item">
      <input type="hidden" name="id" id="editId">

      <?php if ($hasImage): ?>
      <div class="fg">
        <label class="fl">Product Photo</label>
        <div style="display:flex;align-items:center;gap:14px">
          <div id="editImgPreview" style="width:70px;height:70px;border-radius:9px;border:1.5px dashed var(--border);display:flex;align-items:center;justify-content:center;overflow:hidden;background:var(--bg3);flex-shrink:0;font-size:24px"></div>
          <div>
            <input type="file" id="editImageInput" name="edit_image" accept="image/jpeg,image/png,image/webp" style="display:none" onchange="previewEditImage(this)">
            <label for="editImageInput" style="display:inline-block;background:var(--bg3);border:1px solid var(--border);padding:6px 12px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;color:var(--text2)">Replace Photo</label>
            <div style="font-size:11px;color:var(--text3);margin-top:4px">Leave empty to keep current photo</div>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
        <div class="fg" style="grid-column:1/-1"><label class="fl">Name *</label><input class="fi" name="name" id="editName" required></div>
        <div class="fg"><label class="fl">Emoji</label><input class="fi" name="emoji" id="editEmoji" maxlength="4"></div>
        <div class="fg"><label class="fl">Regular Price (Rs) *</label><input class="fi" type="number" step="0.01" name="price" id="editPrice" required></div>
        <div class="fg">
          <label class="fl">Sale Price (Rs) <span style="color:var(--text3);font-size:11px">optional — must be less than regular</span></label>
          <input class="fi" type="number" step="0.01" name="sale_price" id="editSalePrice" placeholder="Leave blank for no sale">
          <div style="font-size:11px;color:var(--text3);margin-top:3px">When set, the regular price shows crossed out and sale price shown in red.</div>
        </div>
        <div class="fg">
          <label class="fl">Category *</label>
          <select class="fi" name="category" id="editCategory">
            <?php foreach ($categories as $c): ?>
              <option value="<?= htmlspecialchars($c['slug']) ?>"><?= $c['emoji'] ?> <?= htmlspecialchars($c['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg"><label class="fl">Badge</label>
          <select class="fi" name="badge" id="editBadge">
            <option value="">None</option>
            <option value="hot">Hot</option>
            <option value="new">New</option>
          </select>
        </div>
        <div class="fg" style="grid-column:1/-1"><label class="fl">Description</label>
          <textarea class="fi" name="description" id="editDescription" rows="3" style="resize:vertical"></textarea>
        </div>
      </div>

      <div style="display:flex;gap:8px;margin-top:6px">
        <button type="submit" class="btn-p" style="flex:1">Save Changes</button>
        <button type="button" class="btn-g" onclick="closeEditModal()">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- ══ ADD ITEM TAB ═══════════════════════════════════════ -->
<div class="menu-section" id="ms-add">
  <div style="max-width:760px">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="add_item" value="1">

      <div class="set-card">
        <h3 style="font-size:14px;font-weight:700;margin-bottom:14px">Basic Details</h3>

        <?php if ($hasImage): ?>
        <div class="fg">
          <label class="fl">Product Photo</label>
          <div style="display:flex;align-items:center;gap:14px">
            <div id="imgPreviewBox" style="width:80px;height:80px;border-radius:9px;border:1.5px dashed var(--border);display:flex;align-items:center;justify-content:center;overflow:hidden;background:var(--bg3);flex-shrink:0">
              <span style="font-size:13px;color:var(--text3)">No photo</span>
            </div>
            <div>
              <input type="file" id="productImageInput" name="product_image" accept="image/jpeg,image/png,image/webp" style="display:none" onchange="previewProductImage(this)">
              <label for="productImageInput" style="display:inline-block;background:var(--bg3);border:1px solid var(--border);padding:7px 14px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;color:var(--text2)">Upload Photo</label>
              <div style="font-size:11px;color:var(--text3);margin-top:6px">JPG, PNG or WEBP. Square image looks best (e.g. 400×400px). If no photo is uploaded, the emoji is shown instead.</div>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="fg"><label class="fl">Name *</label><input class="fi" name="name" placeholder="e.g. Crispy Fries" required></div>
          <div class="fg"><label class="fl">Emoji</label><input class="fi" name="emoji" placeholder="🍟" maxlength="4"></div>
          <div class="fg"><label class="fl">Regular Price (Rs) *</label><input class="fi" type="number" step="0.01" name="price" placeholder="350" required></div>
          <div class="fg"><label class="fl">Sale Price (Rs) <span style="color:var(--text3);font-size:11px">optional</span></label><input class="fi" type="number" step="0.01" name="sale_price" placeholder="Leave blank for no sale"></div>
            <label class="fl">Category *</label>
            <select class="fi" name="category" id="categorySelect">
              <?php foreach ($categories as $c): ?>
                <option value="<?= htmlspecialchars($c['slug']) ?>"><?= $c['emoji'] ?> <?= htmlspecialchars($c['label']) ?></option>
              <?php endforeach; ?>
            </select>
            <div style="font-size:11px;color:var(--text3);margin-top:4px">Need a new category? Use the <b>Categories</b> tab, then refresh this form.</div>
          </div>
          <div class="fg"><label class="fl">Badge</label>
            <select class="fi" name="badge"><option value="">None</option><option value="hot">🔥 Hot</option><option value="new">✨ New</option></select>
          </div>
          <div class="fg" style="grid-column:1/-1"><label class="fl">Description</label><input class="fi" name="description" placeholder="Short description shown to customers"></div>
        </div>
      </div>

      <!-- Add-on groups -->
      <div class="set-card">
        <h3 style="font-size:14px;font-weight:700;margin-bottom:6px">Add-ons / Variants</h3>
        <p style="font-size:12px;color:var(--text2);margin-bottom:12px">Pick existing add-on groups (e.g. "Extras", "Add a Drink") to attach to this item, or create a custom group below.</p>

        <?php if (!empty($addonTemplates)): ?>
          <?php foreach ($addonTemplates as $t): ?>
            <div class="addon-pick" onclick="toggleAddonPick(this, <?= $t['id'] ?>)">
              <label>
                <input type="checkbox" name="addon_templates[]" value="<?= $t['id'] ?>" onclick="event.stopPropagation()" onchange="syncAddonPick(this)">
                <?= htmlspecialchars($t['name']) ?>
                <span style="font-weight:400;color:var(--text3);font-size:11px">(<?= $t['type']==='radio'?'choose one':'choose multiple' ?><?= $t['required']?', required':'' ?>)</span>
              </label>
              <div class="opts-preview">
                <?= implode(' · ', array_map(fn($o) => htmlspecialchars($o['name']) . ($o['price_add']>0 ? ' +Rs '.number_format($o['price_add']) : ''), $t['options'])) ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php else: ?>
          <p style="font-size:12px;color:var(--text3);margin-bottom:10px">No reusable add-on groups yet. Create one in the <b>Add-on Groups</b> tab.</p>
        <?php endif; ?>

        <div style="margin-top:14px;padding-top:14px;border-top:1px dashed var(--border)">
          <div style="font-size:13px;font-weight:700;margin-bottom:8px">Or add a one-off custom group for this item only</div>
          <div style="display:grid;grid-template-columns:2fr 1fr;gap:10px;margin-bottom:10px">
            <div class="fg" style="margin-bottom:0"><label class="fl">Group Name</label><input class="fi" name="custom_addon_name" placeholder="e.g. Spice Level"></div>
            <div class="fg" style="margin-bottom:0"><label class="fl">Type</label>
              <select class="fi" name="custom_addon_type">
                <option value="radio">Choose One</option>
                <option value="checkbox">Choose Multiple</option>
              </select>
            </div>
          </div>
          <div id="customOptsWrap">
            <div class="opt-row">
              <input class="fi" name="custom_opt_name[]" placeholder="Option name e.g. Mild">
              <input class="fi" type="number" step="0.01" name="custom_opt_price[]" placeholder="Extra Rs">
              <span></span><span></span>
            </div>
            <div class="opt-row">
              <input class="fi" name="custom_opt_name[]" placeholder="Option name e.g. Spicy">
              <input class="fi" type="number" step="0.01" name="custom_opt_price[]" placeholder="Extra Rs">
              <span></span><span></span>
            </div>
          </div>
          <button type="button" onclick="addCustomOptRow()" style="background:var(--bg3);border:1px solid var(--border);padding:6px 14px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;margin-top:6px">+ Add Option</button>
        </div>
      </div>

      <button type="submit" class="btn-p" style="width:auto;padding:11px 28px">Add to Menu</button>
    </form>
  </div>
</div>

<!-- ══ CATEGORIES TAB ══════════════════════════════════════ -->
<div class="menu-section" id="ms-categories">
  <div style="max-width:640px">

    <?php if (!$hasCatTable || !$hasCatSort): ?>
      <div class="alert alert-err">Run <code>category_hierarchy.sql</code> (and <code>menu_upgrade.sql</code> if not already done) to enable hierarchy management.</div>
    <?php else: ?>

    <div class="set-card">
      <h3 style="font-size:14px;font-weight:700;margin-bottom:6px">Category Hierarchy</h3>
      <p style="font-size:12px;color:var(--text2);margin-bottom:14px">
        Set the order categories appear in the navigation bar — <b>1</b> shows first. Leave the order field <b>blank</b> to hide a category from the navbar and the "All" menu view (items stay in the database, just hidden from customers).
      </p>
      <form method="POST">
        <input type="hidden" name="action" value="update_hierarchy">
        <table class="ct">
          <thead><tr><th style="width:90px">Order #</th><th>Category</th><th style="width:90px">Items</th><th style="width:80px">Action</th></tr></thead>
          <tbody>
            <?php foreach ($categories as $c):
              $itemCount = db()->prepare('SELECT COUNT(*) FROM menu_items WHERE category=?');
              $itemCount->execute([$c['slug']]);
              $cnt = (int)$itemCount->fetchColumn();
              $isHidden = $c['sort_order'] === null;
            ?>
              <tr style="<?= $isHidden ? 'opacity:.5' : '' ?>">
                <td>
                  <input class="fi" type="number" min="1" name="order[<?= $c['id'] ?>]" value="<?= $c['sort_order'] !== null ? (int)$c['sort_order'] : '' ?>" placeholder="—" style="width:70px;text-align:center;padding:6px 8px">
                </td>
                <td style="font-weight:600">
                  <?= $c['emoji'] ?> <?= htmlspecialchars($c['label']) ?>
                  <?php if ($isHidden): ?><span class="badge badge-rej" style="margin-left:6px">Hidden</span><?php endif; ?>
                </td>
                <td style="color:var(--text3)"><?= $cnt ?></td>
                <td>
                  <?php if ($cnt === 0): ?>
                    <button type="button" class="rej-btn" style="font-size:11px" onclick="submitStandaloneForm('delete_category',{id:<?= $c['id'] ?>},'Delete category \'<?= htmlspecialchars(addslashes($c['label']), ENT_QUOTES) ?>\'?')">Delete</button>
                  <?php else: ?>
                    <span style="font-size:11px;color:var(--text3)">In use</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <button type="submit" class="btn-p" style="width:auto;padding:10px 24px;margin-top:14px">Save Order</button>
      </form>
    </div>
    <?php endif; ?>

    <?php if (!$hasCatTable): ?>
      <div class="alert alert-err">Run <code>menu_upgrade.sql</code> to enable adding new categories.</div>
    <?php else: ?>
      <div class="set-card">
        <h3 style="font-size:14px;font-weight:700;margin-bottom:10px">+ Add New Category</h3>
        <form method="POST">
          <input type="hidden" name="action" value="add_category">
          <div style="display:grid;grid-template-columns:80px 1fr auto;gap:10px;align-items:end">
            <div class="fg" style="margin-bottom:0"><label class="fl">Emoji</label><input class="fi" name="cat_emoji" placeholder="🍟" maxlength="4"></div>
            <div class="fg" style="margin-bottom:0"><label class="fl">Category Name</label><input class="fi" name="cat_label" placeholder="e.g. Sides, Combos, Beverages" required></div>
            <button type="submit" class="btn-p" style="width:auto;padding:10px 20px">+ Add</button>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- ══ ADD-ON GROUPS TAB ═══════════════════════════════════ -->
<div class="menu-section" id="ms-addons">
  <div style="max-width:700px">
    <?php if (!$hasAddonTpl): ?>
      <div class="alert alert-err">Run <code>menu_upgrade.sql</code> to enable reusable add-on groups.</div>
    <?php else: ?>

      <div class="set-card">
        <h3 style="font-size:14px;font-weight:700;margin-bottom:14px">Existing Add-on Groups</h3>
        <?php if (empty($addonTemplates)): ?>
          <p style="font-size:12px;color:var(--text3)">No add-on groups yet — create one below.</p>
        <?php else: ?>
          <?php foreach ($addonTemplates as $t): ?>
            <div class="tpl-card">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                <div style="font-weight:700;font-size:13.5px"><?= htmlspecialchars($t['name']) ?>
                  <span style="font-weight:400;color:var(--text3);font-size:11px">(<?= $t['type']==='radio'?'choose one':'choose multiple' ?><?= $t['required']?', required':'' ?>)</span>
                </div>
                <button type="button" class="rej-btn" style="font-size:11px" onclick="submitStandaloneForm('delete_template',{id:<?= $t['id'] ?>},'Delete add-on group \'<?= htmlspecialchars(addslashes($t['name']), ENT_QUOTES) ?>\'? Items using it keep their existing options.')">Delete</button>
              </div>
              <div style="font-size:12px;color:var(--text2)">
                <?= implode(' · ', array_map(fn($o) => htmlspecialchars($o['name']) . ($o['price_add']>0 ? ' (+Rs '.number_format($o['price_add']).')' : ($o['is_default']?' (default)':'')), $t['options'])) ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <div class="set-card">
        <h3 style="font-size:14px;font-weight:700;margin-bottom:6px">+ Create New Add-on Group</h3>
        <p style="font-size:12px;color:var(--text2);margin-bottom:12px">e.g. "Bread Type" (choose one), "Extras" (choose multiple), "Spice Level"...</p>
        <form method="POST">
          <input type="hidden" name="action" value="add_template">
          <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:10px;margin-bottom:12px">
            <div class="fg" style="margin-bottom:0"><label class="fl">Group Name *</label><input class="fi" name="tpl_name" placeholder="e.g. Bread Type" required></div>
            <div class="fg" style="margin-bottom:0"><label class="fl">Selection Type</label>
              <select class="fi" name="tpl_type">
                <option value="radio">Choose One</option>
                <option value="checkbox">Choose Multiple</option>
              </select>
            </div>
            <div class="fg" style="margin-bottom:0;display:flex;align-items:center;padding-top:18px">
              <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;font-weight:600;cursor:pointer">
                <input type="checkbox" name="tpl_required" style="width:16px;height:16px"> Required
              </label>
            </div>
          </div>

          <label class="fl">Options</label>
          <div id="tplOptsWrap">
            <div class="opt-row">
              <input class="fi" name="opt_name[]" placeholder="Option name e.g. Plain Bread">
              <input class="fi" type="number" step="0.01" name="opt_price[]" placeholder="Extra Rs (0 = free)">
              <label style="display:flex;align-items:center;gap:4px;font-size:11px;white-space:nowrap"><input type="radio" name="opt_default" value="0"> Default</label>
              <span></span>
            </div>
            <div class="opt-row">
              <input class="fi" name="opt_name[]" placeholder="Option name e.g. Multi Grain Bread">
              <input class="fi" type="number" step="0.01" name="opt_price[]" placeholder="Extra Rs">
              <label style="display:flex;align-items:center;gap:4px;font-size:11px;white-space:nowrap"><input type="radio" name="opt_default" value="1"> Default</label>
              <span></span>
            </div>
          </div>
          <button type="button" onclick="addTplOptRow()" style="background:var(--bg3);border:1px solid var(--border);padding:6px 14px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;margin-top:6px;margin-bottom:14px">+ Add Option</button>
          <br>
          <button type="submit" class="btn-p" style="width:auto;padding:10px 24px">+ Create Add-on Group</button>
        </form>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- ══ TRASH TAB ════════════════════════════════════════════ -->
<?php if (!empty($trashed)): ?>
<div class="menu-section" id="ms-trash">
  <div class="alert alert-ok" style="background:var(--bg3);color:var(--text2);border-color:var(--border)">
    Soft-deleted items — hidden from customers but order history is preserved. You can restore anytime.
  </div>
  <table class="ct">
    <thead><tr><th>Item</th><th>Category</th><th>Price</th><th>Deleted</th><th>Action</th></tr></thead>
    <tbody data-pager="25" data-pager-fit data-pager-label="Trash pages">
      <?php foreach ($trashed as $item): ?>
        <tr>
          <td>
            <div style="display:flex;align-items:center;gap:8px">
              <span style="font-size:20px;opacity:.5"><?= $item['emoji'] ?></span>
              <div style="font-weight:600;font-size:13px;color:var(--text3)"><?= htmlspecialchars($item['name']) ?></div>
            </div>
          </td>
          <td style="font-size:12.5px;color:var(--text3)"><?= $item['category'] ?></td>
          <td style="color:var(--text3)">Rs <?= number_format($item['price']) ?></td>
          <td style="font-size:11.5px;color:var(--text3)"><?= date('M j, Y', strtotime($item['deleted_at'])) ?></td>
          <td>
            <form method="POST">
              <input type="hidden" name="action" value="restore_item">
              <input type="hidden" name="id" value="<?= $item['id'] ?>">
              <button type="submit" class="acc-btn" style="font-size:11px">Restore</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<script src="../js/app.js"></script>
<script>
function previewProductImage(input) {
  if (!input.files || !input.files[0]) return;
  const reader = new FileReader();
  reader.onload = e => {
    document.getElementById('imgPreviewBox').innerHTML = `<img src="${e.target.result}" style="width:100%;height:100%;object-fit:cover">`;
  };
  reader.readAsDataURL(input.files[0]);
}

// ── Upload/replace photo for an existing item ─────────────
function uploadItemImage(input, itemId) {
  if (!input.files || !input.files[0]) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.enctype = 'multipart/form-data';
  form.style.display = 'none';

  const action = document.createElement('input');
  action.name = 'action'; action.value = 'update_image';
  form.appendChild(action);

  const idInput = document.createElement('input');
  idInput.name = 'id'; idInput.value = itemId;
  form.appendChild(idInput);

  const fileInput = document.createElement('input');
  fileInput.type = 'file'; fileInput.name = 'product_image';
  const dt = new DataTransfer();
  dt.items.add(input.files[0]);
  fileInput.files = dt.files;
  form.appendChild(fileInput);

  document.body.appendChild(form);
  form.submit();
}

// ── Edit item modal ────────────────────────────────────────
function openEditModal(item) {
  document.getElementById('editId').value = item.id;
  document.getElementById('editName').value = item.name;
  document.getElementById('editEmoji').value = item.emoji || '🍽';
  document.getElementById('editPrice').value = item.price;
  const salePriceEl = document.getElementById('editSalePrice');
  if (salePriceEl) salePriceEl.value = item.sale_price || '';
  document.getElementById('editCategory').value = item.category;
  document.getElementById('editBadge').value = item.badge || '';
  document.getElementById('editDescription').value = item.description || '';

  const preview = document.getElementById('editImgPreview');
  if (preview) {
    if (item.image) {
      preview.innerHTML = `<img src="../${item.image}" style="width:100%;height:100%;object-fit:cover">`;
    } else {
      preview.innerHTML = `<span>${item.emoji || '🍽'}</span>`;
    }
  }
  const fileInput = document.getElementById('editImageInput');
  if (fileInput) fileInput.value = '';

  document.getElementById('editItemMod').classList.add('open');
}
function closeEditModal() {
  document.getElementById('editItemMod').classList.remove('open');
}
document.getElementById('editItemMod').addEventListener('click', function(e){
  if (e.target === this) closeEditModal();
});
function previewEditImage(input) {
  if (!input.files || !input.files[0]) return;
  const reader = new FileReader();
  reader.onload = e => {
    document.getElementById('editImgPreview').innerHTML = `<img src="${e.target.result}" style="width:100%;height:100%;object-fit:cover">`;
  };
  reader.readAsDataURL(input.files[0]);
}

function showMTab(name) {
  document.querySelectorAll('.menu-section').forEach(s => s.classList.remove('active'));
  document.querySelectorAll('.menu-tab').forEach(t => t.classList.remove('active'));
  document.getElementById('ms-' + name).classList.add('active');
  document.getElementById('mt-' + name).classList.add('active');
}

function confirmDelete(id, name) {
  submitStandaloneForm('delete_item', {id: id}, 'Move "' + name + '" to trash? It will be hidden from customers but order history stays intact.');
}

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

function toggleAddonPick(el, id) {
  const cb = el.querySelector('input[type=checkbox]');
  cb.checked = !cb.checked;
  syncAddonPick(cb);
}
function syncAddonPick(cb) {
  cb.closest('.addon-pick').classList.toggle('selected', cb.checked);
}

function addCustomOptRow() {
  const wrap = document.getElementById('customOptsWrap');
  const row = document.createElement('div');
  row.className = 'opt-row';
  row.innerHTML = `<input class="fi" name="custom_opt_name[]" placeholder="Option name">
    <input class="fi" type="number" step="0.01" name="custom_opt_price[]" placeholder="Extra Rs">
    <span></span>
    <button type="button" onclick="this.closest('.opt-row').remove()" style="background:var(--pl);color:var(--primary);border:none;border-radius:5px;width:28px;height:28px;cursor:pointer;font-size:13px">✕</button>`;
  wrap.appendChild(row);
}

let tplOptCount = 2;
function addTplOptRow() {
  const wrap = document.getElementById('tplOptsWrap');
  const row = document.createElement('div');
  row.className = 'opt-row';
  row.innerHTML = `<input class="fi" name="opt_name[]" placeholder="Option name">
    <input class="fi" type="number" step="0.01" name="opt_price[]" placeholder="Extra Rs">
    <label style="display:flex;align-items:center;gap:4px;font-size:11px;white-space:nowrap"><input type="radio" name="opt_default" value="${tplOptCount}"> Default</label>
    <button type="button" onclick="this.closest('.opt-row').remove()" style="background:var(--pl);color:var(--primary);border:none;border-radius:5px;width:28px;height:28px;cursor:pointer;font-size:13px">✕</button>`;
  wrap.appendChild(row);
  tplOptCount++;
}
</script>
<?php require '_layout_end.php'; ?>