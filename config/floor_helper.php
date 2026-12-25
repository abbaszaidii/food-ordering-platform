<?php
// config/floor_helper.php — The drawn floor plan: where each table sits, its live state, walk-ins and moving a party.
// Positions are on a 1000 × 680 grid with 20-unit snapping; the screen scales it to fit.
require_once __DIR__ . '/dine_helper.php';
require_once __DIR__ . '/branches_helper.php';
require_once __DIR__ . '/booking_helper.php';

const FLOOR_W = 1000;
const FLOOR_H = 680;
const FLOOR_SNAP = 20;
const TABLE_SHAPES = ['round', 'square', 'long', 'diamond'];

function floorSnap(float $v): int {
    return (int)(round($v / FLOOR_SNAP) * FLOOR_SNAP);
}

// Saves one table's place on the plan (and its floor, when area_id is given). Returns what was saved.
function saveTableLayout(int $tableId, array $in): array {
    $table = getTable($tableId);
    if (!$table) throw new DineError('That table was not found.');
    $shape = (string)($in['shape'] ?? ($table['shape'] ?: 'square'));
    if (!in_array($shape, TABLE_SHAPES, true)) throw new DineError('Pick a table shape: round, square, long or diamond.');
    $w = max(40, min(400, floorSnap((float)($in['w'] ?? 80))));
    $h = max(40, min(400, floorSnap((float)($in['h'] ?? 80))));
    $x = max(0, min(FLOOR_W - $w, floorSnap((float)($in['x'] ?? 0))));
    $y = max(0, min(FLOOR_H - $h, floorSnap((float)($in['y'] ?? 0))));
    $area = array_key_exists('area_id', $in) ? ((int)$in['area_id'] ?: null) : ($table['area_id'] ? (int)$table['area_id'] : null);
    if ($area && array_key_exists('area_id', $in)) {
        $s = db()->prepare('SELECT COUNT(*) FROM dine_areas WHERE id = ?');
        $s->execute([$area]);
        if (!$s->fetchColumn()) throw new DineError('That floor was not found.');
    }
    db()->prepare('UPDATE dine_tables SET shape = ?, pos_x = ?, pos_y = ?, width = ?, height = ?, area_id = ? WHERE id = ?')
        ->execute([$shape, $x, $y, $w, $h, $area, $tableId]);
    return ['id' => $tableId, 'shape' => $shape, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'area_id' => $area];
}

// The size a table gets before the owner draws it
function defaultTableSize(int $seats): array {
    if ($seats > 4) return ['shape' => 'long', 'w' => 180, 'h' => 80];
    return $seats > 2 ? ['shape' => 'square', 'w' => 100, 'h' => 100] : ['shape' => 'square', 'w' => 80, 'h' => 80];
}

