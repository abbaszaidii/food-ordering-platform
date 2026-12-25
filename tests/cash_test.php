<?php
// tests/cash_test.php — Cash-up checks. Run: php -d extension=pdo_mysql tests/cash_test.php
require __DIR__ . '/bootstrap.php';

// A live site (no test constants) must still load its own credentials
$live = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(realpath(__DIR__ . '/../config/db.php'), true) . '; echo defined(\'DB_HOST\') ? \'yes\' : \'no\';'));
check('live sites load credentials', trim((string)$live), 'yes');

// Task 1: tables
check('tables exist', (bool)db()->query("SHOW TABLES LIKE 'cash_shifts'")->fetch(), true);
check('orders take car', (bool)db()->query("SHOW COLUMNS FROM orders WHERE Field='order_source' AND Type LIKE '%car%'")->fetch(), true);
// The migration must also apply to a site built from the previous schema (what live sites have)
$mig = testServer();
$mig->exec('DROP DATABASE IF EXISTS ' . DB_NAME . '_mig');
$mig->exec('CREATE DATABASE ' . DB_NAME . '_mig CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mig->exec('USE ' . DB_NAME . '_mig');
$mig->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", schemaBefore('002'))) as $sql) {
    if (trim($sql) !== '') $mig->exec($sql);
}
$migFile = __DIR__ . '/../install/migrations/002_cash_up.sql';
try {
    foreach (explode(";\n", str_replace("\r\n", "\n", (string)@file_get_contents($migFile))) as $sql) if (trim($sql) !== '') $mig->exec($sql);
    check('migration applies to a live site', is_file($migFile) && (bool)$mig->query("SHOW TABLES LIKE 'salesmen'")->fetch(), true);
} catch (PDOException $e) {
    check('migration applies to a live site', $e->getMessage(), true);
}
$mig->exec('DROP DATABASE ' . DB_NAME . '_mig');

// Task 2: cash helper
require_once __DIR__ . '/../config/settings_helper.php';
require_once __DIR__ . '/../config/cash_helper.php';
$o = fn(string $id) => db()->query("SELECT * FROM orders WHERE id = " . db()->quote($id))->fetch();
$day = '2026-11-09 ';

check('destination walk-in cash', cashDestination(['payment_method' => 'cod', 'order_source' => 'walk_in', 'rider_id' => null]), 'drawer_now');
check('destination card', cashDestination(['payment_method' => 'jazzcash', 'order_source' => 'walk_in', 'rider_id' => null]), 'none');
check('destination foodpanda', cashDestination(['payment_method' => 'cod', 'order_source' => 'foodpanda', 'rider_id' => null]), 'none');
check('destination car', cashDestination(['payment_method' => 'cod', 'order_source' => 'car', 'rider_id' => null]), 'salesman');
check('destination rider', cashDestination(['payment_method' => 'cod', 'order_source' => 'online', 'rider_id' => 4]), 'rider');
check('destination delivery', cashDestination(['payment_method' => 'cod', 'order_source' => 'whatsapp', 'rider_id' => null]), 'drawer_on_delivery');
check('no-branch drawer', drawerOf(null), 0);

$s1 = openShift(0, 1, 2000, $day . '09:00:00');
check('open shift', $s1 > 0, true);
refused('second open refused', fn() => openShift(0, 2, 500, $day . '09:05:00'));
check('other branch opens', openShift(2, 3, 1000, $day . '09:06:00') > 0, true);
check('open shift found', (int)openShiftAt(0)['id'], $s1);

$w = fixtureOrder(['total' => 850, 'placed_at' => $day . '09:10:00']);
recordOrderCash($o($w), $day . '09:10:00');
check('walk-in cash counts', expectedCash($s1), 2850.0);
recordOrderCash($o($w), $day . '09:11:00');
check('same order counted once', expectedCash($s1), 2850.0);
recordOrderCash($o(fixtureOrder(['total' => 400, 'payment_method' => 'jazzcash'])), $day . '09:12:00');
check('card not counted', expectedCash($s1), 2850.0);
recordOrderCash($o(fixtureOrder(['total' => 400, 'order_source' => 'foodpanda'])), $day . '09:13:00');
check('foodpanda not counted', expectedCash($s1), 2850.0);

