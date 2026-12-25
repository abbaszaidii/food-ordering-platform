<?php
// tests/dine_test.php — Dine-in checks. Run: php -d extension=pdo_mysql tests/dine_test.php
require __DIR__ . '/bootstrap.php';

// Task 1: tables
check('dine tables exist', (bool)db()->query("SHOW TABLES LIKE 'table_visits'")->fetch() && (bool)db()->query("SHOW COLUMNS FROM orders LIKE 'visit_id'")->fetch(), true);
// The migration must apply to a site built from the schema from before it
$mig = testServer();
$mig->exec('DROP DATABASE IF EXISTS ' . DB_NAME . '_mig');
$mig->exec('CREATE DATABASE ' . DB_NAME . '_mig CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mig->exec('USE ' . DB_NAME . '_mig');
$mig->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", schemaBefore('003'))) as $sql) {
    if (trim($sql) !== '') $mig->exec($sql);
}
$migFile = __DIR__ . '/../install/migrations/003_dine_in.sql';
try {
    foreach (explode(";\n", str_replace("\r\n", "\n", (string)@file_get_contents($migFile))) as $sql) if (trim($sql) !== '') $mig->exec($sql);
    check('dine migration applies to a live site', is_file($migFile) && (bool)$mig->query("SHOW COLUMNS FROM salesmen LIKE 'staff_type'")->fetch(), true);
} catch (PDOException $e) {
    check('dine migration applies to a live site', $e->getMessage(), true);
}
$mig->exec('DROP DATABASE ' . DB_NAME . '_mig');

// Task 2: dine-in rules. Settings first, before anything caches them.
db()->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('tax_enabled','1'),('store_province','Punjab'),('tip_enabled','1'),('qr_orders_need_accept','1'),('waiter_commission_enabled','0')");
require_once __DIR__ . '/../config/settings_helper.php';
require_once __DIR__ . '/../config/branches_helper.php';
require_once __DIR__ . '/../config/deals_helper.php';
require_once __DIR__ . '/../config/order_helper.php';
require_once __DIR__ . '/../config/pos_helper.php';
require_once __DIR__ . '/../config/dine_helper.php';
$setS = fn(string $k, string $v) => db()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
$visit = fn(int $id) => db()->query("SELECT * FROM table_visits WHERE id = $id")->fetch();
$order = fn(string $id) => db()->query('SELECT * FROM orders WHERE id = ' . db()->quote($id))->fetch();
$now = date('Y-m-d H:i:s');
dineShopOpenOverride(true);

db()->exec("INSERT INTO menu_items (name, price, category) VALUES ('Zinger', 500, 'burgers'), ('Cola', 200, 'drinks')");
$zinger = (int)db()->query("SELECT id FROM menu_items WHERE name='Zinger'")->fetchColumn();
$cola   = (int)db()->query("SELECT id FROM menu_items WHERE name='Cola'")->fetchColumn();
$cart = fn(...$ids) => ['cart' => array_map(fn($id) => ['id' => $id, 'qty' => 1], $ids)];
db()->exec("INSERT INTO dine_areas (name) VALUES ('Ground floor'), ('First floor')");
$ground = (int)db()->query("SELECT id FROM dine_areas WHERE name='Ground floor'")->fetchColumn();
$t1 = saveTable(['name' => 'Table 1', 'seats' => 4, 'area_id' => $ground], null);
$t2 = saveTable(['name' => 'Table 2', 'seats' => 2, 'area_id' => $ground], null);
$t3 = saveTable(['name' => 'Table 3', 'seats' => 2, 'area_id' => null], null);
refused('saveTable validates seats', fn() => saveTable(['name' => 'Bad', 'seats' => 0], null));
refused('saveTable validates seats (too many)', fn() => saveTable(['name' => 'Bad', 'seats' => 31], null));
$tok = db()->query("SELECT qr_token FROM dine_tables WHERE id = $t1")->fetchColumn();
check('table token is 24 hex', (bool)preg_match('/^[0-9a-f]{24}$/', $tok), true);
check('table found by token', (int)tableByToken($tok)['id'], $t1);
$newTok = reprintTable($t1);
check('old QR code refused after reprint', tableByToken($tok), null);
check('new QR code works', (int)tableByToken($newTok)['id'], $t1);

