<?php
// config/booking_helper.php — Table bookings: website requests, staff bookings, the no-double-booking rule,
// seating, no-shows and the WhatsApp messages staff send with one tap.
// Settings are read through dineSetting() (fresh), never settings() (cached for the whole request).
require_once __DIR__ . '/dine_helper.php';
require_once __DIR__ . '/branches_helper.php';

class BookingError extends Exception {}

const BOOKING_TAGS = ['birthday', 'vip', 'advance_paid'];
const BOOKING_SOURCES = ['website', 'phone', 'whatsapp', 'walk_in'];
const BOOKING_ACTIVE = ['requested', 'confirmed'];

function bookingHold(): int {
    return max(30, min(300, (int)dineSetting('booking_hold_minutes', '90')));
}
function bookingLate(): int {
    return max(5, min(120, (int)dineSetting('booking_late_minutes', '15')));
}

// One key per Pakistani mobile however it was typed: 0300-1234567, +92 300 1234567, 0092… and 300… all give 923001234567
function phoneKey(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($d, '0092')) $d = substr($d, 2);
    elseif (str_starts_with($d, '0')) $d = '92' . substr($d, 1);
    elseif (strlen($d) === 10 && str_starts_with($d, '3')) $d = '92' . $d;
    return substr($d, 0, 15);
}

function plusMinutes(string $at, int $minutes): string {
    return date('Y-m-d H:i:s', strtotime($at) + $minutes * 60);
}