paidOut(0, 300, 'Ice', 1, 'po1', $day . '09:20:00');
check('paid out reduces', expectedCash($s1), 2550.0);
paidOut(0, 300, 'Ice', 1, 'po1', $day . '09:20:01');
check('paid out once per tap', expectedCash($s1), 2550.0);
refused('paid out needs a reason', fn() => paidOut(0, 100, ' ', 1, 'po2', $day . '09:21:00'));
refused('paid out needs an amount', fn() => paidOut(0, 0, 'x', 1, 'po3', $day . '09:21:00'));

$w2 = fixtureOrder(['total' => 500, 'placed_at' => $day . '09:30:00']);
recordOrderCash($o($w2), $day . '09:30:00');
reverseOrderCash($o($w2), $day . '09:35:00');
check('reverse in open shift deletes', expectedCash($s1), 2550.0);

$res = closeShift($s1, 2500, ['1000' => 2, '500' => 1], 1, $day . '17:00:00');
check('blind close expected', $res['expected'], 2550.0);
check('blind close difference', $res['difference'], -50.0);
check('within Rs 50 is ok', $res['status'], 'ok');
refused('close twice refused', fn() => closeShift($s1, 2500, null, 1, $day . '17:01:00'));
check('float defaults to last count', lastCounted(0), 2500.0);
check('short', cashStatus(-150, 50), 'short');
check('over', cashStatus(200, 50), 'over');

$late = fixtureOrder(['total' => 700, 'placed_at' => $day . '10:00:00']);
recordOrderCash($o($late), $day . '10:00:00');
$s2 = openShift(0, 1, 2500, $day . '18:00:00');
// Its cash was in shift 1's drawer when shift 1 was counted, and shift 2's opening cash already includes it
check('late order does not touch the next shift', expectedCash($s2), 2500.0);
check('late order is noted on the shift it happened in', db()->query("SELECT CONCAT(kind, ':', shift_id) FROM cash_entries WHERE order_id = " . db()->quote($late))->fetchColumn(), "adjustment:$s1");
reverseOrderCash($o($w), $day . '18:30:00');
check('reverse after close adjusts', expectedCash($s2), 1650.0);
check('closed shift stays frozen', (float)db()->query("SELECT expected FROM cash_shifts WHERE id = $s1")->fetchColumn(), 2550.0);

db()->exec("INSERT INTO riders (name, phone, pin_hash) VALUES ('Ali', '0300', 'x')");
$r = (int)db()->lastInsertId();
fixtureOrder(['total' => 1200, 'status' => 'delivered', 'order_source' => 'online', 'order_type' => 'delivery', 'rider_id' => $r]);
fixtureOrder(['total' => 900, 'status' => 'on_the_way', 'order_source' => 'online', 'order_type' => 'delivery', 'rider_id' => $r]);
check('rider holds delivered cod', riderCash($r), 1200.0);
$h1 = receiveCash('rider', $r, 1000, 'cashier', 1, 0, 'h1', $day . '19:00:00');
check('handover lowers rider', riderCash($r), 200.0);
check('handover fills drawer', expectedCash($s2), 2650.0);
check('same client_ref once', receiveCash('rider', $r, 1000, 'cashier', 1, 0, 'h1', $day . '19:00:02'), $h1);
check('rider not lowered twice', riderCash($r), 200.0);
check('handover line names the person', db()->query("SELECT note FROM cash_entries WHERE kind = 'handover' ORDER BY id LIMIT 1")->fetchColumn(), 'From Ali (rider)');
receiveCash('rider', $r, 200, 'owner', null, null, 'h2', $day . '19:05:00');
check('owner receipt clears rider', riderCash($r), 0.0);
check('owner receipt skips drawer', expectedCash($s2), 2650.0);
// Pressing "Received by me" again must not record money that was never handed over
refused('cannot receive from someone holding nothing', fn() => receiveCash('rider', $r, 200, 'owner', null, null, 'h2b', $day . '19:05:30'));
check('a second press leaves the rider at zero, not owed', riderCash($r), 0.0);
db()->exec("INSERT INTO riders (name, phone, pin_hash) VALUES ('Extra Rider', '0399', 'x')");
$r2 = (int)db()->lastInsertId();
fixtureOrder(['total' => 500, 'status' => 'delivered', 'order_source' => 'online', 'order_type' => 'delivery', 'rider_id' => $r2]);
refused('cannot receive more than the person holds', fn() => receiveCash('rider', $r2, 800, 'cashier', 1, 0, 'h2c', $day . '19:05:40'));
check('cash received by the owner is listed', array_sum(array_column(ownerReceipts($day . '00:00:00', $day . '23:59:59'), 'amount')), 200.0);
refused('cashier receive needs open shift', fn() => receiveCash('rider', $r, 10, 'cashier', 1, 7, 'h3', $day . '19:06:00'));

