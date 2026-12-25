<?php
// config/hr_helper.php — HR for the owner: staff profiles (linked to till, rider and floor-staff logins), private staff
// images, clock-in at the till, attendance, advances and the monthly salary sheet. Owner pages and the till call these.
// Needs db.php loaded first (and cash_helper/dine_helper for commission and tips on the salary sheet).

class HrError extends Exception {}

const HR_ROLES = ['manager', 'cashier', 'chef', 'waiter', 'rider', 'salesman', 'cleaner', 'helper', 'other'];
const HR_ROLE_LABELS = ['manager' => 'Manager', 'cashier' => 'Cashier', 'chef' => 'Chef', 'waiter' => 'Waiter', 'rider' => 'Rider',
                        'salesman' => 'Salesman', 'cleaner' => 'Cleaner', 'helper' => 'Helper', 'other' => 'Other'];

function hrLog(string $what, string $by): void {
    db()->prepare('INSERT INTO hr_log (at, actor, what) VALUES (NOW(), ?, ?)')->execute([mb_substr($by, 0, 60), mb_substr($what, 0, 255)]);
}

function hrDigits(?string $s): string {
    return preg_replace('/\D/', '', (string)$s);
}

// ── Profiles ─────────────────────────────────────────────
function getStaff(int $id): ?array {
    $s = db()->prepare('SELECT * FROM staff WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

// $filter: role, branch (int), status ('active'|'left'|'all', default active), q (name, phone or CNIC)
function listStaff(array $filter = []): array {
    $where = []; $args = [];
    $status = $filter['status'] ?? 'active';
    if ($status !== 'all') { $where[] = 'status = ?'; $args[] = $status === 'left' ? 'left' : 'active'; }
    if (!empty($filter['role']) && in_array($filter['role'], HR_ROLES, true)) { $where[] = 'role = ?'; $args[] = $filter['role']; }
    if (!empty($filter['branch'])) { $where[] = '(branch_id = ? OR branch_id IS NULL)'; $args[] = (int)$filter['branch']; }
    $q = trim((string)($filter['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(full_name LIKE ? OR phone LIKE ? OR REPLACE(cnic, "-", "") LIKE ?)';
        $digits = hrDigits($q);
        array_push($args, "%$q%", "%$q%", $digits === '' ? "%$q%" : "%$digits%");
    }
    $s = db()->prepare('SELECT * FROM staff' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY status, full_name');
    $s->execute($args);
    return $s->fetchAll();
}

function maskCnic(?string $cnic): string {
    $d = hrDigits($cnic);   // old Riders page saved CNICs as typed, often without dashes
    return strlen($d) === 13 ? substr($d, 0, 5) . '-•••••••-' . substr($d, 12) : '';
}

// Adds or edits a profile. Fields not sent keep their value. Linked logins follow the name, phone and branch.
function saveStaff(array $in, ?int $id): int {
    $cur = $id ? getStaff($id) : null;
    if ($id && !$cur) throw new HrError('That staff member was not found.');
    $v = fn(string $k, $default = null) => array_key_exists($k, $in) ? $in[$k] : ($cur[$k] ?? $default);
    $name = trim((string)$v('full_name', ''));
    if ($name === '' || mb_strlen($name) > 80) throw new HrError('Enter the person\'s name (up to 80 characters).');
    $role = (string)$v('role', 'other');
    if (!in_array($role, HR_ROLES, true)) throw new HrError('Pick a role.');
    $phone = trim((string)$v('phone', ''));
    if ($phone !== '' && (strlen(hrDigits($phone)) < 10 || strlen(hrDigits($phone)) > 13)) throw new HrError('Check the phone number.');
    $cnic = hrDigits((string)$v('cnic', ''));
    if ($cnic !== '' && strlen($cnic) !== 13) throw new HrError('A CNIC has 13 digits, like 35202-1234567-1.');
    $cnic = $cnic === '' ? null : substr($cnic, 0, 5) . '-' . substr($cnic, 5, 7) . '-' . substr($cnic, 12);
    $salary = (float)$v('monthly_salary', 0);
    if ($salary < 0 || $salary > 10000000) throw new HrError('Enter a monthly salary of 0 or more.');
    $leave = (int)$v('paid_leave_days', 4);
    if ($leave < 0 || $leave > 31) throw new HrError('Paid leave must be between 0 and 31 days a month.');
    $duty = substr((string)$v('duty_start', '12:00'), 0, 5);
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $duty)) throw new HrError('Enter the duty start time.');
    $hours = (int)$v('duty_hours', 8);
    if ($hours < 1 || $hours > 16) throw new HrError('Duty hours must be between 1 and 16.');
    $date = function (string $k) use ($v): ?string {
        $d = trim((string)$v($k, ''));
        if ($d === '') return null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d)) throw new HrError('Check the dates.');
        return $d;
    };
    $text = fn(string $k, int $max) => ($t = trim((string)$v($k, ''))) === '' ? null : mb_substr($t, 0, $max);
    $row = [
        'full_name' => $name, 'father_name' => $text('father_name', 80), 'phone' => $phone === '' ? null : $phone, 'cnic' => $cnic,
        'role' => $role, 'branch_id' => (int)$v('branch_id', 0) ?: null, 'joined_on' => $date('joined_on'),
        'monthly_salary' => round($salary, 2), 'paid_leave_days' => $leave, 'duty_start' => $duty . ':00', 'duty_hours' => $hours,
        'emergency_name' => $text('emergency_name', 80), 'emergency_phone' => $text('emergency_phone', 20),
        'address' => $text('address', 255), 'notes' => $text('notes', 2000),
    ];
    if ($id) {
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($row)));
        db()->prepare("UPDATE staff SET $set WHERE id = ?")->execute([...array_values($row), $id]);
    } else {
        db()->prepare('INSERT INTO staff (' . implode(',', array_keys($row)) . ') VALUES (' . rtrim(str_repeat('?,', count($row)), ',') . ')')
            ->execute(array_values($row));
        $id = (int)db()->lastInsertId();
    }
    syncLogins($id);
    return $id;
}

// Keeps the linked login rows' name, phone and branch the same as the profile
function syncLogins(int $id): void {
    $p = getStaff($id);
    if ($p['cashier_id']) db()->prepare('UPDATE cashiers SET name = ?, branch_id = ? WHERE id = ?')->execute([$p['full_name'], $p['branch_id'], $p['cashier_id']]);
    if ($p['rider_id'])   db()->prepare('UPDATE riders SET name = ?, phone = COALESCE(?, phone), cnic = COALESCE(?, cnic), branch_id = ? WHERE id = ?')->execute([$p['full_name'], $p['phone'], $p['cnic'], $p['branch_id'], $p['rider_id']]);
    if ($p['salesman_id']) db()->prepare('UPDATE salesmen SET name = ?, phone = COALESCE(?, phone), branch_id = ? WHERE id = ?')->execute([$p['full_name'], $p['phone'], $p['branch_id'], $p['salesman_id']]);
}

