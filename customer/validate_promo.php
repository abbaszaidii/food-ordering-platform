<?php
// customer/validate_promo.php — Validate a promo code against admin-managed list
require_once '../config/db.php';

header('Content-Type: application/json');

if (isset($_POST['payload'])) {
    $raw = $_POST['payload'];
} else {
    $raw = file_get_contents('php://input');
}
$body = json_decode($raw, true);

$code = trim($body['code'] ?? '');
if (!$code) {
    echo json_encode(['valid' => false, 'error' => 'Please enter a promo code']);
    exit;
}

try {
    $stmt = db()->prepare('SELECT * FROM promo_codes WHERE code = ? AND active = 1');
    $stmt->execute([strtoupper($code)]);
    $promo = $stmt->fetch();
} catch (Exception $e) {
    $promo = null;
}

if (!$promo) {
    echo json_encode(['valid' => false, 'error' => 'Invalid or expired promo code']);
    exit;
}

echo json_encode([
    'valid' => true,
    'code'  => $promo['code'],
    'type'  => $promo['type'],   // 'percent' or 'fixed'
    'value' => (float)$promo['value'],
]);