db()->exec("INSERT INTO salesmen (name, phone, branch_id, commission_type, commission_value) VALUES ('Bilal', '0301', NULL, 'percent', 5)");
$sm = (int)db()->lastInsertId();
fixtureOrder(['subtotal' => 1000, 'discount' => 100, 'total' => 900, 'order_source' => 'car', 'salesman_id' => $sm, 'car_number' => 'LEA-123', 'placed_at' => $day . '20:00:00']);
fixtureOrder(['total' => 300, 'order_source' => 'car', 'salesman_id' => $sm, 'status' => 'rejected', 'placed_at' => $day . '20:05:00']);
check('salesman holds car cash', salesmanCash($sm), 900.0);
db()->exec("UPDATE salesmen SET active = 0 WHERE id = $sm");
$holders = array_values(array_filter(peopleHoldingCash(null), fn($p) => $p['type'] === 'salesman' && (int)$p['id'] === $sm));
check('inactive holder still listed', $holders ? (float)$holders[0]['amount'] : null, 900.0);
$smRow = db()->query("SELECT * FROM salesmen WHERE id = $sm")->fetch();
check('percent commission', salesmanCommission($smRow, $day . '00:00:00', $day . '23:59:59'), 45.0);
db()->exec("INSERT INTO salesmen (name, commission_type, commission_value) VALUES ('Kamran', 'fixed', 20)");
$sf = (int)db()->lastInsertId();
foreach ([1, 2, 3] as $i) fixtureOrder(['total' => 100, 'order_source' => 'car', 'salesman_id' => $sf, 'placed_at' => $day . '21:0' . $i . ':00']);
fixtureOrder(['total' => 100, 'order_source' => 'car', 'salesman_id' => $sf, 'status' => 'rejected', 'placed_at' => $day . '21:09:00']);
check('fixed commission', salesmanCommission(db()->query("SELECT * FROM salesmen WHERE id = $sf")->fetch(), $day . '00:00:00', $day . '23:59:59'), 60.0);
// Task 3: orders feed the drawer, Car orders
require_once __DIR__ . '/../config/branches_helper.php';
require_once __DIR__ . '/../config/deals_helper.php';
require_once __DIR__ . '/../config/order_helper.php';
require_once __DIR__ . '/../config/pos_helper.php';
db()->exec("INSERT INTO menu_items (name, price, category) VALUES ('Zinger', 500, 'burgers')");
$item = (int)db()->lastInsertId();
$B = 5;
$now = fn() => date('Y-m-d H:i:s');
$body = fn(array $over = []) => $over + ['cart' => [['id' => $item, 'qty' => 1]], 'payment_method' => 'cod', 'order_source' => 'walk_in', 'customer_name' => 'Ahmed'];
refused('live order without shift refused', fn() => placePosOrder($body(), 1, $B, $now()));
$s5 = openShift($B, 1, 0, date('Y-m-d H:i:s', time() - 3600));
$walk = placePosOrder($body(), 1, $B, $now());
check('walk-in counts when placed', expectedCash($s5), 500.0);

db()->exec("INSERT INTO salesmen (name, branch_id) VALUES ('Usman', $B)");
$usman = (int)db()->lastInsertId();
refused('car order needs salesman', fn() => placePosOrder($body(['order_source' => 'car', 'car_number' => 'LEA-1']), 1, $B, $now()));
refused('car order needs number', fn() => placePosOrder($body(['order_source' => 'car', 'salesman_id' => $usman, 'car_number' => ' ']), 1, $B, $now()));
refused('car order needs active salesman', fn() => placePosOrder($body(['order_source' => 'car', 'salesman_id' => $sm, 'car_number' => 'LEA-1']), 1, $B, $now()));
$car = $o(placePosOrder($body(['order_source' => 'car', 'salesman_id' => $usman, 'car_number' => ' lea-123 ']), 1, $B, $now()));
check('car order stored', [$car['order_source'], $car['order_type'], (int)$car['salesman_id'], $car['car_number']], ['car', 'pickup', $usman, 'LEA-123']);
check('car cash goes to salesman', salesmanCash($usman), 500.0);
check('car cash not in drawer', expectedCash($s5), 500.0);