function setStaffPin(int $id, string $pin): void {
    if (!preg_match('/^\d{4}$/', $pin)) throw new HrError('The PIN must be 4 digits.');
    db()->prepare('UPDATE staff SET pin_hash = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
}

// The clock-in PIN: the person's own HR PIN, or the PIN of their rider or waiter/salesman login
function staffPinOk(array $staff, string $pin): bool {
    if (!preg_match('/^\d{4}$/', $pin)) return false;
    $hashes = [$staff['pin_hash'] ?? null];
    if (!empty($staff['rider_id']))    $hashes[] = db()->query('SELECT pin_hash FROM riders WHERE id = ' . (int)$staff['rider_id'])->fetchColumn();
    if (!empty($staff['salesman_id'])) $hashes[] = db()->query('SELECT pin_hash FROM salesmen WHERE id = ' . (int)$staff['salesman_id'])->fetchColumn();
    foreach ($hashes as $h) if ($h && password_verify($pin, $h)) return true;
    return false;
}

// ── Logins from HR ───────────────────────────────────────
// $login['kind']: 'cashier' (username, password), 'rider' (pin, vehicle_type, vehicle_number), 'floor' (phone_login, pin).
// Creates the login row the first time, then updates it. A blank password or PIN keeps the old one.
function linkLogin(int $staffId, array $login): void {
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That staff member was not found.');
    $kind = (string)($login['kind'] ?? '');
    $pin  = trim((string)($login['pin'] ?? ''));
    if ($pin !== '' && !preg_match('/^\d{4}$/', $pin)) throw new HrError('The PIN must be 4 digits.');
    $pinHash = $pin === '' ? null : password_hash($pin, PASSWORD_DEFAULT);
    if ($kind === 'cashier') {
        $user = strtolower(trim((string)($login['username'] ?? '')));
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $user)) throw new HrError('Till username: 3 to 40 letters or numbers.');
        $s = db()->prepare('SELECT COUNT(*) FROM cashiers WHERE username = ? AND id <> ?');
        $s->execute([$user, (int)$p['cashier_id']]);
        if ($s->fetchColumn()) throw new HrError('That till username is already taken.');
        $pass = (string)($login['password'] ?? '');
        if ($pass !== '' && strlen($pass) < 8) throw new HrError('The till password needs at least 8 characters.');
        if ($p['cashier_id']) {
            db()->prepare('UPDATE cashiers SET username = ?, active = ? WHERE id = ?')->execute([$user, $p['status'] === 'active' ? 1 : 0, $p['cashier_id']]);
            if ($pass !== '') db()->prepare('UPDATE cashiers SET password = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $p['cashier_id']]);
        } else {
            if ($pass === '') throw new HrError('Set a till password.');
            db()->prepare('INSERT INTO cashiers (name, username, password, branch_id) VALUES (?,?,?,?)')
                ->execute([$p['full_name'], $user, password_hash($pass, PASSWORD_DEFAULT), $p['branch_id']]);
            db()->prepare('UPDATE staff SET cashier_id = ? WHERE id = ?')->execute([(int)db()->lastInsertId(), $staffId]);
        }
    } elseif ($kind === 'rider') {
        if (!$p['phone']) throw new HrError('A rider needs a phone number to sign in.');
        $vt = mb_substr(trim((string)($login['vehicle_type'] ?? '')), 0, 50) ?: null;
        $vn = mb_substr(strtoupper(trim((string)($login['vehicle_number'] ?? ''))), 0, 20) ?: null;
        if ($p['rider_id']) {
            db()->prepare('UPDATE riders SET vehicle_type = ?, vehicle_number = ?, pin_hash = COALESCE(?, pin_hash) WHERE id = ?')->execute([$vt, $vn, $pinHash, $p['rider_id']]);
        } else {
            if (!$pinHash) throw new HrError('Set a 4-digit PIN for the rider.');
            db()->prepare('INSERT INTO riders (name, phone, cnic, vehicle_type, vehicle_number, branch_id, active, pin_hash) VALUES (?,?,?,?,?,?,1,?)')
                ->execute([$p['full_name'], $p['phone'], $p['cnic'], $vt, $vn, $p['branch_id'], $pinHash]);
            db()->prepare('UPDATE staff SET rider_id = ? WHERE id = ?')->execute([(int)db()->lastInsertId(), $staffId]);
        }
    } elseif ($kind === 'floor') {
        $type  = $p['role'] === 'salesman' ? 'salesman' : 'waiter';
        $phone = !empty($login['phone_login']) ? 1 : 0;
        if ($phone && !$p['phone']) throw new HrError('Phone login needs the person\'s phone number.');
        if ($p['salesman_id']) {
            db()->prepare('UPDATE salesmen SET staff_type = ?, phone_login = ?, pin_hash = COALESCE(?, pin_hash) WHERE id = ?')->execute([$type, $phone, $pinHash, $p['salesman_id']]);
        } else {
            db()->prepare('INSERT INTO salesmen (name, phone, branch_id, staff_type, phone_login, pin_hash) VALUES (?,?,?,?,?,?)')
                ->execute([$p['full_name'], (string)$p['phone'], $p['branch_id'], $type, $phone, $pinHash]);
            db()->prepare('UPDATE staff SET salesman_id = ? WHERE id = ?')->execute([(int)db()->lastInsertId(), $staffId]);
        }
        if ($phone && !db()->query('SELECT pin_hash FROM salesmen WHERE id = ' . (int)getStaff($staffId)['salesman_id'])->fetchColumn()) {
            throw new HrError('Set a 4-digit PIN for phone login.');
        }
    } else {
        throw new HrError('Unknown login type.');
    }
    syncLogins($staffId);
}

// A login made on the old Cashiers, Riders or Floor staff pages gets its HR profile here (same phone = same person)
function ensureStaffFor(string $kind, int $loginId): int {
    $map = ['cashier' => ['cashier_id', 'cashiers'], 'rider' => ['rider_id', 'riders'], 'salesman' => ['salesman_id', 'salesmen']];
    if (!isset($map[$kind])) throw new HrError('Unknown login type.');
    [$col, $table] = $map[$kind];
    $s = db()->prepare("SELECT id FROM staff WHERE $col = ?");
    $s->execute([$loginId]);
    if ($id = (int)$s->fetchColumn()) return $id;
    $s = db()->prepare("SELECT * FROM $table WHERE id = ?");
    $s->execute([$loginId]);
    $l = $s->fetch();
    if (!$l) throw new HrError('Login not found.');
    $digits = hrDigits($l['phone'] ?? '');
    if ($kind !== 'cashier' && $digits !== '') {
        foreach (db()->query("SELECT id, phone FROM staff WHERE $col IS NULL AND phone IS NOT NULL ORDER BY id") as $p) {
            if (hrDigits($p['phone']) === $digits) {
                db()->prepare("UPDATE staff SET $col = ? WHERE id = ?")->execute([$loginId, $p['id']]);
                return (int)$p['id'];
            }
        }
    }
    $role = $kind === 'salesman' ? $l['staff_type'] : $kind;
    db()->prepare("INSERT INTO staff (full_name, phone, cnic, role, branch_id, status, $col) VALUES (?,?,?,?,?,?,?)")
        ->execute([$l['name'], ($l['phone'] ?? '') === '' ? null : $l['phone'], $l['cnic'] ?? null, $role, $l['branch_id'], $l['active'] ? 'active' : 'left', $loginId]);
    return (int)db()->lastInsertId();
}

