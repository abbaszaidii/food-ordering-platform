<?php
$activePage = 'settings';
require_once '../config/db.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }
require_once '../config/settings_helper.php';

$msg = ''; $msgType = '';

// Cashiers may only change shop timings and holidays
$cashierOnly = empty($_SESSION['admin_id']);
if ($cashierOnly && $_SERVER['REQUEST_METHOD'] === 'POST'
    && !in_array($_POST['action'] ?? '', ['save_settings','add_holiday','delete_holiday'], true)) {
    header('Location: settings.php'); exit;
}

// ── SAVE GENERAL/DESIGN/FOOTER/MARKETING SETTINGS ─────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
    $fields = [
        'store_name','store_description',
        'shop_open_time','shop_close_time','shop_days_closed',
        'preorder_enabled','preorder_slot_interval',
        'primary_color','secondary_color','accent_color','font_primary','font_secondary',
        'topbar_bg_color','cats_nav_bg_color','footer_bg_color','nav_text_color','nav_hover_color',
        'shop_address','whatsapp_number',
        'social_facebook','social_instagram','social_tiktok','social_twitter','social_youtube',
        'fb_pixel_id','fb_conversion_api_token','fb_domain_verification','google_analytics_id',
        'bank_name','bank_account_title','bank_account_number','bank_iban',
        'raast_id','jazzcash_wallet','easypaisa_wallet',
        'jazzcash_merchant_id','jazzcash_password','jazzcash_integrity_salt',
        'stripe_publishable_key','stripe_secret_key',
        'store_province','tax_enabled','tax_number','tip_enabled',
        'loyalty_enabled','loyalty_redemption_rate',
        'store_province','tax_number',
        'discount_active','discount_value','discount_label',
        'hero_title','hero_subtitle','tray_main_label','tray_drink_label','tray_side_label',
    ];
    // The cashier form only contains these fields; saving the rest would blank them
    if ($cashierOnly) {
        $fields = ['shop_open_time','shop_close_time','shop_days_closed','preorder_enabled','preorder_slot_interval'];
    }

    $stmt = db()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');

    foreach ($fields as $f) {
        if ($f === 'loyalty_enabled') {
            $val = isset($_POST['loyalty_enabled']) ? '1' : '0';
            $stmt->execute([$f, $val]);
            continue;
        }
        if ($f === 'tax_enabled') {
            $val = isset($_POST['tax_enabled']) ? '1' : '0';
            $stmt->execute([$f, $val]);
            continue;
        }
        if ($f === 'tip_enabled') {
            $val = isset($_POST['tip_enabled']) ? '1' : '0';
            $stmt->execute([$f, $val]);
            continue;
        }
        if ($f === 'preorder_enabled') {
            $val = isset($_POST['preorder_enabled']) ? '1' : '0';
            $stmt->execute([$f, $val]);
            continue;
        }
        if ($f === 'discount_active') {
            $val = isset($_POST['discount_active']) ? '1' : '0';
            $stmt->execute([$f, $val]);
            continue;
        }
        if ($cashierOnly && !isset($_POST[$f])) continue;
        $val = $_POST[$f] ?? '';
        if ($f === 'shop_days_closed' && is_array($val)) {
            $val = implode(',', $val);
        }
        $stmt->execute([$f, trim($val)]);
    }

    $msg = 'Settings saved successfully!'; $msgType = 'ok';
}

// ── ADD PROMO CODE ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_promo') {
    $code  = strtoupper(preg_replace('/[^A-Z0-9]/', '', trim($_POST['promo_code'] ?? '')));
    $type  = in_array($_POST['promo_type'] ?? '', ['percent','fixed']) ? $_POST['promo_type'] : 'percent';
    $value = (float)($_POST['promo_value'] ?? 0);
    if ($code && $value > 0) {
        try {
            db()->prepare('INSERT INTO promo_codes (code,type,value,active) VALUES (?,?,?,1)
                ON DUPLICATE KEY UPDATE type=VALUES(type), value=VALUES(value), active=1')
               ->execute([$code, $type, $value]);
            $msg = "Promo code '$code' saved!"; $msgType = 'ok';
        } catch (Exception $e) {
            $msg = 'Run promo_codes.sql first to create the promo codes table.'; $msgType = 'err';
        }
    } else {
        $msg = 'Code and value are required.'; $msgType = 'err';
    }
    header('Location: settings.php?tab=promos'); exit;
}

// ── TOGGLE PROMO ACTIVE ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_promo') {
    $id = (int)$_POST['id'];
    db()->prepare('UPDATE promo_codes SET active = NOT active WHERE id = ?')->execute([$id]);
    header('Location: settings.php?tab=promos'); exit;
}

// ── DELETE PROMO CODE ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_promo') {
    db()->prepare('DELETE FROM promo_codes WHERE id = ?')->execute([(int)$_POST['id']]);
    header('Location: settings.php?tab=promos'); exit;
}

// ── ADD / UPDATE DEAL ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_deal') {
    $did         = (int)($_POST['deal_id'] ?? 0);
    $name        = trim($_POST['deal_name']        ?? '');
    $desc        = trim($_POST['deal_desc']        ?? '');
    $badge       = trim($_POST['deal_badge']       ?? '🔥 Deal');
    $dealType    = $_POST['deal_type']             ?? 'bundle';
    $discType    = $_POST['deal_discount_type']    ?? 'percent';
    $discVal     = (float)($_POST['deal_discount_value'] ?? 0);
    $minQty      = max(1,(int)($_POST['deal_min_qty'] ?? 1));
    $timeFrom    = trim($_POST['deal_time_from']   ?? '') ?: null;
    $timeTo      = trim($_POST['deal_time_to']     ?? '') ?: null;
    $stackable   = isset($_POST['deal_stackable']) ? 1 : 0;
    $active      = isset($_POST['deal_active'])    ? 1 : 0;
    $sortOrder   = (int)($_POST['deal_sort']       ?? 0);

    // Collect target IDs (item IDs or category slugs)
    $rawTargets  = array_filter(array_map('trim', explode(',', $_POST['deal_targets'] ?? '')));
    $targetJson  = !empty($rawTargets) ? json_encode(array_values($rawTargets)) : null;

    if ($name && $discVal >= 0) {
        try {
            if ($did > 0) {
                db()->prepare('UPDATE deals SET name=?,description=?,badge=?,deal_type=?,discount_type=?,discount_value=?,min_qty=?,target_ids=?,time_from=?,time_to=?,stackable=?,active=?,sort_order=? WHERE id=?')
                   ->execute([$name,$desc,$badge,$dealType,$discType,$discVal,$minQty,$targetJson,$timeFrom,$timeTo,$stackable,$active,$sortOrder,$did]);
            } else {
                db()->prepare('INSERT INTO deals (name,description,badge,deal_type,discount_type,discount_value,min_qty,target_ids,time_from,time_to,stackable,active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                   ->execute([$name,$desc,$badge,$dealType,$discType,$discVal,$minQty,$targetJson,$timeFrom,$timeTo,$stackable,$active,$sortOrder]);
            }
            $msg = 'Deal saved!'; $msgType = 'ok';
        } catch (Exception $e) {
            $msg = 'Could not save this deal. Please try again.'; $msgType = 'err';
        }
    } else { $msg = 'Deal name and value are required.'; $msgType = 'err'; }
    header('Location: settings.php?tab=promos'); exit;
}

// ── TOGGLE DEAL ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_deal') {
    try { db()->prepare('UPDATE deals SET active = NOT active WHERE id = ?')->execute([(int)$_POST['id']]); } catch (Exception $e) {}
    header('Location: settings.php?tab=promos'); exit;
}

// ── DELETE DEAL ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_deal') {
    try { db()->prepare('DELETE FROM deals WHERE id = ?')->execute([(int)$_POST['id']]); } catch (Exception $e) {}
    header('Location: settings.php?tab=promos'); exit;
}

// ── BANNER UPLOAD ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_banner') {
    $slot = (int)($_POST['slot'] ?? 0);
    if ($slot >= 1 && $slot <= 5 && !empty($_FILES['banner']['tmp_name'])) {
        $ext = strtolower(pathinfo($_FILES['banner']['name'], PATHINFO_EXTENSION));
        $allowedExt = ['jpg','jpeg','png','webp'];
        if (in_array($ext, $allowedExt)) {
            $uploadDir = '../uploads/banners/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
            $filename = 'banner_' . $slot . '_' . time() . '.' . $ext;
            $dest = $uploadDir . $filename;
            if (move_uploaded_file($_FILES['banner']['tmp_name'], $dest)) {
                // Delete old banner file if exists
                $old = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
                $old->execute(['banner_'.$slot]);
                $oldFile = $old->fetchColumn();
                if ($oldFile && file_exists('../'.$oldFile)) @unlink('../'.$oldFile);

                $relPath = 'uploads/banners/' . $filename;
                db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?')
                   ->execute(['banner_'.$slot, $relPath, $relPath]);
                $msg = "Banner $slot uploaded!"; $msgType = 'ok';
            } else {
                $msg = 'Upload failed.'; $msgType = 'err';
            }
        } else {
            $msg = 'Only JPG, PNG, WEBP allowed.'; $msgType = 'err';
        }
    }
}

// ── DELETE BANNER ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_banner') {
    $slot = (int)($_POST['slot'] ?? 0);
    if ($slot >= 1 && $slot <= 5) {
        $old = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $old->execute(['banner_'.$slot]);
        $oldFile = $old->fetchColumn();
        if ($oldFile && file_exists('../'.$oldFile)) @unlink('../'.$oldFile);
        db()->prepare('UPDATE settings SET setting_value="" WHERE setting_key=?')->execute(['banner_'.$slot]);
        $msg = 'Banner removed.'; $msgType = 'ok';
    }
}

