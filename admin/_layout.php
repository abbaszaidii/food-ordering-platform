<?php
// admin/_layout.php  —  Shared admin/cashier sidebar/navbar include

// Accept both admin and cashier sessions
if (!empty($_SESSION['admin_id'])) {
    $isCashier       = false;
    $currentUserName = $_SESSION['admin_name'] ?? 'Admin';
} elseif (!empty($_SESSION['cashier_id'])) {
    $isCashier       = true;
    $currentUserName = $_SESSION['cashier_name'] ?? 'Cashier';
} else {
    header('Location: auth.php'); exit;
}

require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';

if (!$isCashier && (settings()['owner_must_set_password'] ?? '') === '1') { header('Location: set_password.php'); exit; }

// Safely load branches helper
if (!function_exists('isMultiBranchEnabled')) {
    $bh = __DIR__ . '/../config/branches_helper.php';
    if (file_exists($bh)) require_once $bh;
}

// Ensure cashier_branch key always exists in session
if (!isset($_SESSION['cashier_branch'])) {
    $_SESSION['cashier_branch'] = 0;
    if (!empty($_SESSION['cashier_id'])) {
        try {
            $cols = db()->query('SHOW COLUMNS FROM cashiers')->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('branch_id', $cols)) {
                $bstmt = db()->prepare('SELECT branch_id FROM cashiers WHERE id = ?');
                $bstmt->execute([$_SESSION['cashier_id']]);
                $_SESSION['cashier_branch'] = (int)($bstmt->fetchColumn() ?? 0);
            }
        } catch (Exception $e) {}
    }
}

$cashierBranchId = (int)($_SESSION['cashier_branch'] ?? 0);

// Scope pending count to cashier's branch if multi-branch is on
try {
    $cols = db()->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
    $hasBranchCol = in_array('branch_id', $cols);
    $mbEnabled = function_exists('isMultiBranchEnabled') ? isMultiBranchEnabled() : false;

    if ($isCashier && $cashierBranchId && $hasBranchCol && $mbEnabled) {
        $pcStmt = db()->prepare("SELECT COUNT(*) FROM orders WHERE status='pending' AND branch_id=?");
        $pcStmt->execute([$cashierBranchId]);
        $pendingCount = (int)$pcStmt->fetchColumn();
        $ocStmt = db()->prepare('SELECT COUNT(*) FROM orders WHERE branch_id=?');
        $ocStmt->execute([$cashierBranchId]);
        $orderCount = (int)$ocStmt->fetchColumn();
    } else {
        $pendingCount = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status='pending'")->fetchColumn();
        $orderCount   = (int)db()->query('SELECT COUNT(*) FROM orders')->fetchColumn();
    }
} catch (Exception $e) {
    $pendingCount = 0;
    $orderCount   = 0;
}

$custCount  = $isCashier ? 0 : (int)db()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
try { $reviewCount = $isCashier ? 0 : (int)db()->query("SELECT COUNT(*) FROM reviews WHERE status = 'pending'")->fetchColumn(); } catch (Exception $e) { $reviewCount = 0; }
$activePage = $activePage ?? 'dashboard';
$st         = settings(); // used for logo + store name throughout layout

// Nav items with SVG icon keys
$adminNavItems = [
    'dashboard'  => ['icon' => 'dashboard',  'label' => 'Dashboard'],
    'orders'     => ['icon' => 'orders',     'label' => 'Orders'],
    'cashup'     => ['icon' => 'cashup',     'label' => 'Cash-up'],
    'tables'     => ['icon' => 'tables',     'label' => 'Tables'],
    'bookings'   => ['icon' => 'bookings',   'label' => 'Bookings'],
    'customers'  => ['icon' => 'customers',  'label' => 'Customers'],
    'menu'       => ['icon' => 'menu',       'label' => 'Menu'],
    'inventory'  => ['icon' => 'inventory',  'label' => 'Inventory'],
    'analytics'  => ['icon' => 'analytics',  'label' => 'Analytics'],
    'cashiers'   => ['icon' => 'cashiers',   'label' => 'Cashiers'],
    'branches'   => ['icon' => 'branches',   'label' => 'Branches'],
    'riders'     => ['icon' => 'riders',     'label' => 'Riders'],
    'salesmen'   => ['icon' => 'salesmen',   'label' => 'Floor staff'],
    'hr'         => ['icon' => 'hr',         'label' => 'HR'],
    'reviews'    => ['icon' => 'reviews',    'label' => 'Reviews'],
    'settings'   => ['icon' => 'settings',   'label' => 'Settings'],
];

$cashierNavItems = [
    'orders'     => ['icon' => 'orders',     'label' => 'Orders'],
    'bookings'   => ['icon' => 'bookings',   'label' => 'Bookings'],
    'customers'  => ['icon' => 'customers',  'label' => 'Customers'],
    'menu'       => ['icon' => 'menu',       'label' => 'Menu'],
    'inventory'  => ['icon' => 'inventory',  'label' => 'Inventory'],
    'settings'   => ['icon' => 'settings',   'label' => 'Settings'],
];