function getBooking(int $id): ?array {
    $s = db()->prepare('SELECT r.*, t.name AS table_name FROM reservations r LEFT JOIN dine_tables t ON t.id = r.table_id WHERE r.id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function lockBooking(int $id): array {
    $s = db()->prepare('SELECT * FROM reservations WHERE id = ? FOR UPDATE');
    $s->execute([$id]);
    $b = $s->fetch();
    if (!$b) throw new BookingError('That booking was not found.');
    return $b;
}

function lockTable(int $tableId): array {
    $s = db()->prepare('SELECT * FROM dine_tables WHERE id = ? AND active = 1 FOR UPDATE');
    $s->execute([$tableId]);
    $t = $s->fetch();
    if (!$t) throw new BookingError('That table is not available.');
    return $t;
}

// Runs $fn inside a transaction, rolling back on any error
function bookingTx(callable $fn) {
    db()->beginTransaction();
    try {
        $out = $fn();
        db()->commit();
        return $out;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

// Every window in which these tables are taken, as [table_id => [[from, to, booking_id, visit_booking_id], ...]].
// Taken by: a confirmed or seated booking; a website dine-in order staff gave the table (held from its time for the hold
// time); or someone sitting there now (taken from the past until now + hold). One query each, so slot lists stay fast.
function tableBusyWindows(array $tableIds, string $from, string $to, string $now): array {
    $tableIds = array_values(array_unique(array_map('intval', $tableIds)));
    $out = array_fill_keys($tableIds, []);
    if (!$tableIds) return $out;
    $in = implode(',', $tableIds);
    $s = db()->prepare("SELECT id, table_id, starts_at, ends_at FROM reservations WHERE table_id IN ($in) AND status IN ('confirmed','seated') AND starts_at < ? AND ends_at > ?");
    $s->execute([$to, $from]);
    foreach ($s->fetchAll() as $r) $out[(int)$r['table_id']][] = [$r['starts_at'], $r['ends_at'], (int)$r['id'], 0];
    $hold = bookingHold();
    foreach (db()->query("SELECT table_id, status, reserved_for, opened_at, reservation_id FROM table_visits WHERE table_id IN ($in) AND status IN ('reserved','open','bill_requested')")->fetchAll() as $v) {
        if ($v['status'] === 'reserved') {
            $start = $v['reserved_for'] ?: $v['opened_at'];
            $out[(int)$v['table_id']][] = [$start, plusMinutes($start, $hold), 0, 0];
        } else {
            $out[(int)$v['table_id']][] = ['1970-01-01 00:00:00', plusMinutes($now, $hold), 0, (int)$v['reservation_id']];
        }
    }
    return $out;
}

function windowsFree(array $windows, string $start, string $end, ?int $exceptBookingId): bool {
    foreach ($windows as [$from, $to, $bookingId, $visitBooking]) {
        if ($exceptBookingId && ($bookingId === $exceptBookingId || $visitBooking === $exceptBookingId)) continue;
        if ($from < $end && $to > $start) return false;
    }
    return true;
}

// Is the table free for [start, end)? $exceptBookingId ignores that booking (and the visit it is seated in).
function tableFreeFor(int $tableId, string $start, string $end, ?int $exceptBookingId, string $now): bool {
    return windowsFree(tableBusyWindows([$tableId], $start, $end, $now)[$tableId], $start, $end, $exceptBookingId);
}

function cleanBookingInput(array $in): array {
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) throw new BookingError('Please give a name for the booking.');
    $phone = trim((string)($in['phone'] ?? ''));
    $key = phoneKey($phone);
    if (strlen($key) < 11) throw new BookingError('Please give a phone number we can reach on WhatsApp.');
    $party = (int)($in['party_size'] ?? 0);
    if ($party < 1 || $party > 30) throw new BookingError('Guests must be between 1 and 30.');
    $ts = strtotime((string)($in['starts_at'] ?? ''));
    if (!$ts) throw new BookingError('Pick a date and time.');
    $tags = array_values(array_intersect(BOOKING_TAGS, array_map('trim', explode(',', strtolower((string)($in['tags'] ?? ''))))));
    $email = trim((string)($in['email'] ?? ''));
    return [
        'name' => $name, 'phone' => mb_substr($phone, 0, 30), 'phone_key' => $key, 'party_size' => $party,
        'starts_at' => date('Y-m-d H:i:s', $ts), 'ends_at' => date('Y-m-d H:i:s', $ts + bookingHold() * 60),
        'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 300) ?: null, 'tags' => $tags ? implode(',', $tags) : null,
        'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 120) : null,
    ];
}

function checkTableFits(array $table, int $party): void {
    if ((int)$table['seats'] < $party) throw new BookingError($table['name'] . ' seats ' . $table['seats'] . '. Pick a bigger table.');
}

// A website booking arrives as requested with no table. Staff bookings (phone, WhatsApp, walk-in) pick a table and are confirmed.
function createBooking(array $in, string $source, ?string $by, string $now): int {
    if (!in_array($source, BOOKING_SOURCES, true)) throw new BookingError('Unknown booking source.');
    $ref = substr(trim((string)($in['client_ref'] ?? '')), 0, 32) ?: null;
    if ($ref) {
        $s = db()->prepare('SELECT id FROM reservations WHERE client_ref = ?');
        $s->execute([$ref]);
        if ($id = $s->fetchColumn()) return (int)$id;   // a retry of the same send
    }
    $b = cleanBookingInput($in);
    if ($b['ends_at'] <= $now) throw new BookingError('That time has already passed.');
    if ($source === 'website') {
        if ($b['starts_at'] < plusMinutes($now, 30)) throw new BookingError('Please book at least 30 minutes ahead, or call us.');
        if (substr($b['starts_at'], 0, 10) > date('Y-m-d', strtotime($now) + 30 * 86400)) throw new BookingError('We take bookings up to 30 days ahead.');
    }
    $s = db()->prepare("SELECT COUNT(*) FROM reservations WHERE phone_key = ? AND starts_at = ? AND status IN ('requested','confirmed')");
    $s->execute([$b['phone_key'], $b['starts_at']]);
    if ((int)$s->fetchColumn() > 0) throw new BookingError('There is already a booking for this phone number at that time.');
    $tableId = (int)($in['table_id'] ?? 0);
    if ($source !== 'website' && !$tableId) throw new BookingError('Pick a table for this booking.');
    return bookingTx(function () use ($b, $source, $by, $now, $ref, $tableId, $in) {
        $branch = (int)($in['branch_id'] ?? 0) ?: null;
        $status = 'requested';
        if ($source !== 'website') {
            $table = lockTable($tableId);
            checkTableFits($table, $b['party_size']);
            if (!tableFreeFor($tableId, $b['starts_at'], $b['ends_at'], null, $now)) throw new BookingError($table['name'] . ' is booked then. Pick another table or time.');
            $branch = $table['branch_id'] ? (int)$table['branch_id'] : $branch;
            $status = 'confirmed';
        }
        db()->prepare('INSERT INTO reservations (branch_id, table_id, name, phone, phone_key, email, party_size, starts_at, ends_at, status, source, note, tags, created_at, confirmed_by, client_ref)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$branch, $source === 'website' ? null : $tableId, $b['name'], $b['phone'], $b['phone_key'], $b['email'], $b['party_size'], $b['starts_at'], $b['ends_at'],
                       $status, $source, $b['note'], $b['tags'], $now, $status === 'confirmed' ? $by : null, $ref]);
        return (int)db()->lastInsertId();
    });
}

// Staff accept a website request onto a table that is free for its whole time and big enough
function acceptBooking(int $id, int $tableId, string $by, string $now): void {
    bookingTx(function () use ($id, $tableId, $by, $now) {
        $table = lockTable($tableId);
        $b = lockBooking($id);
        if ($b['status'] !== 'requested') throw new BookingError('This booking has already been answered.');
        checkTableFits($table, (int)$b['party_size']);
        if (!tableFreeFor($tableId, $b['starts_at'], $b['ends_at'], $id, $now)) throw new BookingError($table['name'] . ' is booked then. Pick another table.');
        db()->prepare("UPDATE reservations SET status = 'confirmed', table_id = ?, branch_id = COALESCE(branch_id, ?), confirmed_by = ? WHERE id = ?")
            ->execute([$tableId, $table['branch_id'], mb_substr($by, 0, 60), $id]);
    });
}

function declineBooking(int $id, string $reason, string $by): void {
    $reason = trim($reason);
    if ($reason === '') throw new BookingError('Say why the booking is declined; the customer sees it.');
    bookingTx(function () use ($id, $reason, $by) {
        $b = lockBooking($id);
        if ($b['status'] !== 'requested') throw new BookingError('This booking has already been answered.');
        db()->prepare("UPDATE reservations SET status = 'declined', decline_reason = ?, confirmed_by = ? WHERE id = ?")->execute([mb_substr($reason, 0, 160), mb_substr($by, 0, 60), $id]);
    });
}

function cancelBooking(int $id, string $by): void {
    bookingTx(function () use ($id, $by) {
        $b = lockBooking($id);
        if (!in_array($b['status'], BOOKING_ACTIVE, true)) throw new BookingError('Only a booking that is still to come can be cancelled.');
        db()->prepare("UPDATE reservations SET status = 'cancelled', confirmed_by = COALESCE(confirmed_by, ?) WHERE id = ?")->execute([mb_substr($by, 0, 60), $id]);
    });
}

// A new table and/or time for a booking still to come. $tableId 0 keeps its table.
function moveBooking(int $id, int $tableId, ?string $startsAt, string $now): void {
    // Which table, read before the transaction: a plain read inside it would fix the snapshot before the table lock,
    // and the free check would then miss a booking another till saved while we waited for that lock.
    $b = getBooking($id);
    if (!$b) throw new BookingError('That booking was not found.');
    $keep = (int)$b['table_id'];
    $tableId = $tableId ?: $keep;
    bookingTx(function () use ($id, $tableId, $keep, $startsAt, $now) {
        $table = $tableId ? lockTable($tableId) : null;
        $b = lockBooking($id);
        if ((int)$b['table_id'] !== $keep) throw new BookingError('This booking was just changed by someone else. Please try again.');
        if (!in_array($b['status'], BOOKING_ACTIVE, true)) throw new BookingError('Only a booking that is still to come can be changed.');
        $start = $startsAt ? date('Y-m-d H:i:s', strtotime($startsAt) ?: 0) : $b['starts_at'];
        if ($start < '2000-01-01') throw new BookingError('Pick a date and time.');
        $end = plusMinutes($start, bookingHold());
        if ($end <= $now) throw new BookingError('That time has already passed.');
        if ($table) {
            checkTableFits($table, (int)$b['party_size']);
            if ($b['status'] === 'confirmed' && !tableFreeFor($tableId, $start, $end, $id, $now)) throw new BookingError($table['name'] . ' is booked then. Pick another table or time.');
        }
        db()->prepare('UPDATE reservations SET table_id = ?, starts_at = ?, ends_at = ? WHERE id = ?')->execute([$table ? $tableId : null, $start, $end, $id]);
    });
}

// Guests arrived: the table's bill (visit) opens, linked to the booking. $tableId seats them somewhere else.
function seatBooking(int $id, ?int $tableId, string $now): int {
    $b = getBooking($id);
    if (!$b || $b['status'] !== 'confirmed') throw new BookingError('Only a confirmed booking can be seated.');
    $tableId = $tableId ?: (int)$b['table_id'];
    $table = getTable($tableId);
    if (!$table || !$table['active']) throw new BookingError('That table is not available.');
    checkTableFits($table, (int)$b['party_size']);
    if (currentVisit($tableId)) throw new BookingError($table['name'] . ' is not free. Pick another table.');
    if ($tableId !== (int)$b['table_id'] && !tableFreeFor($tableId, $now, plusMinutes($now, bookingHold()), $id, $now)) {
        throw new BookingError($table['name'] . ' is booked soon. Pick another table.');
    }
    // One locked step: the table must still be empty and the booking still confirmed, or nothing is written
    [, $visit] = joinOrOpenVisit($tableId, 'cashier', null, null, $now, true, function (array $visit) use ($id, $tableId) {
        $b = lockBooking($id);
        if ($b['status'] !== 'confirmed') throw new BookingError('This booking was just seated or changed by someone else.');
        db()->prepare('UPDATE table_visits SET party_size = ?, reservation_id = ?, reserved_name = ? WHERE id = ?')->execute([$b['party_size'], $id, $b['name'], $visit['id']]);
        db()->prepare("UPDATE reservations SET status = 'seated', visit_id = ?, table_id = ? WHERE id = ?")->execute([$visit['id'], $tableId, $id]);
    });
    return (int)$visit['id'];
}

function markNoShow(int $id, string $now): void {
    bookingTx(function () use ($id, $now) {
        $b = lockBooking($id);
        if ($b['status'] !== 'confirmed') throw new BookingError('Only a confirmed booking can be a no-show.');
        if ($now < plusMinutes($b['starts_at'], bookingLate())) throw new BookingError('They are not late yet. A no-show can be marked ' . bookingLate() . ' minutes after the booking time.');
        db()->prepare("UPDATE reservations SET status = 'no_show' WHERE id = ?")->execute([$id]);
    });
}

function noShowCount(string $phone): int {
    $s = db()->prepare("SELECT COUNT(*) FROM reservations WHERE phone_key = ? AND status = 'no_show'");
    $s->execute([phoneKey($phone)]);
    return (int)$s->fetchColumn();
}

// Bookings from $from to $to (dates, inclusive). Filter keys: status, source, q (a name, or a phone in any format).
function bookingsOn(?int $branch, string $from, string $to, array $filter = []): array {
    $sql = 'SELECT r.*, t.name AS table_name FROM reservations r LEFT JOIN dine_tables t ON t.id = r.table_id WHERE r.starts_at >= ? AND r.starts_at < ?' . atBranchSql($branch, 'r.branch_id');
    $args = [$from . ' 00:00:00', date('Y-m-d', strtotime($to) + 86400) . ' 00:00:00'];
    if (!empty($filter['status'])) { $sql .= ' AND r.status = ?'; $args[] = (string)$filter['status']; }
    if (!empty($filter['source'])) { $sql .= ' AND r.source = ?'; $args[] = (string)$filter['source']; }
    $q = trim((string)($filter['q'] ?? ''));
    if ($q !== '') {
        if (strlen(preg_replace('/\D+/', '', $q)) >= 4) { $sql .= ' AND r.phone_key LIKE ?'; $args[] = '%' . (strlen(phoneKey($q)) >= 11 ? phoneKey($q) : preg_replace('/\D+/', '', $q)) . '%'; }
        else { $sql .= ' AND r.name LIKE ?'; $args[] = '%' . $q . '%'; }
    }
    $s = db()->prepare($sql . ' ORDER BY r.starts_at, r.id');
    $s->execute($args);
    return $s->fetchAll();
}

function bookingWhen(string $at): string {
    return date('D j M, g:i a', strtotime($at));
}

// A wa.me link with the message filled in; staff press send in WhatsApp
function bookingWhatsApp(array $b, string $kind): string {
    $shop = dineSetting('store_name', 'FoodFlow') ?: 'FoodFlow';
    $n = (int)$b['party_size'];
    $guests = $n . ' ' . ($n === 1 ? 'guest' : 'guests');
    $text = $kind === 'declined'
        ? "Assalam-o-Alaikum {$b['name']}, sorry, we can't take your booking for $guests at $shop on " . bookingWhen($b['starts_at']) . ': ' . ($b['decline_reason'] ?: 'we are fully booked') . '. Please call us for another time.'
        : "Assalam-o-Alaikum {$b['name']}, your table for $guests at $shop is confirmed for " . bookingWhen($b['starts_at']) . '. Please arrive on time; we hold the table for ' . bookingLate() . ' minutes. See you soon!';
    return 'https://wa.me/' . $b['phone_key'] . '?text=' . rawurlencode($text);
}

// ── Website time slots ──────────────────────────────────
// Opening hours are the shop's (Settings › Store hours), the same ones that open and close the website.
function bookingDayClosed(string $date): bool {
    $closed = array_filter(array_map('trim', explode(',', dineSetting('shop_days_closed', ''))), fn($d) => $d !== '');
    if (in_array(date('w', strtotime($date)), $closed, true)) return true;
    $s = db()->prepare('SELECT COUNT(*) FROM store_holidays WHERE date = ? AND all_day = 1');
    $s->execute([$date]);
    return (int)$s->fetchColumn() > 0;
}

// Today and the next 30 days, each marked open or closed
function bookingDays(string $now): array {
    $days = [];
    $today = strtotime(substr($now, 0, 10));
    for ($i = 0; $i <= 30; $i++) {
        $date = date('Y-m-d', strtotime("+$i day", $today));
        $days[] = ['date' => $date, 'open' => !bookingDayClosed($date), 'label' => $i === 0 ? 'Today' : ($i === 1 ? 'Tomorrow' : date('D j M', strtotime($date)))];
    }
    return $days;
}

// The times on $date a party can book: 15-minute steps from opening until closing minus the hold time, at least
// 30 minutes from now, outside part-day holiday hours, and only where some big-enough table is free for the hold time.
// When the shop closes after midnight the late slots belong to this date but are stored on the next calendar day.
function bookingSlots(?int $branch, string $date, int $party, string $now): array {
    if ($party < 1 || bookingDayClosed($date)) return [];
    $open  = substr(dineSetting('shop_open_time', '00:00') ?: '00:00', 0, 5);
    $close = substr(dineSetting('shop_close_time', '23:59') ?: '23:59', 0, 5);
    $from = strtotime("$date $open");
    $to   = strtotime("$date $close");
    if ($to <= $from) $to += 86400;
    $hold = bookingHold();
    $from = (int)(ceil($from / 900) * 900);
    $last = $to - $hold * 60;
    $earliest = strtotime($now) + 30 * 60;
    $s = db()->prepare('SELECT start_time, end_time FROM store_holidays WHERE date = ? AND all_day = 0 AND start_time IS NOT NULL AND end_time IS NOT NULL');
    $s->execute([$date]);
    $breaks = $s->fetchAll();
    $s = db()->prepare('SELECT id FROM dine_tables WHERE active = 1 AND seats >= ?' . atBranchSql($branch ?: null));
    $s->execute([$party]);
    $tables = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    if (!$tables) return [];
    $busy = tableBusyWindows($tables, date('Y-m-d H:i:s', $from), date('Y-m-d H:i:s', $to), $now);
    $slots = [];
    for ($t = $from; $t <= $last; $t += 900) {
        if ($t < $earliest) continue;
        $hm = date('H:i:s', $t);
        foreach ($breaks as $b) if (date('Y-m-d', $t) === $date && $hm >= $b['start_time'] && $hm < $b['end_time']) continue 2;
        $start = date('Y-m-d H:i:s', $t);
        $end = date('Y-m-d H:i:s', $t + $hold * 60);
        foreach ($tables as $id) {
            if (windowsFree($busy[$id], $start, $end, null)) { $slots[] = ['at' => $start, 'label' => date('g:i a', $t)]; break; }
        }
    }
    return $slots;
}

// ── Website booking page (customer/book.php wraps this) ─
// Actions: days, slots (date, party, branch), send (date, at, party, name, phone, note, branch, client_ref).
// Returns ['status' => HTTP code, 'body' => array].
function bookEndpoint(array $req, string $now): array {
    $res = fn(int $status, array $body) => ['status' => $status, 'body' => $body];
    if (!websiteBookingsOpen()) return $res(403, ['error' => 'Table bookings are closed right now. Please call us.']);
    $branch = 0;
    if (function_exists('isMultiBranchEnabled') && isMultiBranchEnabled()) {
        $branch = (int)($req['branch'] ?? 0);
        $ids = array_map(fn($b) => (int)$b['id'], getActiveBranches());
        if (!in_array($branch, $ids, true)) $branch = $ids[0] ?? 0;
    }
    $action = (string)($req['action'] ?? '');
    $party = max(0, min(30, (int)($req['party'] ?? 0)));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($req['date'] ?? '')) ? (string)$req['date'] : '';
    if ($action === 'days') return $res(200, ['days' => bookingDays($now)]);
    if ($action === 'slots') {
        if (!$date || $party < 1) return $res(400, ['error' => 'Pick a day and the number of guests.']);
        return $res(200, ['slots' => bookingSlots($branch, $date, $party, $now)]);
    }
    if ($action !== 'send') return $res(400, ['error' => 'Unknown action.']);
    if (trim((string)($req['website'] ?? '')) !== '') return $res(200, ['ok' => true, 'id' => 0]);   // a bot filled the hidden field
    $at = (string)($req['at'] ?? '');
    if (!$date || $party < 1 || !in_array($at, array_column(bookingSlots($branch, $date, $party, $now), 'at'), true)) {
        return $res(400, ['error' => 'That time is no longer free. Please pick another time.']);
    }
    try {
        $id = createBooking([
            'name' => $req['name'] ?? '', 'phone' => $req['phone'] ?? '', 'party_size' => $party, 'starts_at' => $at,
            'note' => $req['note'] ?? '', 'branch_id' => $branch ?: null, 'client_ref' => $req['client_ref'] ?? '',
        ], 'website', null, $now);
    } catch (BookingError $e) {
        return $res(400, ['error' => $e->getMessage()]);
    }
    return $res(200, ['ok' => true, 'id' => $id]);
}

