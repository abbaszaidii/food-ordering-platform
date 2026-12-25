<?php
// config/pos_helper.php — Places an order from the cashier screen (live, or uploaded later from offline mode).
// Needs db.php, settings_helper.php, branches_helper.php, deals_helper.php and order_helper.php loaded first.
require_once __DIR__ . '/cash_helper.php';

const POS_SOURCES = ['walk_in', 'whatsapp', 'foodpanda', 'car'];

// Returns the order id. A retry with the same client_ref returns the first order instead of making another,
// even when two uploads of it arrive at the same moment.
function placePosOrder(array $body, int $cashierId, ?int $branchId, string $now): string {
    if (empty($body['cart'])) throw new OrderError('Cart is empty.');
    $clientRef = substr(trim((string)($body['client_ref'] ?? '')), 0, 32) ?: null;
    if (!$clientRef) return placePosOrderOnce($body, null, $cashierId, $branchId, $now);
    $lock = 'ffref:' . $clientRef;
    if (!(int)db()->query('SELECT GET_LOCK(' . db()->quote($lock) . ', 10)')->fetchColumn()) throw new OrderError('This order is already being saved. Try again in a moment.');
    try {
        return placePosOrderOnce($body, $clientRef, $cashierId, $branchId, $now);
    } finally {
        db()->query('SELECT RELEASE_LOCK(' . db()->quote($lock) . ')');
    }
}

function placePosOrderOnce(array $body, ?string $clientRef, int $cashierId, ?int $branchId, string $now): string {
    if ($clientRef) {
        $s = db()->prepare('SELECT * FROM orders WHERE offline_temp_id = ?');
        $s->execute([$clientRef]);
        if ($existing = $s->fetch()) {
            // A retry after the cash write failed: record it now (recordOrderCash never records twice)
            if (cashDestination($existing) === 'drawer_now') recordOrderCash($existing, $existing['placed_at']);
            return (string)$existing['id'];
        }
    }

    // Orders uploaded from offline mode carry the time they were taken and are never refused for a closed drawer
    $offline  = !empty($body['taken_at']);
    $placedAt = $now;
    if ($offline) {
        // The tablet's clock can be wrong. With sent_at (the tablet's time at upload) the order time is
        // "server now minus how long ago it was taken", which cancels any clock offset. Then keep it within
        // the last 7 days and never in the future.
        $taken = strtotime((string)$body['taken_at']);
        $sent  = !empty($body['sent_at']) ? strtotime((string)$body['sent_at']) : false;
        $nowTs = strtotime($now);
        if ($taken !== false) {
            $ts = $sent !== false ? $nowTs - max(0, $sent - $taken) : $taken;
            $placedAt = date('Y-m-d H:i:s', max($nowTs - 7 * 86400, min($nowTs, $ts)));
        }
    }
    // A salesman's own phone (cashier 0) needs no open till: his Car order cash stays with him until he hands it in
    $fromSalesmanPhone = $cashierId === 0 && ($body['order_source'] ?? '') === 'car';
    if (!$offline && !$fromSalesmanPhone && !openShiftAt(drawerOf($branchId))) throw new OrderError('Open a shift before taking orders.');

    // A dine-in order typed by the cashier is a round on its table's bill (the notepad way)
    if (($body['order_source'] ?? '') === 'dine_in') {
        require_once __DIR__ . '/dine_helper.php';
        $tableId = (int)($body['table_id'] ?? 0);
        if (!$tableId || !getTable($tableId)) throw new OrderError('Pick the table for this dine-in order.');
        $waiter = (int)($body['salesman_id'] ?? 0) ?: null;
        try {
            return placeTableRound($body + ['client_ref' => $clientRef], $tableId, 'cashier', $waiter, null, $placedAt)['order_id'];
        } catch (DineError $e) {
            throw new OrderError($e->getMessage());
        }
    }

    $source = in_array($body['order_source'] ?? '', POS_SOURCES, true) ? $body['order_source'] : 'walk_in';
    $salesmanId = null; $carNumber = null;
    if ($source === 'car') {
        $salesmanId = (int)($body['salesman_id'] ?? 0);
        $s = db()->prepare('SELECT id FROM salesmen WHERE id = ? AND active = 1');
        $s->execute([$salesmanId]);
        if (!$salesmanId || !$s->fetchColumn()) throw new OrderError('Pick the salesman who took this car order.');
        $carNumber = strtoupper(trim((string)($body['car_number'] ?? '')));
        if ($carNumber === '' || mb_strlen($carNumber) > 20) throw new OrderError('Enter the car number (up to 20 characters).');
    }

    $custName    = trim((string)($body['customer_name'] ?? '')) ?: ($source === 'car' ? "Car $carNumber" : 'Walk-in Customer');
    $custPhone   = trim((string)($body['customer_phone'] ?? '')) ?: '—';
    $custAddress = trim((string)($body['customer_address'] ?? '')) ?: ($source === 'car' ? 'Car' : 'Walk-in');
    $orderType   = in_array($source, ['walk_in', 'car'], true) ? 'pickup' : 'delivery';

    $quote = quoteOrder(['cart' => $body['cart'], 'payment_method' => $body['payment_method'] ?? 'cod', 'order_type' => 'pickup'], null, 'pos');

    $oid = insertWithOrderId('ORD', function (string $oid) use ($quote, $custName, $custPhone, $custAddress, $source, $orderType, $cashierId, $branchId, $clientRef, $salesmanId, $carNumber, $placedAt) {
        db()->prepare('INSERT INTO orders
            (id,customer_name,customer_phone,customer_address,subtotal,discount,tax_amount,tip_amount,delivery_fee,total,status,pts_earned,
             payment_method,payment_status,guest_name,guest_phone,order_source,order_type,cashier_id,branch_id,offline_temp_id,salesman_id,car_number,placed_at)
            VALUES (?,?,?,?,?,?,?,0,0,?,"preparing",0,?,"paid",?,?,?,?,?,?,?,?,?,?)')
           ->execute([$oid, $custName, $custPhone, $custAddress, $quote['subtotal'], $quote['discount'], $quote['tax_amount'],
                      $quote['total'], $quote['payment_method'], $custName, $custPhone, $source, $orderType, $cashierId ?: null, $branchId, $clientRef,
                      $salesmanId, $carNumber, $placedAt]);
        insertOrderItems($oid, $quote['lines']);
    });

    $s = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $s->execute([$oid]);
    $order = $s->fetch();
    // Paid on the spot at the counter: the cash is in the drawer now. Deliveries count when delivered.
    if (cashDestination($order) === 'drawer_now') recordOrderCash($order, $placedAt);
    return $oid;
}

// A salesman takes a Car order on his own phone (waiter/ screen). It goes straight to the kitchen and the cash stays
// with him until the cashier receives it, exactly like a Car order typed at the till. Cashier id 0 = taken on the phone.
function placeSalesmanCarOrder(array $body, int $salesmanId, ?int $branchId, string $now): string {
    $s = db()->prepare("SELECT COUNT(*) FROM salesmen WHERE id = ? AND staff_type = 'salesman' AND active = 1 AND phone_login = 1");
    $s->execute([$salesmanId]);
    if (!$s->fetchColumn()) throw new OrderError('Only salesmen with phone login can take Car orders here.');
    return placePosOrder(['cart' => $body['cart'] ?? [], 'car_number' => (string)($body['car_number'] ?? ''), 'client_ref' => (string)($body['client_ref'] ?? '')]
        + ['payment_method' => 'cod', 'order_source' => 'car', 'salesman_id' => $salesmanId], 0, $branchId, $now);
}
