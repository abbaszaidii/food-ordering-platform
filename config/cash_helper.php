<?php
// config/cash_helper.php — Cash-up: shifts, the drawer ledger, rider and salesman cash, commission.
// Every cash movement into a branch drawer is a row in cash_entries, written when the money lands and filed
// under the shift open then. Rider and salesman balances are always worked out from orders minus handovers.
// Times are passed in as 'Y-m-d H:i:s' strings so the rules can be tested.

class CashError extends Exception {}

// Branch 0 is "the shop" when a restaurant has no branches
function drawerOf(?int $branchId): int {
    return $branchId ?: 0;
}

// $lock (inside a transaction) holds the row so a close can't happen between finding the shift and writing to it
function openShiftAt(int $branch, bool $lock = false): ?array {
    $s = db()->prepare('SELECT * FROM cash_shifts WHERE branch_id = ? AND closed_at IS NULL ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$branch]);
    return $s->fetch() ?: null;
}

function lastCounted(int $branch): ?float {
    $s = db()->prepare('SELECT counted FROM cash_shifts WHERE branch_id = ? AND closed_at IS NOT NULL ORDER BY closed_at DESC, id DESC LIMIT 1');
    $s->execute([$branch]);
    $v = $s->fetchColumn();
    return $v === false || $v === null ? null : (float)$v;
}

function shiftAt(int $branch, string $at, bool $lock = false): ?array {
    $s = db()->prepare('SELECT * FROM cash_shifts WHERE branch_id = ? AND opened_at <= ? AND (closed_at IS NULL OR closed_at > ?) ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$branch, $at, $at]);
    return $s->fetch() ?: null;
}

// Locks the branch's shifts so two cashiers can't open or close at the same moment
function lockBranchShifts(int $branch): void {
    db()->prepare('SELECT id FROM cash_shifts WHERE branch_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE')->execute([$branch]);
}

function inCashTransaction(callable $fn) {
    $own = !db()->inTransaction();
    if ($own) db()->beginTransaction();
    try {
        $out = $fn();
        if ($own) db()->commit();
        return $out;
    } catch (Throwable $e) {
        if ($own && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function openShift(int $branch, int $cashierId, float $float, string $now): int {
    if ($float < 0) throw new CashError('The opening cash cannot be negative.');
    return inCashTransaction(function () use ($branch, $cashierId, $float, $now) {
        lockBranchShifts($branch);
        if (openShiftAt($branch)) throw new CashError('A shift is already open at this branch.');
        db()->prepare('INSERT INTO cash_shifts (branch_id, opened_by, opened_at, opening_float) VALUES (?,?,?,?)')
            ->execute([$branch, $cashierId, $now, round($float, 2)]);
        // Cash that landed while no shift was open is already in the drawer, so it is part of this opening count
        return (int)db()->lastInsertId();
    });
}

// Where an order's cash goes: nowhere, a drawer now, a drawer when delivered, a rider, or a salesman
function cashDestination(array $order): string {
    // Table orders are paid as one bill when the table closes (recordVisitCash), never on their own
    if (!empty($order['visit_id'])) return 'none';
    if (($order['payment_method'] ?? '') !== 'cod' || ($order['order_source'] ?? '') === 'foodpanda') return 'none';
    if (($order['order_source'] ?? '') === 'car') return 'salesman';
    if (($order['order_source'] ?? '') === 'walk_in') return 'drawer_now';
    if (!empty($order['rider_id'])) return 'rider';
    return 'drawer_on_delivery';
}

function addCashEntry(int $branch, ?int $shiftId, string $kind, float $amount, ?string $orderId, ?string $note, ?int $by, ?string $clientRef, string $now): void {
    db()->prepare('INSERT INTO cash_entries (branch_id, shift_id, kind, order_id, order_key, amount, note, created_by, client_ref, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$branch, $shiftId, $kind, $orderId, $kind === 'order' ? $orderId : null, round($amount, 2), $note, $by, $clientRef, $now]);
}

// Files an order's cash under the shift whose drawer it went into. Lands once per order, however often it is called.
// - Shift open at that time: it counts towards that shift's expected cash.
// - That shift has closed since (an offline order uploaded late): the money was in its drawer when it was counted,
//   so it is noted on that shift to explain its "over", and never added to a later cashier.
// - No shift open at that time: the money was in the drawer before the next opening count, which already includes it.
function recordOrderCash(array $order, string $at): void {
    if (!in_array(cashDestination($order), ['drawer_now', 'drawer_on_delivery'], true)) return;
    inCashTransaction(function () use ($order, $at) {
        $branch = drawerOf($order['branch_id'] ? (int)$order['branch_id'] : null);
        $shift  = shiftAt($branch, $at, true);
        $s = db()->prepare("SELECT COUNT(*) FROM cash_entries WHERE order_id = ? AND kind IN ('order','adjustment') AND amount > 0");
        $s->execute([$order['id']]);
        if ($s->fetchColumn()) return;
        $amount = (float)$order['total'];
        if ($shift && $shift['closed_at'] === null) {
            addCashEntry($branch, (int)$shift['id'], 'order', $amount, $order['id'], null, null, null, $at);
        } elseif ($shift) {
            addCashEntry($branch, (int)$shift['id'], 'adjustment', $amount, $order['id'], 'Uploaded after this shift closed; it was in the drawer at the count', null, null, $at);
        } else {
            addCashEntry($branch, null, 'order', $amount, $order['id'], 'Taken while no shift was open; part of the next opening cash', null, null, $at);
        }
    });
}

// A table bill paid in cash lands in the drawer once, under the shift open when it was paid (same rules as orders)
function recordVisitCash(array $visit, string $at, ?int $drawer = null): void {
    inCashTransaction(function () use ($visit, $at, $drawer) {
        $branch = $drawer ?? drawerOf($visit['branch_id'] ? (int)$visit['branch_id'] : null);
        $shift  = shiftAt($branch, $at, true);
        $key    = 'V' . (int)$visit['id'];
        $s = db()->prepare('SELECT COUNT(*) FROM cash_entries WHERE order_key = ?');
        $s->execute([$key]);
        if ($s->fetchColumn()) return;
        $t = db()->prepare('SELECT name FROM dine_tables WHERE id = ?');
        $t->execute([$visit['table_id']]);
        $note = 'Table ' . preg_replace('/^table\s+/i', '', (string)$t->fetchColumn()) . ' bill';
        $shiftId = $shift ? (int)$shift['id'] : null;
        if ($shift && $shift['closed_at'] !== null) $note .= '; paid after this shift closed';
        if (!$shift) $note .= '; paid while no shift was open';
        db()->prepare("INSERT INTO cash_entries (branch_id, shift_id, kind, order_key, amount, note, created_at) VALUES (?,?,'order',?,?,?,?)")
            ->execute([$branch, $shiftId, $key, round((float)$visit['total'], 2), $note, $at]);
    });
}

// Money given back from a table bill that was paid in cash comes out of today's drawer
function reverseVisitCash(array $visit, float $amount, string $now): void {
    inCashTransaction(function () use ($visit, $amount, $now) {
        // The same drawer the bill's cash went into
        $s = db()->prepare('SELECT branch_id FROM cash_entries WHERE order_key = ?');
        $s->execute(['V' . (int)$visit['id']]);
        $found  = $s->fetchColumn();
        $branch = $found !== false ? (int)$found : drawerOf($visit['branch_id'] ? (int)$visit['branch_id'] : null);
        $open   = openShiftAt($branch, true);
        addCashEntry($branch, $open ? (int)$open['id'] : null, 'adjustment', -$amount, null, 'Table bill #' . (int)$visit['id'] . ' reduced after payment', null, null, $now);
    });
}

// Takes a cancelled order's cash back out. A closed shift is never changed: the current one gets an adjustment.
function reverseOrderCash(array $order, string $now): void {
    inCashTransaction(function () use ($order, $now) {
        $s = db()->prepare("SELECT e.*, sh.closed_at FROM cash_entries e LEFT JOIN cash_shifts sh ON sh.id = e.shift_id
                            WHERE e.order_id = ? AND e.kind IN ('order','adjustment') ORDER BY e.id");
        $s->execute([$order['id']]);
        $rows = $s->fetchAll();
        $net = array_sum(array_map(fn($r) => (float)$r['amount'], $rows));
        if ($net <= 0) return;
        $first  = $rows[0];
        $branch = (int)$first['branch_id'];
        $open   = openShiftAt($branch, true);
        if (count($rows) === 1 && $first['shift_id'] && $open && (int)$open['id'] === (int)$first['shift_id']) {
            db()->prepare('DELETE FROM cash_entries WHERE id = ?')->execute([$first['id']]);
            return;
        }
        // The refund comes out of today's drawer
        $from = $first['shift_id'] ? " after shift #{$first['shift_id']} closed" : '';
        addCashEntry($branch, $open ? (int)$open['id'] : null, 'adjustment', -$net, $order['id'], "Order #{$order['id']} cancelled$from", null, null, $now);
    });
}

function cashRefSeen(string $table, string $clientRef): ?int {
    if ($clientRef === '') return null;
    $s = db()->prepare("SELECT id FROM $table WHERE client_ref = ?");
    $s->execute([$clientRef]);
    $id = $s->fetchColumn();
    return $id === false ? null : (int)$id;
}

function paidOut(int $branch, float $amount, string $reason, int $cashierId, string $clientRef, string $now): void {
    if ($amount <= 0) throw new CashError('Enter the amount paid out.');
    if (trim($reason) === '') throw new CashError('Say what the money was for.');
    inCashTransaction(function () use ($branch, $amount, $reason, $cashierId, $clientRef, $now) {
        if (cashRefSeen('cash_entries', $clientRef) !== null) return;
        $shift = openShiftAt($branch, true);
        if (!$shift) throw new CashError('Open a shift first.');
        addCashEntry($branch, (int)$shift['id'], 'paid_out', -$amount, null, mb_substr(trim($reason), 0, 255), $cashierId, $clientRef ?: null, $now);
    });
}

// Money a rider or salesman hands in. To a cashier it goes into the drawer; to the owner it doesn't.
function receiveCash(string $personType, int $personId, float $amount, string $by, ?int $cashierId, ?int $branch, string $clientRef, string $now): int {
    if (!in_array($personType, ['rider', 'salesman'], true)) throw new CashError('Pick who is handing in cash.');
    if (!in_array($by, ['cashier', 'owner'], true)) throw new CashError('Unknown receiver.');
    if ($amount <= 0) throw new CashError('Enter the amount received.');
    $s = db()->prepare($personType === 'rider' ? 'SELECT name FROM riders WHERE id = ?' : 'SELECT name FROM salesmen WHERE id = ?');
    $s->execute([$personId]);
    $name = $s->fetchColumn();
    if ($name === false) throw new CashError('That person was not found.');
    return inCashTransaction(function () use ($personType, $personId, $name, $amount, $by, $cashierId, $branch, $clientRef, $now) {
        if (($seen = cashRefSeen('cash_handovers', $clientRef)) !== null) return $seen;
        // Never more than the person is holding (a second press of "Received by me" must not invent money)
        $held = $personType === 'rider' ? riderCash($personId) : salesmanCash($personId);
        if ($held <= 0.005) throw new CashError($name . ' has no cash to hand in.');
        if ($amount > $held + 0.005) throw new CashError($name . ' is holding Rs ' . number_format($held) . '. You cannot receive more than that.');
        $shiftId = null;
        if ($by === 'cashier') {
            $shift = openShiftAt(drawerOf($branch), true);
            if (!$shift) throw new CashError('Open a shift first.');
            $shiftId = (int)$shift['id'];
        }
        db()->prepare('INSERT INTO cash_handovers (person_type, person_id, amount, received_by, cashier_id, shift_id, client_ref, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$personType, $personId, round($amount, 2), $by, $cashierId, $shiftId, $clientRef ?: null, $now]);
        $id = (int)db()->lastInsertId();
        if ($shiftId) addCashEntry(drawerOf($branch), $shiftId, 'handover', $amount, null, mb_substr("From $name ($personType)", 0, 255), $cashierId, null, $now);
        return $id;
    });
}

// Cash the owner took from riders and salesmen directly (it never goes into a till drawer)
function ownerReceipts(string $from, string $to): array {
    $s = db()->prepare("SELECT h.id, h.person_type, h.person_id, h.amount, h.created_at,
                               COALESCE(CASE WHEN h.person_type = 'rider' THEN r.name ELSE m.name END, '?') AS name
                        FROM cash_handovers h LEFT JOIN riders r ON h.person_type = 'rider' AND r.id = h.person_id
                        LEFT JOIN salesmen m ON h.person_type = 'salesman' AND m.id = h.person_id
                        WHERE h.received_by = 'owner' AND h.created_at BETWEEN ? AND ? ORDER BY h.created_at DESC");
    $s->execute([$from, $to]);
    return $s->fetchAll();
}

function expectedCash(int $shiftId): float {
    $s = db()->prepare('SELECT opening_float + COALESCE((SELECT SUM(amount) FROM cash_entries WHERE shift_id = sh.id), 0) FROM cash_shifts sh WHERE id = ?');
    $s->execute([$shiftId]);
    return round((float)$s->fetchColumn(), 2);
}

function cashStatus(float $difference, float $tolerance): string {
    if (abs($difference) <= $tolerance) return 'ok';
    return $difference < 0 ? 'short' : 'over';
}

function cashTolerance(): float {
    return function_exists('settings') ? (float)(settings()['cash_tolerance'] ?? 50) : 50.0;
}

// The count is submitted first; only then are the expected amount and the difference worked out and frozen
function closeShift(int $shiftId, float $counted, ?array $noteCounts, int $cashierId, string $now): array {
    if ($counted < 0) throw new CashError('The counted cash cannot be negative.');
    return inCashTransaction(function () use ($shiftId, $counted, $noteCounts, $cashierId, $now) {
        $s = db()->prepare('SELECT * FROM cash_shifts WHERE id = ? FOR UPDATE');
        $s->execute([$shiftId]);
        $shift = $s->fetch();
        if (!$shift) throw new CashError('Shift not found.');
        if ($shift['closed_at'] !== null) throw new CashError('This shift is already closed.');
        $expected = expectedCash($shiftId);
        db()->prepare('UPDATE cash_shifts SET closed_by = ?, closed_at = ?, expected = ?, counted = ?, note_counts = ? WHERE id = ?')
            ->execute([$cashierId, $now, $expected, round($counted, 2), $noteCounts ? json_encode($noteCounts) : null, $shiftId]);
        $diff = round($counted - $expected, 2);
        return ['expected' => $expected, 'counted' => round($counted, 2), 'difference' => $diff, 'status' => cashStatus($diff, cashTolerance())];
    });
}

function handedIn(string $type, int $id): float {
    $s = db()->prepare('SELECT COALESCE(SUM(amount), 0) FROM cash_handovers WHERE person_type = ? AND person_id = ?');
    $s->execute([$type, $id]);
    return (float)$s->fetchColumn();
}

// Cash-up counts staff cash from the moment it was installed; older deliveries were settled the old way
function cashTrackingSince(): string {
    $s = db()->prepare("SELECT setting_value FROM settings WHERE setting_key = 'cash_tracking_since'");
    $s->execute();
    return (string)($s->fetchColumn() ?: '2000-01-01 00:00:00');
}

function riderCash(int $riderId): float {
    $s = db()->prepare("SELECT COALESCE(SUM(total), 0) FROM orders WHERE rider_id = ? AND status = 'delivered' AND payment_method = 'cod' AND order_source <> 'foodpanda' AND placed_at >= ?");
    $s->execute([$riderId, cashTrackingSince()]);
    return round((float)$s->fetchColumn() - handedIn('rider', $riderId), 2);
}

function salesmanCash(int $id): float {
    $s = db()->prepare("SELECT COALESCE(SUM(total), 0) FROM orders WHERE salesman_id = ? AND order_source = 'car' AND status <> 'rejected' AND payment_method = 'cod' AND placed_at >= ?");
    $s->execute([$id, cashTrackingSince()]);
    return round((float)$s->fetchColumn() - handedIn('salesman', $id), 2);
}

// Everyone holding (or owed) cash, active or not, optionally for one branch
function peopleHoldingCash(?int $branch): array {
    $out = [];
    foreach (['rider' => 'riders', 'salesman' => 'salesmen'] as $type => $table) {
        foreach (db()->query("SELECT id, name, branch_id FROM $table ORDER BY name") as $p) {
            if ($branch !== null && drawerOf($p['branch_id'] ? (int)$p['branch_id'] : null) !== $branch) continue;
            $amount = $type === 'rider' ? riderCash((int)$p['id']) : salesmanCash((int)$p['id']);
            if (abs($amount) < 0.005) continue;
            $s = db()->prepare('SELECT MAX(created_at) FROM cash_handovers WHERE person_type = ? AND person_id = ?');
            $s->execute([$type, $p['id']]);
            $out[] = ['type' => $type, 'id' => (int)$p['id'], 'name' => $p['name'], 'branch_id' => $p['branch_id'], 'amount' => $amount, 'last_handover_at' => $s->fetchColumn() ?: null];
        }
    }
    return $out;
}

// Dashboard "Needs attention" rows, in its [tone, text, link, button] shape
function cashNeeds(string $now): array {
    $money = fn($n) => 'Rs ' . number_format(abs((float)$n));
    $tol   = cashTolerance();
    $hours = function_exists('settings') ? (int)(settings()['cashup_overdue_hours'] ?? 16) : 16;
    $needs = [];
    $s = db()->prepare('SELECT id, counted - expected AS diff FROM cash_shifts WHERE closed_at IS NOT NULL AND closed_at >= ? AND counted - expected < ? ORDER BY closed_at DESC LIMIT 3');
    $s->execute([date('Y-m-d H:i:s', strtotime($now) - 86400), -$tol]);
    foreach ($s->fetchAll() as $r) $needs[] = ['bad', 'Shift short by ' . $money($r['diff']), 'cashup.php?shift=' . (int)$r['id'], 'Check'];
    $s = db()->prepare('SELECT COUNT(*) FROM cash_shifts WHERE closed_at IS NULL AND opened_at < ?');
    $s->execute([date('Y-m-d H:i:s', strtotime($now) - $hours * 3600)]);
    if ($n = (int)$s->fetchColumn()) $needs[] = ['', 'Cash-up not done' . ($n > 1 ? " at $n branches" : '') . " for over $hours hours", 'cashup.php', 'Open'];
    $open = array_map('intval', db()->query('SELECT branch_id FROM cash_shifts WHERE closed_at IS NULL')->fetchAll(PDO::FETCH_COLUMN));
    foreach (peopleHoldingCash(null) as $p) {
        if ($p['amount'] <= 0 || in_array(drawerOf($p['branch_id'] ? (int)$p['branch_id'] : null), $open, true)) continue;
        $needs[] = ['', $money($p['amount']) . ' still with ' . $p['name'], 'cashup.php', 'Settle'];
    }
    return $needs;
}

// "CAR · LEA-123 · Bilal" for Car orders (kitchen ticket, receipt, rail, Orders page); empty for others
function orderCarLabel(array $order): string {
    if (($order['order_source'] ?? '') !== 'car') return '';
    static $names = [];
    $id = (int)($order['salesman_id'] ?? 0);
    if ($id && !array_key_exists($id, $names)) {
        $s = db()->prepare('SELECT name FROM salesmen WHERE id = ?');
        $s->execute([$id]);
        $names[$id] = (string)$s->fetchColumn();
    }
    return implode(' · ', array_filter(['CAR', (string)($order['car_number'] ?? ''), $names[$id] ?? '']));
}

// "DINE IN · Table 3 · Ground floor · Imran" for table orders (rail, tickets, receipt, Orders page); empty for others.
// The waiter is the table visit's waiter, or whoever placed this round.
function orderTableLabel(array $order): string {
    if (empty($order['table_id'])) return '';
    $s = db()->prepare('SELECT t.name, a.name AS area, COALESCE(w.name, s.name) AS waiter
                        FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id
                        LEFT JOIN table_visits v ON v.id = ? LEFT JOIN salesmen w ON w.id = v.waiter_id
                        LEFT JOIN salesmen s ON s.id = ?
                        WHERE t.id = ?');
    $s->execute([(int)($order['visit_id'] ?? 0), (int)($order['salesman_id'] ?? 0), (int)$order['table_id']]);
    $r = $s->fetch();
    if (!$r) return '';
    return implode(' · ', array_filter(['DINE IN', $r['name'], (string)$r['area'], (string)$r['waiter']]));
}

// Minutes a customer's QR order has waited for staff to accept it (0 once accepted)
function railQrWaitMinutes(array $order, int $now): int {
    if (($order['status'] ?? '') !== 'pending' || empty($order['visit_id']) || ($order['order_source'] ?? '') !== 'online') return 0;
    return max(0, (int)floor(($now - strtotime((string)$order['placed_at'])) / 60));
}

// What the cashier screen may know. Never the expected amount: the count is blind.
function cashierCashStatus(int $branch): array {
    $shift = openShiftAt($branch);
    $here = 'active = 1 AND (branch_id IS NULL OR branch_id = ' . (int)$branch . ($branch === 0 ? ' OR branch_id = 0' : '') . ')';
    $onlySalesmen = " AND staff_type = 'salesman'";   // waiters never hold cash and never take Car orders
    $people = [];
    foreach (['rider' => 'riders', 'salesman' => 'salesmen'] as $type => $table) {
        foreach (db()->query("SELECT id, name FROM $table WHERE $here" . ($type === 'salesman' ? $onlySalesmen : '') . ' ORDER BY name') as $p) {
            $people[] = ['type' => $type, 'id' => (int)$p['id'], 'name' => $p['name'], 'amount' => $type === 'rider' ? riderCash((int)$p['id']) : salesmanCash((int)$p['id'])];
        }
    }
    return [
        'shift_open'    => (bool)$shift,
        'shift_id'      => $shift ? (int)$shift['id'] : null,
        'opened_at'     => $shift['opened_at'] ?? null,
        'opening_float' => $shift ? (float)$shift['opening_float'] : null,
        'default_float' => lastCounted($branch) ?? 0.0,
        'holders'       => peopleHoldingCash($branch),
        'people'        => $people,
        'salesmen'      => db()->query("SELECT id, name FROM salesmen WHERE $here$onlySalesmen ORDER BY name")->fetchAll(),
    ];
}

// Percent: of each Car order's subtotal after discounts (no tax). Fixed: per Car order. Rejected orders never count.
function salesmanCommission(array $salesman, string $from, string $to): float {
    $type = $salesman['commission_type'] ?? 'none';
    if ($type === 'none') return 0.0;
    $s = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(subtotal - discount), 0) base FROM orders
                        WHERE salesman_id = ? AND order_source = 'car' AND status <> 'rejected' AND placed_at BETWEEN ? AND ?");
    $s->execute([$salesman['id'], $from, $to]);
    $row = $s->fetch();
    $value = (float)$salesman['commission_value'];
    return round($type === 'percent' ? (float)$row['base'] * $value / 100 : (int)$row['n'] * $value, 2);
}
