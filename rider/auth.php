<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';

if (!empty($_SESSION['rider_id'])) { header('Location: portal.php'); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $phone = trim($_POST['phone'] ?? '');
    $pin   = trim($_POST['pin']   ?? '');
    if ($phone && $pin) {
        try {
            $stmt = db()->prepare('SELECT * FROM riders WHERE phone=? AND active=1 LIMIT 1');
            $stmt->execute([$phone]);
            $rider = $stmt->fetch();
            if (loginLocked('rider', $phone)) {
                $error = 'Too many wrong attempts. Please try again in 15 minutes.';
            } elseif ($rider && password_verify($pin, $rider['pin_hash'])) {
                loginSucceeded('rider', $phone);
                $_SESSION['rider_id']     = $rider['id'];
                $_SESSION['rider_name']   = $rider['name'];
                $_SESSION['rider_branch'] = $rider['branch_id'];
                // Set status to available
                db()->prepare('UPDATE riders SET status="available" WHERE id=? AND status<>"on_delivery"')->execute([$rider['id']]);
                header('Location: portal.php'); exit;
            } else {
                loginFailed('rider', $phone);
                $error = 'Invalid phone number or PIN.';
            }
        } catch (Exception $e) { $error = 'System error. Please try again.'; }
    } else {
        $error = 'Please enter your phone and PIN.';
    }
}

$store = settings();

$role = 'rider';
$extraHead = '<link rel="manifest" href="/manifest.php">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Rider Portal">
';
require '../partials/staff_login.php';
