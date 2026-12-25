<?php
// customer/poll_order_status.php — lightweight polling for live order status
require_once '../config/db.php';
if (empty($_SESSION['customer_id'])) { http_response_code(401); echo '{}'; exit; }

$stmt = db()->prepare("SELECT id, status FROM orders WHERE customer_id = ? AND status NOT IN ('delivered','rejected') ORDER BY placed_at DESC");
$stmt->execute([$_SESSION['customer_id']]);
$orders = $stmt->fetchAll();

header('Content-Type: application/json');
echo json_encode(['orders' => $orders]);