// Rounds
$r1 = placeTableRound($cart($zinger), $t1, 'qr', null, null, $now);
check('first QR round opens a visit', $r1['visit_id'] > 0 && strlen($r1['visit_token']) === 24, true);
check('QR round needs accept when switch on', $r1['status'], 'pending');
check('round is dine-in at the table', [$order($r1['order_id'])['order_type'], (int)$order($r1['order_id'])['table_id'], (int)$order($r1['order_id'])['visit_id']], ['dine_in', $t1, $r1['visit_id']]);
$r2 = placeTableRound($cart($cola), $t1, 'qr', null, $r1['visit_token'], $now);
check('second round joins the same visit', $r2['visit_id'], $r1['visit_id']);
check('two first rounds share one visit', $r2['visit_token'], $r1['visit_token']);
refused('stranger without visit token refused', fn() => placeTableRound($cart($cola), $t1, 'qr', null, 'x' . str_repeat('0', 23), $now));
$setS('qr_orders_need_accept', '0');
check('QR round goes to kitchen when switch off', placeTableRound($cart($cola), $t2, 'qr', null, null, $now)['status'], 'preparing');
$setS('qr_orders_need_accept', '1');
dineShopOpenOverride(false);
refused('QR refused while shop closed', fn() => placeTableRound($cart($cola), $t3, 'qr', null, null, $now));
dineShopOpenOverride(true);
check('waiter round goes to kitchen', placeTableRound($cart($zinger), $t3, 'waiter', 7, null, $now)['status'], 'preparing');
check('waiter joins without a token', placeTableRound($cart($cola), $t3, 'waiter', 8, null, $now)['visit_id'], currentVisit($t3)['id'] * 1);
check('first waiter becomes the visit\'s waiter', (int)currentVisit($t3)['waiter_id'], 7);

// Bill and tax (rounds of table 1: Zinger 500 + Cola 200)
$b = visitBill($r1['visit_id'], 'cod');
check('bill sums rounds', $b['subtotal'], 700.0);
check('tax estimate at cash rate', [$b['tax_amount'], $b['estimate']], [112.0, true]);
check('tax at payment by card', visitBill($r1['visit_id'], 'stripe')['tax_amount'], 35.0);
check('tip 10 percent on food only', tipAmount(700, '10', 0), 70.0);
check('other tip', tipAmount(700, 'other', 150), 150.0);
check('no tip', tipAmount(700, 'none', 0), 0.0);

// Asking for the bill, then dessert
requestBill($r1['visit_token']);
check('bill requested', $visit($r1['visit_id'])['status'], 'bill_requested');
$r3 = placeTableRound($cart($cola), $t1, 'qr', null, $r1['visit_token'], $now);
check('ordering after asking for the bill keeps one visit', [$r3['visit_id'], $visit($r1['visit_id'])['status']], [$r1['visit_id'], 'open']);

// Cancelling (only cashier or owner, with a reason)
$items3 = db()->query('SELECT id FROM order_items WHERE order_id = ' . db()->quote($r3['order_id']))->fetchAll(PDO::FETCH_COLUMN);
refused('cancel needs cashier or owner', fn() => cancelItem((int)$items3[0], 'Wrong item', 'waiter:3'));
refused('cancel needs a reason', fn() => cancelItem((int)$items3[0], ' ', 'owner'));
cancelItem((int)$items3[0], 'Customer changed mind', 'cashier:1');
check('cancel item lowers the bill', visitBill($r1['visit_id'], 'cod')['subtotal'], 700.0);

