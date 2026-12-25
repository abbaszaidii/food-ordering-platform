<?php
// waiter/poll.php — The waiter's phone: tables, a table's orders, accepting QR orders, marking food served, taking an order.
// Waiters cannot cancel, close bills, confirm transfers or see cash.
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
require_once '../config/pos_helper.php';
require_once '../config/floor_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (empty($_SESSION['waiter_id']) || !waiterSessionValid((int)$_SESSION['waiter_id'])) {
    unset($_SESSION['waiter_id'], $_SESSION['waiter_name'], $_SESSION['waiter_branch']);
    http_response_code(401); echo json_encode(['error' => 'Please sign in again.']); exit;
}

$waiterId = (int)$_SESSION['waiter_id'];
$branch   = drawerOf($_SESSION['waiter_branch'] ?? null);
$action   = (string)($_POST['action'] ?? $_GET['action'] ?? 'list');
$now      = date('Y-m-d H:i:s');
// Salesmen (Car orders at the roadside) and waiters (tables) share this screen; each only gets their own actions
$isSalesman = db()->query('SELECT staff_type FROM salesmen WHERE id = ' . $waiterId)->fetchColumn() === 'salesman';
$salesmanActions = ['car_order', 'my_day'];
if ($isSalesman !== in_array($action, $salesmanActions, true)) { echo json_encode(['error' => 'That is not on your screen.']); exit; }

// A waiter only acts on tables at their own branch (or tables with no branch)
$tableOk = function (int $tableId) use ($branch): bool {
    $t = getTable($tableId);
    return $t && $t['active'] && (!$branch || !$t['branch_id'] || (int)$t['branch_id'] === $branch);
};
$roundOk = function (string $orderId) use ($tableOk): ?array {
    $s = db()->prepare('SELECT * FROM orders WHERE id = ? AND visit_id IS NOT NULL');
    $s->execute([$orderId]);
    $o = $s->fetch();
    return $o && $tableOk((int)$o['table_id']) ? $o : null;
};

try {
    switch ($action) {
        case 'list':
            echo json_encode(['areas' => cashierTablesList($branch, $now), 'me' => $waiterId]);
            break;

        case 'detail':
            $v = getVisit((int)($_POST['visit_id'] ?? $_GET['visit_id'] ?? 0));
            if (!$v || !$tableOk((int)$v['table_id'])) throw new DineError('Table not found.');
            $d = visitDetail((int)$v['id']);
            $d['bill'] = visitBill((int)$v['id'], 'cod')['total'];
            echo json_encode($d);
            break;

        case 'accept':
            $o = $roundOk((string)($_POST['order_id'] ?? ''));
            if (!$o || $o['status'] !== 'pending') throw new DineError('That order has already been handled.');
            acceptTableRound($o['id']);
            db()->prepare('UPDATE table_visits SET waiter_id = COALESCE(waiter_id, ?) WHERE id = ?')->execute([$waiterId, $o['visit_id']]);
            echo json_encode(['success' => true]);
            break;

        case 'served':
            $o = $roundOk((string)($_POST['order_id'] ?? ''));
            if (!$o) throw new DineError('Order not found.');
            db()->prepare('UPDATE orders SET served_at = COALESCE(served_at, NOW()) WHERE id = ?')->execute([$o['id']]);
            echo json_encode(['success' => true]);
            break;

        case 'order':
            $tableId = (int)($_POST['table_id'] ?? 0);
            if (!$tableOk($tableId)) throw new DineError('That table is not available.');
            $cart = json_decode((string)($_POST['cart'] ?? '[]'), true);
            $r = placeTableRound(['cart' => is_array($cart) ? $cart : [], 'client_ref' => substr((string)($_POST['client_ref'] ?? ''), 0, 32)], $tableId, 'waiter', $waiterId, null, $now);
            echo json_encode(['success' => true, 'order_id' => $r['order_id'], 'visit_id' => $r['visit_id']]);
            break;

        case 'car_order':
            $cart = json_decode((string)($_POST['cart'] ?? '[]'), true);
            $oid = placeSalesmanCarOrder(['cart' => is_array($cart) ? $cart : [], 'car_number' => (string)($_POST['car_number'] ?? ''), 'client_ref' => substr((string)($_POST['client_ref'] ?? ''), 0, 32)],
                                         $waiterId, $branch ?: null, $now);
            echo json_encode(['success' => true, 'order_id' => $oid]);
            break;

        case 'my_day':
            $s = db()->prepare("SELECT id, car_number, total, status, placed_at FROM orders WHERE salesman_id = ? AND order_source = 'car' AND placed_at >= CURDATE() ORDER BY placed_at DESC");
            $s->execute([$waiterId]);
            $orders = $s->fetchAll();
            $live = array_filter($orders, fn($o) => $o['status'] !== 'rejected');
            echo json_encode(['orders' => array_slice($orders, 0, 15), 'count' => count($live), 'sales' => array_sum(array_column($live, 'total')), 'cash' => salesmanCash($waiterId)]);
            break;

        case 'floor':   // the floor plan to look at: names and states, never phone numbers
            echo json_encode(waiterFloorState($branch, $now));
            break;

        default:
            echo json_encode(['error' => 'Unknown action.']);
    }
} catch (DineError | OrderError $e) {
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('FoodFlow waiter: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not save that. Please try again.']);
}