// The person has left: their logins stop working at once. Their records stay.
function staffLeft(int $id, string $date, string $reason): void {
    if (!getStaff($id)) throw new HrError('That staff member was not found.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new HrError('Enter the leaving date.');
    // Logins stop at once, so a future date would turn notice days into absences. Mark it on their last day.
    if ($date > date('Y-m-d')) throw new HrError('Mark someone as left on or after their last day, not before.');
    db()->prepare("UPDATE staff SET status = 'left', left_on = ?, left_reason = ? WHERE id = ?")->execute([$date, mb_substr(trim($reason), 0, 160) ?: null, $id]);
    $p = getStaff($id);
    if ($p['cashier_id'])  db()->prepare('UPDATE cashiers SET active = 0 WHERE id = ?')->execute([$p['cashier_id']]);
    if ($p['rider_id'])    db()->prepare('UPDATE riders SET active = 0 WHERE id = ?')->execute([$p['rider_id']]);
    if ($p['salesman_id']) db()->prepare('UPDATE salesmen SET active = 0 WHERE id = ?')->execute([$p['salesman_id']]);
    hrLog('Left: ' . $p['full_name'] . ' on ' . $date, 'owner');
}

// What this person appears in. Anyone with history is marked Left instead of deleted, so orders, cash-up and
// salary records stay correct. Returns the kinds of history found: orders, deliveries, cash, shifts, tables,
// attendance, salary, advances.
function staffHistory(int $id): array {
    $p = getStaff($id);
    if (!$p) return [];
    $c = (int)$p['cashier_id']; $r = (int)$p['rider_id']; $m = (int)$p['salesman_id'];
    $count = function (string $sql, array $args): bool {
        try { $s = db()->prepare($sql); $s->execute($args); return (bool)$s->fetchColumn(); } catch (PDOException $e) { return false; }
    };
    $found = [];
    if (($c && $count('SELECT 1 FROM orders WHERE cashier_id = ? LIMIT 1', [$c])) || ($r && $count('SELECT 1 FROM orders WHERE rider_id = ? LIMIT 1', [$r]))
        || ($m && $count('SELECT 1 FROM orders WHERE salesman_id = ? LIMIT 1', [$m]))) $found[] = 'orders';
    if ($r && $count('SELECT 1 FROM rider_deliveries WHERE rider_id = ? LIMIT 1', [$r])) $found[] = 'deliveries';
    if (($r && $count("SELECT 1 FROM cash_handovers WHERE person_type = 'rider' AND person_id = ? LIMIT 1", [$r]))
        || ($m && $count("SELECT 1 FROM cash_handovers WHERE person_type = 'salesman' AND person_id = ? LIMIT 1", [$m]))
        || ($c && $count('SELECT 1 FROM cash_handovers WHERE cashier_id = ? LIMIT 1', [$c]))) $found[] = 'cash';
    if ($c && $count('SELECT 1 FROM cash_shifts WHERE opened_by = ? OR closed_by = ? LIMIT 1', [$c, $c])) $found[] = 'shifts';
    if ($m && $count('SELECT 1 FROM table_visits WHERE waiter_id = ? LIMIT 1', [$m])) $found[] = 'tables';
    if ($count('SELECT 1 FROM attendance WHERE staff_id = ? LIMIT 1', [$id])) $found[] = 'attendance';
    if ($count('SELECT 1 FROM salary_months WHERE staff_id = ? LIMIT 1', [$id])) $found[] = 'salary';
    if ($count('SELECT 1 FROM staff_advances WHERE staff_id = ? LIMIT 1', [$id])) $found[] = 'advances';
    return $found;
}

// Removes a person added by mistake (a duplicate, a test) with their logins and pictures. Refused when they have
// history: then mark them Left.
function deleteStaff(int $id, string $by): void {
    $p = getStaff($id);
    if (!$p) throw new HrError('That staff member was not found.');
    $history = staffHistory($id);
    if ($history) throw new HrError($p['full_name'] . ' has ' . implode(', ', $history) . ' on record, so they cannot be deleted. Mark them as left instead: their records stay correct.');
    db()->beginTransaction();
    try {
        if ($p['cashier_id']) { db()->prepare('DELETE FROM cashier_login_log WHERE cashier_id = ?')->execute([$p['cashier_id']]); db()->prepare('DELETE FROM cashiers WHERE id = ?')->execute([$p['cashier_id']]); }
        if ($p['rider_id']) db()->prepare('DELETE FROM riders WHERE id = ?')->execute([$p['rider_id']]);
        if ($p['salesman_id']) db()->prepare('DELETE FROM salesmen WHERE id = ?')->execute([$p['salesman_id']]);
        db()->prepare('DELETE FROM staff WHERE id = ?')->execute([$id]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    foreach (['photo', 'cnic_front', 'cnic_back'] as $f) hrDeleteImage($p[$f]);
    hrLog('Deleted: ' . $p['full_name'] . ' (' . (HR_ROLE_LABELS[$p['role']] ?? $p['role']) . ')', $by);
}

// Is this phone already used by another working waiter or salesman? (Phone + PIN is how they sign in.)
function floorPhoneTaken(string $phone, int $exceptId): bool {
    $digits = hrDigits($phone);
    if ($digits === '') return false;
    $s = db()->prepare('SELECT phone FROM salesmen WHERE active = 1 AND id <> ?');
    $s->execute([$exceptId]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $p) if (hrDigits($p) === $digits) return true;
    return false;
}

// Two profiles for one person: the second's logins, attendance, advances and salary months move to the first
function mergeStaff(int $keepId, int $dropId): void {
    $keep = getStaff($keepId); $drop = getStaff($dropId);
    if (!$keep || !$drop || $keepId === $dropId) throw new HrError('Pick two different people to merge.');
    db()->beginTransaction();
    try {
        $fill = [];
        foreach (['cashier_id', 'rider_id', 'salesman_id'] as $c) {
            if ($keep[$c] && $drop[$c]) throw new HrError('Both have a ' . str_replace('_id', '', $c) . ' login. Remove one first.');
            if (!$keep[$c] && $drop[$c]) $fill[$c] = $drop[$c];
        }
        foreach (['father_name', 'phone', 'cnic', 'photo', 'cnic_front', 'cnic_back', 'joined_on', 'emergency_name', 'emergency_phone', 'address', 'pin_hash'] as $c) {
            if (empty($keep[$c]) && !empty($drop[$c])) $fill[$c] = $drop[$c];
        }
        db()->prepare('UPDATE staff SET cashier_id = NULL, rider_id = NULL, salesman_id = NULL WHERE id = ?')->execute([$dropId]);
        if ($fill) {
            db()->prepare('UPDATE staff SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($fill))) . ' WHERE id = ?')->execute([...array_values($fill), $keepId]);
        }
        db()->prepare('UPDATE IGNORE attendance SET staff_id = ? WHERE staff_id = ?')->execute([$keepId, $dropId]);
        db()->prepare('UPDATE IGNORE salary_months SET staff_id = ? WHERE staff_id = ?')->execute([$keepId, $dropId]);
        db()->prepare('UPDATE staff_advances SET staff_id = ? WHERE staff_id = ?')->execute([$keepId, $dropId]);
        db()->prepare('DELETE FROM attendance WHERE staff_id = ?')->execute([$dropId]);
        db()->prepare('DELETE FROM salary_months WHERE staff_id = ?')->execute([$dropId]);
        db()->prepare('DELETE FROM staff WHERE id = ?')->execute([$dropId]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    syncLogins($keepId);
    hrLog('Merged ' . $drop['full_name'] . ' into ' . $keep['full_name'], 'owner');
}

// ── Private staff images (photos, CNIC front and back) ───
// Kept in uploads/hr (kept by updates, included in the weekly photo backup), never reachable from the web:
// a deny-all .htaccess guards the folder and admin/hr_file.php serves them to the owner only.
const HR_MAX_UPLOAD = 5 * 1024 * 1024;
const HR_MAX_SIDE   = 1600;

function hrDir(): string {
    $dir = defined('HR_UPLOAD_DIR') ? HR_UPLOAD_DIR : dirname(__DIR__) . '/uploads/hr';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "# Staff documents: never served directly (admin/hr_file.php serves them to the owner)\nRequire all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}

// Checks the upload really is a JPG, PNG or WebP picture, then saves a fresh JPEG (at most 1600 px, no hidden photo data)
function hrStoreImage(string $tmpPath, string $origName, int $size): string {
    if ($size <= 0 || $size > HR_MAX_UPLOAD) throw new HrError('Pictures must be under 5 MB.');
    $info = @getimagesize($tmpPath);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new HrError('Upload a JPG, PNG or WebP picture.');
    $src = @imagecreatefromstring((string)file_get_contents($tmpPath));
    if (!$src) throw new HrError('That picture could not be read.');
    [$w, $h] = [imagesx($src), imagesy($src)];
    $scale = min(1, HR_MAX_SIDE / max($w, $h));
    [$nw, $nh] = [max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale))];
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparent PNGs get a white background
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $name = bin2hex(random_bytes(16)) . '.jpg';
    if (!imagejpeg($dst, hrDir() . '/' . $name, 82)) throw new HrError('The picture could not be saved.');
    imagedestroy($src);
    imagedestroy($dst);
    return $name;
}

function hrImagePath(string $name): ?string {
    if (!preg_match('/^[0-9a-f]{32}\.jpg$/', $name)) return null;
    $path = hrDir() . '/' . $name;
    return is_file($path) ? $path : null;
}

function hrDeleteImage(?string $name): void {
    if ($name && ($path = hrImagePath($name))) @unlink($path);
}

// For someone who has left: their photo and CNIC pictures are deleted; name, salary and attendance history stay
function removePersonalFiles(int $staffId): void {
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That staff member was not found.');
    foreach (['photo', 'cnic_front', 'cnic_back'] as $c) hrDeleteImage($p[$c]);
    db()->prepare('UPDATE staff SET photo = NULL, cnic_front = NULL, cnic_back = NULL WHERE id = ?')->execute([$staffId]);
    hrLog('Removed personal files: ' . $p['full_name'], 'owner');
}

// The old Cashiers, Riders and Floor staff pages call this after saving a login: the HR profile exists and shows the
// same name, phone and branch as the login
function staffFollowLogin(string $kind, int $loginId): void {
    $id = ensureStaffFor($kind, $loginId);
    $table = ['cashier' => 'cashiers', 'rider' => 'riders', 'salesman' => 'salesmen'][$kind];
    $l = db()->query("SELECT * FROM $table WHERE id = " . (int)$loginId)->fetch();
    if (!$l) return;
    // No NULLIF(?, '') here: on the live MariaDB 11.8 two plain values of different collations cannot be compared
    // (error 1267), so whether the login has a phone is decided in PHP
    $phone = trim((string)($l['phone'] ?? ''));
    if ($phone !== '') {
        db()->prepare('UPDATE staff SET full_name = ?, branch_id = ?, phone = ? WHERE id = ?')->execute([$l['name'], $l['branch_id'], $phone, $id]);
    } else {
        db()->prepare('UPDATE staff SET full_name = ?, branch_id = ? WHERE id = ?')->execute([$l['name'], $l['branch_id'], $id]);
    }
}

// ── Attendance ───────────────────────────────────────────
// Staff clock in and out at the cashier till: tap their name, type their PIN. A shift belongs to the day it started.
const HR_LATE_GRACE_MIN     = 10;   // late only after 10 minutes
const HR_ABSENT_AFTER_HOURS = 4;    // no clock-in by duty start + 4 hours = absent
const HR_OPEN_SHIFT_HOURS   = 16;   // a clock-in older than this is not closed by the next punch
const HR_DOUBLE_TAP_SECONDS = 120;  // a second punch this soon is the same punch
const HR_MIN_SHIFT_MINUTES  = 30;   // without a clear "clock out", a punch this soon after clocking in is a repeat
const HR_OFFLINE_MAX_HOURS  = 48;   // a punch saved on an offline till is accepted for 2 days
const HR_DAY_STATUSES       = ['present', 'leave', 'absent', 'off'];

// $tillBranch: the till's branch (null = whole shop). $clientRef: the till's id for this punch, so a resend counts once.
// $intent: what the till showed the person ('in' when they were out, 'out' when they were in); null = work it out.
// Returns ['action' => 'in'|'out', 'name' => ..., 'time' => 'H:i']. $now is for tests (default: the server clock).
function clockPunch(int $staffId, string $pin, string $at, ?int $tillBranch, ?string $clientRef = null, ?string $now = null, ?string $intent = null): array {
    $intent = in_array($intent, ['in', 'out'], true) ? $intent : null;
    $nowTs = $now ? strtotime($now) : time();
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That person was not found.');
    $reply = fn(string $action, string $time) => ['action' => $action, 'name' => $p['full_name'], 'time' => date('H:i', strtotime($time))];
    $ref = $clientRef !== null ? (substr(trim($clientRef), 0, 32) ?: null) : null;
    if ($ref) {   // the same punch sent again (a till that lost the reply, or an offline queue resending)
        $s = db()->prepare('SELECT * FROM attendance WHERE staff_id = ? AND (client_ref = ? OR out_ref = ?)');
        $s->execute([$staffId, $ref, $ref]);
        if ($r = $s->fetch()) return $r['out_ref'] === $ref ? $reply('out', $r['out_at']) : $reply('in', $r['in_at']);
    }
    if ($p['status'] !== 'active') throw new HrError($p['full_name'] . ' no longer works here.');
    if ($tillBranch && $p['branch_id'] && (int)$p['branch_id'] !== $tillBranch) throw new HrError($p['full_name'] . ' works at another branch.');
    $who = 'staff:' . $staffId;
    if (loginLocked('clock', $who)) throw new HrError('Too many wrong PINs. Try again in 15 minutes.');
    if (!staffPinOk($p, $pin)) { loginFailed('clock', $who); throw new HrError('Wrong PIN. Try again.'); }
    try { db()->prepare('DELETE FROM login_attempts WHERE id_hash = ?')->execute([loginKey('clock', $who)]); } catch (Exception $e) {}   // never renews the till's session

    $ts = min(strtotime($at) ?: $nowTs, $nowTs);   // a till clock running fast never puts a punch in the future
    if ($ts < $nowTs - HR_OFFLINE_MAX_HOURS * 3600) throw new HrError('That punch is too old to save. Ask the owner to fix the day.');
    $at  = date('Y-m-d H:i:s', $ts);
    $day = date('Y-m-d', $ts);

    db()->beginTransaction();
    try {
        db()->query('SELECT id FROM staff WHERE id = ' . $staffId . ' FOR UPDATE');   // one punch per person at a time
        $s = db()->prepare('SELECT * FROM attendance WHERE staff_id = ? AND (in_at IS NOT NULL OR out_at IS NOT NULL) ORDER BY GREATEST(COALESCE(in_at, 0), COALESCE(out_at, 0)) DESC LIMIT 1');
        $s->execute([$staffId]);
        $last = $s->fetch();
        $lastTs = $last ? max(strtotime((string)$last['in_at']) ?: 0, strtotime((string)$last['out_at']) ?: 0) : 0;
        if ($last && abs($ts - $lastTs) <= HR_DOUBLE_TAP_SECONDS) {   // a double tap: the punch already saved
            db()->commit();
            return $last['out_at'] && strtotime($last['out_at']) === $lastTs ? $reply('out', $last['out_at']) : $reply('in', $last['in_at']);
        }
        // A punch saved offline that arrives after a later one: never rewrite what is already saved
        if ($last && $ts < $lastTs) throw new HrError('A later clock-in or out is already saved for ' . $p['full_name'] . '. Ask the owner to fix the day.');
        $s = db()->prepare('SELECT * FROM attendance WHERE staff_id = ? AND in_at IS NOT NULL AND out_at IS NULL AND in_at <= ? AND in_at >= ? ORDER BY in_at DESC LIMIT 1');
        $s->execute([$staffId, $at, date('Y-m-d H:i:s', $ts - HR_OPEN_SHIFT_HOURS * 3600)]);
        if ($open = $s->fetch()) {
            // Already in: a till that meant "clock in" (a retry, a second till, a queued punch) or a punch minutes after
            // clocking in is the same clock-in, never an instant clock-out
            $minsIn = ($ts - strtotime($open['in_at'])) / 60;
            if ($intent === 'in' || ($intent === null && $minsIn < HR_MIN_SHIFT_MINUTES)) {
                db()->commit();
                return $reply('in', $open['in_at']);
            }
            db()->prepare("UPDATE attendance SET out_at = ?, out_source = 'till', out_ref = ? WHERE id = ?")->execute([$at, $ref, $open['id']]);
            db()->commit();
            return $reply('out', $at);
        }
        if ($intent === 'out') throw new HrError($p['full_name'] . ' is not clocked in. Ask the owner to fix the day.');
        $s = db()->prepare('SELECT * FROM attendance WHERE staff_id = ? AND work_date = ?');
        $s->execute([$staffId, $day]);
        $row = $s->fetch();
        if ($row && $row['out_at']) throw new HrError('Already clocked out today. Ask the owner to fix it.');
        if ($row) {   // the owner had marked the day (leave, off): the person came in after all
            db()->prepare("UPDATE attendance SET in_at = ?, in_source = 'till', status = 'present', client_ref = ? WHERE id = ?")->execute([$at, $ref, $row['id']]);
        } else {
            db()->prepare("INSERT INTO attendance (staff_id, work_date, in_at, in_source, status, client_ref) VALUES (?,?,?,'till','present',?)")->execute([$staffId, $day, $at, $ref]);
        }
        db()->commit();
        return $reply('in', $at);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function lateMinutes(array $staff, ?array $row): int {
    if (!$row || empty($row['in_at'])) return 0;
    $due  = strtotime(($row['work_date'] ?? substr($row['in_at'], 0, 10)) . ' ' . substr((string)$staff['duty_start'], 0, 5));
    $mins = (int)floor((strtotime($row['in_at']) - $due) / 60);
    return $mins > HR_LATE_GRACE_MIN ? $mins : 0;
}

// First day the person counts: their joining date, or the day their profile was made
function staffStart(array $staff): string {
    return $staff['joined_on'] ?: substr((string)($staff['created_at'] ?? date('Y-m-d')), 0, 10);
}

// present, late, leave, absent, off, not_yet (today before duty + 4 h, or a future day) or not_employed
function dayStatus(array $staff, string $date, ?array $row, string $now): string {
    if ($date < staffStart($staff) || (!empty($staff['left_on']) && $date > $staff['left_on'])) return 'not_employed';
    if ($row) {
        if (!empty($row['in_at'])) return lateMinutes($staff, $row) > 0 ? 'late' : 'present';
        if (in_array($row['status'], ['leave', 'absent', 'off'], true)) return $row['status'];
    }
    $absentFrom = strtotime($date . ' ' . substr((string)$staff['duty_start'], 0, 5)) + HR_ABSENT_AFTER_HOURS * 3600;
    return strtotime($now) < $absentFrom ? 'not_yet' : 'absent';
}

// Everyone employed during the month, with every day: ['staff' => row, 'days' => ['Y-m-d' => ['status','in','out','late','note']]]
function attendanceMonth(string $ym, ?int $branch, string $now): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) throw new HrError('Pick a month.');
    $first = $ym . '-01';
    $last  = date('Y-m-t', strtotime($first));
    $args  = [$first, $last];
    $sql = "SELECT * FROM staff WHERE (left_on IS NULL OR left_on >= ?) AND COALESCE(joined_on, DATE(created_at)) <= ? AND (status = 'active' OR left_on IS NOT NULL)";
    if ($branch) { $sql .= ' AND (branch_id = ? OR branch_id IS NULL)'; $args[] = $branch; }
    $s = db()->prepare($sql . ' ORDER BY full_name');
    $s->execute($args);
    $people = $s->fetchAll();
    $rows = [];
    if ($people) {
        $in = implode(',', array_map('intval', array_column($people, 'id')));
        $q = db()->prepare("SELECT * FROM attendance WHERE staff_id IN ($in) AND work_date BETWEEN ? AND ?");
        $q->execute([$first, $last]);
        foreach ($q as $r) $rows[$r['staff_id']][$r['work_date']] = $r;
    }
    $out = [];
    foreach ($people as $p) {
        $days = [];
        for ($d = $first; $d <= $last; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $r = $rows[$p['id']][$d] ?? null;
            $days[$d] = ['status' => dayStatus($p, $d, $r, $now), 'in' => $r && $r['in_at'] ? substr($r['in_at'], 11, 5) : null,
                         'out' => $r && $r['out_at'] ? substr($r['out_at'], 11, 5) : null, 'late' => lateMinutes($p, $r), 'note' => $r['edit_reason'] ?? null];
        }
        $out[] = ['staff' => $p, 'days' => $days];
    }
    return $out;
}

// The owner sets a day: present (with times), leave, absent or off. A reason is always kept.
// $in / $out are 'HH:MM'; an out time earlier than the in time is the next morning.
function setAttendanceDay(int $staffId, string $date, string $status, ?string $in, ?string $out, string $reason, string $by): void {
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That person was not found.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new HrError('Pick a day.');
    if (!in_array($status, HR_DAY_STATUSES, true)) throw new HrError('Pick present, leave, absent or off.');
    $reason = trim($reason);
    if ($reason === '') throw new HrError('Say why the day is being changed.');
    if (function_exists('salaryMonthPaid') && salaryMonthPaid($staffId, substr($date, 0, 7))) throw new HrError('That month\'s salary is already paid. Reopen it first.');
    $inAt = $outAt = null;
    if ($status === 'present') {
        if (!$in || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $in)) throw new HrError('Enter the time they came in.');
        $inAt = "$date $in:00";
        if ($out) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $out)) throw new HrError('Check the time they left.');
            $outAt = ($out < $in ? date('Y-m-d', strtotime($date . ' +1 day')) : $date) . " $out:00";
        }
    }
    db()->prepare("INSERT INTO attendance (staff_id, work_date, in_at, out_at, in_source, out_source, status, edited_by, edit_reason)
                   VALUES (?,?,?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE in_at = VALUES(in_at), out_at = VALUES(out_at), in_source = VALUES(in_source), out_source = VALUES(out_source),
                   status = VALUES(status), edited_by = VALUES(edited_by), edit_reason = VALUES(edit_reason)")
        ->execute([$staffId, $date, $inAt, $outAt, $inAt ? 'owner' : null, $outAt ? 'owner' : null, $status, $by, mb_substr($reason, 0, 160)]);
    hrLog("Attendance $date for {$p['full_name']}: $status" . ($inAt ? " $in-" . ($out ?: '') : '') . " ($reason)", $by);
}

// One line for the HR list: where the person is today
function hrTodayLabel(array $staff, ?string $now = null): string {
    $now = $now ?? date('Y-m-d H:i:s');
    $day = substr($now, 0, 10);
    $s = db()->prepare('SELECT * FROM attendance WHERE staff_id = ? AND (work_date = ? OR (out_at IS NULL AND in_at >= ?)) ORDER BY work_date DESC LIMIT 1');
    $s->execute([$staff['id'], $day, date('Y-m-d H:i:s', strtotime($now) - HR_OPEN_SHIFT_HOURS * 3600)]);
    $r = $s->fetch() ?: null;
    if ($r && $r['in_at'] && !$r['out_at']) return 'In since ' . date('g:i a', strtotime($r['in_at']));
    if ($r && $r['out_at']) return 'Left at ' . date('g:i a', strtotime($r['out_at']));
    return ['present' => 'Here today', 'late' => 'Here today', 'leave' => 'On leave', 'absent' => 'Absent today', 'off' => 'Day off',
            'not_yet' => 'Not in yet', 'not_employed' => ''][dayStatus($staff, $day, $r, $now)];
}

// ── Advances and salary ──────────────────────────────────
// Salary is worked out per calendar month. Every day not worked (absent, or leave the owner marked) comes out of the
// paid-leave allowance first; only days beyond it are unpaid. "Off" days (shop closed) never use the allowance.
// Suggested deduction = salary ÷ 30 × unpaid days. The owner can change it; a paid month is frozen until reopened.
const HR_PAY_METHODS = ['cash' => 'Cash', 'bank' => 'Bank transfer', 'wallet' => 'JazzCash / Easypaisa'];

function hrMonthOk(string $ym): void {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) throw new HrError('Pick a month.');
}

function salaryMonthPaid(int $staffId, string $ym): bool {
    $s = db()->prepare("SELECT status FROM salary_months WHERE staff_id = ? AND ym = ?");
    $s->execute([$staffId, $ym]);
    return $s->fetchColumn() === 'paid';
}

// An advance is recovered from salary: in the month it was given, or spread evenly over $months months
function addAdvance(int $staffId, float $amount, string $date, string $note, int $months, string $by): int {
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That person was not found.');
    if ($amount <= 0 || $amount > 10000000) throw new HrError('Enter the advance amount.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new HrError('Enter the date the advance was given.');
    if ($months < 1 || $months > 12) throw new HrError('Spread it over 1 to 12 months.');
    if (salaryMonthPaid($staffId, substr($date, 0, 7))) throw new HrError('That month\'s salary is already paid. Reopen it first, or date the advance in the next month.');
    db()->prepare('INSERT INTO staff_advances (staff_id, amount, given_on, note, months, given_by) VALUES (?,?,?,?,?,?)')
        ->execute([$staffId, round($amount, 2), $date, mb_substr(trim($note), 0, 160) ?: null, $months, $by]);
    $id = (int)db()->lastInsertId();   // before the log row, which has its own id
    hrLog('Advance Rs ' . number_format($amount) . " to {$p['full_name']} on $date over $months month(s)", $by);
    return $id;
}

function advanceDueFor(int $staffId, string $ym): float {
    $s = db()->prepare('SELECT amount, given_on, months FROM staff_advances WHERE staff_id = ?');
    $s->execute([$staffId]);
    [$y, $m] = array_map('intval', explode('-', $ym));
    $due = 0.0;
    foreach ($s as $a) {
        [$ay, $am] = array_map('intval', explode('-', substr($a['given_on'], 0, 7)));
        $k = ($y - $ay) * 12 + ($m - $am);
        $n = (int)$a['months'];
        if ($k < 0 || $k >= $n) continue;
        $per = floor((float)$a['amount'] / $n);
        $due += $k === $n - 1 ? (float)$a['amount'] - $per * ($n - 1) : $per;
    }
    return round($due, 2);
}

// A wrong advance (a typo) is removed while none of the months it is taken from are paid
function deleteAdvance(int $advanceId, string $by): void {
    $s = db()->prepare('SELECT a.*, s.full_name FROM staff_advances a JOIN staff s ON s.id = a.staff_id WHERE a.id = ?');
    $s->execute([$advanceId]);
    $a = $s->fetch();
    if (!$a) throw new HrError('That advance was not found.');
    $start = strtotime(substr($a['given_on'], 0, 7) . '-01');
    for ($k = 0; $k < (int)$a['months']; $k++) {
        if (salaryMonthPaid((int)$a['staff_id'], date('Y-m', strtotime("+$k month", $start)))) {
            throw new HrError('Part of this advance was already taken from a paid salary. Reopen that month first.');
        }
    }
    db()->prepare('DELETE FROM staff_advances WHERE id = ?')->execute([$advanceId]);
    hrLog('Removed advance Rs ' . number_format((float)$a['amount']) . " given to {$a['full_name']} on {$a['given_on']}", $by);
}

// Advances being taken back in a month, with this month's share: for the salary sheet
function monthAdvances(string $ym): array {
    hrMonthOk($ym);
    $rows = db()->query('SELECT a.*, s.full_name FROM staff_advances a JOIN staff s ON s.id = a.staff_id ORDER BY a.given_on DESC, a.id DESC')->fetchAll();
    [$y, $m] = array_map('intval', explode('-', $ym));
    $out = [];
    foreach ($rows as $a) {
        [$ay, $am] = array_map('intval', explode('-', substr($a['given_on'], 0, 7)));
        $k = ($y - $ay) * 12 + ($m - $am);
        $n = (int)$a['months'];
        if ($k < 0 || $k >= $n) continue;
        $per = floor((float)$a['amount'] / $n);
        $out[] = $a + ['share' => $k === $n - 1 ? (float)$a['amount'] - $per * ($n - 1) : $per, 'part' => $k + 1];
    }
    return $out;
}

function staffAdvances(int $staffId): array {
    $s = db()->prepare('SELECT * FROM staff_advances WHERE staff_id = ? ORDER BY given_on DESC, id DESC');
    $s->execute([$staffId]);
    return $s->fetchAll();
}

function salaryRow(int $staffId, string $ym): ?array {
    $s = db()->prepare('SELECT * FROM salary_months WHERE staff_id = ? AND ym = ?');
    $s->execute([$staffId, $ym]);
    return $s->fetch() ?: null;
}

// One person's salary line for a month. A paid month returns what was paid, whatever changed since.
function salaryLine(array $staff, string $ym, string $now): array {
    hrMonthOk($ym);
    $row = salaryRow((int)$staff['id'], $ym);
    if ($row && $row['status'] === 'paid' && $row['snapshot']) {
        return ['status' => 'paid', 'paid_at' => $row['paid_at'], 'paid_method' => $row['paid_method']] + (json_decode($row['snapshot'], true) ?: []);
    }
    $first = "$ym-01";
    $last  = date('Y-m-t', strtotime($first));
    $s = db()->prepare('SELECT * FROM attendance WHERE staff_id = ? AND work_date BETWEEN ? AND ?');
    $s->execute([$staff['id'], $first, $last]);
    $rows = [];
    foreach ($s as $r) $rows[$r['work_date']] = $r;
    $count = ['present' => 0, 'late' => 0, 'leave' => 0, 'absent' => 0, 'off' => 0, 'not_yet' => 0, 'not_employed' => 0];
    $lateMin = 0;
    for ($d = $first; $d <= $last; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $st = dayStatus($staff, $d, $rows[$d] ?? null, $now);
        $count[$st]++;
        $lateMin += lateMinutes($staff, $rows[$d] ?? null);
    }
    $daysInMonth = (int)date('t', strtotime($first));
    // Pay follows the joining and leaving dates only. A profile with no joining date (every existing employee on the
    // day HR was installed) is paid the whole month; days before the profile existed are simply not counted as absent.
    $payFrom  = max($first, (string)($staff['joined_on'] ?: $first));
    $payTo    = min($last, (string)($staff['left_on'] ?: $last));
    $employed = $payFrom > $payTo ? 0 : (int)round((strtotime($payTo) - strtotime($payFrom)) / 86400) + 1;
    $salary   = (float)$staff['monthly_salary'];
    $base     = $employed >= $daysInMonth ? $salary : round($salary / 30 * $employed);
    $allow    = (int)$staff['paid_leave_days'];
    $missed   = $count['absent'] + $count['leave'];
    $covered  = min($allow, $missed);
    $unpaid   = $missed - $covered;
    $suggest  = (float)round($salary / 30 * $unpaid);
    $from = "$first 00:00:00"; $to = "$last 23:59:59";
    $commission = $tips = 0.0;
    if (!empty($staff['salesman_id'])) {
        $sm = db()->query('SELECT * FROM salesmen WHERE id = ' . (int)$staff['salesman_id'])->fetch();
        if ($sm && $sm['staff_type'] === 'waiter') {
            if (function_exists('waiterCommission')) $commission = waiterCommission($sm, $from, $to);
            if (function_exists('waiterTips')) $tips = waiterTips((int)$sm['id'], $from, $to);
        } elseif ($sm && function_exists('salesmanCommission')) {
            $commission = salesmanCommission($sm, $from, $to);
        }
    }
    $bonus     = $row ? (float)$row['bonus'] : 0.0;
    $deduction = $row && $row['deduction'] !== null ? (float)$row['deduction'] : $suggest;
    $advances  = advanceDueFor((int)$staff['id'], $ym);
    return [
        'status' => 'open', 'paid_at' => null, 'paid_method' => null,
        'base' => (float)$base, 'salary' => $salary, 'employed_days' => $employed, 'days_in_month' => $daysInMonth,
        'present' => $count['present'] + $count['late'], 'late_days' => $count['late'], 'late_minutes' => $lateMin,
        'leave' => $count['leave'], 'absent' => $count['absent'], 'off' => $count['off'],
        'allowance' => $allow, 'covered' => $covered, 'unpaid' => $unpaid, 'suggested' => $suggest,
        'advances' => $advances, 'commission' => $commission, 'tips' => $tips,
        'bonus' => $bonus, 'deduction' => $deduction, 'deduction_set' => $row && $row['deduction'] !== null,
        'net' => round($base - $deduction - $advances + $bonus, 2),
    ];
}

// Bonus and deduction for a month. $deduction null = use the suggestion from attendance.
function saveSalaryMonth(int $staffId, string $ym, float $bonus, ?float $deduction): void {
    hrMonthOk($ym);
    if (!getStaff($staffId)) throw new HrError('That person was not found.');
    if (salaryMonthPaid($staffId, $ym)) throw new HrError('This month is already paid. Reopen it first.');
    if ($bonus < 0 || ($deduction !== null && $deduction < 0)) throw new HrError('Bonus and deduction cannot be below 0.');
    db()->prepare("INSERT INTO salary_months (staff_id, ym, bonus, deduction, status) VALUES (?,?,?,?,'open')
                   ON DUPLICATE KEY UPDATE bonus = VALUES(bonus), deduction = VALUES(deduction)")
        ->execute([$staffId, $ym, round($bonus, 2), $deduction === null ? null : round($deduction, 2)]);
}

function markSalaryPaid(int $staffId, string $ym, string $method, string $by, string $now): void {
    hrMonthOk($ym);
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That person was not found.');
    if (!isset(HR_PAY_METHODS[$method])) throw new HrError('Pick how the salary was paid.');
    if (salaryMonthPaid($staffId, $ym)) throw new HrError('This month is already paid.');
    $line = salaryLine($p, $ym, $now);
    unset($line['status'], $line['paid_at'], $line['paid_method']);
    db()->prepare("INSERT INTO salary_months (staff_id, ym, bonus, deduction, status, paid_at, paid_method, paid_by, snapshot) VALUES (?,?,?,?,'paid',?,?,?,?)
                   ON DUPLICATE KEY UPDATE status = 'paid', paid_at = VALUES(paid_at), paid_method = VALUES(paid_method), paid_by = VALUES(paid_by), snapshot = VALUES(snapshot)")
        ->execute([$staffId, $ym, $line['bonus'], $line['deduction'], $now, $method, $by, json_encode($line, JSON_PRESERVE_ZERO_FRACTION)]);
    hrLog("Paid $ym salary to {$p['full_name']}: Rs " . number_format($line['net']) . ' (' . HR_PAY_METHODS[$method] . ')', $by);
}

function reopenSalary(int $staffId, string $ym, string $reason, string $by): void {
    hrMonthOk($ym);
    $p = getStaff($staffId);
    if (!$p) throw new HrError('That person was not found.');
    $reason = trim($reason);
    if ($reason === '') throw new HrError('Say why the paid month is being reopened.');
    if (!salaryMonthPaid($staffId, $ym)) throw new HrError('This month is not paid yet.');
    db()->prepare("UPDATE salary_months SET status = 'open', paid_at = NULL, paid_method = NULL, paid_by = NULL, snapshot = NULL WHERE staff_id = ? AND ym = ?")->execute([$staffId, $ym]);
    hrLog("Reopened $ym salary for {$p['full_name']} ($reason)", $by);
}

// Everyone employed during the month with their salary line: [['staff' => row, 'line' => salaryLine]]
function salarySheet(string $ym, ?int $branch, string $now): array {
    return array_map(fn($r) => ['staff' => $r['staff'], 'line' => salaryLine($r['staff'], $ym, $now)], attendanceMonth($ym, $branch, $now));
}

// ── Clock-in screens ─────────────────────────────────────
// A counter tablet or phone the owner (or a cashier the owner allows) has set up once. It keeps a long random key in a
// cookie; only the key's sha256 is stored. Staff then clock in on it with their PIN, with nobody signed in to the till.
const CLOCK_COOKIE = 'ff_clock';

// The people a till or clock-in screen at this branch can clock: working here, at this branch or at every branch
function clockStaff(int $branch): array {
    return db()->query("SELECT id, full_name, role, photo, branch_id FROM staff WHERE status = 'active'" . ($branch ? ' AND (branch_id = ' . $branch . ' OR branch_id IS NULL)' : '') . ' ORDER BY full_name')->fetchAll();
}

// Which branch this person may set up a clock-in screen for: 0 = any (the owner), a branch id, or null = not allowed
function canSetupClock(array $session): ?int {
    if (!empty($session['admin_id'])) return 0;
    if (empty($session['cashier_id'])) return null;
    $s = db()->prepare('SELECT branch_id, active, can_setup_clock FROM cashiers WHERE id = ?');
    $s->execute([(int)$session['cashier_id']]);
    $c = $s->fetch();
    if (!$c || !$c['active'] || !$c['can_setup_clock']) return null;
    return (int)($session['cashier_branch'] ?? 0) ?: (int)$c['branch_id'];
}

function setupClockDevice(array $session, int $branch, string $name): string {
    $allowed = canSetupClock($session);
    if ($allowed === null) throw new HrError('Only the owner, or a cashier the owner allows, can set up a clock-in screen.');
    if ($allowed && $branch !== $allowed) throw new HrError('You can set up clock-in screens for your own branch only.');
    return registerClockDevice($branch, $name, !empty($session['admin_id']) ? 'owner' : 'cashier:' . (int)$session['cashier_id']);
}

// Returns the device's key. It is shown once (in the cookie); only its hash is kept.
function registerClockDevice(int $branch, string $name, string $by): string {
    $name = mb_substr(trim($name), 0, 60) ?: 'Counter';
    $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    db()->prepare('INSERT INTO clock_devices (branch_id, name, key_hash, created_by, created_at) VALUES (?,?,?,?,?)')
        ->execute([$branch ?: null, $name, hash('sha256', $key), $by, date('Y-m-d H:i:s')]);
    hrLog('Clock-in screen set up: ' . $name, $by);
    return $key;
}

function clockDeviceFromKey(?string $key): ?array {
    if (!$key || !preg_match('/^[A-Za-z0-9_-]{43}$/', $key)) return null;
    $s = db()->prepare('SELECT * FROM clock_devices WHERE key_hash = ?');
    $s->execute([hash('sha256', $key)]);
    $d = $s->fetch();
    if (!$d) return null;
    db()->prepare('UPDATE clock_devices SET last_used_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $d['id']]);
    return $d;
}

function renameClockDevice(int $id, string $name): void {
    $name = mb_substr(trim($name), 0, 60);
    if ($name === '') throw new HrError('Give the screen a name, for example "Front counter".');
    db()->prepare('UPDATE clock_devices SET name = ? WHERE id = ?')->execute([$name, $id]);
}

function removeClockDevice(int $id): void {
    db()->prepare('DELETE FROM clock_devices WHERE id = ?')->execute([$id]);
}

function listClockDevices(): array {
    return db()->query('SELECT d.id, d.branch_id, d.name, d.created_by, d.created_at, d.last_used_at, b.name AS branch_name
                        FROM clock_devices d LEFT JOIN branches b ON b.id = d.branch_id ORDER BY d.name, d.id')->fetchAll();
}

// The branch a clock-in request works for: a set-up device's, or the signed-in till's. Null when neither.
function clockBranch(array $cookies, array $session): ?int {
    if ($d = clockDeviceFromKey($cookies[CLOCK_COOKIE] ?? null)) return (int)$d['branch_id'];
    if (!empty($session['cashier_id'])) return (int)($session['cashier_branch'] ?? 0);
    return null;
}

// cashier/clock.php wraps this. Actions: list (who can clock here, and who is in), punch (staff_id, pin, intent, taken_at, client_ref).
function clockEndpoint(array $req, array $cookies, array $session = []): array {
    $res = fn(int $status, array $body) => ['status' => $status, 'body' => $body];
    $branch = clockBranch($cookies, $session);
    if ($branch === null) return $res(401, ['error' => 'This device is not set up for clock-in. Ask the owner to set it up.']);
    try {
        $action = (string)($req['action'] ?? 'list');
        if ($action === 'list') {
            $s = db()->prepare('SELECT staff_id FROM attendance WHERE in_at >= ? AND out_at IS NULL');
            $s->execute([date('Y-m-d H:i:s', time() - HR_OPEN_SHIFT_HOURS * 3600)]);
            $open = array_flip($s->fetchAll(PDO::FETCH_COLUMN));
            return $res(200, ['staff' => array_map(fn($p) => [
                'id' => (int)$p['id'], 'name' => $p['full_name'], 'role' => HR_ROLE_LABELS[$p['role']] ?? '', 'photo' => (bool)$p['photo'],
                'state' => isset($open[$p['id']]) ? 'in' : 'out',
            ], clockStaff($branch))]);
        }
        if ($action === 'punch') {
            $id = (int)($req['staff_id'] ?? 0);
            if (!in_array($id, array_map('intval', array_column(clockStaff($branch), 'id')), true)) throw new HrError('That person does not work at this branch.');
            $taken = trim((string)($req['taken_at'] ?? ''));
            $at = $taken !== '' && ($ts = strtotime($taken)) ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');   // offline punches carry their own time
            $intent = in_array($req['intent'] ?? '', ['in', 'out'], true) ? $req['intent'] : null;   // what the tile showed
            return $res(200, clockPunch($id, (string)($req['pin'] ?? ''), $at, $branch ?: null, substr((string)($req['client_ref'] ?? ''), 0, 32) ?: null, null, $intent));
        }
        return $res(400, ['error' => 'Unknown action.']);
    } catch (HrError $e) {
        return $res(200, ['error' => $e->getMessage()]);
    }
}