// Closing by card (Review: never bill an order nobody accepted)
refused('close refused while an order waits to be accepted', fn() => closeVisit($r1['visit_id'], 'stripe', 70, 1, $now));
acceptTableRound($r1['order_id']);
acceptTableRound($r2['order_id']);
$c = closeVisit($r1['visit_id'], 'stripe', 70, 1, $now);
check('close by card freezes total', $c['total'], 805.0);
check('card visit adds no drawer cash', (int)db()->query('SELECT COUNT(*) FROM cash_entries')->fetchColumn(), 0);
check('rounds of a closed visit are delivered', $order($r1['order_id'])['status'], 'delivered');
check('round tax rewritten at the paid rate', [$order($r1['order_id'])['payment_method'], (float)$order($r1['order_id'])['tax_amount']], ['stripe', 25.0]);
check('old visit token rejected after close', visitByToken($r1['visit_token']), null);
$r4 = placeTableRound($cart($cola), $t1, 'qr', null, $r1['visit_token'], $now);
check('old phone starts a new visit, not the old bill', $r4['visit_id'] !== $r1['visit_id'], true);

// Closing by cash with a shift open
$shift = openShift(0, 1, 1000, date('Y-m-d H:i:s', time() - 60));
$vt3 = currentVisit($t3);
$c3 = closeVisit((int)$vt3['id'], 'cod', 0, 1, $now);
check('cash visit total', $c3['total'], 812.0);
check('cash visit counts once', expectedCash($shift), 1812.0);
refused('closing twice refused', fn() => closeVisit((int)$vt3['id'], 'cod', 0, 1, $now));
$cola3 = db()->query("SELECT oi.id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.visit_id = {$vt3['id']} AND oi.item_name = 'Cola'")->fetchColumn();
cancelItem((int)$cola3, 'Charged by mistake', 'owner');
check('cancel after cash close adjusts drawer', expectedCash($shift), 1580.0);

// Website dine-in requests and reservations
$web = fixtureOrder(['order_source' => 'online', 'order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Sara', 'customer_phone' => '03001234567']);
check('website request has no visit until a table is saved', $order($web)['visit_id'], null);
$t5 = saveTable(['name' => 'Table 5', 'seats' => 6], null);
$rv = reserveTable($t5, $web, $now);
check('reserving links the request to the visit', (int)$order($web)['visit_id'], $rv);
refused('table with a visit refuses a reservation', fn() => reserveTable($t1, fixtureOrder(['order_type' => 'dine_in', 'status' => 'pending']), $now));
$t4 = saveTable(['name' => 'Table 4', 'seats' => 2], null);
$rv4 = reserveTable($t4, $web2 = fixtureOrder(['order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Ali']), $now);
refused('reserved table refuses a second reservation', fn() => reserveTable($t4, fixtureOrder(['order_type' => 'dine_in', 'status' => 'pending']), $now));
check('website request reserves table', [$visit($rv4)['status'], $visit($rv4)['reserved_name'], (int)$order($web2)['visit_id']], ['reserved', 'Ali', $rv4]);
releaseReservation($rv4);
check('rejecting request frees table', [$visit($rv4)['status'], currentVisit($t4)], ['cancelled', null]);
$rv5 = reserveTable($t4, fixtureOrder(['order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Hina']), $now);
// Review: a reserved table is not merged with whoever sits there
refused('QR refused at a reserved table', fn() => placeTableRound($cart($cola), $t4, 'qr', null, null, $now));
refused('staff round refused at a reserved table', fn() => placeTableRound($cart($cola), $t4, 'waiter', 7, null, $now));
$rv5o = db()->query("SELECT id FROM orders WHERE visit_id = $rv5")->fetchColumn();
acceptTableRound($rv5o);
check('accepting the reservation\'s order seats it', $visit($rv5)['status'], 'open');
check('then staff can add to it', placeTableRound($cart($cola), $t4, 'waiter', 7, null, $now)['visit_id'], $rv5);
$paid = fixtureOrder(['order_source' => 'online', 'order_type' => 'dine_in', 'status' => 'pending', 'payment_method' => 'bank_transfer', 'customer_name' => 'Prepaid']);
refused('prepaid website request cannot be given a table', fn() => reserveTable(saveTable(['name' => 'Table 11', 'seats' => 2], null), $paid, $now));

