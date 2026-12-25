<?php
// customer/table_order.php — An order sent from a customer's phone at a table (after scanning its QR code)
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
$body = json_decode((string)($_POST['payload'] ?? file_get_contents('php://input')), true);
try {
    $out = tableOrderHandle($_SESSION['dine'] ?? [], is_array($body) ? $body : [], date('Y-m-d H:i:s'));
    if (!empty($_SESSION['dine'])) $_SESSION['dine'] = $out['session'];
    echo json_encode($out['response']);
} catch (Throwable $e) {
    error_log('FoodFlow table order: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'We could not send your order. Please ask a waiter.']);
}
