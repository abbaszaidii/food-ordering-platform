<?php
// cashier/tables.php — The cashier's Tables panel: table status, a table's bill, closing it, transfers, cancelling, waiters.
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (empty($_SESSION['cashier_id'])) { echo json_encode(['error' => 'Please sign in again.']); exit; }

$cashierId = (int)$_SESSION['cashier_id'];
$branch    = drawerOf((int)($_SESSION['cashier_branch'] ?? 0) ?: null);
$now       = date('Y-m-d H:i:s');
$action    = (string)($_POST['action'] ?? 'list');
$visitId   = (int)($_POST['visit_id'] ?? 0);
$by        = 'cashier:' . $cashierId;
$payMethod = in_array($_POST['pay_method'] ?? '', DINE_PAY_METHODS, true) ? $_POST['pay_method'] : 'cod';
$tipFor    = function (int $visitId) use ($payMethod): float {
    if (!isTipEnabled()) return 0.0;
    $b = visitBill($visitId, $payMethod);
    return tipAmount($b['subtotal'] - $b['discount'], (string)($_POST['tip_choice'] ?? 'none'), (float)($_POST['tip_other'] ?? 0));
};

try {
    // A cashier only works on tables at their own branch (tables with no branch are shared)
    if (in_array($action, ['detail', 'bill', 'close', 'confirm_transfer', 'set_waiter', 'clear'], true) && !visitAtBranch($visitId, $branch)) {
        throw new DineError('That table belongs to another branch.');
    }
    if ($action === 'cancel_round' && !orderAtBranch((string)($_POST['order_id'] ?? ''), $branch)) throw new DineError('That order belongs to another branch.');
    if ($action === 'cancel_item') {
        $s = db()->prepare('SELECT order_id FROM order_items WHERE id = ?');
        $s->execute([(int)($_POST['order_item_id'] ?? 0)]);
        if (!orderAtBranch((string)$s->fetchColumn(), $branch)) throw new DineError('That order belongs to another branch.');
    }
    if ($action === 'reserve' && !tableAtBranch(getTable((int)($_POST['table_id'] ?? 0)), $branch)) throw new DineError('That table belongs to another branch.');

    switch ($action) {
        case 'list':
            echo json_encode([
                'areas'    => cashierTablesList($branch, $now),
                'requests' => cashierRequests($branch),
                'waiters' => db()->query("SELECT id, name FROM salesmen WHERE active = 1 AND staff_type = 'waiter'" . atBranchSql($branch) . ' ORDER BY name')->fetchAll(),
                'tips'    => isTipEnabled(),
            ]);
            break;

        case 'detail':
            echo json_encode(visitDetail($visitId));
            break;

        case 'bill':
            $b = visitBill($visitId, $payMethod, $tipFor($visitId));
            unset($b['rounds']);
            echo json_encode($b);
            break;

        case 'close':
            $b = closeVisit($visitId, $payMethod, $tipFor($visitId), $cashierId, $now, substr((string)($_POST['client_ref'] ?? ''), 0, 32) ?: null, $branch);
            unset($b['rounds']);
            echo json_encode(['success' => true, 'receipt' => '../admin/print_order.php?visit=' . $visitId . '&type=receipt'] + $b);
            break;

        case 'confirm_transfer':
            $v = getVisit($visitId);
            if (!$v || $v['transfer_status'] !== 'claimed') throw new DineError('There is no transfer to confirm on this table.');
            $b = closeVisit($visitId, transferPayMethod($v['transfer_method']), (float)$v['tip_amount'], $cashierId, $now, substr((string)($_POST['client_ref'] ?? ''), 0, 32) ?: null);
            unset($b['rounds']);
            echo json_encode(['success' => true, 'receipt' => '../admin/print_order.php?visit=' . $visitId . '&type=receipt'] + $b);
            break;

        case 'cancel_round':
            cancelRound((string)($_POST['order_id'] ?? ''), (string)($_POST['reason'] ?? ''), $by);
            echo json_encode(['success' => true]);
            break;

        case 'cancel_item':
            cancelItem((int)($_POST['order_item_id'] ?? 0), (string)($_POST['reason'] ?? ''), $by);
            echo json_encode(['success' => true]);
            break;

        case 'set_waiter':
            $w = (int)($_POST['waiter_id'] ?? 0) ?: null;
            db()->prepare("UPDATE table_visits SET waiter_id = ? WHERE id = ? AND status IN ('reserved','open','bill_requested')")->execute([$w, $visitId]);
            echo json_encode(['success' => true]);
            break;

        case 'clear':
            clearVisit($visitId, $by);
            echo json_encode(['success' => true]);
            break;

        case 'reserve':
            $id = reserveTable((int)($_POST['table_id'] ?? 0), (string)($_POST['order_id'] ?? ''), $now);
            echo json_encode(['success' => true, 'visit_id' => $id]);
            break;

        default:
            echo json_encode(['error' => 'Unknown action.']);
    }
} catch (DineError | OrderError $e) {
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('FoodFlow tables: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not save that. Please try again.']);
}
