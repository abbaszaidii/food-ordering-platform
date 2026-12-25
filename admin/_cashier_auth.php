<?php
// admin/_cashier_auth.php
// Allows both admins and cashiers to access the page.
// Sets $isCashier = true/false and $currentUserName.
// Redirects to cashier login if neither session is set.

if (!empty($_SESSION['admin_id'])) {
    $isCashier       = false;
    $currentUserName = $_SESSION['admin_name'] ?? 'Admin';
} elseif (!empty($_SESSION['cashier_id'])) {
    $isCashier       = true;
    $currentUserName = $_SESSION['cashier_name'] ?? 'Cashier';
} else {
    header('Location: auth.php'); exit;
}
