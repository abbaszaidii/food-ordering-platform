<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';

if (!empty($_SESSION['cashier_id'])) { header('Location: pos.php'); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $stmt = db()->prepare('SELECT * FROM cashiers WHERE username = ? AND active = 1');
    $stmt->execute([$username]);
    $cashier = $stmt->fetch();
    if (loginLocked('cashier', $username)) {
        $error = '❌ Too many wrong attempts. Please try again in 15 minutes.';
    } elseif ($cashier && password_verify($password, $cashier['password'])) {
        loginSucceeded('cashier', $username);
        $_SESSION['cashier_id']     = $cashier['id'];
        $_SESSION['cashier_name']   = $cashier['name'];
        $_SESSION['cashier_branch'] = $cashier['branch_id'] ?? null;

        // ── Audit log: record login time + IP ──────────────
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        try {
            // Update last_login_at on cashier record
            db()->prepare('UPDATE cashiers SET last_login_at = NOW() WHERE id = ?')
               ->execute([$cashier['id']]);
            // Insert full audit row
            db()->prepare('INSERT INTO cashier_login_log (cashier_id, ip_address) VALUES (?,?)')
               ->execute([$cashier['id'], $ip]);
        } catch (Exception $e) {}

        header('Location: pos.php'); exit;
    }
    if (!$error) {
        loginFailed('cashier', $username);
        $error = '❌ Invalid username or password.';
    }
}
$store = settings();

$role = 'cashier';
require '../partials/staff_login.php';
