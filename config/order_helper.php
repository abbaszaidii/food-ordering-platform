<?php
// config/order_helper.php — The one place that prices orders and changes their status.
// Requires db(), settings helpers, branches helper and deals helper.

class OrderError extends RuntimeException {}
require_once __DIR__ . '/cash_helper.php';

// ── Loyalty rewards offered at checkout ───────────────────
// The owner sets them in Settings › Loyalty: points needed, which menu categories the free item comes from, and the
// most the reward pays (above it the customer pays the difference). The customer picks the actual item at checkout.
function loyaltyRewardTiers(): array {
    try {
        $rows = db()->query('SELECT * FROM loyalty_rewards WHERE active = 1 ORDER BY sort_order, points, id')->fetchAll();
    } catch (PDOException $e) {
        $rows = [];   // a site that has not run migration 005 yet
    }
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'pts' => (int)$r['points'], 'label' => $r['name'],
        'categories' => array_values(array_filter(array_map('trim', explode(',', (string)$r['categories'])), 'strlen')),
        'max_value' => $r['max_value'] !== null ? (float)$r['max_value'] : null,
    ], $rows);
}

// Every reward, switched on or off, for the owner's Rewards page
function allLoyaltyRewards(): array {
    try { return db()->query('SELECT * FROM loyalty_rewards ORDER BY sort_order, points, id')->fetchAll(); }
    catch (PDOException $e) { return []; }
}

// $in: name, points, categories (list of menu categories; empty = any item), max_value ('' = no limit), active
function saveLoyaltyReward(array $in, ?int $id): int {
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 80) throw new OrderError('Give the reward a name (up to 80 characters).');
    $pts = (int)($in['points'] ?? 0);
    if ($pts < 1 || $pts > 1000000) throw new OrderError('Set how many points the reward needs.');
    $max = trim((string)($in['max_value'] ?? ''));
    if ($max !== '' && (!is_numeric($max) || (float)$max < 0)) throw new OrderError('The limit must be 0 or more, or empty for no limit.');
    $cats = array_values(array_unique(array_filter(array_map(fn($c) => trim(str_replace(',', ' ', (string)$c)), (array)($in['categories'] ?? [])), 'strlen')));
    $row = [$name, $pts, $cats ? implode(',', $cats) : null, $max === '' ? null : round((float)$max, 2), !empty($in['active']) ? 1 : 0];
    if ($id) {
        db()->prepare('UPDATE loyalty_rewards SET name = ?, points = ?, categories = ?, max_value = ?, active = ? WHERE id = ?')->execute([...$row, $id]);
        return $id;
    }
    db()->prepare('INSERT INTO loyalty_rewards (name, points, categories, max_value, active, sort_order) VALUES (?,?,?,?,?, (SELECT COALESCE(MAX(r.sort_order), 0) + 1 FROM loyalty_rewards r))')->execute($row);
    return (int)db()->lastInsertId();
}

function rewardCoversCategory(array $tier, string $category): bool {
    if (!$tier['categories']) return true;
    foreach ($tier['categories'] as $c) if (strcasecmp($c, $category) === 0) return true;
    return false;
}

