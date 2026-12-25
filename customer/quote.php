<?php
// customer/quote.php — The order total as the server will charge it. Checkout shows these figures.
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';

$raw  = $_POST['payload'] ?? file_get_contents('php://input');
$body = json_decode((string)$raw, true);
if (!is_array($body)) json_response(['error' => 'Invalid request'], 400);

$customer = null;
if (!empty($_SESSION['customer_id'])) {
    $s = db()->prepare('SELECT * FROM customers WHERE id = ?');
    $s->execute([$_SESSION['customer_id']]);
    $customer = $s->fetch() ?: null;
}

try {
    json_response(quoteOrder($body, $customer));
} catch (OrderError $e) {
    json_response(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('FoodFlow quote: ' . $e->getMessage());
    json_response(['error' => 'Could not calculate your total. Please try again.'], 500);
}
