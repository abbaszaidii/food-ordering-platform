<?php
// cashier/clock.php — Clock in and out, at the till or on a clock-in screen (cashier/clock-screen.php).
// Lists the people who work at this branch (name, role, photo only: never CNIC or salary), sends one person's photo,
// and saves a punch after checking their PIN. Works for a signed-in till or a device the owner has set up.
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/cash_helper.php';
require_once '../config/hr_helper.php';

header('Cache-Control: no-store');
$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'list');

if ($action === 'photo') {
    $branch = clockBranch($_COOKIE, $_SESSION);
    $id = (int)($_GET['id'] ?? 0);
    if ($branch !== null) foreach (clockStaff($branch) as $s) {
        if ((int)$s['id'] === $id && $s['photo'] && ($path = hrImagePath($s['photo']))) {
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, max-age=3600');
            header('X-Content-Type-Options: nosniff');
            readfile($path);
            exit;
        }
    }
    http_response_code(404);
    exit;
}

header('Content-Type: application/json');
try {
    if ($action === 'punch' && $_SERVER['REQUEST_METHOD'] !== 'POST') $action = '';
    $out = clockEndpoint(['action' => $action] + $_POST, $_COOKIE, $_SESSION);
    http_response_code($out['status']);
    echo json_encode($out['body']);
} catch (Throwable $e) {
    error_log('FoodFlow clock: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not save that. Please try again.']);
}