// The menu items a reward can be spent on, with their option groups (for the checkout's picker)
function rewardItems(array $tier): array {
    $rows = db()->query('SELECT id, name, price, sale_price, category, image FROM menu_items WHERE deleted_at IS NULL AND available = 1 ORDER BY name')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        if (!rewardCoversCategory($tier, (string)$r['category'])) continue;
        $price = (float)$r['sale_price'] > 0 && (float)$r['sale_price'] < (float)$r['price'] ? (float)$r['sale_price'] : (float)$r['price'];
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'price' => $price, 'image' => $r['image'], 'category' => $r['category'],
                  'you_pay' => $tier['max_value'] !== null ? max(0, $price - $tier['max_value']) : 0.0];
    }
    if ($out) {
        $ids = implode(',', array_column($out, 'id'));
        $groups = [];
        foreach (db()->query("SELECT g.id, g.menu_item_id, g.name, g.required, o.name AS opt, o.price_add FROM variant_groups g JOIN variant_options o ON o.group_id = g.id WHERE g.menu_item_id IN ($ids) ORDER BY g.id, o.id") as $g) {
            $groups[(int)$g['menu_item_id']][(int)$g['id']]['name'] = $g['name'];
            $groups[(int)$g['menu_item_id']][(int)$g['id']]['required'] = (bool)$g['required'];
            $groups[(int)$g['menu_item_id']][(int)$g['id']]['options'][] = ['name' => $g['opt'], 'add' => (float)$g['price_add']];
        }
        foreach ($out as &$o) $o['groups'] = array_values($groups[$o['id']] ?? []);
        unset($o);
    }
    return $out;
}

