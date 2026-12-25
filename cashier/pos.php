<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/branches_helper.php';
if (empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }

$cashierName = $_SESSION['cashier_name'];
// Tables and waiters for Dine-in orders (tables.js keeps both lists current when online)
try {
    $tillBranch  = (int)($_SESSION['cashier_branch'] ?? 0);   // this till's branch: only its own tables and waiters
    $dineTables  = db()->query('SELECT id, name FROM dine_tables WHERE active = 1' . atBranchSql($tillBranch) . ' ORDER BY sort_order, id')->fetchAll();
    $dineWaiters = db()->query("SELECT id, name FROM salesmen WHERE active = 1 AND staff_type = 'waiter'" . atBranchSql($tillBranch) . ' ORDER BY name')->fetchAll();
} catch (Exception $e) { $dineTables = []; $dineWaiters = []; }
// Salesmen who take Car orders at this branch (those with no branch work everywhere); cash.js refreshes the list
$salesmenBranch = (int)($_SESSION['cashier_branch'] ?? 0);
try {
    $sms = db()->prepare("SELECT id, name FROM salesmen WHERE active = 1 AND staff_type = 'salesman' AND (branch_id IS NULL OR branch_id = ? OR ? = 0) ORDER BY name");
    $sms->execute([$salesmenBranch, $salesmenBranch]);
    $salesmen = $sms->fetchAll();
} catch (Exception $e) { $salesmen = []; }
$cashierId   = $_SESSION['cashier_id'];
$store       = settings();
$shopStatus  = shopStatus();

// Load menu data
$miCols     = db()->query('SHOW COLUMNS FROM menu_items')->fetchAll(PDO::FETCH_COLUMN);
$hasDeleted = in_array('deleted_at', $miCols);
$delClause  = $hasDeleted ? 'AND deleted_at IS NULL' : '';

$items = db()->query("SELECT * FROM menu_items WHERE available=1 $delClause ORDER BY category,name")->fetchAll();
$variants = [];
foreach ($items as $item) {
    $gs = db()->prepare('SELECT * FROM variant_groups WHERE menu_item_id=? ORDER BY sort_order');
    $gs->execute([$item['id']]);
    $groups = $gs->fetchAll();
    foreach ($groups as &$g) {
        $os = db()->prepare('SELECT * FROM variant_options WHERE group_id=? ORDER BY id');
        $os->execute([$g['id']]);
        $g['options'] = $os->fetchAll();
    }
    $variants[$item['id']] = $groups;
}
unset($g);

// Categories
try {
    $catRows = db()->query('SELECT * FROM menu_categories WHERE sort_order IS NOT NULL ORDER BY sort_order,id')->fetchAll();
    $categories = array_merge(['all'], array_column($catRows, 'slug'));
    $catEmoji   = array_combine(array_column($catRows, 'slug'), array_column($catRows, 'emoji'));
    $catLabels  = array_combine(array_column($catRows, 'slug'), array_column($catRows, 'label'));
    $catEmoji['all']  = '🍽'; $catLabels['all'] = 'All';
} catch (Exception $e) {
    $categories = ['all']; $catEmoji = ['all'=>'🍽']; $catLabels = ['all'=>'All'];
}

$taxEnabled = isTaxEnabled();
$taxInfo    = getTaxRate('cod');
$tipEnabled = isTipEnabled();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>POS — <?= htmlspecialchars($store['store_name']) ?></title>
<link rel="stylesheet" href="../css/style.css">
<?= settingsCSS() ?>
<style>
*{box-sizing:border-box}
body{margin:0;font-family:'DM Sans',sans-serif;background:var(--bg3);height:100vh;overflow:hidden}

/* ── Offline Banner ─────────────────────────────────────── */
#ff-offline-banner{display:none;align-items:center;justify-content:center;gap:10px;
  padding:9px 20px;font-size:13px;font-weight:500;position:sticky;top:0;z-index:9999;
  border-bottom:1px solid rgba(0,0,0,.1);transition:background .3s}
