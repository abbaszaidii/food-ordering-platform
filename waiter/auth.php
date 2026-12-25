<?php
// waiter/auth.php — A waiter signs in on their own phone with phone number + 4-digit PIN (owner switches this on per waiter)
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';

if (!empty($_SESSION['waiter_id'])) { header('Location: index.php'); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $phone = trim((string)($_POST['phone'] ?? ''));
    $pin   = trim((string)($_POST['pin'] ?? ''));
    if ($phone === '' || $pin === '') {
        $error = 'Please enter your phone and PIN.';
    } elseif (loginLocked('waiter', $phone)) {
        $error = 'Too many wrong attempts. Please try again in 15 minutes.';
    } elseif ($w = waiterLogin($phone, $pin)) {
        loginSucceeded('waiter', $phone);
        session_regenerate_id(true);
        $_SESSION['waiter_id']     = (int)$w['id'];
        $_SESSION['waiter_name']   = $w['name'];
        $_SESSION['waiter_branch'] = $w['branch_id'] ? (int)$w['branch_id'] : null;
        header('Location: index.php'); exit;
    } else {
        loginFailed('waiter', $phone);
        $error = 'Invalid phone number or PIN.';
    }
}

$store = settings();
$role = 'waiter';
$extraHead = '<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="Waiter">';
require '../partials/staff_login.php';
