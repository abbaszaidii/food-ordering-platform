<?php
// customer/book.php — The website's table booking: open days, free times, and sending a booking request.
// All the rules are in bookEndpoint() (config/booking_helper.php).
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/booking_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $req = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: $_POST) : $_GET;
    if (($req['action'] ?? '') === 'send' && $_SERVER['REQUEST_METHOD'] !== 'POST') $req['action'] = '';
    $out = bookEndpoint(is_array($req) ? $req : [], date('Y-m-d H:i:s'));
    http_response_code($out['status']);
    echo json_encode($out['body']);
} catch (Throwable $e) {
    error_log('book.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Something went wrong. Please try again or call us.']);
}
