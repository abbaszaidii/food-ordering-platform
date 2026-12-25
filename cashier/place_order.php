<?php
// cashier/place_order.php — Orders from the cashier screen, live or uploaded later from offline mode
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/pos_helper.php';

header('Content-Type: application/json');

if (empty($_SESSION['cashier_id'])) {
    echo json_encode(['error' => 'Not authenticated']); exit;
}

$raw  = isset($_POST['payload']) ? $_POST['payload'] : file_get_contents('php://input');
$body = json_decode((string)$raw, true);
if (!$body || empty($body['cart'])) {
    echo json_encode(['error' => 'Empty cart']); exit;
}

try {
    $oid = placePosOrder($body, (int)$_SESSION['cashier_id'], (int)($_SESSION['cashier_branch'] ?? 0) ?: null, date('Y-m-d H:i:s'));
    echo json_encode(['success' => true, 'order_id' => $oid]);
} catch (OrderError $e) {
    echo json_encode(['error' => $e->getMessage()]);
} catch (PDOException $e) {
    // The database is busy or dropped the connection: the till keeps the order and sends it again later
    error_log('FoodFlow cashier order (database busy): ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'The server is busy. The order is kept on this till and sent shortly.']);
} catch (Throwable $e) {
    error_log('FoodFlow cashier order: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not save this order. Please try again.']);
}