// ── UPLOAD LOGO ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_logo') {
    if (!empty($_FILES['logo']['tmp_name'])) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        $allowedExt = ['jpg','jpeg','png','webp'];
        if (in_array($ext, $allowedExt)) {
            $uploadDir = '../uploads/logo/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
            $filename = 'logo_' . time() . '.' . $ext;
            $dest = $uploadDir . $filename;
            if (move_uploaded_file($_FILES['logo']['tmp_name'], $dest)) {
                // Delete old logo file if exists
                $old = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
                $old->execute(['store_logo']);
                $oldFile = $old->fetchColumn();
                if ($oldFile && file_exists('../'.$oldFile)) @unlink('../'.$oldFile);

                $relPath = 'uploads/logo/' . $filename;
                db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?')
                   ->execute(['store_logo', $relPath, $relPath]);
                $msg = 'Logo uploaded!'; $msgType = 'ok';
            } else {
                $msg = 'Logo upload failed.'; $msgType = 'err';
            }
        } else {
            $msg = 'Only JPG, PNG, WEBP allowed for logo.'; $msgType = 'err';
        }
    }
}

// ── HERO PHOTO ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_hero' && !empty($_FILES['hero']['tmp_name'])) {
    $ext = strtolower(pathinfo($_FILES['hero']['name'], PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg','jpeg','png','webp'], true) && @getimagesize($_FILES['hero']['tmp_name'])) {
        $uploadDir = '../uploads/banners/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = 'hero_' . time() . '.' . $ext;
        if (move_uploaded_file($_FILES['hero']['tmp_name'], $uploadDir . $filename)) {
            $relPath = 'uploads/banners/' . $filename;
            db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?')
               ->execute(['hero_image', $relPath, $relPath]);
            $msg = 'Home photo updated!'; $msgType = 'ok';
        }
    } else {
        $msg = 'Only JPG, PNG, WEBP allowed.'; $msgType = 'err';
    }
}

// ── DELETE LOGO ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_logo') {
    $old = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $old->execute(['store_logo']);
    $oldFile = $old->fetchColumn();
    if ($oldFile && file_exists('../'.$oldFile)) @unlink('../'.$oldFile);
    db()->prepare('UPDATE settings SET setting_value="" WHERE setting_key="store_logo"')->execute();
    $msg = 'Logo removed — using default icon.'; $msgType = 'ok';
}

// ── ADD HOLIDAY ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_holiday') {
    $date     = $_POST['holiday_date']  ?? '';
    $reason   = trim($_POST['holiday_reason'] ?? '');
    $allDay   = ($_POST['all_day'] ?? '1') === '1' ? 1 : 0;
    $start    = $_POST['start_time'] ?? null;
    $end      = $_POST['end_time']   ?? null;

    if ($date) {
        db()->prepare('INSERT INTO store_holidays (date,reason,all_day,start_time,end_time) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE reason=VALUES(reason), all_day=VALUES(all_day), start_time=VALUES(start_time), end_time=VALUES(end_time)')
           ->execute([$date, $reason ?: null, $allDay, $allDay ? null : $start, $allDay ? null : $end]);
        $msg = 'Holiday added!'; $msgType = 'ok';
    }
}

// ── DELETE HOLIDAY ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_holiday') {
    db()->prepare('DELETE FROM store_holidays WHERE id = ?')->execute([(int)$_POST['id']]);
    $msg = 'Holiday removed.'; $msgType = 'ok';
}

// Force reload settings after save
$s = settings();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Re-fetch fresh from DB (bypass cache)
    $rows = db()->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
    foreach ($rows as $r) $s[$r['setting_key']] = $r['setting_value'];
}

$holidays = db()->query('SELECT * FROM store_holidays ORDER BY date ASC')->fetchAll();
$shopStatus = shopStatus();

// Load promo codes (table may not exist until promo_codes.sql is run)
$promoCodes = [];
try { $promoCodes = db()->query('SELECT * FROM promo_codes ORDER BY created_at DESC')->fetchAll(); } catch (Exception $e) {}

// Load promotional deals
$deals = [];
try { $deals = db()->query('SELECT * FROM deals ORDER BY sort_order,id')->fetchAll(); } catch (Exception $e) {}

// Load menu items + categories for deal target selector
$dealMenuItems = [];
$dealCategories = [];
try {
    $dealMenuItems  = db()->query('SELECT id, name, emoji, category FROM menu_items WHERE deleted_at IS NULL ORDER BY name')->fetchAll();
    $dealCategories = db()->query('SELECT slug, label, emoji FROM menu_categories ORDER BY sort_order')->fetchAll();
} catch (Exception $e) {}

// Restore active tab after redirect (e.g. after adding a promo code)
$activeTab = htmlspecialchars($_GET['tab'] ?? 'general');

require '_layout.php';

$weekDays = ['0'=>'Sunday','1'=>'Monday','2'=>'Tuesday','3'=>'Wednesday','4'=>'Thursday','5'=>'Friday','6'=>'Saturday'];
$closedDays = array_filter(array_map('trim', explode(',', $s['shop_days_closed'] ?? '')));

$fontOptions = ['DM Sans','Poppins','Inter','Roboto','Lato','Montserrat','Nunito','Open Sans','Playfair Display','Raleway','Work Sans','Outfit'];
?>

