<?php
// config/dine_helper.php — Dine-in: tables with QR codes, table visits (one bill each), rounds, tips, closing, cancelling.
// A visit starts with a table's first order and ends when its bill is paid. Every order placed for the table in
// between (a "round") is an ordinary orders row with visit_id. Tax is worked out on the whole bill when it is paid.
// Needs db.php, settings_helper.php, branches_helper.php, deals_helper.php and order_helper.php loaded first.
require_once __DIR__ . '/cash_helper.php';

class DineError extends Exception {}

const DINE_PAY_METHODS = ['cod', 'bank_transfer', 'jazzcash', 'stripe'];
const DINE_OPEN_STATES = ['reserved', 'open', 'bill_requested'];

function newToken(): string {
    return bin2hex(random_bytes(12));
}

// Read straight from the database: these switches can change while a page is running
function dineSetting(string $key, string $default): string {
    $s = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $s->execute([$key]);
    $v = $s->fetchColumn();
    return $v === false || $v === null ? $default : (string)$v;
}

// QR ordering only while the shop is open. Tests can fix the answer.
function dineShopOpenOverride(?bool $open = null): ?bool {
    static $forced = null;
    if (func_num_args()) $forced = $open;
    return $forced;
}
function dineShopOpen(): bool {
    $forced = dineShopOpenOverride();
    return $forced ?? (bool)(shopStatus()['open'] ?? false);
}

// ── Tables ───────────────────────────────────────────────
function saveTable(array $in, ?int $id): int {
    $name  = trim((string)($in['name'] ?? ''));
    $seats = (int)($in['seats'] ?? 0);
    if ($name === '' || mb_strlen($name) > 30) throw new DineError('Give the table a name or number (up to 30 characters).');
    if ($seats < 1 || $seats > 30) throw new DineError('Seats must be between 1 and 30.');
    $area = (int)($in['area_id'] ?? 0) ?: null;
    if ($area) {
        $s = db()->prepare('SELECT COUNT(*) FROM dine_areas WHERE id = ?');
        $s->execute([$area]);
        if (!$s->fetchColumn()) throw new DineError('That area was not found.');
    }
    $branch = (int)($in['branch_id'] ?? 0) ?: null;
    $active = isset($in['active']) ? ((int)$in['active'] ? 1 : 0) : 1;
    if ($id) {
        db()->prepare('UPDATE dine_tables SET name = ?, seats = ?, area_id = ?, branch_id = ?, active = ? WHERE id = ?')->execute([$name, $seats, $area, $branch, $active, $id]);
        return $id;
    }
    db()->prepare('INSERT INTO dine_tables (name, seats, area_id, branch_id, active, qr_token) VALUES (?,?,?,?,?,?)')->execute([$name, $seats, $area, $branch, $active, newToken()]);
    return (int)db()->lastInsertId();
}

// A new code for the table's card; the old printed code stops working at once
function reprintTable(int $tableId): string {
    $token = newToken();
    db()->prepare('UPDATE dine_tables SET qr_token = ? WHERE id = ?')->execute([$token, $tableId]);
    return $token;
}

function tableByToken(string $qrToken): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/', $qrToken)) return null;
    $s = db()->prepare('SELECT t.*, a.name AS area_name FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id WHERE t.qr_token = ? AND t.active = 1');
    $s->execute([$qrToken]);
    return $s->fetch() ?: null;
}

function getTable(int $tableId): ?array {
    $s = db()->prepare('SELECT t.*, a.name AS area_name FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id WHERE t.id = ?');
    $s->execute([$tableId]);
    return $s->fetch() ?: null;
}

// ── Visits ───────────────────────────────────────────────
function currentVisit(int $tableId, bool $lock = false): ?array {
    $s = db()->prepare("SELECT * FROM table_visits WHERE table_id = ? AND status IN ('reserved','open','bill_requested') ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$tableId]);
    return $s->fetch() ?: null;
}

// The customer's phone holds this token. It stops working the moment the bill is closed.
function visitByToken(string $visitToken): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/', $visitToken)) return null;
    $s = db()->prepare("SELECT * FROM table_visits WHERE visit_token = ? AND status IN ('open','bill_requested')");
    $s->execute([$visitToken]);
    return $s->fetch() ?: null;
}

function getVisit(int $visitId): ?array {
    $s = db()->prepare('SELECT * FROM table_visits WHERE id = ?');
    $s->execute([$visitId]);
    return $s->fetch() ?: null;
}

// The shop's web folder from a page's own path: '' when it sits at the web root, '/shop' when it is in a folder.
// $levels: how deep the page is inside the app (0 for t.php, 1 for admin/table_cards.php).
function appRootFrom(string $scriptName, int $levels): string {
    $dir = str_replace('\\', '/', $scriptName);
    for ($i = 0; $i <= $levels; $i++) $dir = str_replace('\\', '/', dirname($dir));
    return rtrim($dir, '/.');
}

// Staff at a branch only work on that branch's tables. Branch 0 is the whole shop; a table with no branch belongs to every branch.
function tableAtBranch(?array $table, int $branch): bool {
    return $table && (!$branch || !$table['branch_id'] || (int)$table['branch_id'] === $branch);
}

function visitAtBranch(int $visitId, int $branch): bool {
    $v = getVisit($visitId);
    return $v && tableAtBranch(getTable((int)$v['table_id']), $branch);
}