// ── Rebuild cart lines from the database ──────────────────
// Lines only need id, qty and chosen option names. Prices sent by a browser are ignored.
function priceCartLines(array $cart): array {
    $ids = array_values(array_unique(array_filter(array_map(fn($c) => (int)($c['id'] ?? 0), $cart))));
    if (empty($ids)) throw new OrderError('Your cart appears to be empty. Please add items and try again.');

    $pl = implode(',', array_fill(0, count($ids), '?'));
    $s  = db()->prepare("SELECT * FROM menu_items WHERE id IN ($pl) AND deleted_at IS NULL AND available = 1");
    $s->execute($ids);
    $items = [];
    foreach ($s->fetchAll() as $row) $items[(int)$row['id']] = $row;

    $s = db()->prepare("SELECT g.id AS group_id, g.menu_item_id, g.name AS group_name, g.required, o.name, o.price_add
        FROM variant_groups g JOIN variant_options o ON o.group_id = g.id WHERE g.menu_item_id IN ($pl)");
    $s->execute($ids);
    $options = []; $required = [];
    foreach ($s->fetchAll() as $o) {
        $options[(int)$o['menu_item_id']][$o['name']] = $o;
        if ($o['required']) $required[(int)$o['menu_item_id']][(int)$o['group_id']] = $o['group_name'];
    }

    $lines = [];
    foreach ($cart as $c) {
        $id  = (int)($c['id'] ?? 0);
        $qty = (int)($c['qty'] ?? 0);
        if ($qty < 1 || $qty > 99) throw new OrderError('Please check the item quantities in your cart.');
        if (!isset($items[$id])) throw new OrderError(($c['name'] ?? 'An item') . ' is no longer available. Please remove it from your cart.');
        $item = $items[$id];

        $unit = (float)$item['price'];
        if ((float)$item['sale_price'] > 0 && (float)$item['sale_price'] < $unit) $unit = (float)$item['sale_price'];

        $chosen = []; $chosenGroups = [];
        foreach (($c['variants'] ?? []) as $v) {
            $name = (string)($v['name'] ?? '');
            if (!isset($options[$id][$name])) throw new OrderError($item['name'] . ' has changed. Please remove it and add it again.');
            $opt = $options[$id][$name];
            $unit += (float)$opt['price_add'];
            $chosen[] = ['name' => $name, 'price_add' => (float)$opt['price_add']];
            $chosenGroups[(int)$opt['group_id']] = true;
        }
        foreach (($required[$id] ?? []) as $groupId => $groupName) {
            if (empty($chosenGroups[$groupId])) throw new OrderError('Please choose ' . $groupName . ' for ' . $item['name'] . '.');
        }

        $lines[] = [
            'id' => $id, 'name' => $item['name'], 'emoji' => $item['emoji'], 'category' => $item['category'],
            'price' => $unit, 'qty' => $qty, 'variants' => $chosen, 'line_total' => $unit * $qty,
        ];
    }
    return $lines;
}

// ── Delivery fee: free for pickup/dine-in, otherwise from the branch's own rules ──
function orderDeliveryFee(string $orderType, ?array $branch, float $subtotal, ?float $lat, ?float $lng): float {
    if ($orderType !== 'delivery') return 0;
    if (!$branch) $branch = getDefaultBranch();
    if (!$branch) return 0;
    $distance = ($lat !== null && $lng !== null) ? distanceKm($lat, $lng, (float)$branch['lat'], (float)$branch['lng']) : 0;
    return (float)calculateDeliveryFee($branch, $distance, $subtotal)['fee'];
}

// ── Full price of an order ────────────────────────────────
// $channel: 'online' for the website, 'pos' for the cashier screen.
function quoteOrder(array $input, ?array $customer = null, string $channel = 'online'): array {
    $lines    = priceCartLines(is_array($input['cart'] ?? null) ? $input['cart'] : []);
    $subtotal = array_sum(array_column($lines, 'line_total'));

    $allowedPay = $channel === 'pos' ? ['cod','bank_transfer','jazzcash','stripe'] : ['cod','bank_transfer'];
    $payment    = in_array($input['payment_method'] ?? '', $allowedPay, true) ? $input['payment_method'] : 'cod';
    $orderType  = in_array($input['order_type'] ?? '', ['delivery','pickup','dine_in'], true) ? $input['order_type'] : 'delivery';
    if ($channel === 'pos') $orderType = 'pickup';

    // Deals
    $dealResults = calculateDealDiscounts($lines);
    $dealSaving  = array_sum(array_column($dealResults, 'saving'));
    $dealLabels  = array_column($dealResults, 'label');
    $noPromo     = !empty(array_filter($dealResults, fn($r) => !$r['stackable']));

    // Promo code
    $promoCode = null; $promoDiscount = 0.0;
    $code = strtoupper(trim((string)($input['promo'] ?? '')));
    if ($code !== '' && !$noPromo) {
        $s = db()->prepare('SELECT * FROM promo_codes WHERE code = ? AND active = 1');
        $s->execute([$code]);
        if ($promo = $s->fetch()) {
            $promoCode     = $promo['code'];
            $promoDiscount = $promo['type'] === 'percent'
                ? round($subtotal * (float)$promo['value'] / 100)
                : min((float)$promo['value'], $subtotal);
        }
    }
    $dealSaving    = min($dealSaving, $subtotal);
    $promoDiscount = min($promoDiscount, $subtotal - $dealSaving);

    // Loyalty points
    $ptsRedeemed = 0; $loyaltyDiscount = 0.0; $reward = null;
    $mode = $input['redeem_mode'] ?? 'none';
    if ($customer && loyaltyEnabled() && in_array($mode, ['discount','reward'], true)) {
        $balance = (int)$customer['loyalty_pts'];
        if ($mode === 'reward') {
            // The customer's chosen free item joins the order as its own line. The reward pays its price up to the
            // reward's limit; anything above that and any paid extras are charged as normal.
            $rid  = (int)($input['reward_id'] ?? 0);
            $tier = null;
            foreach (loyaltyRewardTiers() as $t) if ($rid ? $t['id'] === $rid : $t['pts'] === (int)($input['pts_redeemed'] ?? 0)) $tier = $t;
            if (!$tier) throw new OrderError('That reward is no longer offered. Please pick another.');
            if ($balance < $tier['pts']) throw new OrderError('You need ' . $tier['pts'] . ' points for ' . $tier['label'] . '.');
            $pick = is_array($input['reward_item'] ?? null) ? $input['reward_item'] : [];
            if (empty($pick['id'])) throw new OrderError('Pick your free item for ' . $tier['label'] . '.');
            $free = priceCartLines([['id' => (int)$pick['id'], 'qty' => 1, 'variants' => is_array($pick['variants'] ?? null) ? $pick['variants'] : []]])[0];
            if (!rewardCoversCategory($tier, (string)$free['category'])) throw new OrderError($free['name'] . ' is not part of ' . $tier['label'] . '. Please pick another item.');
            $base = $free['price'] - array_sum(array_column($free['variants'], 'price_add'));
            $loyaltyDiscount = $tier['max_value'] !== null ? min($base, $tier['max_value']) : $base;
            $ptsRedeemed = $tier['pts'];
            $reward      = $tier['label'] . ': ' . $free['name'];
            $free['name'] .= ' — FREE (' . $tier['pts'] . ' points)';
            $free['free'] = true;
            $lines[]   = $free;
            $subtotal += $free['line_total'];
        } else {
            $rate = max(1, (float)(settings()['loyalty_redemption_rate'] ?? 1));
            $pts  = min(max(0, (int)($input['pts_redeemed'] ?? 0)), $balance);
            $loyaltyDiscount = min(floor($pts / $rate), $subtotal - $dealSaving - $promoDiscount);
            $ptsRedeemed     = (int)ceil($loyaltyDiscount * $rate);
        }
    }

    // Tax: on the food's full price before points (a free item or points money-off never lowers the GST)
    $taxable = max(0, $subtotal - $dealSaving - $promoDiscount);
    $taxRate = 0.0; $taxName = '';
    if (isTaxEnabled()) {
        $info    = getTaxRate($payment);
        $taxRate = (float)$info['rate'];
        $taxName = $info['name'];
    }
    $tax = round($taxable * $taxRate / 100);

    // Delivery
    $branchId = !empty($input['branch_id']) ? (int)$input['branch_id'] : null;
    $branch   = $branchId ? getBranch($branchId) : null;
    if ($branchId && (!$branch || !$branch['active'])) { $branch = null; $branchId = null; }
    $lat = is_numeric($input['lat'] ?? null) ? (float)$input['lat'] : null;
    $lng = is_numeric($input['lng'] ?? null) ? (float)$input['lng'] : null;
    $fee = $channel === 'pos' ? 0.0 : orderDeliveryFee($orderType, $branch, $subtotal, $lat, $lng);

    return [
        'lines'            => $lines,
        'subtotal'         => $subtotal,
        'deal_saving'      => $dealSaving,
        'deal_labels'      => $dealLabels,
        'promo_code'       => $promoCode,
        'promo_discount'   => $promoDiscount,
        'loyalty_discount' => $loyaltyDiscount,
        'pts_redeemed'     => $ptsRedeemed,
        'redeemed_reward'  => $reward,
        'discount'         => $dealSaving + $promoDiscount + $loyaltyDiscount,
        'tax_rate'         => $taxRate,
        'tax_name'         => $taxName,
        'tax_amount'       => $tax,
        'order_type'       => $orderType,
        'branch_id'        => $branchId,
        'delivery_fee'     => $fee,
        'payment_method'   => $payment,
        'total'            => max(0, $taxable - $loyaltyDiscount) + $tax + $fee,
        'pts_earned'       => ($customer && loyaltyEnabled()) ? (int)floor($subtotal / 50) : 0,
    ];
}

// ── Next order ID, safe against two orders at the same moment ──
function nextOrderId(string $prefix): string {
    $s = db()->prepare('SELECT COALESCE(MAX(CAST(SUBSTRING(id, ?) AS UNSIGNED)), 0) FROM orders WHERE id LIKE ?');
    $s->execute([strlen($prefix) + 1, $prefix . '%']);
    $max = (int)$s->fetchColumn();
    if ($prefix === '#') $max = max($max, 5823);
    return $prefix . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

// Runs $insert with a fresh ID, trying again if another order took that ID first.
function insertWithOrderId(string $prefix, callable $insert): string {
    if (siteState() !== 'live') throw new OrderError('This restaurant is not taking orders right now.');
    for ($try = 0; $try < 5; $try++) {
        $oid = nextOrderId($prefix);
        try {
            db()->beginTransaction();
            $insert($oid);
            db()->commit();
            return $oid;
        } catch (PDOException $e) {
            if (db()->inTransaction()) db()->rollBack();
            if ($e->getCode() !== '23000') throw $e;
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            throw $e;
        }
    }
    throw new OrderError('We are very busy right now. Please try again.');
}

function insertOrderItems(string $oid, array $lines): void {
    $ins = db()->prepare('INSERT INTO order_items (order_id,menu_item_id,item_name,emoji,price,qty,variants_json,item_total) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($lines as $l) {
        $ins->execute([$oid, $l['id'], $l['name'], $l['emoji'], $l['price'], $l['qty'],
            $l['variants'] ? json_encode($l['variants']) : null, $l['line_total']]);
    }
}

// ── Next customer ID (C001, C002…), safe after deletions ──
function nextCustomerId(): string {
    $max = (int)db()->query("SELECT COALESCE(MAX(CAST(SUBSTRING(id, 2) AS UNSIGNED)), 0) FROM customers WHERE id LIKE 'C%'")->fetchColumn();
    return 'C' . str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
}

// ── The one way an order changes status ───────────────────
// Returns false when the change isn't allowed (finished orders stay finished).
function changeOrderStatus(string $oid, string $newStatus, ?int $riderId = null): bool {
    $allowed = ['pending','preparing','on_the_way','delivered','rejected','pre_order'];
    if (!in_array($newStatus, $allowed, true)) return false;

    db()->beginTransaction();
    try {
        $s = db()->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $s->execute([$oid]);
        $order = $s->fetch();
        if (!$order || in_array($order['status'], ['delivered','rejected'], true) || $order['status'] === $newStatus) {
            db()->rollBack();
            return false;
        }

        db()->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$newStatus, $oid]);

        if ($newStatus === 'on_the_way' && $riderId) {
            db()->prepare('UPDATE orders SET rider_id=?, rider_assigned_at=NOW(), rider_rejected_reason=NULL WHERE id=?')
               ->execute([$riderId, $oid]);
            db()->prepare("UPDATE riders SET status='on_delivery' WHERE id=?")->execute([$riderId]);
        }
        if ($newStatus === 'delivered') {
            awardOrderPoints($order);
            deductOrderStock($oid);
            if ($order['rider_id']) recordRiderDelivery($order);
            // Cash collected at the door or counter lands in the drawer now
            if (cashDestination($order) === 'drawer_on_delivery') recordOrderCash($order, date('Y-m-d H:i:s'));
        }
        if ($newStatus === 'rejected') {
            refundOrderPoints($order);
            if ($order['rider_id']) releaseRider((int)$order['rider_id'], $oid);
            reverseOrderCash($order, date('Y-m-d H:i:s'));
        }

        db()->commit();
        return true;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function awardOrderPoints(array $order): void {
    if (!$order['customer_id'] || (int)$order['pts_earned'] <= 0) return;
    db()->prepare('UPDATE customers SET loyalty_pts = loyalty_pts + ? WHERE id = ?')
       ->execute([$order['pts_earned'], $order['customer_id']]);
    $pts = db()->prepare('SELECT loyalty_pts FROM customers WHERE id = ?');
    $pts->execute([$order['customer_id']]);
    $p    = (int)$pts->fetchColumn();
    $tier = $p >= 2500 ? 'Platinum' : ($p >= 1000 ? 'Gold' : ($p >= 500 ? 'Silver' : 'Bronze'));
    db()->prepare('UPDATE customers SET tier = ? WHERE id = ?')->execute([$tier, $order['customer_id']]);

    // Older orders already wrote their history row when they were placed
    $desc = 'Order ' . $order['id'];
    $seen = db()->prepare("SELECT 1 FROM loyalty_history WHERE customer_id = ? AND type = 'earn' AND description = ?");
    $seen->execute([$order['customer_id'], $desc]);
    if (!$seen->fetchColumn()) {
        db()->prepare('INSERT INTO loyalty_history (customer_id,type,icon,description,points) VALUES (?,?,?,?,?)')
           ->execute([$order['customer_id'], 'earn', '🛒', $desc, $order['pts_earned']]);
    }
}

function refundOrderPoints(array $order): void {
    if (!$order['customer_id'] || (int)$order['pts_redeemed'] <= 0) return;
    db()->prepare('UPDATE customers SET loyalty_pts = loyalty_pts + ? WHERE id = ?')
       ->execute([$order['pts_redeemed'], $order['customer_id']]);
    db()->prepare('INSERT INTO loyalty_history (customer_id,type,icon,description,points) VALUES (?,?,?,?,?)')
       ->execute([$order['customer_id'], 'bonus', '↩️', 'Refund for cancelled order ' . $order['id'], $order['pts_redeemed']]);
}

function deductOrderStock(string $oid): void {
    $items = db()->prepare('SELECT * FROM order_items WHERE order_id = ?');
    $items->execute([$oid]);
    foreach ($items->fetchAll() as $oi) {
        $invRows = [];
        if (!empty($oi['menu_item_id'])) {
            $q = db()->prepare('SELECT id, quantity, qty_per_sale, menu_item_id FROM inventory WHERE menu_item_id = ?');
            $q->execute([$oi['menu_item_id']]);
            $invRows = $q->fetchAll();
        }
        if (empty($invRows)) {
            // Older orders have no menu_item_id, so match by name
            $q = db()->prepare('SELECT inv.id, inv.quantity, inv.qty_per_sale, inv.menu_item_id
                FROM inventory inv JOIN menu_items mi ON mi.id = inv.menu_item_id WHERE mi.name = ?');
            $q->execute([$oi['item_name']]);
            $invRows = $q->fetchAll();
        }
        foreach ($invRows as $inv) {
            $deduct = (float)$inv['qty_per_sale'] * (int)$oi['qty'];
            $newQty = max(0, (float)$inv['quantity'] - $deduct);
            db()->prepare('UPDATE inventory SET quantity = ? WHERE id = ?')->execute([$newQty, $inv['id']]);
            if ($newQty <= 0 && $inv['menu_item_id']) {
                db()->prepare('UPDATE menu_items SET available = 0 WHERE id = ?')->execute([$inv['menu_item_id']]);
            }
            db()->prepare('INSERT INTO inventory_deductions (inventory_id, order_id, item_name, qty_deducted) VALUES (?,?,?,?)')
               ->execute([$inv['id'], $oid, $oi['item_name'], $deduct]);
        }
    }
}

function recordRiderDelivery(array $order): void {
    $riderId = (int)$order['rider_id'];
    $rate    = (float)(settings()['rider_per_delivery_rate'] ?? 100);
    db()->prepare('INSERT INTO rider_deliveries (rider_id,order_id,assigned_at,delivered_at,earning) VALUES (?,?,?,NOW(),?)')
       ->execute([$riderId, $order['id'], $order['rider_assigned_at'] ?: date('Y-m-d H:i:s'), $rate]);
    db()->prepare('UPDATE riders SET total_deliveries = total_deliveries + 1 WHERE id = ?')->execute([$riderId]);
    releaseRider($riderId, $order['id']);
}

// A rider with other orders still out stays on delivery
function releaseRider(int $riderId, string $finishedOrderId): void {
    $s = db()->prepare("SELECT COUNT(*) FROM orders WHERE rider_id = ? AND status = 'on_the_way' AND id != ?");
    $s->execute([$riderId, $finishedOrderId]);
    if (!(int)$s->fetchColumn()) {
        db()->prepare("UPDATE riders SET status='available' WHERE id=? AND status='on_delivery'")->execute([$riderId]);
    }
}