.ff-banner--offline{background:#FEF3C7;color:#92400E;border-color:#FCD34D}
.ff-banner--syncing{background:#EFF6FF;color:#1E40AF;border-color:#93C5FD}
.ff-banner--ok{background:#F0FDF4;color:#166534;border-color:#86EFAC}
#ff-offline-banner span{background:rgba(0,0,0,.1);padding:2px 8px;border-radius:20px;font-size:11px}
.pos-wrap{display:grid;grid-template-columns:1fr 380px;height:100vh}

/* ── Left: Product Grid ── */
.pos-left{display:flex;flex-direction:column;overflow:hidden}
.pos-navbar{background:var(--bg2);border-bottom:1px solid var(--border);padding:0 16px;height:52px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0}
.pos-cats{display:flex;gap:6px;padding:10px 14px;background:var(--bg2);border-bottom:1px solid var(--border);overflow-x:auto;flex-shrink:0;scrollbar-width:none}
.pos-cats::-webkit-scrollbar{display:none}
.pos-cat{padding:6px 14px;border-radius:20px;font-size:12.5px;font-weight:600;cursor:pointer;border:1.5px solid var(--border);background:#fff;color:var(--text2);white-space:nowrap;transition:.2s}
.pos-cat.active{background:var(--primary);border-color:var(--primary);color:#fff}
.pos-search{padding:8px 14px;flex-shrink:0}
.pos-search input{width:100%;padding:8px 12px;border:1.5px solid var(--border);border-radius:8px;font-size:13px;outline:none}
.pos-grid{flex:1;overflow-y:auto;padding:12px 14px;display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;align-content:start}
.pos-item{background:#fff;border:1.5px solid var(--border);border-radius:10px;cursor:pointer;overflow:hidden;transition:.15s}
.pos-item:hover{border-color:var(--primary);box-shadow:0 2px 8px rgba(232,69,10,.15)}
.pos-item-img{height:90px;background:var(--bg3);display:flex;align-items:center;justify-content:center;font-size:36px;position:relative}
.pos-item-img img{width:100%;height:100%;object-fit:cover}
.pos-item-body{padding:8px 10px}
.pos-item-name{font-size:12.5px;font-weight:600;margin-bottom:3px;line-height:1.3}
.pos-item-price{font-size:13px;font-weight:700;color:var(--primary)}

/* ── Right: Cart Sidebar ── */
.pos-right{background:#fff;border-left:1px solid var(--border);display:flex;flex-direction:column;overflow:hidden}
.pos-right-head{padding:12px 16px;border-bottom:1px solid var(--border);flex-shrink:0}
.pos-right-head h3{font-size:15px;font-weight:700;margin-bottom:8px}

/* Source selector */
.source-pills{display:flex;gap:6px;flex-wrap:wrap}
.src-pill{padding:5px 11px;border-radius:20px;font-size:11.5px;font-weight:600;cursor:pointer;border:1.5px solid var(--border);background:var(--bg3);color:var(--text2);transition:.2s}
.src-pill.active{background:var(--blue);border-color:var(--blue);color:#fff}

/* Cart items */
.pos-cart-items{flex:1;overflow-y:auto;padding:10px 14px}
.pos-ci{display:flex;align-items:center;gap:8px;padding:7px 0;border-bottom:1px solid var(--border);font-size:12.5px}
.pos-ci-em{font-size:20px;flex-shrink:0}
.pos-ci-name{flex:1;font-weight:600;min-width:0}
.pos-ci-var{font-size:11px;color:var(--text3);margin-top:1px}
.pos-ci-ctrl{display:flex;align-items:center;gap:4px}
.pos-qb{width:22px;height:22px;border-radius:5px;background:var(--bg3);border:1px solid var(--border);display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:13px;font-weight:700;color:var(--text2)}
.pos-qb:hover{background:var(--pl);border-color:var(--primary);color:var(--primary)}
.pos-qv{font-size:12px;font-weight:600;min-width:16px;text-align:center}
.pos-ci-price{font-size:12.5px;font-weight:700;color:var(--primary);white-space:nowrap}
.pos-ci-del{background:transparent;border:none;color:var(--text3);cursor:pointer;font-size:12px;padding:0 3px}
.pos-ci-del:hover{color:var(--primary)}

/* Customer & totals */
.pos-bottom{flex-shrink:0;border-top:1px solid var(--border);padding:12px 14px}
.pos-cust{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px}
.pos-label{font-size:11px;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:.04em;margin-bottom:3px}
.pos-input{width:100%;padding:7px 10px;border:1.5px solid var(--border);border-radius:7px;font-size:13px;outline:none;background:var(--bg3)}
.pos-input:focus{border-color:var(--primary);background:#fff}
.pos-pay{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-bottom:10px}
.pos-pay-btn{padding:8px 6px;border:1.5px solid var(--border);border-radius:7px;background:var(--bg3);font-size:11.5px;font-weight:600;cursor:pointer;text-align:center;color:var(--text2);transition:.2s}
.pos-pay-btn.active{background:var(--primary);border-color:var(--primary);color:#fff}
.pos-totals{font-size:12.5px;margin-bottom:10px}
.pos-trow{display:flex;justify-content:space-between;padding:2px 0;color:var(--text2)}
.pos-trow.tot{font-size:15px;font-weight:800;color:var(--text);border-top:1px solid var(--border);padding-top:6px;margin-top:4px}
.pos-place{width:100%;padding:13px;background:var(--primary);color:#fff;border:none;border-radius:9px;font-size:15px;font-weight:700;cursor:pointer;transition:.2s}
.pos-place:hover{background:var(--pd)}
.pos-place:disabled{opacity:.5;cursor:not-allowed}
.pos-empty{text-align:center;padding:30px;color:var(--text3);font-size:13px}

/* Variant modal */
.vmod-ov{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:400;display:none;align-items:flex-end;justify-content:center}
.vmod-ov.open{display:flex}
.vmod{background:#fff;border-radius:18px 18px 0 0;width:100%;max-width:480px;max-height:88vh;overflow-y:auto;padding:0 0 20px}
.vmod-head{display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid var(--border)}
.vgrp{margin:12px 18px}
.vgrp-title{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--text2);margin-bottom:8px}
.vopt{display:flex;align-items:center;justify-content:space-between;padding:9px 12px;border:1.5px solid var(--border);border-radius:8px;margin-bottom:6px;cursor:pointer;transition:.2s}
.vopt.selected{border-color:var(--primary);background:var(--pl)}
.vopt input{margin-right:8px;accent-color:var(--primary)}
.vmod-footer{padding:14px 18px 0;border-top:1px solid var(--border)}

/* Success modal */
.success-mod{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:500;display:none;align-items:center;justify-content:center}
.success-mod.open{display:flex}
.success-box{background:#fff;border-radius:16px;padding:28px;max-width:360px;width:90%;text-align:center}

.toast{position:fixed;bottom:90px;right:20px;background:var(--text);color:#fff;padding:11px 18px;border-radius:8px;font-size:13px;font-weight:500;z-index:999;opacity:0;transform:translateY(10px);transition:.3s;pointer-events:none;max-width:280px}
.toast.show{opacity:1;transform:translateY(0)}
</style>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=IBM+Plex+Mono:wght@400;500;700&family=Karla:wght@400;500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/staff.css?v=<?= filemtime(__DIR__ . '/../css/staff.css') ?>">
<script src="../js/ff-dialog.js?v=<?= filemtime(__DIR__ . '/../js/ff-dialog.js') ?>" defer></script>
<link rel="stylesheet" href="../css/pos.css?v=<?= filemtime(__DIR__ . '/../css/pos.css') ?>">
<link rel="stylesheet" href="cash.css?v=<?= filemtime(__DIR__ . '/cash.css') ?>">
<link rel="stylesheet" href="../css/floor.css?v=<?= filemtime(__DIR__ . '/../css/floor.css') ?>">
<?= shopThemeCSS() ?>
</head>
<body>
<div class="toast" id="toast"></div>

<!-- Variant Modal -->
<div class="vmod-ov" id="vmodOv">
  <div class="vmod">
    <div class="vmod-head">
      <div>
        <div style="font-size:17px;font-weight:700" id="vmodName"></div>
        <div style="font-size:12px;color:var(--text3);margin-top:2px" id="vmodDesc"></div>
      </div>
      <button onclick="closeVariantModal()" style="background:var(--bg3);border:none;border-radius:7px;width:30px;height:30px;font-size:15px;cursor:pointer">✕</button>
    </div>
    <div id="vmodGroups"></div>
    <div class="vmod-footer">
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px">
        <div class="pos-qb" onclick="changeVQty(-1)" style="width:30px;height:30px;font-size:16px">−</div>
        <div id="vQtyDisp" style="font-size:16px;font-weight:700;min-width:24px;text-align:center">1</div>
        <div class="pos-qb" onclick="changeVQty(1)" style="width:30px;height:30px;font-size:16px">+</div>
      </div>
      <button class="pos-place" onclick="confirmVariant()">
        Add to Order — <span id="vmodTotal">Rs 0</span>
      </button>
    </div>
  </div>
</div>

<!-- Success / Print Modal -->
<div class="success-mod" id="successMod">
  <div class="success-box">
    <div style="font-size:40px;margin-bottom:8px">✅</div>
    <h3 style="font-size:18px;font-weight:700;margin-bottom:4px">Order Placed!</h3>
    <div style="font-size:13px;color:var(--text3);margin-bottom:8px">Order <b id="sOid"></b> placed & accepted.</div>
    <div id="sOfflineNote" style="display:none;font-size:11.5px;background:#FEF3C7;color:#92400E;padding:7px 12px;border-radius:6px;margin-bottom:12px">
      ⚡ Saved offline — will sync to server automatically when internet returns.
    </div>
    <div style="display:flex;gap:10px;margin-bottom:12px">
      <a id="btnKitchen" href="#" target="_blank" class="pos-place" style="flex:1;text-decoration:none;font-size:14px;padding:11px">🍳 Kitchen</a>
      <a id="btnReceipt" href="#" target="_blank" class="pos-place" style="flex:1;background:var(--blue);text-decoration:none;font-size:14px;padding:11px">🖨 Receipt</a>
    </div>
    <button onclick="closeSuccess()" style="width:100%;padding:10px;background:var(--bg3);border:1px solid var(--border);border-radius:8px;font-size:13px;font-weight:600;cursor:pointer">New Order</button>
  </div>
</div>


<!-- Offline Banner -->
<div id="ff-offline-banner"></div>

<div class="pos-wrap">

  <!-- ── LEFT: Product Grid ────────────────────────── -->
  <div class="pos-left">
    <div class="pos-navbar">
      <div style="display:flex;align-items:center;gap:12px;min-width:0">
        <?php if (!empty($store['store_logo'])): ?><div class="plate"><img src="../<?= htmlspecialchars($store['store_logo']) ?>" alt=""></div><?php endif; ?>
        <div>
          <div class="pos-title">Cashier</div>
          <?php
          $cashierBranchId = $_SESSION['cashier_branch'] ?? null;
          $cashierBranch   = $cashierBranchId ? getBranch((int)$cashierBranchId) : null;
          if ($cashierBranch): ?>
            <div class="pos-sub"><?= htmlspecialchars($cashierBranch['name']) ?></div>
          <?php endif; ?>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:10px">
        <span class="pos-who"><?= htmlspecialchars($cashierName) ?></span>
        <button type="button" class="pos-cash-btn" id="clockBtn">Clock in</button>
        <button type="button" class="pos-cash-btn" id="tablesBtn">Tables</button>
        <button type="button" class="pos-cash-btn" id="cashBtn">Cash</button>
        <a href="../admin/orders.php" class="pos-link">Orders</a>
        <a href="logout.php" class="pos-link">Sign out</a>
      </div>
    </div>

    <!-- Categories -->
    <div class="pos-cats" id="posCats">
      <?php foreach ($categories as $c): ?>
        <div class="pos-cat <?= $c==='all'?'active':'' ?>" data-cat="<?= $c ?>" onclick="filterCat('<?= $c ?>')">
          <?= $catLabels[$c]??ucfirst($c) ?>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Search -->
    <div class="pos-search">
      <input id="posSearch" placeholder="Search items..." oninput="searchItems(this.value)">
    </div>

    <!-- Items grid -->
    <div class="pos-grid" id="posGrid">
      <?php foreach ($items as $item):
        $effectivePrice = !empty($item['sale_price']) && $item['sale_price'] < $item['price']
            ? $item['sale_price'] : $item['price'];
        $category = $item['category'];
      ?>
        <div class="pos-item" data-cat="<?= $item['category'] ?>" data-name="<?= strtolower(htmlspecialchars($item['name'])) ?>"
             onclick='selectItem(<?= json_encode([
               "id"=>$item["id"],"name"=>$item["name"],"emoji"=>$item["emoji"],
               "price"=>$effectivePrice,"regular_price"=>$item["price"],
               "category"=>$category,
               "desc"=>$item["description"],
               "groups"=>$variants[$item["id"]]??[]
             ], JSON_HEX_APOS|JSON_HEX_QUOT) ?>)'>
          <div class="pos-item-img">
            <?php if (!empty($item['image'])): ?>
              <img src="../<?= htmlspecialchars($item['image']) ?>" alt="">
            <?php else: ?>
              <?= $item['emoji'] ?>
            <?php endif; ?>
          </div>
          <div class="pos-item-body">
            <div class="pos-item-name"><?= htmlspecialchars($item['name']) ?></div>
            <?php if (!empty($item['sale_price']) && $item['sale_price'] < $item['price']): ?>
              <div class="pos-item-price">
                <span style="text-decoration:line-through;color:var(--text3);font-weight:400;font-size:11px">Rs <?= number_format($item['price']) ?></span>
                Rs <?= number_format($item['sale_price']) ?>
              </div>
            <?php else: ?>
              <div class="pos-item-price">Rs <?= number_format($item['price']) ?></div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- ── RIGHT: Cart Sidebar ───────────────────────── -->
  <div class="pos-right">
    <div class="pos-rail" aria-hidden="true"></div>
    <div class="pos-ticket" id="posTicket">
    <div class="pos-stamp" aria-hidden="true">SENT</div>
    <div class="pos-right-head">
      <h3>New Order</h3>
      <div class="source-pills">
        <div class="src-pill active" data-src="walk_in" onclick="setSource(this)">Walk-in</div>
        <div class="src-pill" data-src="dine_in" onclick="setSource(this)">Dine-in</div>
        <div class="src-pill" data-src="car" onclick="setSource(this)">Car</div>
        <div class="src-pill" data-src="whatsapp" onclick="setSource(this)">WhatsApp</div>
        <div class="src-pill" data-src="foodpanda" onclick="setSource(this)">Foodpanda</div>
      </div>
    </div>

    <div class="pos-cart-items" id="posCartItems">
      <div class="pos-empty">No items yet.<br>Tap a product to add.</div>
    </div>

    <div class="pos-bottom">
      <!-- Customer details -->
      <div class="pos-cust">
        <div>
          <div class="pos-label">Customer Name *</div>
          <input class="pos-input" id="custName" placeholder="e.g. Ahmed" autocomplete="off">
        </div>
        <div>
          <div class="pos-label" id="custPhoneLabel">Phone (optional)</div>
          <input class="pos-input" id="custPhone" placeholder="+92..." type="tel" autocomplete="off">
        </div>
      </div>

      <!-- Car order: who took it and the car number -->
      <!-- Dine-in: which table, and which waiter took it (tables.js fills both) -->
      <div id="dineFields" hidden>
        <div>
          <label class="pos-label" for="dineTable">Table *</label>
          <select class="pos-input" id="dineTable">
            <option value="">Pick table</option>
            <?php foreach ($dineTables as $dt): ?><option value="<?= (int)$dt['id'] ?>"><?= htmlspecialchars($dt['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="pos-label" for="dineWaiter">Taken by</label>
          <select class="pos-input" id="dineWaiter">
            <option value="">No waiter</option>
            <?php foreach ($dineWaiters as $dw): ?><option value="<?= (int)$dw['id'] ?>"><?= htmlspecialchars($dw['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>

      <div id="carFields" hidden>
        <div>
          <label class="pos-label" for="carSalesman">Taken by *</label>
          <select class="pos-input" id="carSalesman">
            <option value="">Pick salesman</option>
            <?php foreach ($salesmen as $sm): ?><option value="<?= (int)$sm['id'] ?>"><?= htmlspecialchars($sm['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="pos-label" for="carNumber">Car number *</label>
          <input class="pos-input" id="carNumber" placeholder="e.g. LEA-123" maxlength="20" autocomplete="off" style="text-transform:uppercase">
        </div>
      </div>

      <!-- Delivery address — shown only for WhatsApp / FoodPanda -->
      <div id="custAddressWrap" style="display:none;margin-bottom:10px">
        <div class="pos-label">Delivery Address *</div>
        <input class="pos-input" id="custAddress" placeholder="e.g. House 5, Street 3, DHA Phase 5" autocomplete="off">
      </div>

      <!-- Payment method and cash received, side by side -->
      <div class="pos-paybox">
        <div>
          <div class="pos-label" style="margin-bottom:4px">Payment</div>
          <div class="pos-pay">
            <div class="pos-pay-btn active" data-pm="cod" onclick="setPayment(this)">Cash</div>
            <div class="pos-pay-btn" data-pm="bank_transfer" onclick="setPayment(this)">Bank</div>
            <div class="pos-pay-btn" data-pm="stripe" onclick="setPayment(this)">Card</div>
          </div>
        </div>
        <!-- Cash received (for COD) -->
        <div id="cashReceivedWrap">
          <label class="pos-label" for="cashReceived" style="display:block;margin-bottom:4px">Cash received</label>
          <input class="pos-input" type="number" id="cashReceived" placeholder="Amount" inputmode="numeric" oninput="calcChange()">
        </div>
      </div>
      <div id="changeDisplay" style="font-size:12.5px;color:var(--green);font-weight:600;margin:-2px 0 6px"></div>

      <!-- Totals -->
      <div class="pos-totals">
        <div class="pos-trow"><span>Subtotal</span><span id="posSubtotal">Rs 0</span></div>
        <div class="pos-trow" id="posDealRow" style="display:none;color:var(--primary)"><span id="posDealLabel">🔥 Deal</span><span id="posDealAmt"></span></div>
        <?php if ($taxEnabled): ?>
        <div class="pos-trow" id="posTaxRow" style="display:none"><span id="posTaxLabel">Tax</span><span id="posTaxAmt">Rs 0</span></div>
        <?php endif; ?>
        <div class="pos-trow tot"><span>TOTAL</span><span id="posTotal">Rs 0</span></div>
      </div>

      <button class="pos-place" id="posPlaceBtn" onclick="posPlaceOrder()" disabled>
        Send to kitchen
      </button>
    </div>
    </div>
  </div>
</div>

<script src="../js/app.js"></script>
<script src="../js/logo-plate.js?v=<?= filemtime(__DIR__ . '/../js/logo-plate.js') ?>" defer></script>
<?php require __DIR__ . '/cash_panel.php'; ?>
<?php require __DIR__ . '/tables_panel.php'; ?>
<?php require_once __DIR__ . '/../config/hr_helper.php'; $showClockSetup = canSetupClock($_SESSION) !== null; require __DIR__ . '/clock_panel.php'; ?>
<script src="offline.js?v=<?= filemtime(__DIR__ . '/offline.js') ?>"></script>
<script src="cash.js?v=<?= filemtime(__DIR__ . '/cash.js') ?>"></script>
<script src="../js/ff-floor.js?v=<?= filemtime(__DIR__ . '/../js/ff-floor.js') ?>"></script>
<script src="tables.js?v=<?= filemtime(__DIR__ . '/tables.js') ?>"></script>
<script src="clock.js?v=<?= filemtime(__DIR__ . '/clock.js') ?>"></script>
<script>
// ── State ─────────────────────────────────────────────────
let posCart = [];
let posSource = 'walk_in';
let posPayment = 'cod';
let vItem = null, vQty = 1;
let posDealDiscount = 0;
let posDealLabels = [];

// Tax constants
const POS_TAX_ENABLED  = <?= $taxEnabled ? 'true' : 'false' ?>;
const POS_TAX_RATES    = {
  cod: <?= json_encode((float)getTaxRate('cod')['rate']) ?>,
  bank_transfer: <?= json_encode((float)getTaxRate('bank_transfer')['rate']) ?>,
  jazzcash: <?= json_encode((float)getTaxRate('jazzcash')['rate']) ?>,
  stripe: <?= json_encode((float)getTaxRate('stripe')['rate']) ?>,
};
const POS_TAX_NAME     = <?= json_encode(getTaxRate('cod')['name']) ?>;

// ── Fetch active deals for current cart ──────────────────
function fetchPosDeals() {
  if (!posCart.length) {
    posDealDiscount = 0; posDealLabels = [];
    updateTotals(); return;
  }
  fetch('../customer/get_deals.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body: 'payload=' + encodeURIComponent(JSON.stringify({cart: posCart}))
  })
  .then(r => r.json())
  .then(data => {
    posDealDiscount = data.total_saving || 0;
    posDealLabels   = (data.discounts || []).map(d => d.label);
    updateTotals();
  })
  .catch(() => { posDealDiscount = 0; updateTotals(); });
}

function toast(msg) {
  const t = document.getElementById('toast');
  t.innerHTML = msg; t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 2500);
}

// ── Source + Payment ──────────────────────────────────────
function setSource(el) {
  document.querySelectorAll('.src-pill').forEach(p=>p.classList.remove('active'));
  el.classList.add('active');
  posSource = el.dataset.src;

  const needsAddress = posSource === 'whatsapp' || posSource === 'foodpanda';
  const addrWrap = document.getElementById('custAddressWrap');
  const phoneLbl = document.getElementById('custPhoneLabel');

  if (addrWrap) addrWrap.style.display = needsAddress ? 'block' : 'none';
  document.getElementById('carFields').hidden = posSource !== 'car';
  document.getElementById('dineFields').hidden = posSource !== 'dine_in';
  // A table pays when its bill is closed (Tables panel), not per order
  document.querySelector('.pos-paybox').style.display = posSource === 'dine_in' ? 'none' : '';
  document.getElementById('changeDisplay').style.display = posSource === 'dine_in' ? 'none' : '';
  // Car orders don't need the customer's name or phone; hiding them leaves room for the items
  document.querySelector('.pos-cust').style.display = (posSource === 'car' || posSource === 'dine_in') ? 'none' : '';
  document.querySelector('.pos-cust .pos-label').textContent = posSource === 'car' ? 'Customer Name (optional)' : 'Customer Name *';
  if (phoneLbl) phoneLbl.textContent = needsAddress ? 'Phone *' : 'Phone (optional)';

  if (!needsAddress) {
    // Clear address when switching back to walk-in
    const addrInput = document.getElementById('custAddress');
    if (addrInput) addrInput.value = '';
  }
}

function setPayment(el) {
  document.querySelectorAll('.pos-pay-btn').forEach(p=>p.classList.remove('active'));
  el.classList.add('active');
  posPayment = el.dataset.pm;
  document.getElementById('cashReceivedWrap').style.display = posPayment==='cod' ? 'block' : 'none';
  updateTotals();
}

// ── Category + Search ─────────────────────────────────────
function filterCat(cat) {
  document.querySelectorAll('.pos-cat').forEach(c=>c.classList.toggle('active', c.dataset.cat===cat));
  document.querySelectorAll('.pos-item').forEach(item=>{
    item.style.display = (cat==='all' || item.dataset.cat===cat) ? '' : 'none';
  });
  document.getElementById('posSearch').value = '';
}

function searchItems(q) {
  q = q.toLowerCase();
  document.querySelectorAll('.pos-item').forEach(item=>{
    item.style.display = item.dataset.name.includes(q) ? '' : 'none';
  });
  document.querySelectorAll('.pos-cat').forEach(c=>c.classList.remove('active'));
}

// ── Select item → variant modal or direct add ─────────────
function selectItem(item) {
  if (item.groups && item.groups.length > 0) {
    openVariantModal(item);
  } else {
    addPosItem(item.id, item.name, item.emoji, item.price, [], 1, item.category||'');
  }
}

// ── Variant modal ─────────────────────────────────────────
function openVariantModal(item) {
  vItem = item; vQty = 1;
  document.getElementById('vmodName').textContent = item.name;
  document.getElementById('vmodDesc').textContent = item.desc || '';
  document.getElementById('vQtyDisp').textContent = 1;

  const grpsDiv = document.getElementById('vmodGroups');
  grpsDiv.innerHTML = '';

  item.groups.forEach(g => {
    const div = document.createElement('div');
    div.className = 'vgrp';
    div.innerHTML = `<div class="vgrp-title">${g.name}${g.required=='1'?' <span style="color:var(--primary);font-size:10px">Required</span>':' <span style="font-size:10px;color:var(--text3)">Optional</span>'}</div>`;
    const inputType = g.type === 'radio' ? 'radio' : 'checkbox';
    g.options.forEach(opt => {
      const wrap = document.createElement('div');
      wrap.className = 'vopt' + (opt.is_default=='1'?' selected':'');
      wrap.innerHTML = `<label style="display:flex;align-items:center;gap:8px;cursor:pointer;flex:1">
        <input type="${inputType}" name="vg_${g.id}" value="${opt.id}" data-price="${opt.price_add}" data-name="${opt.name}" ${opt.is_default=='1'?'checked':''}  onchange="recalcVmod()">
        <span style="font-size:13px">${opt.name}</span></label>
        <span style="font-size:12px;color:var(--primary);font-weight:600">${parseFloat(opt.price_add)>0?'+Rs '+opt.price_add:''}</span>`;
      wrap.addEventListener('click', e=>{
        if(e.target.tagName!=='INPUT'){
          const inp=wrap.querySelector('input');
          if(inputType==='radio') document.querySelectorAll(`input[name="vg_${g.id}"]`).forEach(r=>r.checked=false);
          inp.checked = inputType==='radio' ? true : !inp.checked;
          recalcVmod();
        }
        wrap.classList.toggle('selected', wrap.querySelector('input').checked);
      });
      div.appendChild(wrap);
    });
    grpsDiv.appendChild(div);
  });
  recalcVmod();
  document.getElementById('vmodOv').classList.add('open');
}

function recalcVmod() {
  if(!vItem) return;
  let extra=0;
  document.querySelectorAll('#vmodGroups input:checked').forEach(i=>extra+=parseFloat(i.dataset.price)||0);
  document.getElementById('vmodTotal').textContent = 'Rs '+((parseFloat(vItem.price)+extra)*vQty).toLocaleString();
  document.querySelectorAll('#vmodGroups .vopt').forEach(w=>{
    w.classList.toggle('selected', w.querySelector('input').checked);
  });
}

function changeVQty(d) {
  vQty = Math.max(1, vQty+d);
  document.getElementById('vQtyDisp').textContent = vQty;
  recalcVmod();
}

function closeVariantModal() {
  document.getElementById('vmodOv').classList.remove('open');
  vItem=null;
}

document.getElementById('vmodOv').addEventListener('click', e=>{ if(e.target===e.currentTarget) closeVariantModal(); });

function confirmVariant() {
  if(!vItem) return;
  let extra=0;
  const sel=[];
  document.querySelectorAll('#vmodGroups input:checked').forEach(i=>{
    extra+=parseFloat(i.dataset.price)||0;
    sel.push({name:i.dataset.name, price_add:parseFloat(i.dataset.price)||0});
  });
  addPosItem(vItem.id, vItem.name, vItem.emoji, parseFloat(vItem.price)+extra, sel, vQty, vItem.category||'');
  closeVariantModal();
}

// ── Cart ──────────────────────────────────────────────────
function addPosItem(id, name, emoji, unitPrice, variants, qty=1, category='') {
  const key = id+'_'+JSON.stringify(variants);
  const ex = posCart.find(c=>c.key===key);
  if(ex) ex.qty+=qty;
  else posCart.push({key,id,name,emoji,price:unitPrice,variants,qty,category});
  renderPosCart();
  toast('🛒 '+emoji+' '+name+' added!');
}

function removePosItem(idx) {
  posCart.splice(idx,1);
  renderPosCart();
}

function changePosQty(idx,d) {
  posCart[idx].qty+=d;
  if(posCart[idx].qty<=0) posCart.splice(idx,1);
  renderPosCart();
}

function renderPosCart() {
  const div = document.getElementById('posCartItems');
  if(!posCart.length) {
    div.innerHTML='<div class="pos-empty">No items yet.<br>Tap a product to add.</div>';
    document.getElementById('posPlaceBtn').disabled=true;
    posDealDiscount=0; posDealLabels=[];
    updateTotals();
    return;
  }
  div.innerHTML = posCart.map((c,idx)=>{
    const varStr = c.variants&&c.variants.length
      ? `<div class="pos-ci-var">${c.variants.map(v=>v.name+(v.price_add>0?' +Rs '+v.price_add:'')).join(' · ')}</div>` : '';
    return `<div class="pos-ci">
      <div class="pos-ci-em">${c.emoji}</div>
      <div style="flex:1;min-width:0">
        <div class="pos-ci-name">${c.name}</div>${varStr}
      </div>
      <div class="pos-ci-ctrl">
        <div class="pos-qb" onclick="changePosQty(${idx},-1)">−</div>
        <div class="pos-qv">${c.qty}</div>
        <div class="pos-qb" onclick="changePosQty(${idx},1)">+</div>
      </div>
      <div class="pos-ci-price">${(c.price*c.qty).toLocaleString()}</div>
      <button class="pos-ci-del" onclick="removePosItem(${idx})">✕</button>
    </div>`;
  }).join('');
  document.getElementById('posPlaceBtn').disabled=false;
  fetchPosDeals(); // updates totals after getting deal discounts
}

function updateTotals() {
  const subtotal    = posCart.reduce((a,c)=>a+c.price*c.qty,0);
  const afterDeals  = Math.max(0, subtotal - posDealDiscount);
  const taxRate     = POS_TAX_ENABLED ? (POS_TAX_RATES[posPayment]||0) : 0;
  const taxAmt      = Math.round(afterDeals * taxRate / 100);
  const total       = afterDeals + taxAmt;

  document.getElementById('posSubtotal').textContent = 'Rs '+subtotal.toLocaleString();
  document.getElementById('posTotal').textContent    = 'Rs '+total.toLocaleString();

  // Deal row
  const dealRow = document.getElementById('posDealRow');
  if (dealRow) {
    if (posDealDiscount > 0) {
      dealRow.style.display = 'flex';
      document.getElementById('posDealLabel').textContent = posDealLabels.join(' + ') || '🔥 Deal';
      document.getElementById('posDealAmt').textContent   = '-Rs ' + posDealDiscount.toLocaleString();
    } else {
      dealRow.style.display = 'none';
    }
  }

  const taxRow = document.getElementById('posTaxRow');
  if (taxRow) {
    taxRow.style.display = (POS_TAX_ENABLED && taxAmt > 0) ? 'flex' : 'none';
    document.getElementById('posTaxLabel').textContent = POS_TAX_NAME + ' (' + taxRate + '%)';
    document.getElementById('posTaxAmt').textContent   = 'Rs ' + taxAmt.toLocaleString();
  }
  calcChange();
}

function calcChange() {
  const subtotal   = posCart.reduce((a,c)=>a+c.price*c.qty,0);
  const afterDeals = Math.max(0, subtotal - posDealDiscount);
  const taxRate    = POS_TAX_ENABLED ? (POS_TAX_RATES[posPayment]||0) : 0;
  const taxAmt     = Math.round(afterDeals * taxRate / 100);
  const grand      = afterDeals + taxAmt;
  const received   = parseFloat(document.getElementById('cashReceived').value) || 0;
  const chg        = received - grand;
  const el         = document.getElementById('changeDisplay');
  if (posPayment === 'cod' && received > 0) {
    el.textContent = chg >= 0 ? 'Change: Rs ' + chg.toLocaleString() : 'Short: Rs ' + Math.abs(chg).toLocaleString();
    el.style.color = chg >= 0 ? 'var(--green)' : 'var(--primary)';
  } else { el.textContent=''; }
}

// ── Place Order ───────────────────────────────────────────
function posPlaceOrder() {
  const custName = document.getElementById('custName').value.trim();
  const salesmanId = document.getElementById('carSalesman').value;
  const carNumber  = document.getElementById('carNumber').value.trim().toUpperCase();
  if (posSource === 'car') {
    if (!salesmanId) { toast('Pick the salesman who took this car order'); document.getElementById('carSalesman').focus(); return; }
    if (!carNumber)  { toast('Enter the car number'); document.getElementById('carNumber').focus(); return; }
  } else if (posSource === 'dine_in') {
    if (!document.getElementById('dineTable').value) { toast('Pick the table'); document.getElementById('dineTable').focus(); return; }
  } else if(!custName) { toast('⚠️ Please enter customer name'); document.getElementById('custName').focus(); return; }
  if(!posCart.length) { toast('⚠️ Cart is empty'); return; }

  const custPhone = document.getElementById('custPhone').value.trim();
  const needsAddress = posSource === 'whatsapp' || posSource === 'foodpanda';
  const custAddress = needsAddress ? document.getElementById('custAddress').value.trim() : '';

  if (needsAddress) {
    if (!custPhone) { toast('⚠️ Phone number is required for ' + (posSource==='whatsapp'?'WhatsApp':'FoodPanda') + ' orders'); document.getElementById('custPhone').focus(); return; }
    if (!custAddress) { toast('⚠️ Delivery address is required for ' + (posSource==='whatsapp'?'WhatsApp':'FoodPanda') + ' orders'); document.getElementById('custAddress').focus(); return; }
  }

  const subtotal    = posCart.reduce((a,c)=>a+c.price*c.qty,0);
  const afterDeals  = Math.max(0, subtotal - posDealDiscount);
  const taxRate     = POS_TAX_ENABLED ? (POS_TAX_RATES[posPayment]||0) : 0;
  const taxAmt      = Math.round(afterDeals * taxRate / 100);
  const total       = afterDeals + taxAmt;

  const payload = {
    cart: posCart, subtotal, tax_amount: taxAmt, tip_amount: 0,
    total, discount: posDealDiscount,
    client_ref: 'pos' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10),
    customer_name: custName, customer_phone: custPhone,
    customer_address: custAddress,
    payment_method: posPayment,
    order_source: posSource,
    salesman_id: posSource === 'car' ? Number(salesmanId) : posSource === 'dine_in' ? (Number(document.getElementById('dineWaiter').value) || null) : null,
    table_id: posSource === 'dine_in' ? Number(document.getElementById('dineTable').value) : null,
    car_number: posSource === 'car' ? carNumber : null,
    is_guest: true, guest_name: custName, guest_phone: custPhone
  };

  document.getElementById('posPlaceBtn').disabled=true;
  document.getElementById('posPlaceBtn').textContent='Placing...';

  // Build FormData for offline.js compatibility
  const fd = new FormData();
  fd.append('payload', JSON.stringify(payload));

  ffPlaceOrder(fd,
    function(result) {
      const oid = result.order_id; // temp or real
      document.getElementById('sOid').textContent = oid;
      if (result.offline) {
        // Offline: show temp receipt link
        document.getElementById('btnKitchen').href = '#';
        document.getElementById('btnKitchen').onclick = () => { window.print(); return false; };
        document.getElementById('btnReceipt').href = '#';
        document.getElementById('btnReceipt').onclick = () => { window.print(); return false; };
        document.getElementById('sOfflineNote').style.display = 'block';
      } else {
        document.getElementById('btnKitchen').href = '../admin/print_order.php?id='+oid+'&type=kitchen';
        document.getElementById('btnReceipt').href = '../admin/print_order.php?id='+oid+'&type=receipt';
        document.getElementById('btnKitchen').onclick = null;
        document.getElementById('btnReceipt').onclick = null;
        document.getElementById('sOfflineNote').style.display = 'none';
      }
      const ticket = document.getElementById('posTicket');
      ticket.classList.add('stamped');
      setTimeout(() => ticket.classList.add('sent'), 420);
      setTimeout(() => document.getElementById('successMod').classList.add('open'), 820);
    },
    function(errMsg) {
      toast('❌ ' + errMsg);
      if (/open a shift/i.test(errMsg) && window.ffCash) window.ffCash.open();
      document.getElementById('posPlaceBtn').disabled = false;
      document.getElementById('posPlaceBtn').textContent = 'Send to kitchen';
    }
  );
}


// ── Register Cashier Service Worker ──────────────────────
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/cashier/sw-cashier.js', { scope: '/cashier/' })
      .then(reg => console.log('[FF] Cashier SW registered', reg.scope))
      .catch(err => console.warn('[FF] SW registration failed:', err));
  });
}

function closeSuccess() {
  document.getElementById('successMod').classList.remove('open');
  document.getElementById('posTicket').classList.remove('stamped', 'sent');
  posCart=[];
  document.getElementById('custName').value='';
  document.getElementById('custPhone').value='';
  document.getElementById('custAddress').value='';
  document.getElementById('carNumber').value='';
  document.getElementById('cashReceived').value='';
  document.getElementById('posPlaceBtn').disabled=true;
  document.getElementById('posPlaceBtn').textContent='Send to kitchen';
  renderPosCart();
  updateTotals();
}
</script>
</body></html>