// Review: rejecting the only order frees the table; an empty visit can be cleared
$t12 = saveTable(['name' => 'Table 12', 'seats' => 2], null);
$prank = placeTableRound($cart($cola), $t12, 'qr', null, null, $now);
cancelRound($prank['order_id'], 'Not accepted', 'owner');
check('rejecting the only order frees the table', currentVisit($t12), null);
$t13 = saveTable(['name' => 'Table 13', 'seats' => 2], null);
db()->prepare("INSERT INTO table_visits (table_id, status, visit_token, opened_at) VALUES (?, 'open', ?, ?)")->execute([$t13, newToken(), $now]);
$empty = (int)db()->lastInsertId();
refused('clearing needs cashier or owner', fn() => clearVisit($empty, 'waiter:3'));
clearVisit($empty, 'cashier:1');
check('empty visit can be cleared by cashier', currentVisit($t13), null);
refused('a table with food on it cannot be cleared', fn() => clearVisit($rv5, 'owner'));

// Review: a new order clears an earlier transfer claim (the customer claims again for the new total)
$t14 = saveTable(['name' => 'Table 14', 'seats' => 2], null);
$c14 = placeTableRound($cart($cola), $t14, 'waiter', 7, null, $now);
claimTransfer($c14['visit_token'], 'jazzcash', 'TID999999', 0);
placeTableRound($cart($cola), $t14, 'waiter', 7, null, $now);
check('new round clears a transfer claim', $visit($c14['visit_id'])['transfer_status'], 'none');

// Transfers
$tv = placeTableRound($cart($zinger), $t3, 'qr', null, null, $now);
refused('transfer needs a reference', fn() => claimTransfer($tv['visit_token'], 'bank_transfer', '12', 0));
claimTransfer($tv['visit_token'], 'jazzcash', 'TID123456', 50);
check('transfer claimed with tip', [$visit($tv['visit_id'])['transfer_status'], (float)$visit($tv['visit_id'])['tip_amount']], ['claimed', 50.0]);

