<?php
// admin/rail.php — Live orders for the dashboard rail. Status changes use the same rules as the Orders page.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/order_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/dine_helper.php';

header('Content-Type: application/json');
if (empty($_SESSION['admin_id'])) { http_response_code(401); echo '{"error":"Please log in again."}'; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $oid    = (string)($_POST['order_id'] ?? '');
    $status = (string)($_POST['new_status'] ?? '');
    $s = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $s->execute([$oid]);
    $order = $s->fetch();
    try {
        // A website dine-in request: save a table for it (staff then call the customer and Accept)
        if (($_POST['action'] ?? '') === 'reserve') {
            reserveTable((int)($_POST['table_id'] ?? 0), $oid, date('Y-m-d H:i:s'));
            echo json_encode(['ok' => true]); exit;
        }
        // Table rounds are served at the table; the bill closes them later
        if ($status === 'served' && $order && $order['visit_id']) {
            db()->prepare('UPDATE orders SET served_at = COALESCE(served_at, NOW()) WHERE id = ?')->execute([$oid]);
            echo json_encode(['ok' => true]); exit;
        }
        if ($status === 'preparing' && $order && $order['visit_id']) {
            echo json_encode(acceptTableRound($oid) ? ['ok' => true] : ['error' => 'That order has already moved on.']); exit;
        }
        if ($status === 'rejected' && $order && $order['visit_id']) {
            $v = getVisit((int)$order['visit_id']);
            cancelRound($oid, 'Not accepted', 'owner');
            if ($v && $v['status'] === 'reserved') releaseReservation((int)$v['id']);
            echo json_encode(['ok' => true]); exit;
        }
    } catch (DineError $e) {
        echo json_encode(['error' => $e->getMessage()]); exit;
    }
    if (!in_array($status, ['preparing', 'on_the_way', 'delivered', 'rejected'], true)) {
        http_response_code(400);
        echo '{"error":"That action is not allowed."}';
        exit;
    }
    if ($order && isTableRequest($order) && $status === 'preparing') {
        echo json_encode(['error' => 'Save a table for this customer first, then call them to confirm.']); exit;
    }
    if ($order && $order['visit_id'] && $status === 'delivered') {
        echo json_encode(['error' => 'Table orders are finished when the table\'s bill is closed.']); exit;
    }
    $riderId = (int)($_POST['rider_id'] ?? 0) ?: null;
    $done = changeOrderStatus($oid, $status, $riderId);
    echo json_encode($done ? ['ok' => true] : ['error' => 'That order has already moved on.']);
    exit;
}

$s = settings();
$orders = db()->query("SELECT o.*, b.name AS branch_name FROM orders o LEFT JOIN branches b ON b.id = o.branch_id
    WHERE o.status IN ('pending','pre_order','preparing','on_the_way') AND o.served_at IS NULL
      AND (o.placed_at >= NOW() - INTERVAL 2 DAY OR o.scheduled_for >= NOW())
    ORDER BY o.placed_at DESC LIMIT 60")->fetchAll();
$orders = array_reverse($orders);

$items = [];
if ($orders) {
    $in = implode(',', array_fill(0, count($orders), '?'));
    $q = db()->prepare("SELECT order_id, qty, item_name FROM order_items WHERE order_id IN ($in)");
    $q->execute(array_column($orders, 'id'));
    foreach ($q->fetchAll() as $row) $items[$row['order_id']][] = $row['qty'] . ' ' . $row['item_name'];
}

$lanes = ['pending' => 'new', 'pre_order' => 'new', 'preparing' => 'cook', 'on_the_way' => 'out'];
$pay   = ['cod' => 'Cash', 'bank_transfer' => 'Bank', 'jazzcash' => 'JazzCash', 'card' => 'Card'];
$now   = time();
$list  = array_map(function ($o) use ($items, $lanes, $pay, $now) {
    $scheduled = $o['status'] === 'pre_order' && !empty($o['scheduled_for']) ? date('j M, g:i a', strtotime($o['scheduled_for'])) : null;
    return [
        'id'     => $o['id'],
        'who'    => orderTableLabel($o) ?: orderCarLabel($o) ?: (trim((string)($o['customer_name'] ?: $o['guest_name'])) ?: 'Guest'),
        'dine'   => $o['order_type'] === 'dine_in' ? [
            'table'   => (bool)$o['table_id'],
            'request' => isTableRequest($o),                                // a website dine-in order still needing a table
            'phone'   => $o['visit_id'] ? '' : (string)($o['customer_phone'] ?: $o['guest_phone']),
            'qr'      => $o['visit_id'] && $o['order_source'] === 'online' && ($o['customer_phone'] ?: '—') === '—',   // website requests carry a phone
            'wait'    => railQrWaitMinutes($o, $now),
        ] : null,
        'items'  => $items[$o['id']] ?? [],
        'total'  => (float)$o['total'],
        'pay'    => $pay[$o['payment_method']] ?? ucfirst(str_replace('_', ' ', (string)$o['payment_method'])),
        'type'   => $o['order_type'] === 'dine_in' ? 'dine_in' : (in_array($o['order_source'] ?? '', ['walk_in', 'car'], true) ? $o['order_source'] : ($o['order_type'] ?: 'delivery')),
        'car'    => orderCarLabel($o),
        'lane'   => $lanes[$o['status']],
        'mins'   => max(0, (int)floor(($now - strtotime($o['placed_at'])) / 60)),
        'when'   => $scheduled,
        'branch' => $o['branch_name'],
    ];
}, $orders);

$riders = [];
if (($s['rider_management_enabled'] ?? '0') === '1') {
    $riders = db()->query("SELECT id, name, status FROM riders WHERE active = 1 ORDER BY status = 'available' DESC, name")->fetchAll();
}

$today = date('Y-m-d');
$sum = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t FROM orders WHERE DATE(placed_at) = ? AND status NOT IN ('rejected', 'pre_order')");
$sum->execute([$today]);
$totals = $sum->fetch();

$free = db()->query("SELECT t.id, t.name FROM dine_tables t WHERE t.active = 1 AND NOT EXISTS (SELECT 1 FROM table_visits v WHERE v.table_id = t.id AND v.status IN ('reserved','open','bill_requested')) ORDER BY t.sort_order, t.id")->fetchAll();
echo json_encode(['orders' => $list, 'riders' => $riders, 'free_tables' => $free, 'takings' => (float)$totals['t'], 'count' => (int)$totals['n']]);
