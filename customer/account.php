<?php
// customer/account.php  —  Profile & Account Settings
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: auth.php');
    exit;
}

$customerId = $_SESSION['customer_id'];

// ── UPDATE PROFILE (name, phone, address) ──────────────────
$msg = ''; $msgType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName  = trim($_POST['last_name'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $address   = trim($_POST['address'] ?? '');

    if ($firstName && $phone) {
        // Check phone uniqueness (excluding self)
        $chk = db()->prepare('SELECT id FROM customers WHERE phone = ? AND id != ?');
        $chk->execute([$phone, $customerId]);
        if ($chk->fetch()) {
            $msg = '⚠️ This phone number is already used by another account.'; $msgType = 'err';
        } else {
            db()->prepare('UPDATE customers SET first_name=?, last_name=?, phone=?, address=? WHERE id=?')
               ->execute([$firstName, $lastName, $phone, $address, $customerId]);
            $_SESSION['customer_name'] = $firstName . ' ' . $lastName;
            $msg = '✅ Profile updated successfully!'; $msgType = 'ok';
        }
    } else {
        $msg = '⚠️ Name and phone are required.'; $msgType = 'err';
    }
}

$stmt = db()->prepare('SELECT * FROM customers WHERE id = ?');
$stmt->execute([$customerId]);
$cust = $stmt->fetch();

// Order stats
$oStmt = db()->prepare('SELECT COUNT(*) as cnt, SUM(CASE WHEN status="delivered" THEN total ELSE 0 END) as spent FROM orders WHERE customer_id = ?');
$oStmt->execute([$customerId]);
$stats = $oStmt->fetch();

$initials = strtoupper(($cust['first_name'][0] ?? '') . ($cust['last_name'][0] ?? ''));
$tier     = $cust['tier'];
$tierBg   = $tier === 'Gold' ? 'var(--gl)' : ($tier === 'Platinum' ? 'var(--bluel)' : 'var(--bg3)');
$tierCol  = $tier === 'Gold' ? 'var(--gold)' : ($tier === 'Platinum' ? 'var(--blue)' : 'var(--text3)');
?>
<?php
$base = '../'; $activeTab = 'account';
$pageTitle = settings()['store_name'] . ' — Account';
require '../partials/shop_head.php';
require '../partials/shop_header.php';
?>
<main>
<div class="c-page">
  <div class="c-hello"><span class="c-av big"><?= shopIcon('user', 28) ?></span><div><h2><?= htmlspecialchars($cust['first_name']) ?></h2><span><?= htmlspecialchars($tier) ?> member<?= loyaltyEnabled() ? ' · ' . number_format($cust['loyalty_pts']) . ' points' : '' ?></span></div></div>
  <?php if ($msg): ?><p class="c-info" role="status"><?= htmlspecialchars(trim(str_replace(['✅','⚠️'], '', $msg))) ?></p><?php endif; ?>
  <form class="c-card" method="POST">
    <h3>Your details</h3>
    <input type="hidden" name="action" value="update_profile">
    <div class="c-field"><label for="aFirst">First name</label><input id="aFirst" name="first_name" required autocomplete="given-name" value="<?= htmlspecialchars($cust['first_name']) ?>"></div>
    <div class="c-field"><label for="aLast">Last name</label><input id="aLast" name="last_name" autocomplete="family-name" value="<?= htmlspecialchars($cust['last_name']) ?>"></div>
    <div class="c-field"><label for="aPhone">Phone number</label><input id="aPhone" name="phone" type="tel" inputmode="tel" required autocomplete="tel" value="<?= htmlspecialchars($cust['phone'] === '—' ? '' : $cust['phone']) ?>"></div>
    <div class="c-field"><label for="aAddr">Delivery address</label><input id="aAddr" name="address" autocomplete="street-address" value="<?= htmlspecialchars($cust['address'] === '—' ? '' : $cust['address']) ?>"></div>
    <button class="c-cta" style="margin-top:12px;justify-content:center">Save changes</button>
  </form>
  <div class="c-card">
    <h3>Your orders</h3>
    <div class="c-row"><span>Orders placed</span><b><?= (int)$stats['cnt'] ?></b></div>
    <div class="c-row"><span>Total spent</span><b><?= shopMoney($stats['spent'] ?? 0) ?></b></div>
    <a class="c-ghost c-linkbtn" href="orders.php">See my orders</a>
  </div>
  <a class="c-ghost c-linkbtn" href="logout.php">Sign out</a>
</div>
</main>
<?php require '../partials/shop_tabs.php'; ?>
</body>
</html>