function orderAtBranch(string $orderId, int $branch): bool {
    $s = db()->prepare('SELECT table_id FROM orders WHERE id = ? AND visit_id IS NOT NULL');
    $s->execute([$orderId]);
    $t = $s->fetchColumn();
    return $t && tableAtBranch(getTable((int)$t), $branch);
}

// Finds the table's visit or opens one, with the table row locked so two first orders can't open two visits.
// $mustBeNew (seating a booking or a walk-in): refuse a table that already has a visit, never join it.
// $then runs inside the same locked transaction with the new visit, for the caller's own writes.
function joinOrOpenVisit(int $tableId, string $source, ?int $staffId, ?string $visitToken, string $now, bool $mustBeNew = false, ?callable $then = null): array {
    db()->beginTransaction();
    try {
        $s = db()->prepare('SELECT * FROM dine_tables WHERE id = ? AND active = 1 FOR UPDATE');
        $s->execute([$tableId]);
        $table = $s->fetch();
        if (!$table) throw new DineError('This table is not taking orders.');
        $visit = currentVisit($tableId, true);
        if ($mustBeNew && $visit) throw new DineError($table['name'] . ' is not free. Pick another table.');
        // A reserved table is held for the website customer: it is seated only when staff accept that customer's order
        if ($visit && $visit['status'] === 'reserved') {
            throw new DineError($source === 'qr' ? 'This table is reserved. Please ask a staff member.'
                : 'This table is reserved for ' . ($visit['reserved_name'] ?: 'a customer') . '. Accept their order to seat them, or pick another table.');
        }
        if ($source === 'qr' && $visit && !hash_equals($visit['visit_token'], (string)$visitToken)) {
            throw new DineError('Someone is already seated at this table. Please ask a waiter for help.');
        }
        $waiter = in_array($source, ['waiter', 'cashier'], true) ? $staffId : null;
        if (!$visit) {
            db()->prepare("INSERT INTO table_visits (table_id, branch_id, status, visit_token, waiter_id, opened_at) VALUES (?,?,'open',?,?,?)")
                ->execute([$tableId, $table['branch_id'], newToken(), $waiter, $now]);
            $visit = getVisit((int)db()->lastInsertId());
        } else {
            // More food clears a bill request, and an earlier transfer claim (it was for the old total)
            if ($visit['status'] === 'bill_requested') {
                db()->prepare("UPDATE table_visits SET status = 'open', bill_requested_at = NULL WHERE id = ?")->execute([$visit['id']]);
            }
            if ($visit['transfer_status'] === 'claimed') {
                db()->prepare("UPDATE table_visits SET transfer_status = 'none', transfer_ref = NULL, transfer_method = NULL, tip_amount = NULL WHERE id = ?")->execute([$visit['id']]);
            }
            if ($waiter && !$visit['waiter_id']) db()->prepare('UPDATE table_visits SET waiter_id = ? WHERE id = ?')->execute([$waiter, $visit['id']]);
            $visit = getVisit((int)$visit['id']);
        }
        if ($then) { $then($visit); $visit = getVisit((int)$visit['id']); }
        db()->commit();
        return [$table, $visit];
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

// One order for a table. $source: 'qr' (customer's phone), 'waiter' (waiter's phone) or 'cashier'.
function placeTableRound(array $body, int $tableId, string $source, ?int $staffId, ?string $visitToken, string $now): array {
    if (!in_array($source, ['qr', 'waiter', 'cashier'], true)) throw new DineError('Unknown order source.');
    if ($source === 'qr' && !dineShopOpen()) throw new DineError('We\'re closed right now, so table orders are paused.');
    if ($source === 'qr' && dineSetting('dinein_paused', '0') === '1') throw new DineError('Ordering from the table is paused right now. Please ask a waiter.');
    if (empty($body['cart']) || !is_array($body['cart'])) throw new DineError('Your order is empty.');
    // The same order sent twice (a double tap, or a retry after a lost reply) is saved once
    $ref = substr(trim((string)($body['client_ref'] ?? '')), 0, 32);
    if ($ref !== '') {
        $s = db()->prepare('SELECT o.id, o.visit_id, o.status, v.visit_token FROM orders o JOIN table_visits v ON v.id = o.visit_id WHERE o.offline_temp_id = ? AND o.table_id = ?');
        $s->execute([$ref, $tableId]);   // only at this table: a ref never hands over another table's bill
        if ($seen = $s->fetch()) return ['order_id' => $seen['id'], 'visit_id' => (int)$seen['visit_id'], 'visit_token' => $seen['visit_token'], 'status' => $seen['status']];
    }
    $quote = quoteOrder(['cart' => $body['cart'], 'payment_method' => 'cod'], null, 'pos');   // prices, deals, tax estimate
    [$table, $visit] = joinOrOpenVisit($tableId, $source, $staffId, $visitToken, $now);
    $status = $source === 'qr' && dineSetting('qr_orders_need_accept', '1') === '1' ? 'pending' : 'preparing';
    $name   = trim((string)($body['customer_name'] ?? '')) ?: $table['name'];
    $ref    = substr(trim((string)($body['client_ref'] ?? '')), 0, 32) ?: null;   // lets a retried upload find this round
    $oid = addRoundToVisit($visit, $table, $quote, $status, $name, $source, $staffId, $ref, $now);
    return ['order_id' => $oid, 'visit_id' => (int)$visit['id'], 'visit_token' => $visit['visit_token'], 'status' => $status];
}

// Saves one round on a visit. The visit row is locked and checked first, so a round sent at the moment the cashier
// closes the bill is refused instead of landing on a bill that is already paid.
function addRoundToVisit(array $visit, array $table, array $quote, string $status, string $name, string $source, ?int $staffId, ?string $ref, string $now): string {
    return insertWithOrderId('ORD', function (string $oid) use ($quote, $table, $visit, $status, $name, $source, $staffId, $now, $ref) {
        $s = db()->prepare('SELECT status FROM table_visits WHERE id = ? FOR UPDATE');
        $s->execute([$visit['id']]);
        if (!in_array($s->fetchColumn(), ['open', 'bill_requested'], true)) {
            throw new DineError('This table\'s bill was just closed. Please send the order again.');
        }
        db()->prepare('INSERT INTO orders
            (id,customer_name,customer_phone,customer_address,subtotal,discount,tax_amount,tip_amount,delivery_fee,total,status,pts_earned,
             payment_method,payment_status,guest_name,order_source,order_type,branch_id,visit_id,table_id,salesman_id,offline_temp_id,placed_at)
            VALUES (?,?,"—",?,?,?,?,0,0,?,?,0,"cod","pending",?,?,"dine_in",?,?,?,?,?,?)')
           ->execute([$oid, $name, $table['name'], $quote['subtotal'], $quote['discount'], $quote['tax_amount'], $quote['total'], $status,
                      $name, $source === 'qr' ? 'online' : 'walk_in', $table['branch_id'], $visit['id'], $table['id'],
                      $source === 'qr' ? null : $staffId, $ref, $now]);
        insertOrderItems($oid, $quote['lines']);
    });
}

const DINE_SCAN_FRESH_SECONDS = 7200;   // a scan of the table's card lets this phone order for 2 hours

// A phone scans a table's card (t.php). It joins the table's open bill, if there is one, and remembers when it scanned.
function tableScan(array $session, array $table, int $nowTs): array {
    $v = currentVisit((int)$table['id']);
    return [
        'table_id'    => (int)$table['id'],
        'visit_token' => $v && in_array($v['status'], ['open', 'bill_requested'], true) ? $v['visit_token'] : null,
        'scanned_at'  => $nowTs,
    ];
}

// The customer's phone sends an order from the table. $session is what t.php stored: table_id, visit_token, scanned_at.
// Returns the updated session and the JSON reply. The visit token stays in the session, never in the reply.
function tableOrderHandle(array $session, array $body, string $now): array {
    $tableId = (int)($session['table_id'] ?? 0);
    $scan    = ['session' => array_merge($session, ['visit_token' => null, 'scanned_at' => null]), 'response' => ['success' => false, 'error' => 'Scan the QR code on your table to order.']];
    if (!$tableId) return $scan;
    $token = (string)($session['visit_token'] ?? '');
    $valid = $token !== '' && ($v = visitByToken($token)) && (int)$v['table_id'] === $tableId;
    if (!$valid) {
        // A bill that has closed, or no recent scan: the phone must scan the card again (an old phone can't order from home)
        $fresh = !empty($session['scanned_at']) && strtotime($now) - (int)$session['scanned_at'] < DINE_SCAN_FRESH_SECONDS;
        if ($token !== '' || !$fresh) return $scan;
        $cur = currentVisit($tableId);   // another phone at this table started the bill after this phone scanned
        $session['visit_token'] = $cur && in_array($cur['status'], ['open', 'bill_requested'], true) ? $cur['visit_token'] : null;
    }
    try {
        $r = placeTableRound(['cart' => $body['cart'] ?? [], 'client_ref' => (string)($body['client_ref'] ?? '')], $tableId, 'qr', null, $session['visit_token'] ?? null, $now);
        $session['visit_token'] = $r['visit_token'];
        return ['session' => $session, 'response' => ['success' => true, 'order_id' => $r['order_id'], 'visit_id' => $r['visit_id'], 'status' => $r['status']]];
    } catch (DineError | OrderError $e) {
        return ['session' => $session, 'response' => ['success' => false, 'error' => $e->getMessage()]];
    }
}

// ── The bill ─────────────────────────────────────────────
function visitRounds(int $visitId): array {
    $s = db()->prepare("SELECT * FROM orders WHERE visit_id = ? AND status <> 'rejected' ORDER BY placed_at, id");
    $s->execute([$visitId]);
    return $s->fetchAll();
}

function visitTaxRate(string $payMethod): float {
    return isTaxEnabled() ? (float)getTaxRate($payMethod)['rate'] : 0.0;
}

function visitBill(int $visitId, string $payMethod, float $tip = 0): array {
    if (!in_array($payMethod, DINE_PAY_METHODS, true)) throw new DineError('Pick how the bill is paid.');
    $visit  = getVisit($visitId);
    if (!$visit) throw new DineError('Table visit not found.');
    $rounds = visitRounds($visitId);
    $sub    = round(array_sum(array_map(fn($o) => (float)$o['subtotal'], $rounds)), 2);
    $disc   = round(min($sub, array_sum(array_map(fn($o) => (float)$o['discount'], $rounds))), 2);
    $rate   = visitTaxRate($payMethod);
    $tax    = round(($sub - $disc) * $rate / 100);
    $tip    = max(0, round($tip, 2));
    return ['rounds' => $rounds, 'subtotal' => $sub, 'discount' => $disc, 'tax_rate' => $rate, 'tax_amount' => (float)$tax,
            'tip' => $tip, 'total' => round($sub - $disc + $tax + $tip, 2), 'estimate' => $visit['status'] !== 'closed'];
}

// Tips are on the food after discounts, never on tax. A tip can't be more than the food bill (stops a typo like 5000 for 500).
function tipAmount(float $base, string $choice, float $other): float {
    if ($choice === '5' || $choice === '10') return (float)round($base * (int)$choice / 100);
    if ($choice === 'other') {
        $tip = max(0.0, (float)round($other));
        if ($tip > $base) throw new DineError('A tip cannot be more than the food bill (Rs ' . number_format($base) . ').');
        return $tip;
    }
    return 0.0;
}

function requestBill(string $visitToken, ?string $now = null): void {
    $v = visitByToken($visitToken);
    if (!$v) throw new DineError('This table\'s bill is already closed.');
    if ($v['status'] === 'open') {
        db()->prepare("UPDATE table_visits SET status = 'bill_requested', bill_requested_at = ? WHERE id = ?")->execute([$now ?? date('Y-m-d H:i:s'), $v['id']]);
    }
}

// The customer says they paid by transfer. The cashier checks the money arrived before closing the table.
function claimTransfer(string $visitToken, string $method, string $ref, float $tip): void {
    $v = visitByToken($visitToken);
    if (!$v) throw new DineError('This table\'s bill is already closed.');
    if (!in_array($method, ['bank_transfer', 'raast', 'jazzcash', 'easypaisa'], true)) throw new DineError('Pick how you paid.');
    $ref = trim($ref);
    if (mb_strlen($ref) < 4 || mb_strlen($ref) > 40) throw new DineError('Enter the transaction ID from your payment.');
    db()->prepare("UPDATE table_visits SET transfer_method = ?, transfer_ref = ?, tip_amount = ?, transfer_status = 'claimed', status = 'bill_requested', bill_requested_at = COALESCE(bill_requested_at, NOW()) WHERE id = ?")
        ->execute([$method, $ref, max(0, round($tip, 2)), $v['id']]);
}

// Which pay method a claimed transfer closes with (wallets count as JazzCash for tax and reports)
function transferPayMethod(?string $method): string {
    return in_array($method, ['jazzcash', 'easypaisa'], true) ? 'jazzcash' : 'bank_transfer';
}

// ── Closing ──────────────────────────────────────────────
// Shares the bill's tax out over its rounds so they add up to the bill exactly (rounding each round on its own can be
// a few rupees off). The leftover rupees go on the biggest round.
function writeRoundTaxes(array $bill): void {
    $rounds = $bill['rounds'];
    if (!$rounds) return;
    $taxes = [];
    $big = 0;
    foreach ($rounds as $i => $o) {
        $base = (float)$o['subtotal'] - (float)$o['discount'];
        $taxes[$i] = (float)round($base * $bill['tax_rate'] / 100);
        if ($base > (float)$rounds[$big]['subtotal'] - (float)$rounds[$big]['discount']) $big = $i;
    }
    $taxes[$big] += (float)$bill['tax_amount'] - array_sum($taxes);
    $upd = db()->prepare('UPDATE orders SET tax_amount = ?, total = ? WHERE id = ?');
    foreach ($rounds as $i => $o) {
        $upd->execute([$taxes[$i], (float)$o['subtotal'] - (float)$o['discount'] + $taxes[$i], $o['id']]);
    }
}
// $drawer: the closing cashier's drawer (branch). Cash goes where the money was actually taken.
function closeVisit(int $visitId, string $payMethod, float $tip, ?int $cashierId, string $now, ?string $clientRef = null, ?int $drawer = null): array {
    if (!in_array($payMethod, DINE_PAY_METHODS, true)) throw new DineError('Pick how the bill is paid.');
    db()->beginTransaction();
    try {
        $s = db()->prepare('SELECT * FROM table_visits WHERE id = ? FOR UPDATE');
        $s->execute([$visitId]);
        $visit = $s->fetch();
        if (!$visit) throw new DineError('Table visit not found.');
        if ($clientRef && $visit['client_ref'] === $clientRef && $visit['status'] === 'closed') {
            db()->commit();
            // A retry of the same close. If the first try stopped after saving the bill, finish it now:
            // rounds served and the cash in the drawer (both are safe to repeat).
            $bill = visitBill($visitId, $visit['pay_method'], (float)$visit['tip_amount']);
            foreach ($bill['rounds'] as $o) if ($o['status'] !== 'delivered') changeOrderStatus($o['id'], 'delivered');
            if ($visit['pay_method'] === 'cod') recordVisitCash($visit, $visit['closed_at'], $drawer);
            return $bill;
        }
        if (!in_array($visit['status'], ['open', 'bill_requested'], true)) throw new DineError('This table\'s bill is already closed.');
        $bill = visitBill($visitId, $payMethod, $tip);
        if (!$bill['rounds']) throw new DineError('There is nothing on this bill yet.');
        if ($bill['tip'] > $bill['subtotal'] - $bill['discount']) throw new DineError('A tip cannot be more than the food bill.');
        // Never charge for an order nobody accepted
        if (array_filter($bill['rounds'], fn($o) => $o['status'] === 'pending')) throw new DineError('Accept or reject the waiting order first.');
        db()->prepare("UPDATE table_visits SET status = 'closed', closed_at = ?, closed_by = ?, pay_method = ?, subtotal = ?, discount = ?, tax_amount = ?, tip_amount = ?, total = ?, client_ref = ?,
                       transfer_status = IF(transfer_status = 'claimed', 'confirmed', transfer_status) WHERE id = ?")
            ->execute([$now, $cashierId, $payMethod, $bill['subtotal'], $bill['discount'], $bill['tax_amount'], $bill['tip'], $bill['total'], $clientRef, $visitId]);
        // Each round now carries its share of the tax at the rate that was actually paid
        db()->prepare('UPDATE orders SET payment_method = ?, payment_status = "paid" WHERE visit_id = ? AND status <> "rejected"')->execute([$payMethod, $visitId]);
        writeRoundTaxes($bill);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    // Served: points and stock work as for any delivered order. Visit orders never count as drawer cash on their own.
    foreach ($bill['rounds'] as $o) changeOrderStatus($o['id'], 'delivered');
    if ($payMethod === 'cod') recordVisitCash(getVisit($visitId), $now, $drawer);
    completeBookingFor($visitId);
    return $bill;
}

// A booking seated in this visit is done once its bill is closed or the table is cleared
function completeBookingFor(int $visitId): void {
    db()->prepare("UPDATE reservations SET status = 'completed' WHERE visit_id = ? AND status = 'seated'")->execute([$visitId]);
}

// ── Website dine-in requests ─────────────────────────────
function reserveTable(int $tableId, string $orderId, string $now): int {
    db()->beginTransaction();
    try {
        $s = db()->prepare('SELECT * FROM dine_tables WHERE id = ? AND active = 1 FOR UPDATE');
        $s->execute([$tableId]);
        $table = $s->fetch();
        if (!$table) throw new DineError('That table is not available.');
        if (currentVisit($tableId, true)) throw new DineError('That table is not free.');
        $s = db()->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $s->execute([$orderId]);
        $order = $s->fetch();
        if (!$order || $order['order_type'] !== 'dine_in' || $order['visit_id'] || !in_array($order['status'], ['pending', 'pre_order'], true)) {
            throw new DineError('This order can\'t be given a table.');
        }
        // Paid in advance (bank transfer at checkout): it stays its own order so it is never charged again
        if ($order['payment_method'] !== 'cod') throw new DineError('This order was paid online. Accept it like a pickup order and seat the customer.');
        db()->prepare("INSERT INTO table_visits (table_id, branch_id, status, visit_token, opened_at, reserved_name, reserved_phone, reserved_for) VALUES (?,?,'reserved',?,?,?,?,?)")
            ->execute([$tableId, $table['branch_id'], newToken(), $now, $order['customer_name'] ?: $order['guest_name'], $order['customer_phone'] ?: $order['guest_phone'], $order['scheduled_for']]);
        $visitId = (int)db()->lastInsertId();
        db()->prepare('UPDATE orders SET visit_id = ?, table_id = ? WHERE id = ?')->execute([$visitId, $tableId, $orderId]);
        db()->commit();
        return $visitId;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

// Staff accept a table order (QR, or a website request after the call): it goes to the kitchen,
// and a reserved table now counts as seated
function acceptTableRound(string $orderId): bool {
    $done = changeOrderStatus($orderId, 'preparing');
    $s = db()->prepare('SELECT visit_id FROM orders WHERE id = ?');
    $s->execute([$orderId]);
    if ($vid = (int)$s->fetchColumn()) db()->prepare("UPDATE table_visits SET status = 'open' WHERE id = ? AND status = 'reserved'")->execute([$vid]);
    return $done;
}

function releaseReservation(int $visitId): void {
    db()->prepare("UPDATE table_visits SET status = 'cancelled' WHERE id = ? AND status = 'reserved'")->execute([$visitId]);
}

// ── Cancelling (cashier or owner only, always with a reason) ──
function checkCanceller(string $reason, string $by): string {
    if (!preg_match('/^(cashier:\d+|owner)$/', $by)) throw new DineError('Only the cashier or owner can cancel.');
    $reason = trim($reason);
    if ($reason === '') throw new DineError('Say why it is being cancelled.');
    return mb_substr($reason, 0, 160);
}

// Recomputes one order's money after items were cancelled. Deal discounts are kept, never more than what is left.
function repriceOrder(string $orderId, string $reason, string $by): void {
    $s = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $s->execute([$orderId]);
    $o = $s->fetch();
    $s = db()->prepare('SELECT COALESCE(SUM(item_total), 0), COUNT(*) FROM order_items WHERE order_id = ? AND cancelled_at IS NULL');
    $s->execute([$orderId]);
    [$sub, $left] = $s->fetch(PDO::FETCH_NUM);
    $sub  = (float)$sub;
    $disc = min((float)$o['discount'], $sub);
    $tax  = round(($sub - $disc) * visitTaxRate($o['payment_method']) / 100);
    db()->prepare('UPDATE orders SET subtotal = ?, discount = ?, tax_amount = ?, total = ? WHERE id = ?')->execute([$sub, $disc, $tax, $sub - $disc + $tax, $orderId]);
    if (!(int)$left) {
        if (!in_array($o['status'], ['delivered', 'rejected'], true)) changeOrderStatus($orderId, 'rejected');
        else db()->prepare("UPDATE orders SET status = 'rejected' WHERE id = ?")->execute([$orderId]);
        db()->prepare('UPDATE orders SET cancel_reason = ?, cancelled_by = ? WHERE id = ?')->execute([$reason, $by, $orderId]);
    }
}

// A closed bill that changes is re-frozen, and a cash bill's difference comes out of today's drawer
function refreezeVisit(?int $visitId, string $now): void {
    if (!$visitId) return;
    $v = getVisit($visitId);
    if (!$v || $v['status'] !== 'closed') return;
    $bill = visitBill($visitId, $v['pay_method'], (float)$v['tip_amount']);
    db()->prepare('UPDATE table_visits SET subtotal = ?, discount = ?, tax_amount = ?, total = ? WHERE id = ?')
        ->execute([$bill['subtotal'], $bill['discount'], $bill['tax_amount'], $bill['total'], $visitId]);
    writeRoundTaxes($bill);
    $diff = round((float)$v['total'] - $bill['total'], 2);
    if ($v['pay_method'] === 'cod' && $diff > 0) reverseVisitCash($v, $diff, $now);
}

// A table whose bill has nothing left on it (its orders were all rejected or cancelled) is free again
function freeIfEmpty(?int $visitId): void {
    if (!$visitId) return;
    $v = getVisit($visitId);
    if (!$v || !in_array($v['status'], ['reserved', 'open', 'bill_requested'], true)) return;
    if (!visitRounds($visitId)) {
        db()->prepare("UPDATE table_visits SET status = 'cancelled', closed_at = NOW() WHERE id = ?")->execute([$visitId]);
    }
}

// The cashier or owner frees a table that has nothing on its bill (for example after a mistake or a lost order)
function clearVisit(int $visitId, string $by): void {
    if (!preg_match('/^(cashier:\d+|owner)$/', $by)) throw new DineError('Only the cashier or owner can clear a table.');
    $v = getVisit($visitId);
    if (!$v || !in_array($v['status'], ['open', 'bill_requested'], true)) throw new DineError('This table is not seated.');
    if (visitRounds($visitId)) throw new DineError('This table has food on its bill. Close the bill, or cancel its orders first.');
    db()->prepare("UPDATE table_visits SET status = 'cancelled', closed_at = NOW() WHERE id = ?")->execute([$visitId]);
    completeBookingFor($visitId);
}

function cancelItem(int $orderItemId, string $reason, string $by): void {
    $reason = checkCanceller($reason, $by);
    $s = db()->prepare('SELECT oi.*, o.visit_id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.id = ?');
    $s->execute([$orderItemId]);
    $item = $s->fetch();
    if (!$item) throw new DineError('Item not found.');
    if (!$item['visit_id']) throw new DineError('Only table orders can be cancelled here.');
    if ($item['cancelled_at']) throw new DineError('That item is already cancelled.');
    db()->prepare('UPDATE order_items SET cancelled_at = NOW(), cancel_reason = ? WHERE id = ?')->execute([$reason . ' (' . $by . ')', $orderItemId]);
    repriceOrder($item['order_id'], $reason, $by);
    refreezeVisit($item['visit_id'] ? (int)$item['visit_id'] : null, date('Y-m-d H:i:s'));
    freeIfEmpty($item['visit_id'] ? (int)$item['visit_id'] : null);
}

function cancelRound(string $orderId, string $reason, string $by): void {
    $reason = checkCanceller($reason, $by);
    $s = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $s->execute([$orderId]);
    $o = $s->fetch();
    if (!$o) throw new DineError('Order not found.');
    if (!$o['visit_id']) throw new DineError('Only table orders can be cancelled here.');
    if ($o['status'] === 'rejected') throw new DineError('That order is already cancelled.');
    db()->prepare('UPDATE order_items SET cancelled_at = NOW(), cancel_reason = ? WHERE order_id = ? AND cancelled_at IS NULL')->execute([$reason . ' (' . $by . ')', $orderId]);
    repriceOrder($orderId, $reason, $by);
    refreezeVisit($o['visit_id'] ? (int)$o['visit_id'] : null, date('Y-m-d H:i:s'));
    freeIfEmpty($o['visit_id'] ? (int)$o['visit_id'] : null);
}

// ── Tables view (cashier and waiters) ────────────────────
// Every active table at a branch with what staff need to see. Never includes a visit token: that is the customer's key.
function cashierTablesList(int $branch, ?string $now = null): array {
    $nowTs = strtotime($now ?? date('Y-m-d H:i:s'));
    $where = $branch ? 'AND (t.branch_id = ' . (int)$branch . ' OR t.branch_id IS NULL)' : '';
    $rows  = db()->query("SELECT t.id, t.name, t.seats, t.area_id, a.name AS area_name, a.sort_order AS area_sort
                          FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id
                          WHERE t.active = 1 $where ORDER BY a.sort_order IS NULL, a.sort_order, a.name, t.sort_order, t.id")->fetchAll();
    $waiters = array_column(db()->query("SELECT id, name FROM salesmen")->fetchAll(), 'name', 'id');
    $areas = [];
    foreach ($rows as $t) {
        $v = currentVisit((int)$t['id']);
        $row = ['id' => (int)$t['id'], 'name' => $t['name'], 'seats' => (int)$t['seats'], 'state' => 'free', 'visit_id' => null,
                'minutes' => 0, 'bill' => 0.0, 'waiter' => '', 'waiter_id' => null, 'pending' => 0, 'transfer' => null, 'reserved' => null, 'bill_wait' => 0];
        if ($v) {
            $rounds  = visitRounds((int)$v['id']);
            $waiting = array_filter($rounds, fn($o) => in_array($o['status'], ['pending', 'preparing', 'on_the_way'], true) && !$o['served_at']);
            $row['visit_id']  = (int)$v['id'];
            $row['minutes']   = max(0, (int)floor(($nowTs - strtotime($v['opened_at'])) / 60));
            $row['bill']      = $rounds ? visitBill((int)$v['id'], 'cod')['total'] : 0.0;
            $row['waiter_id'] = $v['waiter_id'] ? (int)$v['waiter_id'] : null;
            $row['waiter']    = $v['waiter_id'] ? ($waiters[$v['waiter_id']] ?? '') : '';
            $row['pending']   = count(array_filter($rounds, fn($o) => $o['status'] === 'pending'));
            $row['state']     = $v['status'] === 'reserved' ? 'reserved' : ($v['status'] === 'bill_requested' ? 'bill_requested' : ($waiting ? 'waiting' : 'seated'));
            if ($v['status'] === 'bill_requested' && $v['bill_requested_at']) $row['bill_wait'] = max(0, (int)floor(($nowTs - strtotime($v['bill_requested_at'])) / 60));
            if ($v['transfer_status'] === 'claimed') $row['transfer'] = ['method' => $v['transfer_method'], 'ref' => $v['transfer_ref'], 'tip' => (float)$v['tip_amount']];
            if ($v['status'] === 'reserved') $row['reserved'] = ['name' => $v['reserved_name'], 'phone' => $v['reserved_phone'], 'for' => $v['reserved_for']];
        }
        $key = $t['area_id'] ? (int)$t['area_id'] : 0;
        $areas[$key] ??= ['id' => $key, 'name' => $t['area_name'] ?: 'Tables', 'tables' => []];
        $areas[$key]['tables'][] = $row;
    }
    return array_values($areas);
}

// A website dine-in order that needs staff to save a table before it can be accepted. Paid-online orders are accepted
// like pickup, and orders placed before dine-in was installed (setting dine_since) keep working the old way.
function isTableRequest(array $order): bool {
    return ($order['order_type'] ?? '') === 'dine_in' && empty($order['visit_id']) && ($order['payment_method'] ?? '') === 'cod'
        && (string)$order['placed_at'] >= dineSetting('dine_since', '2000-01-01 00:00:00');
}

// Website dine-in orders waiting for staff to save a table
function cashierRequests(int $branch): array {
    $where = $branch ? 'AND (branch_id = ' . (int)$branch . ' OR branch_id IS NULL)' : '';
    $s = db()->prepare("SELECT id, COALESCE(NULLIF(customer_name,''), guest_name) AS name, COALESCE(NULLIF(customer_phone,'—'), guest_phone) AS phone, total, scheduled_for, placed_at
                        FROM orders WHERE order_type = 'dine_in' AND visit_id IS NULL AND status IN ('pending','pre_order') AND payment_method = 'cod'
                        AND placed_at >= GREATEST(NOW() - INTERVAL 2 DAY, ?) $where ORDER BY placed_at");
    $s->execute([dineSetting('dine_since', '2000-01-01 00:00:00')]);
    return $s->fetchAll();
}

// One table's visit in detail for the cashier: rounds with their items (ids for cancelling)
function visitDetail(int $visitId): array {
    $v = getVisit($visitId);
    if (!$v) throw new DineError('Table visit not found.');
    $rounds = [];
    $s = db()->prepare('SELECT * FROM orders WHERE visit_id = ? ORDER BY placed_at, id');
    $s->execute([$visitId]);
    foreach ($s->fetchAll() as $o) {
        $q = db()->prepare('SELECT id, qty, item_name, item_total, cancelled_at, cancel_reason FROM order_items WHERE order_id = ? ORDER BY id');
        $q->execute([$o['id']]);
        $rounds[] = ['id' => $o['id'], 'status' => $o['status'], 'served' => (bool)$o['served_at'], 'source' => $o['order_source'] === 'online' ? 'QR' : 'Staff',
                     'placed_at' => $o['placed_at'], 'cancel_reason' => $o['cancel_reason'], 'items' => $q->fetchAll()];
    }
    $t = getTable((int)$v['table_id']);
    return ['visit_id' => $visitId, 'table' => $t['name'] ?? '', 'status' => $v['status'], 'waiter_id' => $v['waiter_id'] ? (int)$v['waiter_id'] : null,
            'transfer' => $v['transfer_status'] === 'claimed' ? ['method' => $v['transfer_method'], 'ref' => $v['transfer_ref'], 'tip' => (float)$v['tip_amount']] : null,
            'rounds' => $rounds];
}

// ── Owner: warnings and today's numbers ──────────────────
// Dashboard "Needs attention" rows, in its [tone, text, link, button] shape
function dineNeeds(string $now): array {
    $needs = [];
    foreach (db()->query("SELECT v.id, t.name FROM table_visits v JOIN dine_tables t ON t.id = v.table_id WHERE v.transfer_status = 'claimed' AND v.status IN ('open','bill_requested') ORDER BY v.id LIMIT 5") as $r) {
        $needs[] = ['', 'Transfer to confirm · ' . $r['name'], '../cashier/pos.php', 'Check'];
    }
    $s = db()->prepare("SELECT t.name, v.bill_requested_at FROM table_visits v JOIN dine_tables t ON t.id = v.table_id
                        WHERE v.status = 'bill_requested' AND v.transfer_status <> 'claimed' AND v.bill_requested_at <= ? ORDER BY v.bill_requested_at LIMIT 5");
    $s->execute([date('Y-m-d H:i:s', strtotime($now) - 600)]);
    foreach ($s->fetchAll() as $r) {
        $mins = (int)floor((strtotime($now) - strtotime($r['bill_requested_at'])) / 60);
        $needs[] = ['bad', $r['name'] . ' asked for the bill ' . $mins . ' min ago', '../cashier/pos.php', 'Open'];
    }
    return $needs;
}

// Today's dine-in: paid visits only (open tables are not sales yet)
function dineToday(?int $branch, string $date): array {
    $where = "v.status = 'closed' AND DATE(v.closed_at) = ?" . ($branch ? ' AND (v.branch_id = ' . (int)$branch . ' OR v.branch_id IS NULL)' : '');
    $s = db()->prepare("SELECT v.*, t.name AS table_name, COALESCE(a.name, 'No area') AS area_name FROM table_visits v
                        JOIN dine_tables t ON t.id = v.table_id LEFT JOIN dine_areas a ON a.id = t.area_id WHERE $where");
    $s->execute([$date]);
    $out = ['visits' => 0, 'sales' => 0.0, 'tips' => 0.0, 'avg_minutes' => 0, 'by_area' => [], 'by_table' => []];
    $mins = 0;
    foreach ($s->fetchAll() as $v) {
        $food = (float)$v['subtotal'] - (float)$v['discount'];
        $out['visits']++;
        $out['sales'] += $food;
        $out['tips']  += (float)$v['tip_amount'];
        $mins += max(0, (strtotime($v['closed_at']) - strtotime($v['opened_at'])) / 60);
        $out['by_area'][$v['area_name']]   = ($out['by_area'][$v['area_name']] ?? 0) + $food;
        $out['by_table'][$v['table_name']] = ($out['by_table'][$v['table_name']] ?? 0) + $food;
    }
    $out['sales'] = round($out['sales'], 2);
    $out['tips']  = round($out['tips'], 2);
    $out['avg_minutes'] = $out['visits'] ? (int)round($mins / $out['visits']) : 0;
    arsort($out['by_area']); arsort($out['by_table']);
    return $out;
}

// ── Waiters ──────────────────────────────────────────────
// A waiter signs in on their phone with phone number + 4-digit PIN, only if the owner switched phone login on
function waiterLogin(string $phone, string $pin): ?array {
    $digits = preg_replace('/\D/', '', $phone);
    if ($digits === '' || !preg_match('/^\d{4}$/', $pin)) return null;
    $rows = db()->query("SELECT * FROM salesmen WHERE staff_type IN ('waiter', 'salesman') AND active = 1 AND phone_login = 1 AND pin_hash IS NOT NULL")->fetchAll();
    foreach ($rows as $w) {
        if (preg_replace('/\D/', '', (string)$w['phone']) === $digits && password_verify($pin, $w['pin_hash'])) return $w;
    }
    return null;
}
// Checked on every waiter request: a waiter the owner switched off (or whose phone login was turned off) is signed out
function waiterSessionValid(int $waiterId): bool {
    $s = db()->prepare("SELECT COUNT(*) FROM salesmen WHERE id = ? AND staff_type IN ('waiter', 'salesman') AND active = 1 AND phone_login = 1");
    $s->execute([$waiterId]);
    return (bool)$s->fetchColumn();
}

// Commission only while the owner has switched it on. Fixed: per paid visit. Percent: of food after discounts.
function waiterCommission(array $waiter, string $from, string $to): float {
    if (dineSetting('waiter_commission_enabled', '0') !== '1') return 0.0;
    $type = $waiter['commission_type'] ?? 'none';
    if ($type === 'none') return 0.0;
    $s = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(subtotal - discount), 0) base FROM table_visits WHERE waiter_id = ? AND status = 'closed' AND closed_at BETWEEN ? AND ?");
    $s->execute([$waiter['id'], $from, $to]);
    $row = $s->fetch();
    $value = (float)$waiter['commission_value'];
    return round($type === 'percent' ? (float)$row['base'] * $value / 100 : (int)$row['n'] * $value, 2);
}

function waiterTips(int $waiterId, string $from, string $to): float {
    $s = db()->prepare("SELECT COALESCE(SUM(tip_amount), 0) FROM table_visits WHERE waiter_id = ? AND status = 'closed' AND closed_at BETWEEN ? AND ?");
    $s->execute([$waiterId, $from, $to]);
    return round((float)$s->fetchColumn(), 2);
}