// ── Owner Bookings page and the dashboard ───────────────
// Bookings (not declined or cancelled) and guests for the dates, and the share of finished bookings that were no-shows
function bookingTotals(?int $branch, string $from, string $to): array {
    $rows = array_filter(bookingsOn($branch, $from, $to), fn($b) => !in_array($b['status'], ['declined', 'cancelled'], true));
    $done = array_filter($rows, fn($b) => in_array($b['status'], ['completed', 'seated', 'no_show'], true));
    $noShows = count(array_filter($done, fn($b) => $b['status'] === 'no_show'));
    return [
        'bookings' => count($rows),
        'guests' => array_sum(array_map(fn($b) => (int)$b['party_size'], $rows)),
        'no_show_rate' => $done ? (int)round($noShows / count($done) * 100) : 0,
    ];
}

// Website requests still waiting for staff (only ones whose time has not passed)
function pollBookingRequests(?int $branch, ?string $now = null): array {
    $s = db()->prepare("SELECT COUNT(*) AS n, MAX(id) AS newest FROM reservations WHERE status = 'requested' AND starts_at > ?" . atBranchSql($branch, 'branch_id'));
    $s->execute([$now ?? date('Y-m-d H:i:s')]);
    $r = $s->fetch();
    return ['count' => (int)$r['n'], 'newest_id' => (int)$r['newest']];
}
