<?php
// rider/poll.php — lightweight polling for live order alerts
require_once '../config/db.php';
header('Content-Type: application/json');

if (empty($_SESSION['rider_id'])) {
    echo json_encode(['error' => 'unauthorised']); exit;
}

$riderId = (int)$_SESSION['rider_id'];

// Get active assigned orders
$stmt = db()->prepare("
    SELECT o.id, o.customer_name, o.guest_name, o.customer_address,
           o.customer_phone, o.guest_phone, o.total, o.payment_method,
           o.placed_at, o.rider_assigned_at,
           (SELECT COUNT(*) FROM order_items WHERE order_id = o.id) AS item_count
    FROM orders o
    WHERE o.rider_id = ? AND o.status = 'on_the_way'
    ORDER BY o.rider_assigned_at DESC
");
$stmt->execute([$riderId]);
$orders = $stmt->fetchAll();

// Get rider current status
$rStmt = db()->prepare('SELECT status FROM riders WHERE id = ?');
$rStmt->execute([$riderId]);
$rider = $rStmt->fetch();

echo json_encode([
    'orders'  => $orders,
    'count'   => count($orders),
    'status'  => $rider['status'] ?? 'available',
    'ts'      => time(),
]);