// Every active table at the branch, grouped by floor, with a position. Tables the owner has not placed yet get a tidy
// grid spot (200 × 140 cells, left to right) that avoids the placed ones; nothing is saved until the owner moves them.
function floorLayout(int $branch): array {
    $rows = db()->query("SELECT t.id, t.name, t.seats, t.area_id, t.shape, t.pos_x, t.pos_y, t.width, t.height, t.branch_id,
                                a.name AS area_name, a.sort_order AS area_sort
                         FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id
                         WHERE t.active = 1" . atBranchSql($branch ?: null, 't.branch_id') . "
                         ORDER BY a.sort_order IS NULL, a.sort_order, a.name, t.sort_order, t.id")->fetchAll();
    $areas = [];
    foreach ($rows as $t) {
        $key = $t['area_id'] ? (int)$t['area_id'] : 0;
        $areas[$key] ??= ['id' => $key, 'name' => $t['area_name'] ?: 'Tables', 'tables' => [], 'loose' => []];
        $row = ['id' => (int)$t['id'], 'name' => $t['name'], 'seats' => (int)$t['seats'], 'shape' => $t['shape'] ?: 'square'];
        if ($t['pos_x'] !== null && $t['pos_y'] !== null) {
            $areas[$key]['tables'][] = $row + ['x' => (int)$t['pos_x'], 'y' => (int)$t['pos_y'], 'w' => (int)($t['width'] ?: 80), 'h' => (int)($t['height'] ?: 80), 'placed' => true];
        } else {
            $areas[$key]['loose'][] = $row;
        }
    }
    foreach ($areas as &$a) {
        $cell = 0;
        foreach ($a['loose'] as $row) {
            $size = defaultTableSize($row['seats']);
            while (true) {
                $x = 20 + ($cell % 4) * 200;
                $y = 20 + intdiv($cell, 4) * 140;
                $cell++;
                $free = true;
                foreach ($a['tables'] as $p) {
                    if ($x < $p['x'] + $p['w'] && $p['x'] < $x + $size['w'] && $y < $p['y'] + $p['h'] && $p['y'] < $y + $size['h']) { $free = false; break; }
                }
                if ($free || $y > FLOOR_H) break;
            }
            $a['tables'][] = ['shape' => $row['shape'] === 'square' ? $size['shape'] : $row['shape']] + $row + ['x' => $x, 'y' => min($y, FLOOR_H - $size['h']), 'w' => $size['w'], 'h' => $size['h'], 'placed' => false];
        }
        unset($a['loose']);
    }
    unset($a);
    // Floors with no tables yet still show, so the owner can add tables to them in Edit layout
    $empty = db()->query('SELECT id, name, sort_order FROM dine_areas WHERE active = 1' . atBranchSql($branch ?: null) . ' ORDER BY sort_order, name')->fetchAll();
    foreach ($empty as $e) $areas[(int)$e['id']] ??= ['id' => (int)$e['id'], 'name' => $e['name'], 'tables' => []];
    return ['w' => FLOOR_W, 'h' => FLOOR_H, 'areas' => array_values($areas)];
}

// ── Live floor ───────────────────────────────────────────
// The end of the shop's day for "today's" bookings: 6 am, so late-night bookings still count as tonight
function floorDayEnd(string $now): string {
    $ts = strtotime($now);
    $six = strtotime(date('Y-m-d 06:00:00', $ts));
    return date('Y-m-d H:i:s', (int)date('G', $ts) < 6 ? $six : $six + 86400);
}

// Requested and confirmed bookings from (now − hold) to the end of the day, by time
function floorBookings(int $branch, string $now): array {
    $s = db()->prepare("SELECT r.*, t.name AS table_name FROM reservations r LEFT JOIN dine_tables t ON t.id = r.table_id
                        WHERE r.status IN ('requested','confirmed') AND r.starts_at >= ? AND r.starts_at < ?" . atBranchSql($branch ?: null, 'r.branch_id') . '
                        ORDER BY r.starts_at, r.id');
    $s->execute([plusMinutes($now, -bookingHold()), floorDayEnd($now)]);
    return $s->fetchAll();
}

// Every table on the plan with what it needs now, the day's bookings still to come, and the seated tables.
// States (first match wins): bill, food (an order not served yet), seated, late (booked guests overdue),
// reserved (a booking within 30 minutes, or a website dine-in order holding the table), free.
function floorState(int $branch, string $now): array {
    $nowTs = strtotime($now);
    $late = bookingLate();
    $layout = floorLayout($branch);
    $bookings = floorBookings($branch, $now);
    $byTable = [];
    foreach ($bookings as $b) if ($b['status'] === 'confirmed' && $b['table_id']) $byTable[(int)$b['table_id']][] = $b;
    $seated = [];
    foreach ($layout['areas'] as &$area) {
        foreach ($area['tables'] as &$t) {
            $t += ['state' => 'free', 'guest' => '', 'party' => null, 'minutes' => 0, 'bill' => 0.0, 'visit_id' => null, 'booking_id' => null, 'next' => null, 'pending' => 0];
            $visit = currentVisit($t['id']);
            $mine = $byTable[$t['id']] ?? [];
            if ($visit && $visit['status'] === 'reserved') {
                $t['state'] = 'reserved';
                $t['guest'] = (string)$visit['reserved_name'];
                $t['visit_id'] = (int)$visit['id'];
            } elseif ($visit) {
                $rounds = visitRounds((int)$visit['id']);
                $waiting = array_filter($rounds, fn($o) => in_array($o['status'], ['pending', 'preparing', 'on_the_way'], true) && !$o['served_at']);
                $t['state'] = $visit['status'] === 'bill_requested' ? 'bill' : ($waiting ? 'food' : 'seated');
                $t['guest'] = (string)($visit['reserved_name'] ?? '');
                $t['party'] = $visit['party_size'] !== null ? (int)$visit['party_size'] : null;
                $t['minutes'] = max(0, intdiv($nowTs - strtotime($visit['opened_at']), 60));
                $t['bill'] = $rounds ? (float)visitBill((int)$visit['id'], 'cod')['total'] : 0.0;
                $t['visit_id'] = (int)$visit['id'];
                $t['booking_id'] = $visit['reservation_id'] ? (int)$visit['reservation_id'] : null;
                $t['pending'] = count(array_filter($rounds, fn($o) => $o['status'] === 'pending'));
                $seated[] = ['table_id' => $t['id'], 'table' => $t['name'], 'visit_id' => $t['visit_id'], 'guest' => $t['guest'], 'party' => $t['party'],
                             'minutes' => $t['minutes'], 'bill' => $t['bill'], 'state' => $t['state']];
            } else {
                foreach ($mine as $b) {
                    if (strtotime($b['starts_at']) - $nowTs > 30 * 60) break;
                    $t['state'] = $nowTs >= strtotime($b['starts_at']) + $late * 60 ? 'late' : 'reserved';
                    $t['guest'] = $b['name'];
                    $t['party'] = (int)$b['party_size'];
                    $t['booking_id'] = (int)$b['id'];
                    break;
                }
            }
            foreach ($mine as $b) {
                if ((int)$b['id'] !== $t['booking_id'] && $b['starts_at'] > $now) {
                    $t['next'] = ['id' => (int)$b['id'], 'at' => $b['starts_at'], 'time' => date('g:i a', strtotime($b['starts_at'])), 'name' => $b['name'], 'party' => (int)$b['party_size']];
                    break;
                }
            }
        }
        unset($t);
    }
    unset($area);
    $upcoming = array_map(fn($b) => [
        'id' => (int)$b['id'], 'at' => $b['starts_at'], 'time' => date('g:i a', strtotime($b['starts_at'])), 'name' => $b['name'], 'phone' => $b['phone'],
        'party' => (int)$b['party_size'], 'table_id' => $b['table_id'] ? (int)$b['table_id'] : null, 'table' => $b['table_name'], 'status' => $b['status'],
        'source' => $b['source'], 'note' => (string)$b['note'], 'tags' => $b['tags'] ? explode(',', $b['tags']) : [], 'noshows' => noShowCount($b['phone_key']),
        'late' => $b['status'] === 'confirmed' && $nowTs >= strtotime($b['starts_at']) + $late * 60,
    ], $bookings);
    usort($seated, fn($a, $b) => $b['minutes'] <=> $a['minutes']);
    return $layout + ['upcoming' => $upcoming, 'seated' => $seated, 'hold' => bookingHold(), 'late_after' => $late, 'now' => $now];
}

// The waiter phone's copy: names, times and states only. Never phone numbers or notes.
function waiterFloorState(int $branch, string $now): array {
    $fs = floorState($branch, $now);
    $fs['upcoming'] = array_map(fn($b) => array_intersect_key($b, array_flip(['id', 'at', 'time', 'name', 'party', 'table_id', 'table', 'status', 'tags', 'late'])), $fs['upcoming']);
    return $fs;
}

// The next booking that would need this table back within the hold time ('' when none)
function walkInWarning(int $tableId, string $now): string {
    $s = db()->prepare("SELECT name, starts_at FROM reservations WHERE table_id = ? AND status = 'confirmed' AND starts_at < ? AND ends_at > ? ORDER BY starts_at LIMIT 1");
    $s->execute([$tableId, plusMinutes($now, bookingHold()), $now]);
    $b = $s->fetch();
    return $b ? 'Booked for ' . $b['name'] . ' at ' . date('g:i a', strtotime($b['starts_at'])) . '. Seat only if they will leave in time.' : '';
}

// A walk-in party at a free table: opens the table's bill. With a booking due soon and $confirmed false, nothing is
// seated and the warning comes back so staff can say yes first.
function seatWalkIn(int $tableId, int $party, string $now, bool $confirmed = true): array {
    $table = getTable($tableId);
    if (!$table || !$table['active']) throw new BookingError('That table is not available.');
    if ($party < 1 || $party > 30) throw new BookingError('Pick how many guests.');
    checkTableFits($table, $party);
    if (currentVisit($tableId)) throw new BookingError($table['name'] . ' is not free.');
    $warning = walkInWarning($tableId, $now);
    if ($warning && !$confirmed) return ['visit_id' => null, 'warning' => $warning];
    [, $visit] = joinOrOpenVisit($tableId, 'cashier', null, null, $now, true, function (array $visit) use ($party) {
        db()->prepare('UPDATE table_visits SET party_size = ? WHERE id = ?')->execute([$party, $visit['id']]);
    });
    return ['visit_id' => (int)$visit['id'], 'warning' => $warning];
}

// A seated party moves to another free table, with its bill, its orders and its booking
function moveParty(int $visitId, int $toTableId, string $now): void {
    $v = getVisit($visitId);
    if (!$v || !in_array($v['status'], ['open', 'bill_requested'], true)) throw new BookingError('Only a seated table can be moved.');
    if ((int)$v['table_id'] === $toTableId) throw new BookingError('Pick a different table.');
    bookingTx(function () use ($v, $visitId, $toTableId, $now) {
        $ids = [(int)$v['table_id'], $toTableId];
        sort($ids);
        foreach ($ids as $id) db()->prepare('SELECT id FROM dine_tables WHERE id = ? FOR UPDATE')->execute([$id]);
        $to = getTable($toTableId);
        if (!$to || !$to['active']) throw new BookingError('That table is not available.');
        if ($v['party_size'] !== null) checkTableFits($to, (int)$v['party_size']);
        if (currentVisit($toTableId, true)) throw new BookingError($to['name'] . ' is not free.');
        $booking = $v['reservation_id'] ? (int)$v['reservation_id'] : null;
        if (!tableFreeFor($toTableId, $now, plusMinutes($now, bookingHold()), $booking, $now)) throw new BookingError($to['name'] . ' is booked soon. Pick another table.');
        db()->prepare('UPDATE table_visits SET table_id = ?, branch_id = ? WHERE id = ?')->execute([$toTableId, $to['branch_id'], $visitId]);
        db()->prepare('UPDATE orders SET table_id = ? WHERE visit_id = ?')->execute([$toTableId, $visitId]);
        if ($booking) db()->prepare('UPDATE reservations SET table_id = ? WHERE id = ?')->execute([$toTableId, $booking]);
    });
}

// Tables a booking can be accepted onto: at the branch, big enough, and free for its whole time
function bookingTablesFor(int $bookingId, int $branch, string $now): array {
    $b = getBooking($bookingId);
    if (!$b) throw new BookingError('That booking was not found.');
    $s = db()->prepare('SELECT t.id, t.name, t.seats, a.name AS area FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id
                        WHERE t.active = 1 AND t.seats >= ?' . atBranchSql(($branch ?: (int)$b['branch_id']) ?: null, 't.branch_id') . ' ORDER BY t.seats, t.name');
    $s->execute([(int)$b['party_size']]);
    return array_values(array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name'], 'seats' => (int)$t['seats'], 'area' => $t['area'] ?: 'Tables'],
        array_filter($s->fetchAll(), fn($t) => tableFreeFor((int)$t['id'], $b['starts_at'], $b['ends_at'], $bookingId, $now))));
}

// ── The floor endpoint (admin/floor_api.php wraps this) ─
// Owner (any branch, picked with 'branch') or a cashier (their till's branch). Returns ['status' => code, 'body' => array].
function floorApi(array $req, array $session, string $now): array {
    $res = fn(int $status, array $body) => ['status' => $status, 'body' => $body];
    if (!empty($session['admin_id'])) {
        $owner = true; $branch = (int)($req['branch'] ?? 0); $by = 'owner';
    } elseif (!empty($session['cashier_id'])) {
        $owner = false; $branch = (int)($session['cashier_branch'] ?? 0); $by = 'cashier:' . (int)$session['cashier_id'];
    } else {
        return $res(401, ['error' => 'Please sign in again.']);
    }
    $action = (string)($req['action'] ?? 'state');
    $tid = (int)($req['table'] ?? 0);
    $bid = (int)($req['booking'] ?? 0);
    $tableOk = fn(int $id) => tableAtBranch(getTable($id), $branch);
    $bookingOk = function (int $id) use ($branch) {
        $b = getBooking($id);
        return $b && (!$branch || !$b['branch_id'] || (int)$b['branch_id'] === $branch) && (!$b['table_id'] || tableAtBranch(getTable((int)$b['table_id']), $branch));
    };
    $nope = $res(403, ['error' => 'That table is not at your branch.']);
    if (in_array($action, ['layout', 'table_save', 'table_remove'], true) && !$owner) return $res(403, ['error' => 'Only the owner can change the floor plan.']);
    try {
        switch ($action) {
            case 'state':
                return $res(200, floorState($branch, $now));
            case 'layout':
                if (!$tableOk($tid)) return $nope;
                return $res(200, ['ok' => true, 'table' => saveTableLayout($tid, $req)]);
            case 'table_save':
                $old = $tid ? getTable($tid) : null;
                if ($tid && !$old) return $res(400, ['error' => 'That table was not found.']);
                $id = saveTable([
                    'name' => $req['name'] ?? ($old['name'] ?? ''), 'seats' => $req['seats'] ?? ($old['seats'] ?? 2),
                    'area_id' => $req['area_id'] ?? ($old['area_id'] ?? null), 'branch_id' => $req['branch_id'] ?? ($old['branch_id'] ?? ($branch ?: null)), 'active' => 1,
                ], $tid ?: null);
                if (isset($req['x'], $req['y'])) saveTableLayout($id, $req);
                elseif (isset($req['shape']) && $old) saveTableLayout($id, ['shape' => $req['shape'], 'x' => $old['pos_x'] ?? 0, 'y' => $old['pos_y'] ?? 0, 'w' => $old['width'] ?: 80, 'h' => $old['height'] ?: 80]);
                return $res(200, ['ok' => true, 'id' => $id]);
            case 'table_remove':
                $t = getTable($tid);
                if (!$t) return $res(400, ['error' => 'That table was not found.']);
                if (currentVisit($tid)) throw new BookingError($t['name'] . ' has guests or a held order. Close it first.');
                $s = db()->prepare("SELECT COUNT(*) FROM reservations WHERE table_id = ? AND status IN ('confirmed','seated') AND ends_at > ?");
                $s->execute([$tid, $now]);
                if ((int)$s->fetchColumn() > 0) throw new BookingError($t['name'] . ' has bookings to come. Move or cancel its bookings first.');
                db()->prepare('UPDATE dine_tables SET active = 0 WHERE id = ?')->execute([$tid]);
                return $res(200, ['ok' => true]);
            case 'walkin':
                if (!$tableOk($tid)) return $nope;
                return $res(200, ['ok' => true] + seatWalkIn($tid, (int)($req['party'] ?? 0), $now, !empty($req['confirm'])));
            case 'seat':
                if (!$bookingOk($bid) || ($tid && !$tableOk($tid))) return $nope;
                return $res(200, ['ok' => true, 'visit_id' => seatBooking($bid, $tid ?: null, $now)]);
            case 'noshow':
                if (!$bookingOk($bid)) return $nope;
                markNoShow($bid, $now);
                return $res(200, ['ok' => true]);
            case 'cancel':
                if (!$bookingOk($bid)) return $nope;
                cancelBooking($bid, $by);
                return $res(200, ['ok' => true]);
            case 'move':
                $vid = (int)($req['visit'] ?? 0);
                if (!visitAtBranch($vid, $branch) || !$tableOk((int)($req['to'] ?? 0))) return $nope;
                moveParty($vid, (int)$req['to'], $now);
                return $res(200, ['ok' => true]);
            case 'book':
                $tableId = (int)($req['table_id'] ?? 0);
                if ($tableId && !$tableOk($tableId)) return $nope;
                $source = in_array($req['source'] ?? '', ['phone', 'whatsapp', 'walk_in'], true) ? $req['source'] : 'phone';
                return $res(200, ['ok' => true, 'id' => createBooking(['branch_id' => $owner ? ((int)($req['branch_id'] ?? 0) ?: ($branch ?: null)) : ($branch ?: null)] + $req, $source, $by, $now)]);
            case 'free_tables':
                if (!$bookingOk($bid)) return $nope;
                return $res(200, ['tables' => bookingTablesFor($bid, $branch, $now)]);
            case 'accept':
                if (!$bookingOk($bid) || !$tableOk($tid)) return $nope;
                acceptBooking($bid, $tid, $by, $now);
                return $res(200, ['ok' => true, 'whatsapp' => bookingWhatsApp(getBooking($bid), 'confirmed')]);
            case 'decline':
                if (!$bookingOk($bid)) return $nope;
                declineBooking($bid, (string)($req['reason'] ?? ''), $by);
                return $res(200, ['ok' => true, 'whatsapp' => bookingWhatsApp(getBooking($bid), 'declined')]);
            case 'requests':   // website bookings waiting for staff, for the dashboard
                $list = array_values(array_filter(bookingsOn($branch ?: null, date('Y-m-d', strtotime($now)), date('Y-m-d', strtotime($now) + 31 * 86400), ['status' => 'requested']), fn($b) => $b['starts_at'] > $now));
                return $res(200, pollBookingRequests($branch ?: null, $now) + ['requests' => array_map(fn($b) => [
                    'id' => (int)$b['id'], 'at' => $b['starts_at'], 'when' => bookingWhen($b['starts_at']), 'name' => $b['name'], 'phone' => $b['phone'],
                    'party' => (int)$b['party_size'], 'note' => (string)$b['note'], 'noshows' => noShowCount($b['phone_key']),
                ], $list)]);
            case 'edit':   // a new time, table or note for a booking still to come
                if (!$bookingOk($bid) || ($tid && !$tableOk($tid))) return $nope;
                moveBooking($bid, $tid, ($req['starts_at'] ?? '') !== '' ? (string)$req['starts_at'] : null, $now);
                if (array_key_exists('note', $req)) db()->prepare('UPDATE reservations SET note = ? WHERE id = ?')->execute([mb_substr(trim((string)$req['note']), 0, 300) ?: null, $bid]);
                return $res(200, ['ok' => true]);
            case 'whatsapp':
                if (!$bookingOk($bid)) return $nope;
                $b = getBooking($bid);
                return $res(200, ['whatsapp' => bookingWhatsApp($b, $b['status'] === 'declined' ? 'declined' : 'confirmed')]);
        }
        return $res(400, ['error' => 'Unknown action.']);
    } catch (BookingError | DineError $e) {
        return $res(400, ['error' => $e->getMessage()]);
    }
}