// Waiters: commission is off until the owner switches it on; tips per waiter
db()->exec("INSERT INTO salesmen (name, staff_type, commission_type, commission_value) VALUES ('Imran', 'waiter', 'fixed', 50)");
$imran = (int)db()->lastInsertId();
$w = db()->query("SELECT * FROM salesmen WHERE id = $imran")->fetch();
foreach ([1, 2] as $i) {
    $wr = placeTableRound($cart($cola), saveTable(['name' => "W$i", 'seats' => 2], null), 'waiter', $imran, null, $now);
    closeVisit($wr['visit_id'], 'stripe', 20, 1, $now);
}
$day = [date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59')];
check('waiter commission off by default', waiterCommission($w, ...$day), 0.0);
$setS('waiter_commission_enabled', '1');
check('fixed waiter commission per visit', waiterCommission($w, ...$day), 100.0);
check('tips per waiter', waiterTips($imran, ...$day), 40.0);

// Task 5: the cashier screen
$t7 = saveTable(['name' => 'Table 7', 'seats' => 4], null);
$pos = fn(array $over) => $over + ['cart' => [['id' => $zinger, 'qty' => 1]], 'payment_method' => 'cod', 'order_source' => 'dine_in', 'table_id' => $t7, 'salesman_id' => $imran];
$c1 = placePosOrder($pos(['client_ref' => 'dn1']), 1, null, $now);
$c2 = placePosOrder($pos(['client_ref' => 'dn2']), 1, null, $now);
check('cashier dine-in round joins table visit', [(int)$order($c1)['visit_id'] > 0, $order($c1)['visit_id'], $order($c1)['order_type'], $order($c1)['status']], [true, $order($c2)['visit_id'], 'dine_in', 'preparing']);
check('cashier picks the waiter', (int)currentVisit($t7)['waiter_id'], $imran);
check('same client_ref twice makes one dine-in round', placePosOrder($pos(['client_ref' => 'dn1']), 1, null, $now), $c1);
refused('dine-in needs a table', fn() => placePosOrder($pos(['table_id' => 0, 'client_ref' => 'dn3']), 1, null, $now));
$off = placePosOrder($pos(['client_ref' => 'dn4', 'taken_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 300)]), 1, null, $now);
check('offline dine-in round with taken_at joins open visit', $order($off)['visit_id'], $order($c1)['visit_id']);
$list = cashierTablesList(0);
check('tables list never exposes visit_token', str_contains(json_encode($list), 'visit_token') || str_contains(json_encode($list), currentVisit($t7)['visit_token']), false);
$row7 = array_values(array_filter(array_merge(...array_column($list, 'tables')), fn($t) => (int)$t['id'] === $t7))[0] ?? null;
check('tables list shows a seated table with its bill', [$row7['state'] ?? '', $row7['bill'] ?? 0, $row7['waiter'] ?? ''], ['waiting', 1740.0, 'Imran']);

// A cash bill lands in the drawer of the cashier who took the money (tables often have no branch of their own)
$s5 = openShift(5, 1, 0, date('Y-m-d H:i:s', time() - 60));
$t8 = saveTable(['name' => 'Table 8', 'seats' => 2], null);
$r8 = placeTableRound($cart($cola), $t8, 'cashier', null, null, $now);
closeVisit($r8['visit_id'], 'cod', 0, 1, $now, 'cl8', 5);
check('cash bill goes into the closing cashier\'s drawer', expectedCash($s5), 232.0);
$colaItem8 = (int)db()->query("SELECT id FROM order_items WHERE order_id = " . db()->quote($r8['order_id']))->fetchColumn();
cancelItem($colaItem8, 'Spilled', 'owner');
check('refund comes out of the same drawer', expectedCash($s5), 0.0);

// Task 6: labels and the waiting flash
$lbl = $order($c1);
check('table label', orderTableLabel($lbl), 'DINE IN · Table 7 · Imran');
$gl = $order($r2['order_id']);
check('table label with area', orderTableLabel($gl), 'DINE IN · Table 1 · Ground floor');
check('no table label for other orders', orderTableLabel(['order_type' => 'pickup', 'table_id' => null]), '');
check('rail marks QR rounds waiting 3 minutes as late', [railQrWaitMinutes(['status' => 'pending', 'order_source' => 'online', 'visit_id' => 3, 'placed_at' => date('Y-m-d H:i:s', time() - 200)], time()), railQrWaitMinutes(['status' => 'preparing', 'order_source' => 'online', 'visit_id' => 3, 'placed_at' => date('Y-m-d H:i:s', time() - 900)], time())], [3, 0]);

$t9 = saveTable(['name' => 'Table 9', 'seats' => 4], null);
$req9 = fixtureOrder(['order_source' => 'online', 'order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Zara', 'customer_phone' => '03009998888']);
$v9 = reserveTable($t9, $req9, $now);
acceptTableRound($req9);
check('accepting a reserved table\'s order seats the customer', [$visit($v9)['status'], $order($req9)['status']], ['open', 'preparing']);

// Task 7: waiters
db()->prepare("UPDATE salesmen SET phone = '03001112222', phone_login = 1, pin_hash = ? WHERE id = ?")->execute([password_hash('2468', PASSWORD_DEFAULT), $imran]);
check('waiter PIN login checks hash', [(int)(waiterLogin('0300 1112222', '2468')['id'] ?? 0), waiterLogin('03001112222', '1111')], [$imran, null]);
db()->exec("UPDATE salesmen SET phone_login = 0 WHERE id = $imran");
check('waiter without phone login cannot sign in', waiterLogin('03001112222', '2468'), null);
db()->exec("INSERT INTO salesmen (name, staff_type) VALUES ('Roadside Raza', 'salesman')");
check('car list excludes waiters', in_array('Imran', array_column(cashierCashStatus(0)['salesmen'], 'name'), true), false);
$wa = placeTableRound($cart($cola) + ['client_ref' => 'wtap1'], $t9, 'waiter', $imran, null, $now);
check('waiter double tap makes one order', placeTableRound($cart($cola) + ['client_ref' => 'wtap1'], $t9, 'waiter', $imran, null, $now)['order_id'], $wa['order_id']);
refused('waiter cannot cancel', fn() => cancelRound($c1, 'Wrong', 'waiter:' . $imran));

// Task 8: owner reports and dashboard warnings
$needs = implode(' | ', array_column(dineNeeds($now), 1));
check('needs shows claimed transfer', str_contains($needs, 'Transfer to confirm · Table 3'), true);
$t10 = saveTable(['name' => 'Table 10', 'seats' => 2], null);
$r10 = placeTableRound($cart($cola), $t10, 'qr', null, null, $now);
$askedAt = time();
requestBill($r10['visit_token'], date('Y-m-d H:i:s', $askedAt - 12 * 60));
$needs = implode(' | ', array_column(dineNeeds(date('Y-m-d H:i:s', $askedAt)), 1));
check('needs shows bill waiting 10 minutes', str_contains($needs, 'Table 10 asked for the bill 12 min ago'), true);
$today = dineToday(null, date('Y-m-d'));
$closedN = (int)db()->query("SELECT COUNT(*) FROM table_visits WHERE status = 'closed' AND DATE(closed_at) = CURDATE()")->fetchColumn();
$closedSales = (float)db()->query("SELECT COALESCE(SUM(subtotal - discount), 0) FROM table_visits WHERE status = 'closed' AND DATE(closed_at) = CURDATE()")->fetchColumn();
check('today sums closed visits only', [$today['visits'], $today['sales']], [$closedN, $closedSales]);
check('today splits sales by area', isset($today['by_area']['Ground floor']), true);

// Task 4: the customer's phone (session) keeps its visit between orders
$t6 = saveTable(['name' => 'Table 6', 'seats' => 2], null);
$t6row = getTable($t6);
$sess = tableScan([], $t6row, time());
$h1 = tableOrderHandle($sess, $cart($zinger), $now);
check('table order replies with status', [$h1['response']['success'] ?? false, $h1['response']['status'] ?? ''], [true, 'pending']);
check('table_order stores visit token in session', strlen($h1['session']['visit_token'] ?? ''), 24);
$h2 = tableOrderHandle($h1['session'], $cart($cola), $now);
check('second order from the same phone joins the visit', $h2['response']['visit_id'], $h1['response']['visit_id']);
check('the token is never sent back to the page', isset($h2['response']['visit_token']), false);
$h3 = tableOrderHandle(['table_id' => $t6], $cart($cola), $now);
check('a phone that never scanned is asked to scan', [$h3['response']['success'] ?? false, str_contains($h3['response']['error'] ?? '', 'Scan')], [false, true]);
// Review: a second phone (or one that lost its session) scanning the card joins the open bill, as the design says
$second = tableScan([], $t6row, time());
check('fresh scan joins the open visit', tableOrderHandle($second, $cart($cola), $now)['response']['visit_id'] ?? 0, $h1['response']['visit_id']);
// Review: an old phone (bill closed) must scan again; a scan is only good for 2 hours
acceptTableRound($h1['response']['order_id']);
foreach (visitRounds($h1['response']['visit_id']) as $rr) if ($rr['status'] === 'pending') acceptTableRound($rr['id']);
closeVisit($h1['response']['visit_id'], 'stripe', 0, 1, $now);
$old = tableOrderHandle($h2['session'], $cart($cola), $now);
check('stale phone must scan again', [$old['response']['success'] ?? false, currentVisit($t6)], [false, null]);
$stale = tableScan([], $t6row, time() - 3 * 3600);
check('a scan older than 2 hours cannot open a new bill', tableOrderHandle($stale, $cart($cola), $now)['response']['success'] ?? false, false);

// Review: the cashier sees website requests waiting for a table
$wr = fixtureOrder(['order_source' => 'online', 'order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Waiting Wajid', 'customer_phone' => '03005556666']);
check('a new website request appears for the cashier', in_array('Waiting Wajid', array_column(cashierRequests(0), 'name'), true), true);
$setS('dine_since', date('Y-m-d H:i:s', time() - 60));
$before = fixtureOrder(['order_source' => 'online', 'order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Before Update', 'placed_at' => date('Y-m-d H:i:s', time() - 3600)]);
check('website dine-in orders from before the update are not table requests', [in_array('Before Update', array_column(cashierRequests(0), 'name'), true), isTableRequest($order($before))], [false, false]);
check('a new website dine-in order is a table request', isTableRequest($order($wr)), true);
check('a prepaid request is not offered a table', in_array('Prepaid', array_column(cashierRequests(0), 'name'), true), false);

// The owner's Dine-in switch: customers cannot order from a table's QR card while it is off (staff still can)
$tSw = saveTable(['name' => 'Switch Table', 'seats' => 2], null);
$setS('dinein_paused', '1');
$swr = tableOrderHandle(tableScan([], getTable($tSw), time()), $cart($cola), $now);
check('QR table ordering is refused while Dine-in is off', [$swr['response']['success'] ?? null, str_contains($swr['response']['error'] ?? '', 'paused')], [false, true]);
check('a waiter can still order for the table while Dine-in is off', placeTableRound($cart($cola), $tSw, 'waiter', 7, null, $now)['visit_id'] > 0, true);
$setS('dinein_paused', '0');

// 1.8.1 (deferred minors from the 1.8.0 review)
// #9 the table cancel tools only touch table orders
$pick = fixtureOrder(['order_type' => 'pickup', 'status' => 'preparing']);
db()->prepare("INSERT INTO order_items (order_id, menu_item_id, item_name, price, qty, item_total) VALUES (?, ?, 'Zinger', 500, 1, 500)")->execute([$pick, $zinger]);
$pickItem = (int)db()->lastInsertId();
refused('cancelling an item of a non-table order is refused', fn() => cancelItem($pickItem, 'Wrong', 'owner'));
refused('cancelling a non-table order is refused', fn() => cancelRound($pick, 'Wrong', 'owner'));
check('the non-table order is untouched', [$order($pick)['status'], db()->query("SELECT cancelled_at FROM order_items WHERE id = $pickItem")->fetchColumn()], ['preparing', null]);

// #10 a cashier only works on tables at their own branch (tables with no branch belong to every branch)
$tb2 = saveTable(['name' => 'Branch 2 table', 'seats' => 2, 'branch_id' => 2], null);
$vb2 = placeTableRound($cart($cola), $tb2, 'cashier', null, null, $now)['visit_id'];
$tAll = saveTable(['name' => 'Shared table', 'seats' => 2], null);
$vAll = placeTableRound($cart($cola), $tAll, 'cashier', null, null, $now)['visit_id'];
check('branch 1 cashier cannot act on a branch 2 table', [visitAtBranch($vb2, 1), visitAtBranch($vb2, 2), visitAtBranch($vb2, 0)], [false, true, true]);
check('a table with no branch is open to every branch', visitAtBranch($vAll, 1), true);
check('a branch 2 round is not open to a branch 1 cashier', [orderAtBranch(visitRounds($vb2)[0]['id'], 1), orderAtBranch(visitRounds($vb2)[0]['id'], 2)], [false, true]);

// #11 a round can never land on a bill that has just closed
$t21 = saveTable(['name' => 'Table 21', 'seats' => 2], null);
$r21 = placeTableRound($cart($cola), $t21, 'cashier', null, null, $now);
$staleVisit = $visit($r21['visit_id']);
closeVisit($r21['visit_id'], 'stripe', 0, 1, $now);
$q21 = quoteOrder(['cart' => $cart($zinger)['cart'], 'payment_method' => 'cod'], null, 'pos');
refused('a round sent as the bill closes is refused', fn() => addRoundToVisit($staleVisit, getTable($t21), $q21, 'preparing', 'Table 21', 'cashier', null, null, $now));
check('nothing was added to the closed bill', count(visitRounds($r21['visit_id'])), 1);

// #12 a retried close puts back cash that failed to record the first time
$s22 = openShift(22, 1, 0, date('Y-m-d H:i:s', time() - 60));
$t22 = saveTable(['name' => 'Table 22', 'seats' => 2], null);
$r22 = placeTableRound($cart($cola), $t22, 'cashier', null, null, $now);
closeVisit($r22['visit_id'], 'cod', 0, 1, $now, 'cl22', 22);
db()->exec("DELETE FROM cash_entries WHERE order_key = 'V{$r22['visit_id']}'");   // as if the cash write had failed
closeVisit($r22['visit_id'], 'cod', 0, 1, $now, 'cl22', 22);
closeVisit($r22['visit_id'], 'cod', 0, 1, $now, 'cl22', 22);
check('retried close records the missing cash once', [expectedCash($s22), (int)db()->query("SELECT COUNT(*) FROM cash_entries WHERE order_key = 'V{$r22['visit_id']}'")->fetchColumn()], [232.0, 1]);

// #13 the rounds' tax adds up to the bill's tax exactly
db()->exec("INSERT INTO menu_items (name, price, category) VALUES ('Fries', 103, 'sides')");
$fries = (int)db()->query("SELECT id FROM menu_items WHERE name='Fries'")->fetchColumn();
$t23 = saveTable(['name' => 'Table 23', 'seats' => 4], null);
$r23 = [];
foreach ([1, 2, 3] as $_) $r23[] = placeTableRound($cart($fries), $t23, 'cashier', null, null, $now)['order_id'];
$c23 = closeVisit($r23[0] ? $order($r23[0])['visit_id'] * 1 : 0, 'cod', 0, 1, $now, null, 23);
$sumRounds = fn(int $vid) => db()->query("SELECT COALESCE(SUM(tax_amount),0), COALESCE(SUM(total),0) FROM orders WHERE visit_id = $vid AND status <> 'rejected'")->fetch(PDO::FETCH_NUM);
$v23 = (int)$order($r23[0])['visit_id'];
check('round tax adds up to the bill tax', array_map('floatval', $sumRounds($v23)), [(float)$visit($v23)['tax_amount'], (float)$visit($v23)['total'] - (float)$visit($v23)['tip_amount']]);
cancelRound($r23[2], 'Not wanted', 'owner');
check('after a cancel the rounds still add up', array_map('floatval', $sumRounds($v23)), [(float)$visit($v23)['tax_amount'], (float)$visit($v23)['total'] - (float)$visit($v23)['tip_amount']]);

// #14 a waiter who is switched off is signed out on their next tap
db()->exec("UPDATE salesmen SET active = 1, phone_login = 1 WHERE id = $imran");
check('a signed-in waiter stays signed in', waiterSessionValid($imran), true);
db()->exec("UPDATE salesmen SET phone_login = 0 WHERE id = $imran");
check('turning off phone login ends the waiter session', waiterSessionValid($imran), false);
db()->exec("UPDATE salesmen SET phone_login = 1, active = 0 WHERE id = $imran");
check('deactivating a waiter ends the session', waiterSessionValid($imran), false);
db()->exec("UPDATE salesmen SET active = 1 WHERE id = $imran");

// #15 a tip can't be more than the food bill
check('a tip as big as the food bill is fine', tipAmount(700, 'other', 700), 700.0);
refused('a typed tip above the food bill is refused', fn() => tipAmount(700, 'other', 7000));
$t24 = saveTable(['name' => 'Table 24', 'seats' => 2], null);
$r24 = placeTableRound($cart($cola), $t24, 'cashier', null, null, $now);
refused('closing with a tip above the food bill is refused', fn() => closeVisit($r24['visit_id'], 'stripe', 5000, 1, $now));

// #16 a phone that resends the same order (lost reply) makes one order, and a ref only counts at its own table
$t25 = saveTable(['name' => 'Table 25', 'seats' => 2], null);
$q1 = tableOrderHandle(tableScan([], getTable($t25), time()), $cart($cola) + ['client_ref' => 'qr-ref-25'], $now);
$q2 = tableOrderHandle($q1['session'], $cart($cola) + ['client_ref' => 'qr-ref-25'], $now);
check('QR resend makes one order', [$q2['response']['order_id'] ?? '', count(visitRounds($q1['response']['visit_id']))], [$q1['response']['order_id'], 1]);
$t26 = saveTable(['name' => 'Table 26', 'seats' => 2], null);
$q3 = tableOrderHandle(tableScan([], getTable($t26), time()), $cart($cola) + ['client_ref' => 'qr-ref-25'], $now);
check('another table\'s ref does not join that table', ($q3['response']['order_id'] ?? '') !== $q1['response']['order_id'] && ($q3['response']['visit_id'] ?? 0) !== $q1['response']['visit_id'], true);

// #17 card links and the menu redirect work when the shop sits in a folder
check('app root from the script path', [appRootFrom('/t.php', 0), appRootFrom('/shop/t.php', 0), appRootFrom('/admin/table_cards.php', 1), appRootFrom('/shop/admin/table_cards.php', 1), appRootFrom('\\t.php', 0)], ['', '/shop', '', '/shop', '']);

finish();