$wa = placePosOrder($body(['order_source' => 'whatsapp', 'customer_phone' => '0300', 'customer_address' => 'DHA']), 1, $B, $now());
check('rider-less delivery not counted before delivery', expectedCash($s5), 500.0);
changeOrderStatus($wa, 'delivered');
check('rider-less delivery counts on delivery', expectedCash($s5), 1000.0);
changeOrderStatus($wa, 'delivered');
db()->prepare("UPDATE orders SET status = 'on_the_way' WHERE id = ?")->execute([$wa]);
changeOrderStatus($wa, 'delivered');
check('delivered twice counted once', expectedCash($s5), 1000.0);

$pick = fixtureOrder(['total' => 650, 'order_source' => 'online', 'order_type' => 'pickup', 'branch_id' => $B]);
changeOrderStatus($pick, 'delivered');
check('online pickup counts when collected', expectedCash($s5), 1650.0);
$rid = fixtureOrder(['total' => 800, 'order_source' => 'online', 'order_type' => 'delivery', 'branch_id' => $B, 'status' => 'on_the_way', 'rider_id' => $r]);
changeOrderStatus($rid, 'delivered');
check('rider delivery not in drawer', expectedCash($s5), 1650.0);
check('rider delivery goes to rider', riderCash($r), 800.0);
changeOrderStatus($walk, 'rejected');
check('walk-in rejected in open shift removed', expectedCash($s5), 1150.0);

// Task 4: offline orders upload with the time they were taken
$iso = fn(int $ts) => gmdate('Y-m-d\TH:i:s.000\Z', $ts);   // what the tablet sends (JavaScript toISOString)
$t = time();
$off = $o(placePosOrder($body(['taken_at' => $iso($t - 1800), 'client_ref' => 'off1']), 1, $B, $now()));
check('offline order keeps its time', $off['placed_at'], date('Y-m-d H:i:s', $t - 1800));
check('same client_ref twice makes one order', placePosOrder($body(['taken_at' => $iso($t - 1800), 'client_ref' => 'off1']), 1, $B, $now()), $off['id']);
$fut = $o(placePosOrder($body(['taken_at' => $iso($t + 2 * 86400), 'client_ref' => 'off2']), 1, $B, date('Y-m-d H:i:s', $t)));
check('clock in future clamped', $fut['placed_at'], date('Y-m-d H:i:s', $t));
$old = $o(placePosOrder($body(['taken_at' => $iso($t - 30 * 86400), 'client_ref' => 'off3']), 1, $B, date('Y-m-d H:i:s', $t)));
check('clock days old clamped', $old['placed_at'], date('Y-m-d H:i:s', $t - 7 * 86400));
$noShift = placePosOrder($body(['taken_at' => $iso($t - 60), 'client_ref' => 'off4']), 1, 9, $now());
check('offline order allowed with no shift', (bool)$noShift, true);
check('cash taken with no shift open stays outside any shift', db()->query("SELECT shift_id FROM cash_entries WHERE order_id = " . db()->quote($noShift))->fetchColumn(), null);
$s9 = openShift(9, 1, 616, $now());
check('the next opening count already includes it', expectedCash($s9), 616.0);
// Internet down at opening: orders taken first, shift opened after, upload lands after the open
$s13 = openShift(13, 1, 1000, date('Y-m-d H:i:s', $t - 300));
$before = placePosOrder($body(['taken_at' => $iso($t - 600), 'client_ref' => 'off6']), 1, 13, $now());
check('order taken before the shift opened is not added to it', expectedCash($s13), 1000.0);
closeShift($s13, 1000, null, 1, $now());
$s13b = openShift(13, 1, 1000, $now());
check('nor to any later shift', expectedCash($s13b), 1000.0);
$c6 = openShift(6, 1, 0, date('Y-m-d H:i:s', $t - 3 * 3600));
closeShift($c6, 616, null, 1, date('Y-m-d H:i:s', $t - 2 * 3600));
$n6 = openShift(6, 1, 616, date('Y-m-d H:i:s', $t - 3600));
$lateOff = placePosOrder($body(['taken_at' => $iso($t - 150 * 60), 'client_ref' => 'off5']), 1, 6, $now());
check('offline order uploaded after its shift closed is noted on that shift', db()->query("SELECT CONCAT(kind, ':', shift_id) FROM cash_entries WHERE order_id = " . db()->quote($lateOff))->fetchColumn(), "adjustment:$c6");
check('closed shift numbers stay frozen', (float)db()->query("SELECT expected FROM cash_shifts WHERE id = $c6")->fetchColumn(), 0.0);
check('next cashier not made short by a late upload', expectedCash($n6), 616.0);

