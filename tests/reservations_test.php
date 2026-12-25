<?php
// tests/reservations_test.php — Bookings, floor plan and clock-in screen checks. Run: php -d extension=pdo_mysql tests/reservations_test.php
require __DIR__ . '/bootstrap.php';

// ── Task 1: migration and floor layout ───────────────────
// The migration must apply to a site built from the last released schema
$mig = testServer();
$mig->exec('DROP DATABASE IF EXISTS ' . DB_NAME . '_mig');
$mig->exec('CREATE DATABASE ' . DB_NAME . '_mig CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mig->exec('USE ' . DB_NAME . '_mig');
$mig->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", schemaBefore('006'))) as $sql) {
    if (trim($sql) !== '') $mig->exec($sql);
}
$migFile = __DIR__ . '/../install/migrations/006_reservations_floor.sql';
try {
    for ($run = 0; $run < 2; $run++) {   // safe to run twice
        foreach (explode(";\n", str_replace("\r\n", "\n", (string)@file_get_contents($migFile))) as $sql) if (trim($sql) !== '') $mig->exec($sql);
    }
    check('migration applies to the last released site', is_file($migFile) && (bool)$mig->query("SHOW TABLES LIKE 'reservations'")->fetch()
        && $mig->query("SELECT setting_value FROM settings WHERE setting_key = 'bookings_paused'")->fetchColumn() === '1', true);
} catch (PDOException $e) {
    check('migration applies to the last released site', $e->getMessage(), true);
}
$mig->exec('DROP DATABASE ' . DB_NAME . '_mig');

check('booking tables exist', [
    (bool)db()->query("SHOW TABLES LIKE 'reservations'")->fetch(),
    (bool)db()->query("SHOW TABLES LIKE 'clock_devices'")->fetch(),
    (bool)db()->query("SHOW COLUMNS FROM dine_tables LIKE 'shape'")->fetch(),
], [true, true, true]);

require_once __DIR__ . '/../config/settings_helper.php';
require_once __DIR__ . '/../config/branches_helper.php';
require_once __DIR__ . '/../config/deals_helper.php';
require_once __DIR__ . '/../config/order_helper.php';
require_once __DIR__ . '/../config/pos_helper.php';
require_once __DIR__ . '/../config/floor_helper.php';
dineShopOpenOverride(true);
$setS = fn(string $k, string $v) => db()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);

db()->exec("INSERT INTO dine_areas (name, sort_order) VALUES ('Ground floor', 1), ('Roof', 2)");
$area1 = (int)db()->query("SELECT id FROM dine_areas WHERE name='Ground floor'")->fetchColumn();
$area2 = (int)db()->query("SELECT id FROM dine_areas WHERE name='Roof'")->fetchColumn();
$t1 = saveTable(['name' => 'T1', 'seats' => 4, 'area_id' => $area1], null);
$t2 = saveTable(['name' => 'T2', 'seats' => 2, 'area_id' => $area1], null);
$t3 = saveTable(['name' => 'T3', 'seats' => 2, 'area_id' => $area1], null);
$t4 = saveTable(['name' => 'T4', 'seats' => 4, 'area_id' => $area1], null);

