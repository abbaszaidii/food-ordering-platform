<?php
// admin/floor_api.php — One JSON endpoint for the floor plan, used by the till's Tables panel and the owner's Tables page.
// The owner may act on any branch; a cashier only on their till's branch. All rules live in floorApi() (config/floor_helper.php).
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/floor_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $req = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : ['action' => 'state', 'branch' => $_GET['branch'] ?? 0];
    $out = floorApi($req, $_SESSION, date('Y-m-d H:i:s'));
    http_response_code($out['status']);
    echo json_encode($out['body']);
} catch (Throwable $e) {
    error_log('floor_api.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Something went wrong. Please try again.']);
}
