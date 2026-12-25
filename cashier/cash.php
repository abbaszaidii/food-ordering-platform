<?php
// cashier/cash.php — The cashier's cash actions: shift status, open, receive cash, paid out, close.
// The expected amount is only ever sent back after the count is submitted.
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/cash_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (empty($_SESSION['cashier_id'])) { echo json_encode(['error' => 'Please sign in again.']); exit; }

$cashierId  = (int)$_SESSION['cashier_id'];
$ownBranch  = (int)($_SESSION['cashier_branch'] ?? 0) ?: null;
$needBranch = !$ownBranch && isMultiBranchEnabled();
$branch     = drawerOf($ownBranch);
$now        = date('Y-m-d H:i:s');
$action     = (string)($_POST['action'] ?? 'status');
$money      = fn(string $k) => round((float)($_POST[$k] ?? 0), 2);
$ref        = substr(trim((string)($_POST['client_ref'] ?? '')), 0, 32);

try {
    switch ($action) {
        case 'status':
            $out = cashierCashStatus($branch) + ['needs_branch' => $needBranch && !openShiftAt($branch)];
            if ($out['needs_branch']) $out['branches'] = array_map(fn($b) => ['id' => (int)$b['id'], 'name' => $b['name']], getActiveBranches());
            echo json_encode($out);
            break;

        case 'open':
            if ($needBranch) {
                $pick = (int)($_POST['branch_id'] ?? 0);
                $b = $pick ? getBranch($pick) : null;
                if (!$b || empty($b['active'])) throw new CashError('Pick the branch you are working at.');
                $_SESSION['cashier_branch'] = $pick;
                $branch = drawerOf($pick);
            }
            openShift($branch, $cashierId, $money('float'), $now);
            echo json_encode(['success' => true]);
            break;

        case 'receive':
            receiveCash((string)($_POST['person_type'] ?? ''), (int)($_POST['person_id'] ?? 0), $money('amount'), 'cashier', $cashierId, $branch, $ref, $now);
            echo json_encode(['success' => true]);
            break;

        case 'paid_out':
            paidOut($branch, $money('amount'), (string)($_POST['reason'] ?? ''), $cashierId, $ref, $now);
            echo json_encode(['success' => true]);
            break;

        case 'close':
            $shift = openShiftAt($branch);
            if (!$shift) throw new CashError('There is no open shift to close.');
            $notes = json_decode((string)($_POST['note_counts'] ?? ''), true);
            $notes = is_array($notes) ? array_map('intval', array_filter($notes, fn($n) => (int)$n > 0)) : null;
            echo json_encode(['success' => true] + closeShift((int)$shift['id'], $money('counted'), $notes ?: null, $cashierId, $now));
            break;

        default:
            echo json_encode(['error' => 'Unknown action.']);
    }
} catch (CashError $e) {
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('FoodFlow cash: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not save that. Please try again.']);
}