<style>
.settings-tabs{display:flex;gap:2px;background:var(--bg3);border-radius:8px;padding:4px;margin-bottom:20px;flex-wrap:wrap}
.settings-tab{padding:9px 18px;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;color:var(--text2);border:none;background:transparent;transition:.2s;white-space:nowrap}
.settings-tab.active{background:var(--bg2);color:var(--text);box-shadow:0 1px 4px rgba(0,0,0,.08)}
.promo-sub{padding:8px 16px;border:none;background:transparent;font-size:13px;font-weight:600;cursor:pointer;color:var(--text3);border-bottom:2px solid transparent;margin-bottom:-2px;transition:.2s}
.promo-sub.active{color:var(--primary);border-bottom-color:var(--primary)}
.settings-section{display:none}
.settings-section.active{display:block}
.set-card{background:var(--bg2);border:1px solid var(--border);border-radius:10px;padding:20px;margin-bottom:16px}
.set-card h3{font-size:14px;font-weight:700;margin-bottom:14px;display:flex;align-items:center;gap:8px}
.color-row{display:flex;align-items:center;gap:10px}
.color-swatch{width:42px;height:42px;border-radius:8px;border:1.5px solid var(--border);cursor:pointer;flex-shrink:0}
.banner-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:14px}
.banner-slot{border:2px dashed var(--border);border-radius:10px;aspect-ratio:16/9;display:flex;align-items:center;justify-content:center;position:relative;overflow:hidden;background:var(--bg3)}
.banner-slot img{width:100%;height:100%;object-fit:cover}
.banner-slot .upload-label{cursor:pointer;color:var(--text3);font-size:12px;text-align:center;padding:10px}
.banner-slot .del-btn{position:absolute;top:6px;right:6px;background:rgba(0,0,0,.6);color:#fff;border:none;border-radius:5px;padding:3px 8px;font-size:11px;cursor:pointer}
.preview-box{border:1px solid var(--border);border-radius:10px;overflow:hidden;position:sticky;top:70px}
.preview-hero{padding:24px;color:#fff;position:relative}
.preview-cat{display:flex;gap:6px;padding:10px 16px;background:#fff;border-bottom:1px solid var(--border)}
.preview-pill{padding:5px 12px;border-radius:16px;font-size:11px;font-weight:600}
.preview-card{padding:14px 16px;background:#fff}
.preview-item{border:1px solid var(--border);border-radius:8px;padding:10px;display:flex;align-items:center;justify-content:space-between}
.day-pill{padding:6px 12px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;border:1.5px solid var(--border);background:#fff;transition:.2s}
.day-pill.active{background:var(--pl);border-color:var(--primary);color:var(--primary)}
.holiday-row{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border:1px solid var(--border);border-radius:8px;margin-bottom:8px;background:var(--bg2)}
.status-pill{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:20px;font-size:12px;font-weight:700}
</style>

<div style="margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
  <div>
    <h2 class="pg-h">Store Settings</h2>
    <p style="font-size:13px;color:var(--text2);margin-top:3px">Manage your store from one place</p>
  </div>
  <div class="status-pill" style="background:<?= $shopStatus['open'] ? 'var(--greenl)' : 'var(--pl)' ?>;color:<?= $shopStatus['open'] ? 'var(--green)' : 'var(--primary)' ?>">
    <?= $shopStatus['open'] ? 'Store Open' : 'Store Closed — '.htmlspecialchars($shopStatus['message']) ?>
  </div>
</div>

<?php if ($msg): ?>
  <div class="alert <?= $msgType==='ok'?'alert-ok':'alert-err' ?>"><?= $msg ?></div>
<?php endif; ?>

<?php if (!$isCashier):
  $switches = [
      'web'      => ['Website orders', 'Customers order delivery, pickup and pre-orders on your website.', webOrdersPaused()],
      'delivery' => ['Delivery', 'The website offers delivery. Off: pickup (and dine-in) only.', deliveryPaused()],
      'dinein'   => ['Customer dine-in', 'The website\'s Dine in choice and ordering from a table\'s QR card. Off: staff still seat guests and take table orders.', dineInPaused()],
      'bookings' => ['Table bookings', 'Customers book a table on your website and you confirm on WhatsApp. Off: staff can still add bookings.', bookingsPaused()],
  ]; ?>
<section class="set-card ord-switches" id="orderSwitches" aria-labelledby="orderSwitchesH">
  <h3 id="orderSwitchesH">Ordering switches</h3>
  <p class="ord-sw-lead">One click each. Orders taken by your staff (till, waiters, salesmen) always work.</p>
  <?php foreach ($switches as $key => [$label, $about, $off]): ?>
  <form method="post" action="web_orders.php" class="ord-sw <?= $off ? 'is-off' : '' ?>">
    <input type="hidden" name="key" value="<?= $key ?>"><input type="hidden" name="back" value="settings"><input type="hidden" name="paused" value="<?= $off ? '0' : '1' ?>">
    <div><b><?= $label ?>: <span><?= $off ? 'Off' : 'On' ?></span></b><small><?= $about ?></small></div>
    <button type="submit" class="ord-toggle" role="switch" aria-checked="<?= $off ? 'false' : 'true' ?>" aria-label="<?= $label ?>: turn <?= $off ? 'on' : 'off' ?>"><i></i></button>
  </form>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- Tabs -->
<div class="settings-tabs">
  <button class="settings-tab active" onclick="showSTab('general')"  id="st-general">Store</button>
  <?php if (!$isCashier): ?>
  <button class="settings-tab"        onclick="showSTab('design')"   id="st-design">Design</button>
  <button class="settings-tab"        onclick="showSTab('banners')"  id="st-banners">Banners</button>
  <button class="settings-tab"        onclick="showSTab('footer')"   id="st-footer">Footer & Contact</button>
  <button class="settings-tab"        onclick="showSTab('marketing')" id="st-marketing">Marketing</button>
  <button class="settings-tab"        onclick="showSTab('payment')"  id="st-payment">Payment</button>
  <button class="settings-tab"        onclick="showSTab('promos')"   id="st-promos">Promotional</button>
  <?php endif; ?>
</div>

<form method="POST" id="settingsForm">
<input type="hidden" name="action" value="save_settings">
<input type="hidden" name="active_tab" id="activeTabInput" value="general">

<div style="display:grid;grid-template-columns:1fr 340px;gap:18px;align-items:start">
<div>

<!-- ══ STORE TAB ════════════════════════════════════════ -->
<div class="settings-section active" id="ss-general">
  <?php if ($isCashier): ?>
  <div class="alert" style="background:var(--bluel);color:var(--blue);border-color:#BDD0FF;margin-bottom:14px">
    ℹ️ As a cashier, you can only view and edit Shop Timings and Holiday Schedule.
  </div>
  <?php endif; ?>

  <?php if (!$isCashier): ?>
  <div class="set-card">
    <h3>Store Identity</h3>

    <label class="fl">Store Logo</label>
    <div style="display:flex;align-items:center;gap:14px;margin-bottom:14px">
      <div style="min-width:64px;height:64px;max-width:180px;border-radius:10px;border:1.5px dashed var(--border);display:flex;align-items:center;justify-content:center;overflow:hidden;background:var(--bg3);flex-shrink:0;padding:6px">
        <?php if (!empty($s['store_logo'])): ?>
          <img src="../<?= htmlspecialchars($s['store_logo']) ?>" alt="Logo" style="max-width:100%;max-height:100%;object-fit:contain">
        <?php else: ?>
          <span style="font-size:28px"></span>
        <?php endif; ?>
      </div>
      <div>
        <input type="file" id="logoInput" accept="image/png,image/jpeg,image/webp,image/svg+xml" style="display:none" onchange="submitLogoUpload(this)">
        <label for="logoInput" style="display:inline-block;background:var(--bg3);border:1px solid var(--border);padding:7px 14px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;color:var(--text2)"><?= !empty($s['store_logo']) ? 'Replace Logo' : 'Upload Logo' ?></label>
        <?php if (!empty($s['store_logo'])): ?>
          <button type="button" onclick="submitStandaloneForm('delete_logo', {}, 'Remove logo and use default icon?')" style="background:var(--pl);border:1px solid #FFDDD0;color:var(--primary);padding:7px 14px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;margin-left:6px">Remove</button>
        <?php endif; ?>
        <div style="font-size:11px;color:var(--text3);margin-top:6px">Square image recommended (e.g. 256×256px). PNG, JPG, WEBP or SVG. Appears in navbar everywhere.</div>
      </div>
    </div>

    <div class="fg"><label class="fl">Store Name (Page Title for SEO) *</label>
      <input class="fi" name="store_name" id="storeName" value="<?= htmlspecialchars($s['store_name']) ?>" oninput="updatePreview()">
    </div>
    <div class="fg"><label class="fl">Description (Meta description for SEO)</label>
      <textarea class="fi" name="store_description" rows="3" style="resize:vertical"><?= htmlspecialchars($s['store_description']) ?></textarea>
      <div style="font-size:11px;color:var(--text3);margin-top:4px">Appears in Google search results and social media link previews</div>
    </div>
  </div>
  <?php endif; // end admin-only store identity ?>

  <div class="set-card">
    <h3>Shop Timings</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">Orders are automatically blocked outside these hours, with a "We're closed" banner shown to customers.</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="fg"><label class="fl">Opening Time</label><input class="fi" type="time" name="shop_open_time" value="<?= htmlspecialchars($s['shop_open_time']) ?>"></div>
      <div class="fg"><label class="fl">Closing Time</label><input class="fi" type="time" name="shop_close_time" value="<?= htmlspecialchars($s['shop_close_time']) ?>"></div>
    </div>
    <label class="fl" style="margin-top:8px;display:block">Weekly Off Days (shop fully closed)</label>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px" id="dayPills">
      <?php foreach ($weekDays as $num => $name): ?>
        <div class="day-pill <?= in_array($num,$closedDays) ? 'active' : '' ?>" data-day="<?= $num ?>" onclick="this.classList.toggle('active');syncDays()"><?= $name ?></div>
      <?php endforeach; ?>
    </div>
    <input type="hidden" name="shop_days_closed" id="shopDaysClosed" value="<?= htmlspecialchars($s['shop_days_closed']) ?>">

    <!-- Pre-Order Settings -->
    <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border)">
      <h3 style="margin-bottom:6px">Pre-Order Settings</h3>
      <p style="font-size:12px;color:var(--text2);margin-bottom:14px">When enabled, customers can place orders while the store is closed. Orders are scheduled for the next opening time slot they select.</p>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
        <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;cursor:pointer">
          <input type="checkbox" name="preorder_enabled" value="1" <?= ($s['preorder_enabled']??'0')==='1' ? 'checked' : '' ?>
            style="accent-color:var(--primary);width:17px;height:17px">
          Enable Pre-Orders when store is closed
        </label>
      </div>
      <div class="fg" style="max-width:240px">
        <label class="fl">Time Slot Interval</label>
        <select class="fi" name="preorder_slot_interval">
          <?php foreach ([15=>'Every 15 minutes',30=>'Every 30 minutes',60=>'Every 1 hour'] as $v=>$l): ?>
            <option value="<?= $v ?>" <?= ($s['preorder_slot_interval']??'30')==$v ? 'selected' : '' ?>><?= $l ?></option>
          <?php endforeach; ?>
        </select>
        <div style="font-size:11px;color:var(--text3);margin-top:3px">Time slots shown to customers at checkout (e.g. 11:00, 11:30, 12:00...)</div>
      </div>
    </div>
  </div>

  <?php if (!$isCashier): ?>
  <div class="set-card">
    <h3>Website home page</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">The big headline customers see first. Keep each line short. <a href="website_look.php" class="btn-g" style="margin-left:6px">Choose the homepage style →</a></p>
    <div class="fg"><label class="fl">Headline</label><input class="fi" name="hero_title" maxlength="40" placeholder="Fresh to order." value="<?= htmlspecialchars($s['hero_title'] ?? '') ?>"></div>
    <div class="fg">
      <label class="fl" for="heroPhoto">Home page photo</label>
      <?php if (!empty($s['hero_image'])): ?><img src="../<?= htmlspecialchars($s['hero_image']) ?>" alt="Current home page photo" style="display:block;max-height:110px;border-radius:8px;margin-bottom:6px"><?php endif; ?>
      <input class="fi" id="heroPhoto" type="file" accept="image/jpeg,image/png,image/webp" onchange="submitHeroUpload(this)">
    </div>
    <div class="fg"><label class="fl">Second line</label><input class="fi" name="hero_subtitle" maxlength="40" placeholder="Ready when you are." value="<?= htmlspecialchars($s['hero_subtitle'] ?? '') ?>"></div>
    <h3 style="margin-top:14px">Meal Tray slot names</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">The three slots in the customer's tray. Leave blank for Main, Drink and Side.</p>
    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px">
      <div class="fg"><label class="fl">Slot 1</label><input class="fi" name="tray_main_label" maxlength="12" placeholder="Main" value="<?= htmlspecialchars($s['tray_main_label'] ?? '') ?>"></div>
      <div class="fg"><label class="fl">Slot 2</label><input class="fi" name="tray_drink_label" maxlength="12" placeholder="Drink" value="<?= htmlspecialchars($s['tray_drink_label'] ?? '') ?>"></div>
      <div class="fg"><label class="fl">Slot 3</label><input class="fi" name="tray_side_label" maxlength="12" placeholder="Side" value="<?= htmlspecialchars($s['tray_side_label'] ?? '') ?>"></div>
    </div>
  </div>

  <div class="set-card">
    <h3>Store Location & Province</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">Used to calculate the correct provincial sales tax rate for your orders.</p>
    <div class="fg" style="max-width:300px">
      <label class="fl">Province / Territory</label>
      <select class="fi" name="store_province">
        <?php foreach (getProvinceTaxRates() as $province => $info): ?>
          <option value="<?= htmlspecialchars($province) ?>" <?= ($s['store_province'] ?? 'Punjab') === $province ? 'selected' : '' ?>>
            <?= htmlspecialchars($province) ?> — <?= $info['rate_cash'] ?>% cash / <?= $info['rate_online'] ?>% online — <?= htmlspecialchars($info['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <div class="set-card">
    <h3>Sales Tax</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">
      Tax rate is automatically set based on your province above. Applies to subtotal on all orders (cash &amp; online). Shown as a separate line on receipt and checkout.
    </p>
    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px;font-weight:600;margin-bottom:14px">
      <input type="checkbox" name="tax_enabled" id="taxEnabled" <?= ($s['tax_enabled'] ?? '0') === '1' ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:var(--primary)">
      Enable Sales Tax
    </label>
    <?php $taxInfo = getTaxRate('cod'); ?>
    <div style="background:var(--bg3);border-radius:8px;padding:10px 14px;font-size:12.5px;color:var(--text2);margin-bottom:12px">
      <b><?= htmlspecialchars($taxInfo['name']) ?></b>
      <?php if ($taxInfo['authority']): ?>(<?= $taxInfo['authority'] ?>)<?php endif; ?><br>
      Cash on Delivery: <b><?= $taxInfo['rate_cash'] ?>%</b> &nbsp;·&nbsp;
      Bank Transfer / JazzCash / Card: <b><?= $taxInfo['rate_online'] ?>%</b>
      <span style="font-size:11px;color:var(--text3);margin-left:6px">— change province above to update</span>
    </div>
    <div class="fg" style="max-width:320px">
      <label class="fl">Tax Registration Number (NTN / STRN)</label>
      <input class="fi" name="tax_number" placeholder="e.g. 1234567-8" value="<?= htmlspecialchars($s['tax_number'] ?? '') ?>">
      <div style="font-size:11px;color:var(--text3);margin-top:4px">Printed on customer receipts after your WhatsApp number.</div>
    </div>
  </div>

  <div class="set-card">
    <h3>Tip Option</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">When enabled, customers paying via JazzCash or Card can add a custom tip at checkout. Tip is added after tax, not taxed itself.</p>
    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px;font-weight:600">
      <input type="checkbox" name="tip_enabled" id="tipEnabled" <?= ($s['tip_enabled'] ?? '0') === '1' ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:var(--primary)">
      Enable Tip Option for Online Payments
    </label>
  </div>

  <div class="set-card">
    <h3>Loyalty Program</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">When disabled, customers won't earn or see loyalty points anywhere on the site, and the redeem option is hidden at checkout.</p>
    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px;font-weight:600;margin-bottom:14px">
      <input type="checkbox" name="loyalty_enabled" id="loyaltyEnabled" <?= ($s['loyalty_enabled'] ?? '1') === '1' ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:var(--primary)">
      Enable Loyalty Points Program
    </label>
    <div class="fg" style="max-width:240px">
      <label class="fl">Redemption Rate</label>
      <div style="display:flex;align-items:center;gap:8px">
        <input class="fi" type="number" min="1" step="1" name="loyalty_redemption_rate" value="<?= htmlspecialchars($s['loyalty_redemption_rate'] ?? '1') ?>" style="width:100px">
        <span style="font-size:12px;color:var(--text2)">points = Rs 1 discount</span>
      </div>
      <div style="font-size:11px;color:var(--text3);margin-top:4px">e.g. if set to 1, 500 points = Rs 500 off. If set to 2, 500 points = Rs 250 off.</div>
    </div>
    <p style="margin:12px 0 0"><a class="btn-g" href="rewards.php">Free item rewards →</a> <span style="font-size:12px;color:var(--text2)">what customers can pick for their points</span></p>
  </div>

  <?php endif; // end admin-only province/tax/tip/loyalty ?>

  <?php if (!$isCashier): ?>
  <div class="set-card">
    <h3>Discount Bar</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">Shows a dark announcement strip at the very top of your storefront — above the banner — to highlight a sitewide discount or promotion.</p>
    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px;font-weight:600;margin-bottom:16px">
      <input type="checkbox" name="discount_active" id="discountActive" value="1"
        <?= ($s['discount_active'] ?? '0') === '1' ? 'checked' : '' ?>
        style="width:18px;height:18px;accent-color:var(--primary)">
      Show Discount Bar on Storefront
    </label>
    <div style="display:grid;grid-template-columns:160px 1fr;gap:12px">
      <div class="fg">
        <label class="fl">Discount Pill (e.g. 20% OFF)</label>
        <input class="fi" name="discount_value" placeholder="20% OFF"
          value="<?= htmlspecialchars($s['discount_value'] ?? '20% OFF') ?>">
        <div style="font-size:11px;color:var(--text3);margin-top:3px">Yellow badge on the left</div>
      </div>
      <div class="fg">
        <label class="fl">Message</label>
        <input class="fi" name="discount_label"
          placeholder="Flat discount on your entire order — On Delivery Orders Only"
          value="<?= htmlspecialchars($s['discount_label'] ?? '') ?>">
        <div style="font-size:11px;color:var(--text3);margin-top:3px">White text shown next to the badge</div>
      </div>
    </div>
    <!-- Preview -->
    <div style="margin-top:14px;background:linear-gradient(90deg,#1A0A00,#2D1000,#1A0A00);border-radius:8px;padding:11px 20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap">
      <span style="background:#FFD000;color:#111;font-weight:900;font-size:12px;padding:4px 12px;border-radius:20px;white-space:nowrap"><span id="prevDiscPill"><?= htmlspecialchars($s['discount_value'] ?? '20% OFF') ?></span></span>
      <span style="color:#fff;font-size:13px;font-weight:600" id="prevDiscMsg"><?= htmlspecialchars($s['discount_label'] ?? 'Flat discount on your entire order — On Delivery Orders Only') ?></span>
    </div>
    <script>
      document.querySelector('[name="discount_value"]').addEventListener('input',function(){ document.getElementById('prevDiscPill').textContent=this.value||'20% OFF'; });
      document.querySelector('[name="discount_label"]').addEventListener('input',function(){ document.getElementById('prevDiscMsg').textContent=this.value; });
    </script>
  </div>
  <?php endif; ?>

  <div class="set-card">
    <h3>Holiday Schedule</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:12px">Add specific dates when the store is fully or partially closed (e.g. Eid, public holidays)</p>

    <?php if (!empty($holidays)): ?>
      <?php foreach ($holidays as $h): ?>
        <div class="holiday-row">
          <div>
            <b style="font-size:13px"><?= date('d M Y (D)', strtotime($h['date'])) ?></b>
            <?php if ($h['reason']): ?><span style="font-size:12px;color:var(--text2)"> — <?= htmlspecialchars($h['reason']) ?></span><?php endif; ?>
            <div style="font-size:11px;color:var(--text3)">
              <?= $h['all_day'] ? 'Closed all day' : 'Closed '.substr($h['start_time'],0,5).' – '.substr($h['end_time'],0,5) ?>
            </div>
          </div>
          <button type="button" class="rej-btn" style="font-size:11px" onclick="submitStandaloneForm('delete_holiday', {id: <?= $h['id'] ?>}, 'Remove this holiday?')">Remove</button>
        </div>
      <?php endforeach; ?>
    <?php else: ?>
      <p style="font-size:12px;color:var(--text3);margin-bottom:12px">No holidays scheduled.</p>
    <?php endif; ?>

    <div style="margin-top:14px;padding-top:14px;border-top:1px dashed var(--border)">
      <h3 style="margin-bottom:10px">Add Holiday</h3>
      <div style="display:grid;grid-template-columns:1fr 1.5fr 1fr 1fr 1fr;gap:10px;align-items:end">
        <div class="fg" style="margin-bottom:0"><label class="fl">Date *</label><input class="fi" type="date" id="holidayDate"></div>
        <div class="fg" style="margin-bottom:0"><label class="fl">Reason</label><input class="fi" id="holidayReason" placeholder="e.g. Eid ul Fitr"></div>
        <div class="fg" style="margin-bottom:0">
          <label class="fl">Closure Type</label>
          <select class="fi" id="holidayClosureType" onchange="toggleHolidayTime(this.value)">
            <option value="all">All Day</option>
            <option value="partial">Specific Hours</option>
          </select>
        </div>
        <div class="fg" style="margin-bottom:0" id="holStartWrap"><label class="fl">From</label><input class="fi" type="time" id="holStart" disabled></div>
        <div class="fg" style="margin-bottom:0" id="holEndWrap"><label class="fl">To</label><input class="fi" type="time" id="holEnd" disabled></div>
      </div>
      <button type="button" class="btn-p admin" style="width:auto;padding:9px 20px;margin-top:12px;font-size:13px" onclick="submitAddHoliday()">+ Add Holiday</button>
    </div>
  </div>
</div>

<!-- ══ DESIGN TAB ═══════════════════════════════════════ -->
<div class="settings-section" id="ss-design">
  <div class="set-card">
    <h3>Brand Colors</h3>
    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:16px">
      <div>
        <label class="fl">Primary Color</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="primary_color" id="primaryColor" value="<?= htmlspecialchars($s['primary_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="primaryColorText" value="<?= htmlspecialchars($s['primary_color']) ?>" oninput="syncColor('primary')" style="font-family:monospace">
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Buttons, highlights, prices</div>
      </div>
      <div>
        <label class="fl">Secondary Color</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="secondary_color" id="secondaryColor" value="<?= htmlspecialchars($s['secondary_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="secondaryColorText" value="<?= htmlspecialchars($s['secondary_color']) ?>" oninput="syncColor('secondary')" style="font-family:monospace">
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Admin theme, links</div>
      </div>
      <div>
        <label class="fl">Accent Color</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="accent_color" id="accentColor" value="<?= htmlspecialchars($s['accent_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="accentColorText" value="<?= htmlspecialchars($s['accent_color']) ?>" oninput="syncColor('accent')" style="font-family:monospace">
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Loyalty, badges</div>
      </div>
    </div>
  </div>

  <div class="set-card">
    <h3>Typography</h3>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
      <div>
        <label class="fl">Primary Font (body text)</label>
        <select class="fi" name="font_primary" id="fontPrimary" onchange="updatePreview()">
          <?php foreach ($fontOptions as $f): ?>
            <option value="<?= $f ?>" <?= $s['font_primary']===$f?'selected':'' ?>><?= $f ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="fl">Secondary Font (headings)</label>
        <select class="fi" name="font_secondary" id="fontSecondary" onchange="updatePreview()">
          <?php foreach ($fontOptions as $f): ?>
            <option value="<?= $f ?>" <?= $s['font_secondary']===$f?'selected':'' ?>><?= $f ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
  </div>

  <div class="set-card">
    <h3>Layout Colors</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">Customize background colors for major sections of your public menu page.</p>
    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:16px">
      <div>
        <label class="fl">Topbar Background</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="topbar_bg_color" id="topbarColor" value="<?= htmlspecialchars($s['topbar_bg_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="topbarColorText" value="<?= htmlspecialchars($s['topbar_bg_color']) ?>" oninput="syncColor('topbar')" style="font-family:monospace">
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Navbar at the very top</div>
      </div>
      <div>
        <label class="fl">Categories Bar Background</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="cats_nav_bg_color" id="catsNavColor" value="<?= htmlspecialchars($s['cats_nav_bg_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="catsNavColorText" value="<?= htmlspecialchars($s['cats_nav_bg_color']) ?>" oninput="syncColor('catsNav')" style="font-family:monospace">
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Sticky category/search row</div>
      </div>
      <div>
        <label class="fl">Footer Background</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="footer_bg_color" id="footerColor" value="<?= htmlspecialchars($s['footer_bg_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="footerColorText" value="<?= htmlspecialchars($s['footer_bg_color']) ?>" oninput="syncColor('footer')" style="font-family:monospace">
        </div>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Bottom footer section</div>
      </div>
    </div>
  </div>

  <div class="set-card">
    <h3>Navigation Menu Colors</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">Text color for category/nav links, and the color they turn on hover or when active.</p>
    <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:16px">
      <div>
        <label class="fl">Nav Text Color</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="nav_text_color" id="navTextColor" value="<?= htmlspecialchars($s['nav_text_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="navTextColorText" value="<?= htmlspecialchars($s['nav_text_color']) ?>" oninput="syncColor('navText')" style="font-family:monospace">
        </div>
      </div>
      <div>
        <label class="fl">Nav Hover / Active Color</label>
        <div class="color-row">
          <input type="color" class="color-swatch" name="nav_hover_color" id="navHoverColor" value="<?= htmlspecialchars($s['nav_hover_color']) ?>" oninput="updatePreview()">
          <input class="fi" id="navHoverColorText" value="<?= htmlspecialchars($s['nav_hover_color']) ?>" oninput="syncColor('navHover')" style="font-family:monospace">
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ══ BANNERS TAB ══════════════════════════════════════ -->
<div class="settings-section" id="ss-banners">
  <div class="set-card">
    <h3>Main Page Banners (up to 5)</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">Recommended size: 1600×600px. JPG, PNG or WEBP.</p>
    <div class="banner-grid">
      <?php for ($i = 1; $i <= 5; $i++):
        $bannerPath = $s['banner_'.$i] ?? '';
      ?>
        <div>
          <div class="banner-slot">
            <?php if ($bannerPath): ?>
              <img src="../<?= htmlspecialchars($bannerPath) ?>" alt="Banner <?= $i ?>">
              <button type="button" class="del-btn" style="position:absolute;top:6px;right:6px" onclick="submitStandaloneForm('delete_banner', {slot: <?= $i ?>}, 'Remove banner <?= $i ?>?')">✕ Remove</button>
            <?php else: ?>
              <label class="upload-label" for="bannerInput<?= $i ?>">
                Click to upload<br>Banner <?= $i ?>
              </label>
            <?php endif; ?>
          </div>
          <input type="file" name="banner" id="bannerInput<?= $i ?>" accept="image/*" style="display:none" onchange="submitBannerUpload(this, <?= $i ?>)">
          <?php if ($bannerPath): ?>
            <label for="bannerInput<?= $i ?>" style="display:block;text-align:center;font-size:11px;color:var(--blue);cursor:pointer;font-weight:600;margin-top:6px">Replace</label>
          <?php endif; ?>
        </div>
      <?php endfor; ?>
    </div>
  </div>
</div>

<!-- ══ FOOTER TAB ═══════════════════════════════════════ -->
<div class="settings-section" id="ss-footer">
  <div class="set-card">
    <h3>Location & Contact</h3>
    <div class="fg"><label class="fl">Shop Address (shown in footer)</label>
      <textarea class="fi" name="shop_address" rows="2" style="resize:vertical"><?= htmlspecialchars($s['shop_address']) ?></textarea>
    </div>
    <div class="fg"><label class="fl">WhatsApp Number (with country code)</label>
      <input class="fi" name="whatsapp_number" placeholder="+923001234567" value="<?= htmlspecialchars($s['whatsapp_number']) ?>">
      <div style="font-size:11px;color:var(--text3);margin-top:4px">Shown in footer + floating WhatsApp chat icon for customers</div>
    </div>
  </div>

  <div class="set-card">
    <h3>Social Media Links</h3>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="fg"><label class="fl">Facebook</label><input class="fi" name="social_facebook" placeholder="https://facebook.com/..." value="<?= htmlspecialchars($s['social_facebook']) ?>"></div>
      <div class="fg"><label class="fl">Instagram</label><input class="fi" name="social_instagram" placeholder="https://instagram.com/..." value="<?= htmlspecialchars($s['social_instagram']) ?>"></div>
      <div class="fg"><label class="fl">TikTok</label><input class="fi" name="social_tiktok" placeholder="https://tiktok.com/@..." value="<?= htmlspecialchars($s['social_tiktok']) ?>"></div>
      <div class="fg"><label class="fl">Twitter / X</label><input class="fi" name="social_twitter" placeholder="https://x.com/..." value="<?= htmlspecialchars($s['social_twitter']) ?>"></div>
      <div class="fg"><label class="fl">▶️ YouTube</label><input class="fi" name="social_youtube" placeholder="https://youtube.com/..." value="<?= htmlspecialchars($s['social_youtube']) ?>"></div>
    </div>
  </div>
</div>

<!-- ══ MARKETING TAB ════════════════════════════════════ -->
<div class="settings-section" id="ss-marketing">
  <div class="set-card">
    <h3>Facebook & Google Tracking</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">These codes are inserted automatically into every customer-facing page.</p>
    <div class="fg"><label class="fl">Facebook Pixel ID</label><input class="fi" name="fb_pixel_id" placeholder="e.g. 1234567890123456" value="<?= htmlspecialchars($s['fb_pixel_id']) ?>" style="font-family:monospace"></div>
    <div class="fg"><label class="fl">Facebook Conversion API Access Token</label><input class="fi" name="fb_conversion_api_token" placeholder="EAAxxxxxxxxxxxx" value="<?= htmlspecialchars($s['fb_conversion_api_token']) ?>" style="font-family:monospace"></div>
    <div class="fg"><label class="fl">Facebook Domain Verification Code</label><input class="fi" name="fb_domain_verification" placeholder="e.g. abc123def456" value="<?= htmlspecialchars($s['fb_domain_verification']) ?>" style="font-family:monospace"></div>
    <div class="fg"><label class="fl">Google Analytics Measurement ID</label><input class="fi" name="google_analytics_id" placeholder="G-XXXXXXXXXX" value="<?= htmlspecialchars($s['google_analytics_id']) ?>" style="font-family:monospace"></div>
  </div>
</div>

<!-- ══ PAYMENT TAB ══════════════════════════════════════ -->
<div class="settings-section" id="ss-payment">
  <div class="alert" style="background:var(--bluel);color:var(--blue);border-color:#BDD0FF;margin-bottom:16px">
    These fields store your payment credentials so customers can see Bank Transfer details and so JazzCash / Card payments can be wired up. Saving here does <b>not</b> activate live payment processing — that requires connecting these credentials in the checkout code separately.
  </div>

  <div class="set-card">
    <h3>Bank Transfer Details</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">Shown to customers who choose "Bank Transfer" at checkout.</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="fg"><label class="fl">Bank Name</label><input class="fi" name="bank_name" placeholder="e.g. Meezan Bank" value="<?= htmlspecialchars($s['bank_name']) ?>"></div>
      <div class="fg"><label class="fl">Account Title</label><input class="fi" name="bank_account_title" placeholder="e.g. Your restaurant name" value="<?= htmlspecialchars($s['bank_account_title']) ?>"></div>
      <div class="fg"><label class="fl">Account Number</label><input class="fi" name="bank_account_number" placeholder="e.g. 01234567890123" value="<?= htmlspecialchars($s['bank_account_number']) ?>" style="font-family:monospace"></div>
      <div class="fg"><label class="fl">IBAN</label><input class="fi" name="bank_iban" placeholder="e.g. PK00MEZN0001234567890123" value="<?= htmlspecialchars($s['bank_iban']) ?>" style="font-family:monospace"></div>
    </div>
    <p style="font-size:12px;color:var(--text2);margin:6px 0 10px">Table customers paying from their phone also see these. Leave any you don't use empty.</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="fg"><label class="fl" for="raastId">Raast ID</label><input class="fi" id="raastId" name="raast_id" placeholder="e.g. 03001234567" value="<?= htmlspecialchars($s['raast_id'] ?? '') ?>" style="font-family:monospace"></div>
      <div class="fg"><label class="fl" for="jcWallet">JazzCash number</label><input class="fi" id="jcWallet" name="jazzcash_wallet" placeholder="e.g. 0300 1234567" value="<?= htmlspecialchars($s['jazzcash_wallet'] ?? '') ?>"></div>
      <div class="fg"><label class="fl" for="epWallet">Easypaisa number</label><input class="fi" id="epWallet" name="easypaisa_wallet" placeholder="e.g. 0345 1234567" value="<?= htmlspecialchars($s['easypaisa_wallet'] ?? '') ?>"></div>
    </div>
  </div>

  <div class="set-card">
    <h3>JazzCash API Credentials</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">From your JazzCash Merchant Dashboard (Mobile Account / MA, or MWALLET integration).</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="fg"><label class="fl">Merchant ID</label><input class="fi" name="jazzcash_merchant_id" placeholder="e.g. MC12345" value="<?= htmlspecialchars($s['jazzcash_merchant_id']) ?>" style="font-family:monospace"></div>
      <div class="fg"><label class="fl">Password</label><input class="fi" type="password" name="jazzcash_password" placeholder="••••••••" value="<?= htmlspecialchars($s['jazzcash_password']) ?>" style="font-family:monospace" autocomplete="new-password"></div>
      <div class="fg" style="grid-column:1/-1"><label class="fl">Integrity Salt</label><input class="fi" type="password" name="jazzcash_integrity_salt" placeholder="••••••••••••••••" value="<?= htmlspecialchars($s['jazzcash_integrity_salt']) ?>" style="font-family:monospace" autocomplete="new-password"></div>
    </div>
  </div>

  <div class="set-card">
    <h3>Online Debit/Credit Card (Stripe)</h3>
    <p style="font-size:12px;color:var(--text2);margin-bottom:14px">From your Stripe Dashboard → Developers → API Keys.</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="fg"><label class="fl">Publishable Key</label><input class="fi" name="stripe_publishable_key" placeholder="pk_live_..." value="<?= htmlspecialchars($s['stripe_publishable_key']) ?>" style="font-family:monospace"></div>
      <div class="fg"><label class="fl">Secret Key</label><input class="fi" type="password" name="stripe_secret_key" placeholder="sk_live_..." value="<?= htmlspecialchars($s['stripe_secret_key']) ?>" style="font-family:monospace" autocomplete="new-password"></div>
    </div>
  </div>
</div>

<!-- ══ PROMOS / PROMOTIONAL TAB ══════════════════════════ -->
<div class="settings-section" id="ss-promos">

  <!-- Sub-tabs -->
  <div style="display:flex;gap:8px;margin-bottom:18px;border-bottom:2px solid var(--border);padding-bottom:0">
    <button class="promo-sub active" onclick="showPromoSub('promo-codes')"    id="psub-promo-codes">Promo Codes</button>
    <button class="promo-sub"        onclick="showPromoSub('deals')"          id="psub-deals">Deals & Offers</button>
  </div>

  <!-- ─── PROMO CODES ───────────────────────────────────── -->
  <div id="psec-promo-codes">
    <?php if (empty($promoCodes)): ?>
      <div class="alert" style="background:var(--gl);color:var(--gold);border-color:#FFE4A0;margin-bottom:14px">
        Run <code>promo_codes.sql</code> in phpMyAdmin first if codes don't appear.
      </div>
    <?php endif; ?>
    <div class="set-card">
      <h3>Promo Codes</h3>
      <p style="font-size:12px;color:var(--text2);margin-bottom:12px">Customers enter these codes at checkout for a discount.</p>
      <?php if (!empty($promoCodes)): ?>
        <table class="ct" style="margin-bottom:16px">
          <thead><tr><th>Code</th><th>Type</th><th>Value</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($promoCodes as $p): ?>
              <tr>
                <td style="font-family:monospace;font-weight:700;font-size:14px"><?= htmlspecialchars($p['code']) ?></td>
                <td><?= $p['type'] === 'percent' ? '% Percentage' : 'Rs Fixed Amount' ?></td>
                <td style="font-weight:600;color:var(--primary)"><?= $p['type'] === 'percent' ? $p['value'].'% off' : 'Rs '.number_format($p['value']).' off' ?></td>
                <td><span class="badge <?= $p['active'] ? 'badge-done' : 'badge-rej' ?>"><?= $p['active'] ? '✓ Active' : '✕ Disabled' ?></span></td>
                <td style="display:flex;gap:6px">
                  <button type="button" class="<?= $p['active'] ? 'rej-btn' : 'acc-btn' ?>" style="font-size:11px"
                    onclick="submitStandaloneForm('toggle_promo',{id:<?= $p['id'] ?>},'<?= $p['active'] ? 'Disable' : 'Enable' ?> code <?= $p['code'] ?>?')">
                    <?= $p['active'] ? 'Disable' : 'Enable' ?></button>
                  <button type="button" class="rej-btn" style="font-size:11px"
                    onclick="submitStandaloneForm('delete_promo',{id:<?= $p['id'] ?>},'Delete promo code <?= $p['code'] ?>?')">Delete</button>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php else: ?>
        <p style="font-size:12px;color:var(--text3);margin-bottom:14px">No promo codes yet. Add one below.</p>
      <?php endif; ?>
      <div style="border-top:1px dashed var(--border);padding-top:14px">
        <div style="font-size:13px;font-weight:700;margin-bottom:10px">+ Add / Update Promo Code</div>
        <div style="display:grid;grid-template-columns:1fr 1fr 100px auto;gap:10px;align-items:end">
          <div class="fg" style="margin-bottom:0"><label class="fl">Code</label>
            <input class="fi" id="promoCodeInput" placeholder="e.g. SAVE20" maxlength="20" style="text-transform:uppercase" oninput="this.value=this.value.toUpperCase().replace(/[^A-Z0-9]/g,'')"></div>
          <div class="fg" style="margin-bottom:0"><label class="fl">Discount Type</label>
            <select class="fi" id="promoTypeInput">
              <option value="percent">% Percentage off</option>
              <option value="fixed">Rs Fixed amount off</option>
            </select></div>
          <div class="fg" style="margin-bottom:0"><label class="fl">Value</label>
            <input class="fi" type="number" id="promoValueInput" min="1" placeholder="20"></div>
          <button type="button" class="btn-p" style="width:auto;padding:10px 16px;margin-bottom:0" onclick="submitAddPromo()">+ Add</button>
        </div>
      </div>
    </div>
  </div>

  <!-- ─── DEALS & OFFERS ───────────────────────────────── -->
  <div id="psec-deals" style="display:none">

    <?php if (empty($deals)): ?>
      <div class="alert" style="background:var(--gl);color:var(--gold);border-color:#FFE4A0;margin-bottom:14px">
        Run <code>deals.sql</code> in phpMyAdmin first to enable deals.
      </div>
    <?php endif; ?>

    <!-- Active deals list -->
    <?php if (!empty($deals)): ?>
    <div class="set-card" style="margin-bottom:16px">
      <h3>Active Deals</h3>
      <table class="ct">
        <thead><tr><th>Deal</th><th>Type</th><th>Discount</th><th>Time Window</th><th>Stackable</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($deals as $d):
            $typeLabels = ['bundle'=>'Bundle','category'=>'Category','product'=>'Product'];
            $discLabel  = $d['discount_type']==='fixed_price' ? 'Rs '.number_format($d['discount_value']).' fixed price'
                        : ($d['discount_type']==='percent'    ? $d['discount_value'].'% off'
                        : 'Rs '.number_format($d['discount_value']).' off');
          ?>
            <tr>
              <td>
                <div style="font-weight:600"><?= htmlspecialchars($d['badge']) ?> <?= htmlspecialchars($d['name']) ?></div>
                <?php if ($d['description']): ?><div style="font-size:11px;color:var(--text3)"><?= htmlspecialchars($d['description']) ?></div><?php endif; ?>
              </td>
              <td style="font-size:12px"><?= $typeLabels[$d['deal_type']] ?? $d['deal_type'] ?></td>
              <td style="font-weight:600;color:var(--primary);font-size:12px"><?= $discLabel ?></td>
              <td style="font-size:11.5px;color:var(--text2)">
                <?= $d['time_from'] ? substr($d['time_from'],0,5).' – '.substr($d['time_to'],0,5) : 'All day' ?>
              </td>
              <td style="font-size:12px"><?= $d['stackable'] ? 'Yes' : '✕ No' ?></td>
              <td><span class="badge <?= $d['active'] ? 'badge-done' : 'badge-rej' ?>"><?= $d['active'] ? '✓ Active' : 'Disabled' ?></span></td>
              <td>
                <div style="display:flex;gap:5px">
                  <button type="button" class="btn-g" style="font-size:11px" onclick="openEditDeal(<?= htmlspecialchars(json_encode($d)) ?>)">Edit</button>
                  <button type="button" class="<?= $d['active']?'rej-btn':'acc-btn' ?>" style="font-size:11px"
                    onclick="submitStandaloneForm('toggle_deal',{id:<?= $d['id'] ?>},'<?= $d['active']?'Disable':'Enable' ?> deal?')">
                    <?= $d['active']?'Off':'On' ?></button>
                  <button type="button" class="rej-btn" style="font-size:11px"
                    onclick="submitStandaloneForm('delete_deal',{id:<?= $d['id'] ?>},'Delete deal <?= htmlspecialchars(addslashes($d['name']), ENT_QUOTES) ?>?')">Delete</button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <!-- Add / Edit deal form -->
    <div class="set-card" id="dealFormCard">
      <h3 id="dealFormTitle">Add New Deal</h3>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
        <div class="fg"><label class="fl">Deal Name *</label>
          <input class="fi" id="dealName" placeholder="e.g. Any Two Sandwich Deal"></div>
        <div class="fg"><label class="fl">Badge Text</label>
          <input class="fi" id="dealBadge" placeholder="🔥 Hot Deal" value="🔥 Deal"></div>
        <div class="fg" style="grid-column:1/-1"><label class="fl">Description (shown to customers)</label>
          <input class="fi" id="dealDesc" placeholder="e.g. Pick any 2 sandwiches for Rs 1500"></div>
        <div class="fg"><label class="fl">Deal Type</label>
          <select class="fi" id="dealType" onchange="onDealTypeChange()">
            <option value="bundle">Bundle — fixed price for X items</option>
            <option value="product">Product Discount — on specific items</option>
            <option value="category">Category Discount — on a whole category</option>
          </select></div>
        <div class="fg" id="dealMinQtyWrap"><label class="fl">Min Qty (for bundle)</label>
          <input class="fi" type="number" id="dealMinQty" min="1" value="2" placeholder="2"></div>
        <div class="fg"><label class="fl">Discount Type</label>
          <select class="fi" id="dealDiscType">
            <option value="percent">% Percentage off</option>
            <option value="fixed">Rs Fixed amount off per item</option>
            <option value="fixed_price">Rs Fixed total price (bundle)</option>
          </select></div>
        <div class="fg"><label class="fl">Discount Value *</label>
          <input class="fi" type="number" id="dealDiscValue" placeholder="e.g. 1500" min="0" step="0.01"></div>
      </div>

      <!-- Target selector -->
      <div class="fg" style="margin-top:10px">
        <label class="fl">Target Items / Categories <span style="color:var(--text3);font-size:11px">(leave blank = applies to all)</span></label>
        <div id="dealTargetWrap" style="background:var(--bg3);border:1px solid var(--border);border-radius:8px;padding:10px;max-height:200px;overflow-y:auto;display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px">
          <?php foreach ($dealMenuItems as $mi): ?>
            <label style="display:flex;align-items:center;gap:7px;font-size:12.5px;cursor:pointer;padding:5px 8px;border-radius:6px;border:1px solid var(--border);background:#fff">
              <input type="checkbox" class="deal-target-chk" value="<?= $mi['id'] ?>" data-type="item" style="accent-color:var(--primary)">
              <?= $mi['emoji'] ?> <?= htmlspecialchars($mi['name']) ?>
            </label>
          <?php endforeach; ?>
          <?php foreach ($dealCategories as $cat): ?>
            <label style="display:flex;align-items:center;gap:7px;font-size:12.5px;cursor:pointer;padding:5px 8px;border-radius:6px;border:1px solid #BDD0FF;background:var(--bluel)">
              <input type="checkbox" class="deal-target-chk" value="<?= htmlspecialchars($cat['slug']) ?>" data-type="category" style="accent-color:var(--blue)">
              <?= $cat['emoji'] ?> <?= htmlspecialchars($cat['label']) ?> <span style="font-size:10px;color:var(--text3)">(category)</span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Time window -->
      <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:10px;margin-top:10px">
        <div class="fg"><label class="fl">Start Time <span style="color:var(--text3);font-size:11px">(optional)</span></label>
          <input class="fi" type="time" id="dealTimeFrom"></div>
        <div class="fg"><label class="fl">End Time</label>
          <input class="fi" type="time" id="dealTimeTo"></div>
        <div class="fg"><label class="fl">Sort Order</label>
          <input class="fi" type="number" id="dealSort" value="0" min="0"></div>
        <div class="fg" style="justify-content:center">
          <label class="fl">&nbsp;</label>
          <div style="display:flex;flex-direction:column;gap:8px;padding-top:4px">
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;font-weight:600">
              <input type="checkbox" id="dealActive" checked style="accent-color:var(--primary);width:16px;height:16px"> Active
            </label>
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;font-weight:600">
              <input type="checkbox" id="dealStackable" style="accent-color:var(--blue);width:16px;height:16px"> Stackable with promo codes
            </label>
          </div>
        </div>
      </div>

      <input type="hidden" id="dealEditId" value="0">
      <div style="display:flex;gap:8px;margin-top:14px">
        <button type="button" class="btn-p" style="width:auto;padding:10px 24px" onclick="submitDeal()">Save Deal</button>
        <button type="button" class="btn-g" onclick="resetDealForm()">Cancel</button>
      </div>
    </div>
  </div>

</div>

<button type="submit" class="btn-p admin" style="width:auto;padding:12px 32px;font-size:14px">Save All Settings</button>

</div>

<!-- ══ LIVE PREVIEW SIDEBAR ═════════════════════════════ -->
<div class="preview-box">
  <div style="background:var(--bg3);padding:10px 14px;font-size:12px;font-weight:700;color:var(--text2);border-bottom:1px solid var(--border)">Live Preview</div>
  <div id="prevTopbar" style="background:<?= htmlspecialchars($s['topbar_bg_color']) ?>;padding:10px 16px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between">
    <div style="width:28px;height:28px;border-radius:6px;background:var(--bg3)"></div>
    <div style="display:flex;gap:12px;font-size:11px;font-weight:600">
      <span id="prevNav1" style="color:<?= htmlspecialchars($s['nav_hover_color']) ?>">Menu</span>
      <span id="prevNav2" style="color:<?= htmlspecialchars($s['nav_text_color']) ?>">Orders</span>
      <span id="prevNav3" style="color:<?= htmlspecialchars($s['nav_text_color']) ?>">Account</span>
    </div>
  </div>
  <div class="preview-hero" id="prevHero" style="background:<?= htmlspecialchars($s['primary_color']) ?>">
    <div id="prevStoreName" style="font-size:18px;font-weight:800;margin-bottom:4px;font-family:'<?= htmlspecialchars($s['font_secondary']) ?>',sans-serif"><?= htmlspecialchars($s['store_name']) ?></div>
    <div style="font-size:11px;opacity:.85;font-family:'<?= htmlspecialchars($s['font_primary']) ?>',sans-serif">Order Fresh Food, Fast Delivery</div>
  </div>
  <div class="preview-cat" id="prevCatsBar" style="background:<?= htmlspecialchars($s['cats_nav_bg_color']) ?>">
    <span class="preview-pill" id="prevPill1" style="background:<?= htmlspecialchars($s['nav_hover_color']) ?>;color:#fff">🍔 Burgers</span>
    <span class="preview-pill" id="prevPill2" style="background:var(--bg3);color:<?= htmlspecialchars($s['nav_text_color']) ?>">🍕 Pizza</span>
  </div>
  <div class="preview-card">
    <div class="preview-item">
      <div>
        <div style="font-weight:700;font-size:13px;font-family:'<?= htmlspecialchars($s['font_secondary']) ?>',sans-serif" id="prevItemName">Classic Smash Burger</div>
        <div style="font-size:11px;color:var(--text3)">Double patty, cheddar, pickles</div>
      </div>
      <div style="font-weight:800;font-size:15px" id="prevPrice" style="color:<?= htmlspecialchars($s['primary_color']) ?>">Rs 850</div>
    </div>
    <div style="margin-top:10px">
      <button id="prevBtn" style="width:100%;padding:10px;border-radius:8px;border:none;color:#fff;font-weight:700;font-size:13px;background:<?= htmlspecialchars($s['primary_color']) ?>;font-family:'<?= htmlspecialchars($s['font_primary']) ?>',sans-serif">Place Order →</button>
    </div>
    <div style="margin-top:10px;padding:8px 10px;border-radius:7px;font-size:11px;font-weight:700;text-align:center" id="prevAccent" style="background:<?= htmlspecialchars($s['accent_color']) ?>22;color:<?= htmlspecialchars($s['accent_color']) ?>">
      +17 Loyalty Points
    </div>
    <div style="margin-top:10px;padding:8px 10px;border-radius:7px;font-size:11px;font-weight:700;text-align:center;color:#fff" id="prevSecondary" style="background:<?= htmlspecialchars($s['secondary_color']) ?>">
      Admin Panel Theme
    </div>
  </div>
  <div id="prevFooter" style="background:<?= htmlspecialchars($s['footer_bg_color']) ?>;padding:14px 16px;color:#fff;font-size:11px;font-weight:600">
    Footer preview
  </div>
</div>

</div>
</form>

<script src="../js/app.js"></script>
<script>
// ── Submit a standalone POST form (for delete/banner actions) ──
async function submitStandaloneForm(action, params, confirmMsg) {
  if (confirmMsg && !(await ffConfirm(confirmMsg, { danger: /remove|delete|deactivate|reject|cancel|reset|clear/i.test(confirmMsg) }))) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.style.display = 'none';

  const actionInput = document.createElement('input');
  actionInput.name = 'action';
  actionInput.value = action;
  form.appendChild(actionInput);

  for (const [key, val] of Object.entries(params)) {
    const inp = document.createElement('input');
    inp.name = key;
    inp.value = val;
    form.appendChild(inp);
  }

  document.body.appendChild(form);
  form.submit();
}

// ── Add Holiday (standalone, avoids nested-form validation bug) ─
function submitAddHoliday() {
  const date = document.getElementById('holidayDate').value;
  if (!date) {
    ffAlert('Please choose a date for the holiday.', { title: 'Pick a date' });
    return;
  }
  const reason = document.getElementById('holidayReason').value;
  const closureType = document.getElementById('holidayClosureType').value;
  const allDay = closureType === 'all' ? '1' : '0';
  const start = document.getElementById('holStart').value;
  const end   = document.getElementById('holEnd').value;

  const params = {
    holiday_date: date,
    holiday_reason: reason,
    all_day: allDay
  };
  if (closureType === 'partial') {
    params.start_time = start;
    params.end_time = end;
  }
  submitStandaloneForm('add_holiday', params);
}

// ── Add promo code ────────────────────────────────────────
function submitAddPromo() {
  const code  = document.getElementById('promoCodeInput').value.trim();
  const type  = document.getElementById('promoTypeInput').value;
  const value = document.getElementById('promoValueInput').value.trim();
  if (!code) { ffAlert('Please enter a promo code.', { title: 'Promo code missing' }); return; }
  if (!value || parseFloat(value) <= 0) { ffAlert('Please enter a discount value greater than 0.', { title: 'Check the discount' }); return; }
  if (type === 'percent' && parseFloat(value) > 100) { ffAlert('A percentage discount cannot be more than 100%.', { title: 'Check the discount' }); return; }
  submitStandaloneForm('add_promo', { promo_code: code, promo_type: type, promo_value: value });
}

// ── Promo sub-tab switching ───────────────────────────────
function showPromoSub(sub) {
  ['promo-codes','deals'].forEach(s => {
    document.getElementById('psec-'+s).style.display = s===sub ? 'block' : 'none';
    document.getElementById('psub-'+s).classList.toggle('active', s===sub);
  });
}

// ── Deal form helpers ─────────────────────────────────────
function onDealTypeChange() {
  const type = document.getElementById('dealType').value;
  document.getElementById('dealMinQtyWrap').style.display = type === 'bundle' ? 'block' : 'none';
}

function openEditDeal(d) {
  document.getElementById('dealFormTitle').textContent = 'Edit Deal';
  document.getElementById('dealEditId').value     = d.id;
  document.getElementById('dealName').value       = d.name;
  document.getElementById('dealBadge').value      = d.badge;
  document.getElementById('dealDesc').value       = d.description || '';
  document.getElementById('dealType').value       = d.deal_type;
  document.getElementById('dealDiscType').value   = d.discount_type;
  document.getElementById('dealDiscValue').value  = d.discount_value;
  document.getElementById('dealMinQty').value     = d.min_qty;
  document.getElementById('dealTimeFrom').value   = d.time_from || '';
  document.getElementById('dealTimeTo').value     = d.time_to   || '';
  document.getElementById('dealSort').value       = d.sort_order;
  document.getElementById('dealActive').checked   = d.active == 1;
  document.getElementById('dealStackable').checked= d.stackable == 1;
  onDealTypeChange();

  // Restore target checkboxes
  const targets = d.target_ids ? (Array.isArray(d.target_ids) ? d.target_ids : JSON.parse(d.target_ids)) : [];
  document.querySelectorAll('.deal-target-chk').forEach(chk => {
    chk.checked = targets.map(String).includes(String(chk.value));
  });

  document.getElementById('dealFormCard').scrollIntoView({behavior:'smooth'});
  // Switch to deals sub-tab
  showPromoSub('deals');
}

function resetDealForm() {
  document.getElementById('dealFormTitle').textContent = 'Add New Deal';
  document.getElementById('dealEditId').value = '0';
  ['dealName','dealBadge','dealDesc','dealDiscValue','dealTimeFrom','dealTimeTo'].forEach(id => {
    const el = document.getElementById(id); if(el) el.value = id==='dealBadge' ? '🔥 Deal' : '';
  });
  document.getElementById('dealType').value     = 'bundle';
  document.getElementById('dealDiscType').value = 'percent';
  document.getElementById('dealMinQty').value   = '2';
  document.getElementById('dealSort').value     = '0';
  document.getElementById('dealActive').checked    = true;
  document.getElementById('dealStackable').checked = false;
  document.querySelectorAll('.deal-target-chk').forEach(c => c.checked = false);
  onDealTypeChange();
}

function submitDeal() {
  const name  = document.getElementById('dealName').value.trim();
  const val   = document.getElementById('dealDiscValue').value.trim();
  if (!name) { ffAlert('Give the deal a name.', { title: 'Deal name missing' }); return; }
  if (!val || parseFloat(val) < 0) { ffAlert('Enter the deal discount.', { title: 'Discount missing' }); return; }

  const targets = [];
  document.querySelectorAll('.deal-target-chk:checked').forEach(c => targets.push(c.value));

  const from = document.getElementById('dealTimeFrom').value;
  const to   = document.getElementById('dealTimeTo').value;
  if ((from && !to) || (!from && to)) { ffAlert('Set both a start and an end time, or leave both empty for all day.', { title: 'Check the times' }); return; }

  submitStandaloneForm('save_deal', {
    deal_id:              document.getElementById('dealEditId').value,
    deal_name:            name,
    deal_badge:           document.getElementById('dealBadge').value.trim(),
    deal_desc:            document.getElementById('dealDesc').value.trim(),
    deal_type:            document.getElementById('dealType').value,
    deal_discount_type:   document.getElementById('dealDiscType').value,
    deal_discount_value:  val,
    deal_min_qty:         document.getElementById('dealMinQty').value,
    deal_targets:         targets.join(','),
    deal_time_from:       from,
    deal_time_to:         to,
    deal_sort:            document.getElementById('dealSort').value,
    deal_active:          document.getElementById('dealActive').checked   ? '1' : '',
    deal_stackable:       document.getElementById('dealStackable').checked ? '1' : '',
  });
}

// Restore sub-tab on redirect
document.addEventListener('DOMContentLoaded', () => {
  const tab = new URLSearchParams(window.location.search).get('subtab');
  if (tab) showPromoSub(tab);
});

// ── Submit home page photo via standalone form ────────────
function submitHeroUpload(input) {
  if (!input.files || !input.files[0]) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.enctype = 'multipart/form-data';
  form.style.display = 'none';
  const action = document.createElement('input');
  action.name = 'action';
  action.value = 'upload_hero';
  form.appendChild(action);
  input.name = 'hero';
  form.appendChild(input);
  document.body.appendChild(form);
  form.submit();
}

// ── Submit banner upload via standalone form ──────────────
function submitBannerUpload(input, slot) {
  if (!input.files || !input.files[0]) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.enctype = 'multipart/form-data';
  form.style.display = 'none';

  const actionInput = document.createElement('input');
  actionInput.name = 'action';
  actionInput.value = 'upload_banner';
  form.appendChild(actionInput);

  const slotInput = document.createElement('input');
  slotInput.name = 'slot';
  slotInput.value = slot;
  form.appendChild(slotInput);

  // Clone the file input's files into the new form
  const fileInput = document.createElement('input');
  fileInput.type = 'file';
  fileInput.name = 'banner';
  // DataTransfer to copy FileList
  const dt = new DataTransfer();
  dt.items.add(input.files[0]);
  fileInput.files = dt.files;
  form.appendChild(fileInput);

  document.body.appendChild(form);
  form.submit();
}

// ── Submit logo upload via standalone form ────────────────
function submitLogoUpload(input) {
  if (!input.files || !input.files[0]) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.enctype = 'multipart/form-data';
  form.style.display = 'none';

  const actionInput = document.createElement('input');
  actionInput.name = 'action';
  actionInput.value = 'upload_logo';
  form.appendChild(actionInput);

  const fileInput = document.createElement('input');
  fileInput.type = 'file';
  fileInput.name = 'logo';
  const dt = new DataTransfer();
  dt.items.add(input.files[0]);
  fileInput.files = dt.files;
  form.appendChild(fileInput);

  document.body.appendChild(form);
  form.submit();
}

// ── Tab switching ─────────────────────────────────────────
function showSTab(name) {
  document.querySelectorAll('.settings-section').forEach(s => s.classList.remove('active'));
  document.querySelectorAll('.settings-tab').forEach(t => t.classList.remove('active'));
  document.getElementById('ss-' + name).classList.add('active');
  document.getElementById('st-' + name).classList.add('active');
  document.getElementById('activeTabInput').value = name;
  localStorage.setItem('settingsActiveTab', name); // remember across reload
}

// Restore last active tab after page reload (e.g. after saving or adding promo)
document.addEventListener('DOMContentLoaded', () => {
  const phpTab  = '<?= $activeTab ?>';
  const lastTab = phpTab !== 'general' ? phpTab : (localStorage.getItem('settingsActiveTab') || 'general');
  showSTab(lastTab);
});

// ── Sync color picker <-> text input ──────────────────────
function syncColor(which) {
  const text  = document.getElementById(which + 'ColorText').value;
  const swatch = document.getElementById(which + 'Color');
  if (/^#[0-9A-Fa-f]{6}$/.test(text)) {
    swatch.value = text;
    updatePreview();
  }
}

// ── Live preview update ───────────────────────────────────
function updatePreview() {
  const primary   = document.getElementById('primaryColor').value;
  const secondary = document.getElementById('secondaryColor').value;
  const accent    = document.getElementById('accentColor').value;
  const fontP     = document.getElementById('fontPrimary').value;
  const fontS     = document.getElementById('fontSecondary').value;
  const storeName = document.getElementById('storeName').value;
  const topbar    = document.getElementById('topbarColor').value;
  const catsNav   = document.getElementById('catsNavColor').value;
  const footerBg  = document.getElementById('footerColor').value;
  const navText   = document.getElementById('navTextColor').value;
  const navHover  = document.getElementById('navHoverColor').value;

  document.getElementById('primaryColorText').value   = primary;
  document.getElementById('secondaryColorText').value = secondary;
  document.getElementById('accentColorText').value    = accent;
  document.getElementById('topbarColorText').value    = topbar;
  document.getElementById('catsNavColorText').value   = catsNav;
  document.getElementById('footerColorText').value    = footerBg;
  document.getElementById('navTextColorText').value   = navText;
  document.getElementById('navHoverColorText').value  = navHover;

  document.getElementById('prevHero').style.background = primary;
  document.getElementById('prevPill1').style.background = navHover;
  document.getElementById('prevPill2').style.color = navText;
  document.getElementById('prevBtn').style.background = primary;
  document.getElementById('prevPrice').style.color = primary;
  document.getElementById('prevSecondary').style.background = secondary;
  document.getElementById('prevAccent').style.background = accent + '22';
  document.getElementById('prevAccent').style.color = accent;
  document.getElementById('prevStoreName').textContent = storeName || 'FoodFlow';
  document.getElementById('prevStoreName').style.fontFamily = "'" + fontS + "',sans-serif";
  document.getElementById('prevItemName').style.fontFamily = "'" + fontS + "',sans-serif";
  document.getElementById('prevBtn').style.fontFamily = "'" + fontP + "',sans-serif";
  document.getElementById('prevTopbar').style.background = topbar;
  document.getElementById('prevCatsBar').style.background = catsNav;
  document.getElementById('prevFooter').style.background = footerBg;
  document.getElementById('prevNav1').style.color = navHover;
  document.getElementById('prevNav2').style.color = navText;
  document.getElementById('prevNav3').style.color = navText;

  // Load font dynamically for preview
  loadFont(fontP); loadFont(fontS);
}

const loadedFonts = new Set();
function loadFont(name) {
  if (loadedFonts.has(name)) return;
  loadedFonts.add(name);
  const link = document.createElement('link');
  link.rel = 'stylesheet';
  link.href = 'https://fonts.googleapis.com/css2?family=' + name.replace(/ /g,'+') + ':wght@400;700;800&display=swap';
  document.head.appendChild(link);
}
loadFont(document.getElementById('fontPrimary').value);
loadFont(document.getElementById('fontSecondary').value);

// ── Weekly off days ────────────────────────────────────────
function syncDays() {
  const active = Array.from(document.querySelectorAll('.day-pill.active')).map(d => d.dataset.day);
  document.getElementById('shopDaysClosed').value = active.join(',');
}
syncDays();

// ── Holiday closure type toggle ───────────────────────────
function toggleHolidayTime(type) {
  const isPartial = type === 'partial';
  document.getElementById('holStartWrap').style.display = isPartial ? 'block' : 'none';
  document.getElementById('holEndWrap').style.display   = isPartial ? 'block' : 'none';
  document.getElementById('holStart').disabled = !isPartial;
  document.getElementById('holEnd').disabled   = !isPartial;
  document.getElementById('allDayInput').value = isPartial ? '0' : '1';
  if (!isPartial) document.getElementById('allDayInput').name = 'all_day';
  else document.getElementById('allDayInput').removeAttribute('name');
}
// initial state
document.getElementById('holStartWrap').style.display = 'none';
document.getElementById('holEndWrap').style.display = 'none';
</script>
  </div>
</div>
</body>
</html>
