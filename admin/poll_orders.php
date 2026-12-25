<?php
// admin/poll_orders.php — lightweight polling endpoint
require_once '../config/db.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) {
    http_response_code(401); echo '{}'; exit;
}

// Branch scope for cashiers
$branchWhere  = '';
$branchParams = [];
try {
    $cols = db()->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('branch_id', $cols) && !empty($_SESSION['cashier_id'])) {
        $cashierBranch = (int)($_SESSION['cashier_branch'] ?? 0);
        if ($cashierBranch) {
            $branchWhere  = 'AND branch_id = ?';
            $branchParams = [$cashierBranch];
        }
    }
} catch (Exception $e) {}

$stmt = db()->prepare("SELECT id, customer_name, total, placed_at FROM orders WHERE status IN ('pending','pre_order') $branchWhere ORDER BY placed_at DESC");
$stmt->execute($branchParams);
$pending = $stmt->fetchAll();

header('Content-Type: application/json');
$bookingRequests = ['count' => 0, 'newest_id' => 0];
try {
    require_once __DIR__ . '/../config/booking_helper.php';
    $bookingRequests = pollBookingRequests(empty($_SESSION['admin_id']) ? ((int)($_SESSION['cashier_branch'] ?? 0) ?: null) : null);
} catch (Throwable $e) {}
echo json_encode([
    'booking_requests' => $bookingRequests,
    'count'  => count($pending),
    'orders' => array_map(fn($o) => [
        'id'    => $o['id'],
        'name'  => $o['customer_name'],
        'total' => $o['total'],
    ], $pending)
]);