$saved = saveTableLayout($t1, ['x' => 133, 'y' => 47, 'w' => 95, 'h' => 95, 'shape' => 'round']);
check('layout snaps to 20', [$saved['x'], $saved['y'], $saved['w']], [140, 40, 100]);
$edge = saveTableLayout($t1, ['x' => 990, 'y' => 700, 'w' => 100, 'h' => 100]);
check('layout stays inside the floor', [$edge['x'] + $edge['w'] <= FLOOR_W, $edge['y'] + $edge['h'] <= FLOOR_H], [true, true]);
refused('unknown shape refused', fn() => saveTableLayout($t1, ['x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'shape' => 'star']));
refused('unknown area refused', fn() => saveTableLayout($t1, ['x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'area_id' => 9999]));
saveTableLayout($t1, ['x' => 140, 'y' => 40, 'w' => 100, 'h' => 100, 'shape' => 'round']);

$lay = floorLayout(0);
$boxes = [];
foreach ($lay['areas'] as $a) foreach ($a['tables'] as $t) if ((int)$a['id'] === $area1) $boxes[] = $t;
$noOverlap = count($boxes) === 4;
foreach ($boxes as $i => $a) foreach ($boxes as $j => $b) {
    if ($i < $j && $a['x'] < $b['x'] + $b['w'] && $b['x'] < $a['x'] + $a['w'] && $a['y'] < $b['y'] + $b['h'] && $b['y'] < $a['y'] + $a['h']) $noOverlap = false;
}
check('unplaced tables get a grid spot that does not overlap', $noOverlap, true);
check('a floor with no tables still shows', in_array($area2, array_column($lay['areas'], 'id'), true), true);
check('the saved shape comes back', array_values(array_filter($boxes, fn($t) => $t['id'] === $t1))[0]['shape'] ?? null, 'round');

saveTableLayout($t4, ['x' => 140, 'y' => 300, 'w' => 80, 'h' => 80, 'area_id' => $area2]);
$moved = getTable($t4);
check('a table moved to another area keeps its layout', [(int)$moved['area_id'], (int)$moved['pos_x']], [$area2, 140]);
saveTableLayout($t4, ['x' => 400, 'y' => 300, 'w' => 80, 'h' => 80, 'area_id' => $area1]);

// ── Task 2: booking rules ────────────────────────────────
require_once __DIR__ . '/../config/booking_helper.php';
$setS('store_name', 'Demo Kitchen');
$now = '2026-11-20 12:00:00';   // a Friday
$bk = fn(array $over) => $over + ['name' => 'Guest', 'phone' => '0333-' . random_int(1000000, 9999999), 'party_size' => 2];

$b1 = createBooking(['name' => 'Sara', 'phone' => '0300-1234567', 'party_size' => 4, 'starts_at' => '2026-11-20 19:00:00', 'table_id' => $t1], 'phone', 'owner', $now);
check('staff booking is confirmed for the hold time', [getBooking($b1)['status'], getBooking($b1)['ends_at'], getBooking($b1)['phone_key']], ['confirmed', '2026-11-20 20:30:00', '923001234567']);
refused('overlapping staff booking refused', fn() => createBooking($bk(['starts_at' => '2026-11-20 20:00:00', 'table_id' => $t1]), 'phone', 'owner', $now));
refused('booking that starts earlier and runs into it refused', fn() => createBooking($bk(['starts_at' => '2026-11-20 18:00:00', 'table_id' => $t1]), 'phone', 'owner', $now));
check('touching windows allowed', createBooking($bk(['starts_at' => '2026-11-20 20:30:00', 'table_id' => $t1]), 'phone', 'owner', $now) > 0, true);
refused('party bigger than the table refused', fn() => createBooking($bk(['party_size' => 5, 'starts_at' => '2026-11-20 15:00:00', 'table_id' => $t2]), 'phone', 'owner', $now));
refused('staff booking needs a table', fn() => createBooking($bk(['starts_at' => '2026-11-20 15:00:00']), 'phone', 'owner', $now));
refused('name needed', fn() => createBooking($bk(['name' => ' ', 'starts_at' => '2026-11-20 15:00:00', 'table_id' => $t2]), 'phone', 'owner', $now));
refused('a short phone number refused', fn() => createBooking($bk(['phone' => '12345', 'starts_at' => '2026-11-20 15:00:00', 'table_id' => $t2]), 'phone', 'owner', $now));
refused('a booking already over refused', fn() => createBooking($bk(['starts_at' => '2026-11-20 09:00:00', 'table_id' => $t2]), 'phone', 'owner', $now));

$w = createBooking(['name' => 'Ali', 'phone' => '+92 321 7654321', 'party_size' => 2, 'starts_at' => '2026-11-20 19:00:00', 'client_ref' => 'r1', 'tags' => 'birthday,bogus'], 'website', null, $now);
check('website booking is requested with no table', [getBooking($w)['status'], getBooking($w)['table_id'], getBooking($w)['tags']], ['requested', null, 'birthday']);
check('same client_ref returns the same booking', createBooking(['name' => 'Ali', 'phone' => '+92 321 7654321', 'party_size' => 2, 'starts_at' => '2026-11-20 19:00:00', 'client_ref' => 'r1'], 'website', null, $now), $w);
refused('phone formats match: one booking per slot', fn() => createBooking(['name' => 'Ali', 'phone' => '0321-7654321', 'party_size' => 2, 'starts_at' => '2026-11-20 19:00:00', 'client_ref' => 'r2'], 'website', null, $now));
refused('website booking less than 30 minutes ahead refused', fn() => createBooking($bk(['starts_at' => '2026-11-20 12:15:00', 'client_ref' => 'r3']), 'website', null, $now));
refused('website booking more than 30 days ahead refused', fn() => createBooking($bk(['starts_at' => '2026-12-25 19:00:00', 'client_ref' => 'r4']), 'website', null, $now));
refused('overlapping accept refused', fn() => acceptBooking($w, $t1, 'owner', $now));
refused('accepting onto a table too small refused', fn() => acceptBooking(createBooking($bk(['party_size' => 3, 'starts_at' => '2026-11-21 19:00:00', 'client_ref' => 'r5']), 'website', null, $now), $t2, 'owner', $now));
acceptBooking($w, $t2, 'owner', $now);
check('accepted booking is confirmed on its table', [getBooking($w)['status'], (int)getBooking($w)['table_id'], getBooking($w)['confirmed_by']], ['confirmed', $t2, 'owner']);
refused('accepting twice refused', fn() => acceptBooking($w, $t2, 'owner', $now));
$w2 = createBooking($bk(['starts_at' => '2026-11-21 20:00:00', 'client_ref' => 'r6']), 'website', null, $now);
refused('decline needs a reason', fn() => declineBooking($w2, ' ', 'owner'));
declineBooking($w2, 'Fully booked that night', 'owner');
check('declined with its reason', [getBooking($w2)['status'], getBooking($w2)['decline_reason']], ['declined', 'Fully booked that night']);

// A website dine-in order that staff gave a table (13:30) holds it for the hold time
$web = fixtureOrder(['order_source' => 'online', 'order_type' => 'dine_in', 'status' => 'pending', 'customer_name' => 'Zara', 'scheduled_for' => '2026-11-20 13:30:00', 'placed_at' => $now]);
reserveTable($t3, $web, $now);
check('reserved website dine-in order blocks the table', tableFreeFor($t3, '2026-11-20 13:00:00', '2026-11-20 14:30:00', null, $now), false);
check('reserved website dine-in order does not block tonight', tableFreeFor($t3, '2026-11-20 19:00:00', '2026-11-20 20:30:00', null, $now), true);
joinOrOpenVisit($t4, 'cashier', null, null, $now);
check('open walk-in blocks a booking within the hold', tableFreeFor($t4, '2026-11-20 13:00:00', '2026-11-20 14:30:00', null, $now), false);
check('open walk-in does not block tonight', tableFreeFor($t4, '2026-11-20 19:00:00', '2026-11-20 20:30:00', null, $now), true);

refused('no-show before the late time refused', fn() => markNoShow($b1, '2026-11-20 19:10:00'));
markNoShow($b1, '2026-11-20 19:16:00');
check('no-show counted across phone formats', [getBooking($b1)['status'], noShowCount('+923001234567')], ['no_show', 1]);
check('a no-show frees the table', tableFreeFor($t1, '2026-11-20 19:00:00', '2026-11-20 20:30:00', null, $now), true);

$b3 = createBooking($bk(['name' => 'Hina', 'starts_at' => '2026-11-20 20:30:00', 'table_id' => $t2]), 'phone', 'owner', $now);
refused('declined booking cannot be seated', fn() => seatBooking($w2, $t1, '2026-11-20 20:31:00'));
$v = seatBooking($b3, null, '2026-11-20 20:31:00');
check('seating opens the table visit and links it', [getBooking($b3)['status'], (int)getBooking($b3)['visit_id'], (int)getVisit($v)['reservation_id'], (int)getVisit($v)['party_size']], ['seated', $v, $b3, 2]);
refused('a seated table cannot be double-seated', fn() => seatBooking(createBooking($bk(['starts_at' => '2026-11-20 23:00:00', 'table_id' => $t1]), 'phone', 'owner', $now), $t2, '2026-11-20 20:40:00'));
db()->exec("INSERT INTO menu_items (name, price, category) VALUES ('Club', 600, 'sandwiches')");
$club = (int)db()->query("SELECT id FROM menu_items WHERE name='Club'")->fetchColumn();
$round = placeTableRound(['cart' => [['id' => $club, 'qty' => 1]]], $t2, 'cashier', null, null, '2026-11-20 20:35:00');
if (($round['status'] ?? '') === 'pending') acceptTableRound($round['order_id']);
closeVisit($v, 'cod', 0, null, '2026-11-20 21:30:00');
check('closing the bill completes the booking', getBooking($b3)['status'], 'completed');

$wa = bookingWhatsApp(getBooking($w), 'confirmed');
check('WhatsApp link uses the 92 number and names the day', [str_starts_with($wa, 'https://wa.me/923217654321?text='), str_contains(urldecode($wa), 'Fri 20 Nov'), str_contains(urldecode($wa), 'Demo Kitchen')], [true, true, true]);
check('decline message carries the reason', str_contains(urldecode(bookingWhatsApp(getBooking($w2), 'declined')), 'Fully booked that night'), true);
check('phone keys', [phoneKey('0300-1234567'), phoneKey('+92 300 1234567'), phoneKey('0092 300 1234567'), phoneKey('3001234567')], ['923001234567', '923001234567', '923001234567', '923001234567']);

// ── Task 3: time slots ───────────────────────────────────
$setS('shop_open_time', '12:00');
$setS('shop_close_time', '23:00');
$setS('shop_days_closed', '');
$at = fn(array $slots) => array_column($slots, 'at');
$slots = bookingSlots(0, '2026-11-21', 2, $now);
check('first and last slot', [$slots[0]['at'], end($slots)['at'], $slots[0]['label']], ['2026-11-21 12:00:00', '2026-11-21 21:30:00', '12:00 pm']);
check('15-minute steps', $slots[1]['at'], '2026-11-21 12:15:00');
// Tonight: T1 has 20:30 (touching booking); T4 seats 4 and is free tonight. Book T4 at 19:00 so no 4-seater is free at 19:00.
createBooking($bk(['party_size' => 4, 'starts_at' => '2026-11-20 19:00:00', 'table_id' => $t4]), 'phone', 'owner', $now);
createBooking($bk(['party_size' => 4, 'starts_at' => '2026-11-20 19:00:00', 'table_id' => $t1]), 'phone', 'owner', $now);
check('booked-out time is not offered for 4', in_array('2026-11-20 19:00:00', $at(bookingSlots(0, '2026-11-20', 4, $now)), true), false);
check('the same time is still offered for 2', in_array('2026-11-20 19:00:00', $at(bookingSlots(0, '2026-11-20', 2, $now)), true), true);
check('nothing in the next 30 minutes', min($at(bookingSlots(0, '2026-11-20', 2, '2026-11-20 18:50:00'))) >= '2026-11-20 19:30:00', true);
check('a party bigger than every table gets nothing', bookingSlots(0, '2026-11-21', 9, $now), []);
$setS('shop_open_time', '18:00');
$setS('shop_close_time', '02:00');
$late = bookingSlots(0, '2026-11-21', 2, $now);
check('after-midnight slot belongs to the opening day', [in_array('2026-11-22 00:30:00', $at($late), true), end($late)['at']], [true, '2026-11-22 00:30:00']);
db()->exec("INSERT INTO store_holidays (date, reason, all_day) VALUES ('2026-11-25', 'Family event', 1)");
db()->exec("INSERT INTO store_holidays (date, reason, all_day, start_time, end_time) VALUES ('2026-11-26', 'Prayer', 0, '18:00:00', '19:00:00')");
$days = array_column(bookingDays($now), null, 'date');
check('holiday has no slots and shows closed', [bookingSlots(0, '2026-11-25', 2, $now), $days['2026-11-25']['open']], [[], false]);
check('part-day holiday hides only its hours', [in_array('2026-11-26 18:30:00', $at(bookingSlots(0, '2026-11-26', 2, $now)), true), in_array('2026-11-26 19:30:00', $at(bookingSlots(0, '2026-11-26', 2, $now)), true)], [false, true]);
$setS('shop_days_closed', '1');   // Mondays
check('weekly closed day shows closed', [$days['2026-11-23']['open'] ?? null, array_column(bookingDays($now), null, 'date')['2026-11-23']['open']], [true, false]);
check('31 days offered, first is today', [count(bookingDays($now)), bookingDays($now)[0]['label']], [31, 'Today']);
$setS('shop_days_closed', '');
$setS('shop_open_time', '12:00');
$setS('shop_close_time', '23:00');

// ── Task 4: switch and website booking ───────────────────
$good  = ['action' => 'send', 'date' => '2026-11-21', 'at' => '2026-11-21 19:00:00', 'party' => 2, 'name' => 'Noor', 'phone' => '0345-1112223', 'note' => 'Window please', 'client_ref' => 'web1'];
$good2 = ['client_ref' => 'web2', 'phone' => '0345-1112224'] + $good;
$good3 = ['client_ref' => 'web3', 'phone' => '0345-1112225'] + $good;
check('switch off by default refuses the website', [bookEndpoint($good, $now)['status'], websiteBookingsOpen()], [403, false]);
check('days and slots are refused too while off', bookEndpoint(['action' => 'slots', 'date' => '2026-11-21', 'party' => 2], $now)['status'], 403);
$setS('bookings_paused', '0');
$r = bookEndpoint($good, $now);
check('switch on accepts', [$r['status'], $r['body']['ok'] ?? null, getBooking((int)$r['body']['id'])['status'] ?? null], [200, true, 'requested']);
check('days list for the page', count(bookEndpoint(['action' => 'days'], $now)['body']['days']), 31);
check('slots list for the page', bookEndpoint(['action' => 'slots', 'date' => '2026-11-21', 'party' => 2], $now)['body']['slots'][0]['at'] ?? null, '2026-11-21 12:00:00');
check('a time that is not a slot is refused', bookEndpoint(['at' => '2026-11-21 19:07:00'] + $good3, $now)['status'], 400);
check('a filled honeypot is quietly ignored', [bookEndpoint(['website' => 'http://spam'] + $good3, $now)['body']['ok'] ?? null, (int)db()->query("SELECT COUNT(*) FROM reservations WHERE client_ref = 'web3'")->fetchColumn()], [true, 0]);
$setS('dinein_paused', '1');
check('customer dine-in off also refuses', bookEndpoint($good2, $now)['status'], 403);
check('staff booking still works while switched off', createBooking($bk(['starts_at' => '2026-11-22 13:00:00', 'table_id' => $t2]), 'phone', 'owner', $now) > 0, true);
$setS('dinein_paused', '0');
$setS('bookings_paused', '1');

// ── Task 5: live floor state, walk-ins, moving a party, the endpoint ──
db()->exec("INSERT INTO dine_areas (name, sort_order) VALUES ('Patio', 3)");
$patio = (int)db()->query("SELECT id FROM dine_areas WHERE name='Patio'")->fetchColumn();
$mk = fn(string $n, int $seats = 4) => saveTable(['name' => $n, 'seats' => $seats, 'area_id' => $patio], null);
[$tFree, $tRes, $tLate, $tSeat, $tFood, $tBill, $tLater, $tRes2] = [$mk('P-Free'), $mk('P-Res'), $mk('P-Late'), $mk('P-Seat'), $mk('P-Food'), $mk('P-Bill'), $mk('P-Later'), $mk('P-Res2')];
$n5 = '2026-11-27 18:00:00';
$made = '2026-11-27 12:00:00';
createBooking(['name' => 'Sara', 'phone' => '0300-1234567', 'party_size' => 4, 'starts_at' => '2026-11-27 18:20:00', 'table_id' => $tRes, 'tags' => 'vip'], 'phone', 'owner', $made);
$late = createBooking(['name' => 'Ali', 'phone' => '0301-5550001', 'party_size' => 2, 'starts_at' => '2026-11-27 17:40:00', 'table_id' => $tLate], 'phone', 'owner', $made);
createBooking(['name' => 'Rida', 'phone' => '0301-5550002', 'party_size' => 2, 'starts_at' => '2026-11-27 19:00:00', 'table_id' => $tRes2], 'phone', 'owner', $made);
createBooking(['name' => 'Omar', 'phone' => '0301-5550003', 'party_size' => 2, 'starts_at' => '2026-11-27 20:00:00', 'table_id' => $tLater], 'phone', 'owner', $made);
joinOrOpenVisit($tSeat, 'cashier', null, null, '2026-11-27 17:30:00');
placeTableRound(['cart' => [['id' => $club, 'qty' => 1]]], $tFood, 'cashier', null, null, '2026-11-27 17:45:00');
$rb = placeTableRound(['cart' => [['id' => $club, 'qty' => 1]]], $tBill, 'cashier', null, null, '2026-11-27 17:00:00');
db()->exec("UPDATE orders SET served_at = '2026-11-27 17:20:00' WHERE id = " . db()->quote($rb['order_id']));
requestBill($rb['visit_token'], '2026-11-27 17:55:00');

$fs = floorState(0, $n5);
$st = [];
foreach ($fs['areas'] as $a) foreach ($a['tables'] as $t) $st[$t['id']] = $t['state'];
check('states in order', [$st[$tFree], $st[$tRes], $st[$tLate], $st[$tSeat], $st[$tFood], $st[$tBill]], ['free', 'reserved', 'late', 'seated', 'food', 'bill']);
check('booking 2 hours away is still free', [$st[$tLater], $st[$tRes2]], ['free', 'free']);
$stateOf = function (array $fs, int $id) { foreach ($fs['areas'] as $a) foreach ($a['tables'] as $t) if ($t['id'] === $id) return $t['state']; return null; };
check('reserved website dine-in order shows reserved', $stateOf(floorState(0, '2026-11-20 13:20:00'), $t3), 'reserved');   // T3, held from 13:30
$up = array_values(array_filter($fs['upcoming'], fn($b) => substr($b['at'], 0, 10) === '2026-11-27'));
check('upcoming list is by time with no-show warning', [array_column($up, 'name'), $up[1]['noshows'], $up[0]['late'], $up[1]['tags']], [['Ali', 'Sara', 'Rida', 'Omar'], 1, true, ['vip']]);
check('seated list has minutes and bill', array_column(array_filter($fs['seated'], fn($s) => $s['table_id'] === $tFood), 'minutes'), [15]);
$tables = [];
foreach ($fs['areas'] as $a) foreach ($a['tables'] as $t) $tables[$t['id']] = $t;
check('a table shows its guest and next booking', [$tables[$tRes]['guest'], $tables[$tLater]['next']['name'] ?? null], ['Sara', 'Omar']);

$r = seatWalkIn($tRes2, 2, $n5, false);
check('walk-in near a booking asks first', [$r['visit_id'], str_contains($r['warning'] ?? '', 'Seat only if they will leave in time')], [null, true]);
$r = seatWalkIn($tRes2, 2, $n5);
check('walk-in near a booking warns', [$r['visit_id'] > 0, str_contains($r['warning'], 'Rida'), (int)getVisit($r['visit_id'])['party_size']], [true, true, 2]);
refused('walk-in on a seated table refused', fn() => seatWalkIn($tSeat, 2, $n5));
refused('walk-in bigger than the table refused', fn() => seatWalkIn($tFree, 5, $n5));
check('walk-in on a free table has no warning', seatWalkIn($mk('P-Extra'), 3, $n5)['warning'], '');

$foodVisit = (int)currentVisit($tFood)['id'];
moveParty($foodVisit, $tFree, $n5);
check('moving a party moves its orders', [(int)getVisit($foodVisit)['table_id'], array_map('intval', db()->query("SELECT DISTINCT table_id FROM orders WHERE visit_id = $foodVisit")->fetchAll(PDO::FETCH_COLUMN)), currentVisit($tFood)], [$tFree, [$tFree], null]);
refused('move onto a table booked within the hold refused', fn() => moveParty($foodVisit, $tRes, $n5));
refused('move onto a seated table refused', fn() => moveParty($foodVisit, $tSeat, $n5));

$owner = ['admin_id' => 1];
check('no session is refused', floorApi(['action' => 'state'], [], $n5)['status'], 401);
check('owner gets the floor', count(floorApi(['action' => 'state'], $owner, $n5)['body']['areas']) > 0, true);
check('removing a table with a future booking refused', floorApi(['action' => 'table_remove', 'table' => $tRes], $owner, $n5)['status'], 400);
check('removing a free table works', [floorApi(['action' => 'table_remove', 'table' => $tLater], $owner, '2026-11-27 23:00:00')['status'], (int)getTable($tLater)['active']], [200, 0]);
check('cashier cannot edit the layout', floorApi(['action' => 'layout', 'table' => $tFree, 'x' => 0, 'y' => 0], ['cashier_id' => 1, 'cashier_branch' => 0], $n5)['status'], 403);
$tB1 = saveTable(['name' => 'B1-1', 'seats' => 4, 'branch_id' => 1], null);
check('cashier at branch 2 cannot act on branch 1 table', floorApi(['action' => 'walkin', 'table' => $tB1, 'party' => 2], ['cashier_id' => 1, 'cashier_branch' => 2], $n5)['status'], 403);
check('cashier at branch 1 can', floorApi(['action' => 'walkin', 'table' => $tB1, 'party' => 2, 'confirm' => 1], ['cashier_id' => 1, 'cashier_branch' => 1], $n5)['status'], 200);
$api = floorApi(['action' => 'book', 'name' => 'Phone Guest', 'phone' => '0302-7778889', 'party_size' => 2, 'starts_at' => '2026-11-28 20:00:00', 'table_id' => $tFree, 'source' => 'whatsapp'], ['cashier_id' => 1, 'cashier_branch' => 0], $n5);
check('staff book from the floor', [$api['status'], getBooking((int)$api['body']['id'])['confirmed_by'] ?? null, getBooking((int)$api['body']['id'])['source'] ?? null], [200, 'cashier:1', 'whatsapp']);
$req = createBooking(['name' => 'Web', 'phone' => '0302-1110000', 'party_size' => 2, 'starts_at' => '2026-11-28 21:00:00', 'client_ref' => 'fl1'], 'website', null, $n5);
$opts = floorApi(['action' => 'free_tables', 'booking' => $req], $owner, $n5)['body']['tables'];
check('accept offers only free tables big enough', [in_array($tFree, array_column($opts, 'id'), true), count(array_filter($opts, fn($t) => $t['seats'] < 2))], [false, 0]);   // tFree is booked 20:00–21:30
$acc = floorApi(['action' => 'accept', 'booking' => $req, 'table' => $tRes], $owner, $n5);
$wfs = waiterFloorState(0, $n5);
check('waiter floor has names but no phone numbers', [count($wfs['upcoming']) > 0, str_contains(json_encode($wfs), '0300'), str_contains(json_encode($wfs), '92300'), $wfs['upcoming'][0]['name'] !== ''], [true, false, false, true]);
check('accept returns the WhatsApp link', [$acc['status'], str_starts_with($acc['body']['whatsapp'] ?? '', 'https://wa.me/923021110000')], [200, true]);

// ── Task 7: owner Bookings page and requests on the dashboard ──
check('totals and no-show rate', bookingTotals(null, '2026-11-20', '2026-11-20'), ['bookings' => 7, 'guests' => 20, 'no_show_rate' => 50]);   // Sara 4, 20:30 2, Ali 2, Hina 2, 23:00 2, two 19:00 tables 4+4; Sara no-show, Hina completed
check('no bookings gives a zero rate', bookingTotals(null, '2027-01-01', '2027-01-01'), ['bookings' => 0, 'guests' => 0, 'no_show_rate' => 0]);
check('search finds by phone in any format', array_column(bookingsOn(null, '2026-11-20', '2026-11-26', ['q' => '0300 1234567']), 'id'), [$b1]);
check('search finds by name', array_column(bookingsOn(null, '2026-11-20', '2026-11-20', ['q' => 'hin']), 'name'), ['Hina']);
check('filter by status', array_column(bookingsOn(null, '2026-11-20', '2026-11-30', ['status' => 'no_show']), 'id'), [$b1]);
$pr = pollBookingRequests(null, '2026-11-12 12:00:00');
check('poll reports booking requests', [$pr['count'], $pr['newest_id'] > 0], [2, true]);

// ── Task 8: clock-in screen ──────────────────────────────
require_once __DIR__ . '/../config/hr_helper.php';
db()->exec("INSERT INTO cashiers (branch_id, name, username, password, active, can_setup_clock) VALUES (2, 'Manager Till', 'mgr2', 'x', 1, 1), (2, 'Plain Till', 'till2b', 'x', 1, 0)");
$c1 = (int)db()->query("SELECT id FROM cashiers WHERE username = 'mgr2'")->fetchColumn();
$c2 = (int)db()->query("SELECT id FROM cashiers WHERE username = 'till2b'")->fetchColumn();
$branch1Chef = saveStaff(['full_name' => 'Chef One', 'role' => 'chef', 'branch_id' => 1, 'joined_on' => '2026-01-01'], null);
$branch2Chef = saveStaff(['full_name' => 'Chef Two', 'role' => 'chef', 'branch_id' => 2, 'joined_on' => '2026-01-01'], null);
setStaffPin($branch1Chef, '4321');
setStaffPin($branch2Chef, '4321');
check('owner may set up any branch', canSetupClock(['admin_id' => 1]), 0);
check('ticked cashier may set up own branch', canSetupClock(['cashier_id' => $c1, 'cashier_branch' => 2]), 2);
check('unticked cashier may not', canSetupClock(['cashier_id' => $c2, 'cashier_branch' => 2]), null);
check('nobody signed in may not', canSetupClock([]), null);
refused('a ticked cashier cannot set up another branch', fn() => setupClockDevice(['cashier_id' => $c1, 'cashier_branch' => 2], 1, 'Elsewhere'));
$key = setupClockDevice(['cashier_id' => $c1, 'cashier_branch' => 2], 2, 'Front counter');
check('only the hash is stored', [strlen($key) >= 43, (int)db()->query('SELECT COUNT(*) FROM clock_devices WHERE key_hash = ' . db()->quote($key))->fetchColumn(), (int)db()->query('SELECT COUNT(*) FROM clock_devices WHERE key_hash = ' . db()->quote(hash('sha256', $key)))->fetchColumn()], [true, 0, 1]);
check('device found by key', [(int)clockDeviceFromKey($key)['branch_id'], clockDeviceFromKey($key)['name']], [2, 'Front counter']);
check('a made-up key finds nothing', [clockDeviceFromKey('nope'), clockDeviceFromKey(null), clockDeviceFromKey(str_repeat('a', 43))], [null, null, null]);
check('device staff are its branch only', array_map(fn($s) => (int)$s['id'], array_filter(clockStaff(2), fn($s) => in_array((int)$s['id'], [$branch1Chef, $branch2Chef], true))), [$branch2Chef]);
check('other branch\'s staff refused', clockEndpoint(['action' => 'punch', 'staff_id' => $branch1Chef, 'pin' => '4321'], ['ff_clock' => $key], [])['body']['error'] ?? '', 'That person does not work at this branch.');
check('punch works with no cashier session', clockEndpoint(['action' => 'punch', 'staff_id' => $branch2Chef, 'pin' => '4321', 'intent' => 'in'], ['ff_clock' => $key], [])['body']['action'] ?? null, 'in');
check('wrong PIN still refused on the screen', clockEndpoint(['action' => 'punch', 'staff_id' => $branch2Chef, 'pin' => '1111', 'intent' => 'out'], ['ff_clock' => $key], [])['body']['error'] ?? '', 'Wrong PIN. Try again.');
check('list works on the device', in_array($branch2Chef, array_column(clockEndpoint(['action' => 'list'], ['ff_clock' => $key], [])['body']['staff'] ?? [], 'id'), true), true);
check('the till still works with its session', clockEndpoint(['action' => 'list'], [], ['cashier_id' => $c2, 'cashier_branch' => 2])['status'], 200);
renameClockDevice((int)clockDeviceFromKey($key)['id'], 'Kitchen door');
check('rename and list devices', [array_column(listClockDevices(), 'name'), isset(listClockDevices()[0]['key_hash'])], [['Kitchen door'], false]);
removeClockDevice((int)clockDeviceFromKey($key)['id']);
check('removed device refused', clockEndpoint(['action' => 'list'], ['ff_clock' => $key], [])['status'], 401);
check('no key and no session refused', clockEndpoint(['action' => 'list'], [], [])['status'], 401);

// ── Final review fixes ───────────────────────────────────
// Races: a second connection (tests/race_helper.php) holds the table row, writes, waits, then commits while we act.
$race = function (array $args) {
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'extension=pdo_mysql', __DIR__ . '/race_helper.php'], array_map('strval', $args)), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);   // "locked": the other connection now holds the table
    return [$p, $pipes];
};
$raceEnd = function ($r) { fclose($r[1][1]); fclose($r[1][2]); proc_close($r[0]); };
$tRace1 = $mk('R-1'); $tRace2 = $mk('R-2'); $tRace3 = $mk('R-3'); $tRace4 = $mk('R-4');
$toMove = createBooking($bk(['starts_at' => '2026-12-05 20:00:00', 'table_id' => $tRace1]), 'phone', 'owner', $n5);
$r = $race(['booking', $tRace2, '2026-12-05 19:30:00', '2026-12-05 21:00:00', 1.5]);
$moved = null;
try { moveBooking($toMove, $tRace2, null, $n5); $moved = 'moved'; } catch (BookingError $e) { $moved = 'refused'; }
$raceEnd($r);
check('moving a booking onto a table someone just booked is refused', [$moved, (int)db()->query("SELECT COUNT(*) FROM reservations WHERE table_id = $tRace2 AND status = 'confirmed'")->fetchColumn()], ['refused', 1]);

$r = $race(['visit', $tRace3, $n5, 1.5]);
$walk = null;
try { $walk = seatWalkIn($tRace3, 2, $n5); } catch (BookingError | DineError $e) { $walk = 'refused'; }
$raceEnd($r);
check('a walk-in on a table seated a moment ago is refused, not joined to their bill', $walk, 'refused');

$toSeat = createBooking($bk(['starts_at' => '2026-11-27 18:10:00', 'table_id' => $tRace4]), 'phone', 'owner', $made);
$r = $race(['visit', $tRace4, $n5, 1.5]);
$seat = null;
try { $seat = seatBooking($toSeat, null, $n5); } catch (BookingError | DineError $e) { $seat = 'refused'; }
$raceEnd($r);
check('a booking seated on a table filled a moment ago is refused and stays booked', [$seat, getBooking($toSeat)['status']], ['refused', 'confirmed']);
$spoof = floorApi(['action' => 'book', 'name' => 'Spoof', 'phone' => '0302-1212121', 'party_size' => 2, 'starts_at' => '2026-12-06 20:00:00', 'table_id' => $tRace1, 'branch_id' => 1], ['cashier_id' => 1, 'cashier_branch' => 2], $n5);
check('a cashier\'s booking gets their own branch, whatever the request says', [$spoof['status'], (int)getBooking((int)($spoof['body']['id'] ?? 0))['branch_id']], [200, 2]);
$rq = floorApi(['action' => 'requests'], $owner, '2026-11-12 12:00:00')['body'];
check('requests action lists waiting website bookings', [count($rq['requests']), $rq['newest_id'], array_key_exists('noshows', $rq['requests'][0])], [2, $pr['newest_id'], true]);
$ed = floorApi(['action' => 'edit', 'booking' => $api['body']['id'], 'starts_at' => '2026-11-28 13:00:00', 'note' => 'Window'], ['cashier_id' => 1, 'cashier_branch' => 0], $n5);
check('edit moves the time and keeps the table', [$ed['status'], getBooking((int)$api['body']['id'])['starts_at'], getBooking((int)$api['body']['id'])['note'], (int)getBooking((int)$api['body']['id'])['table_id']], [200, '2026-11-28 13:00:00', 'Window', $tFree]);
check('edit onto a booked time refused', floorApi(['action' => 'edit', 'booking' => $api['body']['id'], 'starts_at' => '2026-11-28 21:00:00', 'table' => $tRes], $owner, $n5)['status'], 400);

finish();
