<?php
// admin/auth.php — Admin Login
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
 
// Load store settings — columns: setting_key / setting_value
try {
    $st = db()->query("SELECT setting_key, setting_value FROM settings")
               ->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
} catch (Exception $e) {
    $st = [];
}
 
if (isset($_SESSION['admin_id'])) {
    header('Location: dashboard.php'); exit;
}
 
$error = '';
 
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
 
    $stmt = db()->prepare('SELECT * FROM admins WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $admin = $stmt->fetch();
 
    if (loginLocked('admin', $email)) {
        $error = 'Too many wrong attempts. Please try again in 15 minutes.';
    } elseif ($admin && password_verify($password, $admin['password'])) {
        loginSucceeded('admin', $email);
        $_SESSION['admin_id']   = $admin['id'];
        $_SESSION['admin_name'] = $admin['name'];
        $_SESSION['admin_role'] = $admin['role'] ?? 'admin';
        header('Location: dashboard.php'); exit;
    } else {
        loginFailed('admin', $email);
        $error = 'Invalid email or password.';
    }
}

$role = 'owner';
require '../partials/staff_login.php';
