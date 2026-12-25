<?php
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/deals_helper.php';

header('Content-Type: application/json');

$raw  = isset($_POST['payload']) ? $_POST['payload'] : file_get_contents('php://input');
$body = json_decode($raw, true);
$cart = $body['cart'] ?? [];

if (empty($cart)) {
    echo json_encode(['deals'=>[],'discounts'=>[],'total_saving'=>0,'has_non_stackable'=>false]);
    exit;
}

// Enrich cart with category + sale_price from DB
$itemIds = array_values(array_filter(array_map(fn($c) => (int)($c['id'] ?? 0), $cart)));
$catMap  = [];
if (!empty($itemIds)) {
    $pl   = implode(',', array_fill(0, count($itemIds), '?'));
    $stmt = db()->prepare("SELECT id, category FROM menu_items WHERE id IN ($pl)");
    $stmt->execute($itemIds);
    foreach ($stmt->fetchAll() as $row) {
        $catMap[$row['id']]  = $row['category'];
    }
}

$enrichedCart = array_map(function($c) use ($catMap) {
    $id = (int)($c['id'] ?? 0);
    $c['category']   = $catMap[$id]  ?? ($c['category'] ?? '');
    return $c;
}, $cart);

$deals   = getActiveDeals();
$results = calculateDealDiscounts($enrichedCart);

echo json_encode([
    'deals'             => array_map(fn($d) => ['id'=>$d['id'],'name'=>$d['name'],'badge'=>$d['badge'],'desc'=>$d['description']], $deals),
    'discounts'         => array_map(fn($r) => ['label'=>$r['label'],'saving'=>$r['saving'],'stackable'=>$r['stackable']], $results),
    'total_saving'      => array_sum(array_column($results, 'saving')),
    'has_non_stackable' => !empty(array_filter($results, fn($r) => !$r['stackable'])),
]);