$navItems   = $isCashier ? $cashierNavItems : $adminNavItems;
$logoutHref = $isCashier ? '../cashier/logout.php' : 'logout.php';
$posHref    = '../cashier/pos.php';

// SVG icons map
function adminNavIcon(string $key): string {
    $icons = [
        'dashboard'  => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>',
        'orders'     => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/></svg>',
        'customers'  => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="9" cy="7" r="3"/><path d="M3 20c0-3.314 2.686-6 6-6s6 2.686 6 6"/><circle cx="17" cy="8" r="2.5"/><path d="M21 20c0-2.761-1.791-5-4-5"/></svg>',
        'menu'       => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M12 2a5 5 0 015 5v1H7V7a5 5 0 015-5z"/><path d="M4 8h16l-1.5 11H5.5L4 8z"/></svg>',
        'inventory'  => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M21 8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/><path d="M3.27 6.96L12 12.01l8.73-5.05M12 22.08V12"/></svg>',
        'analytics'  => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M18 20V10M12 20V4M6 20v-6"/></svg>',
        'cashiers'   => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>',
        'branches'   => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><path d="M9 22V12h6v10"/></svg>',
        'riders'     => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="5.5" cy="17.5" r="2.5"/><circle cx="18.5" cy="17.5" r="2.5"/><path d="M15 6h-4l-3 8h10l-2-5-1-3z"/><path d="M9 14l1-3h5"/></svg>',
        'reviews'    => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" viewBox="0 0 24 24"><path d="m12 3 2.8 5.8 6.2.9-4.5 4.4 1.1 6.4L12 17.5l-5.6 3 1.1-6.4L3 9.7l6.2-.9Z"/></svg>',
        'settings'   => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83 2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/></svg>',
        'cashup'     => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 10v4M18 10v4"/></svg>',
        'bookings'   => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M8 14h3"/></svg>',
        'tables'     => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="4" y="8" width="16" height="5" rx="1.5"/><path d="M7 13v6M17 13v6M2 5h20"/></svg>',
        'hr'         => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="11" r="2.5"/><path d="M5.5 17c.6-2 2-3 3.5-3s2.9 1 3.5 3M14 9h4M14 13h4"/></svg>',
        'salesmen'   => '<svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="9" cy="7" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M16 11h6M19 8v6"/></svg>',
    ];
    return $icons[$key] ?? '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= htmlspecialchars($st['store_name'] ?? 'FoodFlow') ?> <?= $isCashier ? 'Cashier' : 'Admin' ?> — <?= htmlspecialchars($navItems[$activePage]['label'] ?? ucfirst($activePage)) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&family=Lexend:wght@400;500;600;700&family=DM+Mono:wght@400;500&display=swap">
  <link rel="stylesheet" href="../css/style.css">
  <link rel="stylesheet" href="../css/mobile.css">
  <link href="https://fonts.googleapis.com/css2?family=Anton&family=IBM+Plex+Mono:wght@400;500;700&family=Karla:wght@400;500;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../css/staff.css?v=<?= filemtime(__DIR__ . '/../css/staff.css') ?>">
  <script src="../js/ff-dialog.js?v=<?= filemtime(__DIR__ . '/../js/ff-dialog.js') ?>" defer></script>
  <script src="../js/ff-alarm.js?v=<?= filemtime(__DIR__ . '/../js/ff-alarm.js') ?>" defer></script>
  <?= shopThemeCSS() ?>
</head>
<body class="admin-body">
<div class="toast" id="toast"></div>

<!-- ── ADMIN APP SHELL ───────────────────────────────────────── -->
<div class="adm-app">

  <!-- ── SIDEBAR ──────────────────────────────────────────────── -->
  <nav class="adm-sidebar" id="admSidebar">

    <!-- Logo -->
    <div class="adm-sb-logo">
      <?php $logo = $st['store_logo'] ?? ''; ?>
      <?php if (!empty($logo)): ?>
        <div class="plate"><img src="../<?= htmlspecialchars($logo) ?>" alt=""></div>
      <?php else: ?>
        <div class="adm-sb-logo-icon">🍽</div>
      <?php endif; ?>
      <div class="adm-sb-logo-name"><?= htmlspecialchars($st['store_name'] ?? 'FoodFlow') ?></div>
      <?php if ($isCashier): ?>
        <span class="adm-sb-role-chip">Cashier</span>
      <?php endif; ?>
    </div>

    <!-- Nav -->
    <div class="adm-sb-nav" id="admSbNav">

      <!-- Main section -->
      <div class="adm-sb-section">
        <div class="adm-sb-section-label"><?= $isCashier ? 'Cashier Panel' : 'Main Menu' ?></div>
        <?php foreach ($navItems as $key => $item): ?>
          <a class="adm-sni <?= $activePage === $key ? 'active' : '' ?>"
             href="<?= $key ?>.php"
             data-page="<?= $key ?>">
            <span class="adm-sni-icon"><?= adminNavIcon($item['icon']) ?></span>
            <span class="adm-sni-label"><?= $item['label'] ?></span>
            <?php if ($key === 'orders' && $pendingCount > 0): ?>
              <span class="adm-sni-badge"><?= $pendingCount ?></span>
            <?php elseif ($key === 'reviews' && $reviewCount > 0): ?>
              <span class="adm-sni-badge"><?= $reviewCount ?></span>
            <?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>

      <?php if ($isCashier): ?>
      <!-- POS shortcut -->
      <div class="adm-sb-section" style="margin-top:8px">
        <a href="<?= $posHref ?>" target="_blank" class="adm-pos-btn">
          <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
          Open POS
        </a>
      </div>
      <?php endif; ?>

    </div><!-- .adm-sb-nav -->

    <!-- Footer -->
    <div class="adm-sb-footer">
      <?php if (!$isCashier): ?>
      <div class="adm-sb-db-card">
        <div class="adm-sb-db-dot"></div>
        <div>
          <div class="adm-sb-db-title">Live Database</div>
          <div class="adm-sb-db-sub"><?= $custCount ?> customers · <?= $orderCount ?> orders</div>
        </div>
      </div>
      <?php endif; ?>
      <a href="<?= $logoutHref ?>" class="adm-sb-logout">
        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        Sign Out
      </a>
    </div>

  </nav><!-- .adm-sidebar -->

  <!-- Sidebar overlay (mobile) -->
  <div class="adm-sb-overlay" id="admSbOverlay"></div>

  <!-- ── MAIN AREA ──────────────────────────────────────────── -->
  <div class="adm-main" id="admMain">

    <!-- ── TOPBAR ──────────────────────────────────────────── -->
    <header class="adm-topbar">
      <!-- Left: hamburger + title -->
      <div class="adm-tb-left">
        <button class="adm-sb-toggle" id="admSbToggle" aria-label="Toggle sidebar">
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
        <div>
          <div class="adm-tb-title"><?= htmlspecialchars($navItems[$activePage]['label'] ?? ucfirst($activePage)) ?></div>
          <div class="adm-tb-sub" id="admTbDate"></div>
        </div>
      </div>

      <!-- Right: actions -->
      <div class="adm-tb-right">
        <?php if (webOrdersPaused()): ?>
          <a href="<?= $isCashier ? '#' : 'settings.php#orderSwitches' ?>" class="adm-tb-chip adm-tb-paused" title="Website orders are paused. Orders at the restaurant still work.">Website orders paused</a>
        <?php endif; ?>
        <?php if (deliveryPaused()): ?><a href="<?= $isCashier ? '#' : 'settings.php#orderSwitches' ?>" class="adm-tb-chip adm-tb-paused">Delivery off</a><?php endif; ?>
        <?php if (dineInPaused()): ?><a href="<?= $isCashier ? '#' : 'settings.php#orderSwitches' ?>" class="adm-tb-chip adm-tb-paused">Customer dine-in off</a><?php endif; ?>
        <?php if (bookingsPaused() && freshSetting('bookings_paused_at', '') !== ''): /* only once the owner has used bookings */ ?><a href="<?= $isCashier ? '#' : 'settings.php#orderSwitches' ?>" class="adm-tb-chip adm-tb-paused">Bookings off</a><?php endif; ?>
        <?php if ($pendingCount > 0): ?>
          <a href="orders.php" class="adm-tb-chip">
            <span class="adm-tb-chip-dot"></span>
            <?= $pendingCount ?> Pending
          </a>
        <?php endif; ?>
        <?php if (!$isCashier): ?>
          <a href="<?= $posHref ?>" target="_blank" class="adm-tb-btn">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
            <span class="adm-tb-btn-label">POS</span>
          </a>
        <?php endif; ?>
        <a href="orders.php?new=1" class="adm-tb-btn adm-tb-btn-primary">
          <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
          <span class="adm-tb-btn-label">New Order</span>
        </a>
        <div class="adm-tb-avatar" title="<?= htmlspecialchars($currentUserName) ?>">
          <?= mb_strtoupper(mb_substr($currentUserName, 0, 1)) ?>
        </div>
      </div>
    </header><!-- .adm-topbar -->

    <!-- Page content injected here — closed in each page -->
    <div class="adm-content">
      <?php if (siteState() !== 'live'): ?>
        <div role="status" style="background:#fdf1d6;color:#7a4c00;padding:12px 16px;border-radius:10px;margin-bottom:14px;font-weight:600">
          <?= siteState() === 'paused' ? 'Your site is paused, so customers cannot order.' : 'Your site is being set up. Customers see a Coming soon page until it goes live.' ?>
        </div>
      <?php endif; ?>