// A tablet whose clock is 3 hours behind: the time is worked out from how long ago the order was taken
$lag = 3 * 3600;
$skew = $o(placePosOrder($body(['taken_at' => $iso($t - $lag - 1800), 'sent_at' => $iso($t - $lag), 'client_ref' => 'off7']), 1, $B, date('Y-m-d H:i:s', $t)));
check('wrong tablet clock corrected', $skew['placed_at'], date('Y-m-d H:i:s', $t - 1800));

// A retry after the cash write failed still records the cash
$dd = placePosOrder($body(['client_ref' => 'dd1']), 1, $B, $now());
db()->prepare('DELETE FROM cash_entries WHERE order_id = ?')->execute([$dd]);
$before5 = expectedCash($s5);
placePosOrder($body(['client_ref' => 'dd1']), 1, $B, $now());
check('retry records missing cash once', expectedCash($s5) - $before5, 500.0);
placePosOrder($body(['client_ref' => 'dd1']), 1, $B, $now());
check('second retry adds nothing', expectedCash($s5) - $before5, 500.0);

// Task 5: what the cashier screen is told
$st = cashierCashStatus($B);
check('cash endpoint never leaks expected before close', array_intersect(['expected', 'difference'], array_keys($st)) === [] && !str_contains(json_encode($st), '"expected"'), true);
check('status shows the open shift', $st['shift_open'], true);
check('status lists people holding cash here', in_array('Usman', array_column($st['holders'], 'name'), true), true);
check('status lists active salesmen here (no-branch ones work everywhere)', array_column($st['salesmen'], 'name'), ['Kamran', 'Usman']);
check('status lists people who can hand in', in_array('Ali', array_column($st['people'], 'name'), true), true);
$st9 = cashierCashStatus(11);
check('no shift: default float offered', [$st9['shift_open'], $st9['default_float']], [false, 0.0]);

// Task 6: one label for Car orders everywhere
check('car label', orderCarLabel($car), 'CAR · LEA-123 · Usman');
check('no label for other orders', orderCarLabel($o($w)), '');

// Task 7: dashboard warnings
$t = time();
$sh8 = openShift(8, 1, 1000, date('Y-m-d H:i:s', $t - 5 * 3600));
closeShift($sh8, 800, null, 1, date('Y-m-d H:i:s', $t - 3600));
openShift(12, 1, 0, date('Y-m-d H:i:s', $t - 20 * 3600));
db()->exec("INSERT INTO salesmen (name, branch_id) VALUES ('Shahid', 8)");
$shahid = (int)db()->lastInsertId();
fixtureOrder(['total' => 450, 'order_source' => 'car', 'salesman_id' => $shahid, 'branch_id' => 8]);
$needText = implode(' | ', array_column(cashNeeds(date('Y-m-d H:i:s', $t)), 1));
check('needs list shows short shift', str_contains($needText, 'Shift short by Rs 200'), true);
check('needs list shows overdue shift', str_contains($needText, 'Cash-up not done'), true);
check('needs list shows cash still with staff after closing', str_contains($needText, 'Rs 450 still with Shahid'), true);
check('needs list skips staff while their branch is open', str_contains($needText, 'Usman'), false);
check('needs list skips an OK shift', substr_count($needText, 'Shift short'), 1);

// Riders' old deliveries from before Cash-up was installed are not cash they hold
db()->exec("INSERT INTO riders (name, phone, pin_hash) VALUES ('Old Timer', '0302', 'x')");
$oldRider = (int)db()->lastInsertId();
fixtureOrder(['total' => 5000, 'status' => 'delivered', 'order_source' => 'online', 'order_type' => 'delivery', 'rider_id' => $oldRider, 'placed_at' => '2026-10-01 12:00:00']);
fixtureOrder(['total' => 300, 'status' => 'delivered', 'order_source' => 'online', 'order_type' => 'delivery', 'rider_id' => $oldRider, 'placed_at' => date('Y-m-d H:i:s')]);
db()->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('cash_tracking_since', '2026-11-01 00:00:00')");
check('cash before tracking started is ignored', riderCash($oldRider), 300.0);
check('migration starts tracking from install time', str_contains((string)file_get_contents(__DIR__ . '/../install/migrations/002_cash_up.sql'), "'cash_tracking_since'"), true);

check('no commission',salesmanCommission(['id' => $sf, 'commission_type' => 'none', 'commission_value' => 0], $day . '00:00:00', $day . '23:59:59'), 0.0);

finish();
