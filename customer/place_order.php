<?php
// customer/place_order.php — Place Order (Guest + Registered)
error_reporting(E_ALL);
ini_set('display_errors', 0);
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';

function safeResponse($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

try {
    $raw  = $_POST['payload'] ?? file_get_contents('php://input');
    $body = json_decode((string)$raw, true);
    if (!is_array($body)) safeResponse(['error' => 'Could not read your order. Please refresh and try again.'], 400);

    // ── The owner paused website orders: only orders taken in person for now ──
    if (webOrdersPaused()) safeResponse(['error' => 'Online orders are paused right now. Please visit us or call the restaurant.'], 403);
    if (($body['order_type'] ?? 'delivery') === 'delivery' && deliveryPaused()) safeResponse(['error' => 'Delivery is paused right now. You can choose Pickup instead.'], 403);
    if (($body['order_type'] ?? '') === 'dine_in' && dineInPaused()) safeResponse(['error' => 'Dine-in orders are paused right now. You can choose Pickup instead.'], 403);

    // ── Open, or a valid pre-order slot ───────────────────
    $status       = shopStatus();
    $scheduledFor = null;
    if (!$status['open']) {
        $slots = isPreOrderEnabled() ? getNextOpeningSlots((int)(settings()['preorder_slot_interval'] ?? 30)) : [];
        if (!in_array($body['scheduled_for'] ?? '', array_column($slots, 'value'), true)) {
            safeResponse(['error' => '🔒 ' . $status['message']], 403);
        }
        $scheduledFor = $body['scheduled_for'];
    }

    // ── Customer details ──────────────────────────────────
    $customerId = $_SESSION['customer_id'] ?? null;
    $customer   = null;
    if ($customerId) {
        $s = db()->prepare('SELECT * FROM customers WHERE id = ?');
        $s->execute([$customerId]);
        $customer = $s->fetch() ?: null;
        if (!$customer) $customerId = null;
    }
    $guestName  = trim($body['guest_name']  ?? '') ?: null;
    $guestPhone = trim($body['guest_phone'] ?? '') ?: null;
    if ($customer) {
        $custName  = trim($customer['first_name'] . ' ' . $customer['last_name']);
        $custPhone = $customer['phone'];
    } else {
        if (!$guestName || !$guestPhone) safeResponse(['error' => 'Please enter your name and phone number.'], 400);
        $custName  = $guestName;
        $custPhone = $guestPhone;
    }

    $quote = quoteOrder($body, $customer);

    // ── Stop if the price the customer saw is out of date ─
    if (isset($body['expected_total']) && abs((float)$body['expected_total'] - $quote['total']) >= 1) {
        safeResponse(['error' => 'Your total has changed. Please check it and place your order again.', 'price_changed' => true, 'quote' => $quote], 409);
    }

    // ── Address ───────────────────────────────────────────
    $deliveryAddress = '—';
    if ($quote['order_type'] === 'delivery') {
        $deliveryAddress = trim($body['delivery_address'] ?? '') ?: ($customer['address'] ?? '');
        if (!$deliveryAddress || $deliveryAddress === '—') safeResponse(['error' => 'Please enter a delivery address.'], 400);
    }
    $deliveryNote = trim($body['delivery_note'] ?? '');
    if ($deliveryNote) $deliveryAddress .= ' | Note: ' . $deliveryNote;

    $orderStatus = $scheduledFor ? 'pre_order' : 'pending';

    $oid = insertWithOrderId('#', function (string $oid) use ($quote, $customerId, $custName, $custPhone, $deliveryAddress, $orderStatus, $scheduledFor, $guestName, $guestPhone) {
        db()->prepare('INSERT INTO orders
            (id,customer_id,customer_name,customer_phone,customer_address,subtotal,discount,tax_amount,tip_amount,delivery_fee,total,status,
             pts_earned,pts_redeemed,redeemed_reward,loyalty_discount,promo_used,payment_method,payment_status,guest_name,guest_phone,branch_id,order_type,scheduled_for)
            VALUES (?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,?,?,"pending",?,?,?,?,?)')
           ->execute([$oid, $customerId, $custName, $custPhone, $deliveryAddress, $quote['subtotal'], $quote['discount'], $quote['tax_amount'],
                      $quote['delivery_fee'], $quote['total'], $orderStatus, $quote['pts_earned'], $quote['pts_redeemed'], $quote['redeemed_reward'], $quote['loyalty_discount'],
                      $quote['promo_code'], $quote['payment_method'], $customerId ? null : $guestName, $customerId ? null : $guestPhone,
                      $quote['branch_id'], $quote['order_type'], $scheduledFor]);

        insertOrderItems($oid, $quote['lines']);

        // Points are spent now and returned if the order is cancelled; earned points arrive on delivery.
        if ($customerId !== null && $quote['pts_redeemed'] > 0) {
            $u = db()->prepare('UPDATE customers SET loyalty_pts = loyalty_pts - ? WHERE id = ? AND loyalty_pts >= ?');
            $u->execute([$quote['pts_redeemed'], $customerId, $quote['pts_redeemed']]);
            if ($u->rowCount() !== 1) throw new OrderError('Insufficient loyalty points.');

            $desc = $quote['redeemed_reward']
                ? "Redeemed for {$quote['redeemed_reward']} (Order {$oid})"
                : "Redeemed as discount on Order {$oid}";
            db()->prepare('INSERT INTO loyalty_history (customer_id,type,icon,description,points) VALUES (?,?,?,?,?)')
               ->execute([$customerId, 'spend', '🎁', $desc, -$quote['pts_redeemed']]);
        }
    });

    safeResponse(['success' => true, 'order_id' => $oid, 'total' => $quote['total'], 'pts_earned' => $quote['pts_earned']]);

} catch (OrderError $e) {
    safeResponse(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('FoodFlow place_order: ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    safeResponse(['error' => 'We could not place your order. Please try again.'], 500);
}
