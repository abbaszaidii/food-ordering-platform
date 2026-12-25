<?php
// customer/table_action.php — From the customer's phone at a table: ask for the bill, say "I paid by transfer", or leave table mode
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';

$action = (string)($_POST['action'] ?? '');
$token  = (string)($_SESSION['dine']['visit_token'] ?? '');
$msg = 'ok';
try {
    if ($action === 'leave') {
        unset($_SESSION['dine']);
        header('Location: ../'); exit;
    }
    if ($action === 'ask_bill') {
        if ($token === '' || !visitByToken($token)) throw new DineError('Order something first, then ask for the bill.');
        requestBill($token);
        $msg = 'asked';
    }
    if ($action === 'pay_transfer') {
        $v = $token !== '' ? visitByToken($token) : null;
        if (!$v) throw new DineError('This table\'s bill is already closed.');
        $base = visitBill((int)$v['id'], 'bank_transfer');
        $tip  = isTipEnabled() ? tipAmount($base['subtotal'] - $base['discount'], (string)($_POST['tip'] ?? 'none'), (float)($_POST['tip_other'] ?? 0)) : 0;
        claimTransfer($token, (string)($_POST['method'] ?? ''), (string)($_POST['ref'] ?? ''), $tip);
        $msg = 'claimed';
    }
} catch (DineError $e) {
    $_SESSION['dine_msg'] = $e->getMessage();
    $msg = 'error';
}
header('Location: table_bill.php?m=' . $msg);
