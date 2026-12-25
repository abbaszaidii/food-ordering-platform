<?php
// tests/hr_test.php — HR checks (profiles, files, attendance, salary, salesman phone orders).
// Run: php -d extension=pdo_mysql tests/hr_test.php
require __DIR__ . '/bootstrap.php';

$migFile = __DIR__ . '/../install/migrations/004_hr.sql';
$runMigration = function (PDO $pdo) use ($migFile) {
    foreach (explode(";\n", str_replace("\r\n", "\n", (string)@file_get_contents($migFile))) as $sql) if (trim($sql) !== '') $pdo->exec($sql);
};

// The migration must apply to a site built from the schema from before it
$mig = testServer();
$mig->exec('DROP DATABASE IF EXISTS ' . DB_NAME . '_mig');
$mig->exec('CREATE DATABASE ' . DB_NAME . '_mig CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mig->exec('USE ' . DB_NAME . '_mig');
$mig->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", schemaBefore('004'))) as $sql) {
    if (trim($sql) !== '') $mig->exec($sql);
}
try {
    $runMigration($mig);
    check('HR migration applies to a live site', is_file($migFile) && (bool)$mig->query("SHOW TABLES LIKE 'salary_months'")->fetch(), true);
} catch (PDOException $e) {
    check('HR migration applies to a live site', $e->getMessage(), true);
}
$mig->exec('DROP DATABASE ' . DB_NAME . '_mig');

require_once __DIR__ . '/../config/settings_helper.php';
require_once __DIR__ . '/../config/branches_helper.php';
require_once __DIR__ . '/../config/deals_helper.php';
require_once __DIR__ . '/../config/order_helper.php';
require_once __DIR__ . '/../config/pos_helper.php';
require_once __DIR__ . '/../config/dine_helper.php';
define('HR_UPLOAD_DIR', sys_get_temp_dir() . '/ff_hr_files_' . getmypid());   // never the real uploads folder
@include_once __DIR__ . '/../config/hr_helper.php';
$now = date('Y-m-d H:i:s');
$staffOf = fn(string $col, int $id) => (int)db()->query("SELECT id FROM staff WHERE $col = $id")->fetchColumn();

// ── Task 1: profiles and logins ──────────────────────────
// Logins made before HR existed get profiles when the migration runs
db()->exec("INSERT INTO cashiers (name, username, password) VALUES ('Till Tariq', 'tariq', 'x')");
$cashierId = (int)db()->lastInsertId();
db()->prepare("INSERT INTO riders (name, phone, cnic, pin_hash) VALUES ('Rider Rafi', '0300-1234567', '35202-1111111-1', ?)")->execute([password_hash('2468', PASSWORD_DEFAULT)]);
$riderId = (int)db()->lastInsertId();
db()->exec("INSERT INTO salesmen (name, phone, staff_type) VALUES ('Rafi as waiter', '03001234567', 'waiter')");
$rafiWaiter = (int)db()->lastInsertId();
db()->exec("INSERT INTO salesmen (name, phone, staff_type) VALUES ('Waiter Wasim', '03009990000', 'waiter')");
$wasim = (int)db()->lastInsertId();
try { $runMigration(db()); } catch (PDOException $e) { check('migration runs on the test database', $e->getMessage(), true); }
$count1 = (int)db()->query('SELECT COUNT(*) FROM staff')->fetchColumn();
check('backfill gives every login a profile', [$staffOf('cashier_id', $cashierId) > 0, $staffOf('rider_id', $riderId) > 0, $staffOf('salesman_id', $wasim) > 0], [true, true, true]);
check('rider and waiter with the same phone share one profile', $staffOf('rider_id', $riderId) === $staffOf('salesman_id', $rafiWaiter) && $staffOf('rider_id', $riderId) > 0, true);
try { $runMigration(db()); } catch (PDOException $e) {}
check('backfill twice adds nothing', (int)db()->query('SELECT COUNT(*) FROM staff')->fetchColumn(), $count1);
check('backfilled rider keeps phone and CNIC', [getStaff($staffOf('rider_id', $riderId))['phone'] ?? '', getStaff($staffOf('rider_id', $riderId))['cnic'] ?? '', getStaff($staffOf('rider_id', $riderId))['role'] ?? ''], ['0300-1234567', '35202-1111111-1', 'rider']);

refused('name required', fn() => saveStaff(['full_name' => ' ', 'role' => 'chef'], null));
refused('unknown role refused', fn() => saveStaff(['full_name' => 'A', 'role' => 'pilot'], null));
refused('bad CNIC refused', fn() => saveStaff(['full_name' => 'A', 'role' => 'chef', 'cnic' => '12345'], null));
refused('negative salary refused', fn() => saveStaff(['full_name' => 'A', 'role' => 'chef', 'monthly_salary' => -5], null));
$chef = saveStaff(['full_name' => 'Chef Asif', 'role' => 'chef', 'cnic' => '3520212345671', 'phone' => '0301 5556666', 'monthly_salary' => 30000, 'joined_on' => '2026-01-01'], null);
check('CNIC stored with dashes', getStaff($chef)['cnic'], '35202-1234567-1');
check('new staff defaults', [(int)getStaff($chef)['paid_leave_days'], substr(getStaff($chef)['duty_start'], 0, 5), (int)getStaff($chef)['duty_hours'], getStaff($chef)['status']], [4, '12:00', 8, 'active']);
check('CNIC masked', maskCnic('35202-1234567-1'), '35202-•••••••-1');
check('no CNIC masks to nothing', maskCnic(null), '');
check('CNIC typed without dashes on the old Riders page is masked too', maskCnic('3520212345671'), '35202-•••••••-1');
refused('PIN must be 4 digits', fn() => setStaffPin($chef, '12'));
setStaffPin($chef, '4321');
check('chef PIN works', [staffPinOk(getStaff($chef), '4321'), staffPinOk(getStaff($chef), '1111')], [true, false]);
$riderStaff = $staffOf('rider_id', $riderId);
check('linked rider uses rider PIN', staffPinOk(getStaff($riderStaff), '2468'), true);
check('list filters by role', array_column(listStaff(['role' => 'chef']), 'full_name'), ['Chef Asif']);
check('list searches by name', count(listStaff(['q' => 'wasim'])), 1);

$cashierStaff = saveStaff(['full_name' => 'Cashier Kiran', 'role' => 'cashier'], null);
linkLogin($cashierStaff, ['kind' => 'cashier', 'username' => 'kiran', 'password' => 'secret12']);
$kiranLogin = (int)getStaff($cashierStaff)['cashier_id'];
check('HR creates a till login', $kiranLogin > 0 && password_verify('secret12', db()->query("SELECT password FROM cashiers WHERE id = $kiranLogin")->fetchColumn()), true);
refused('till username must be unique', fn() => linkLogin($chef, ['kind' => 'cashier', 'username' => 'kiran', 'password' => 'secret12']));
linkLogin($cashierStaff, ['kind' => 'cashier', 'username' => 'kiran', 'password' => '']);
check('blank password on edit keeps the old one', password_verify('secret12', db()->query("SELECT password FROM cashiers WHERE id = $kiranLogin")->fetchColumn()), true);
saveStaff(['full_name' => 'Cashier Kiran Bibi', 'role' => 'cashier'], $cashierStaff);
check('renaming in HR renames the login', db()->query("SELECT name FROM cashiers WHERE id = $kiranLogin")->fetchColumn(), 'Cashier Kiran Bibi');
$waiterStaff = saveStaff(['full_name' => 'Waiter Nadia', 'role' => 'waiter', 'phone' => '03004445555'], null);
linkLogin($waiterStaff, ['kind' => 'floor', 'phone_login' => 1, 'pin' => '7788']);
$nadia = db()->query('SELECT * FROM salesmen WHERE id = ' . (int)getStaff($waiterStaff)['salesman_id'])->fetch();
check('HR creates a waiter phone login', [$nadia['staff_type'], (int)$nadia['phone_login'], password_verify('7788', $nadia['pin_hash'])], ['waiter', 1, true]);
$riderStaff2 = saveStaff(['full_name' => 'Rider Bilal', 'role' => 'rider', 'phone' => '03112223333'], null);
linkLogin($riderStaff2, ['kind' => 'rider', 'pin' => '1357', 'vehicle_type' => 'Bike', 'vehicle_number' => 'LEB-12']);
check('HR creates a rider login', (int)getStaff($riderStaff2)['rider_id'] > 0, true);

db()->exec("INSERT INTO cashiers (name, username, password) VALUES ('Old page cashier', 'oldpage', 'x')");
$oldPage = (int)db()->lastInsertId();
$made = ensureStaffFor('cashier', $oldPage);
check('ensureStaffFor creates a profile for a login made on the old page', [$made > 0, ensureStaffFor('cashier', $oldPage)], [true, $made]);

staffLeft($riderStaff, '2026-11-08', 'Moved city');
check('leaving switches the logins off', [(int)db()->query("SELECT active FROM riders WHERE id = $riderId")->fetchColumn(), (int)db()->query("SELECT active FROM salesmen WHERE id = $rafiWaiter")->fetchColumn(), getStaff($riderStaff)['status'], getStaff($riderStaff)['left_on']], [0, 0, 'left', '2026-11-08']);

$dupe = saveStaff(['full_name' => 'Wasim again', 'role' => 'helper'], null);
$keep = $staffOf('salesman_id', $wasim);
db()->exec("UPDATE staff SET salesman_id = NULL WHERE id = $keep");
db()->exec("UPDATE staff SET salesman_id = $wasim WHERE id = $dupe");
mergeStaff($keep, $dupe);
check('merge moves links and removes the duplicate', [getStaff($dupe), (int)getStaff($keep)['salesman_id']], [null, $wasim]);
check('HR actions are logged', (int)db()->query("SELECT COUNT(*) FROM hr_log")->fetchColumn() > 0, true);

// ── Task 2: private staff images ─────────────────────────
$scratch = sys_get_temp_dir() . '/ff_hr_test_' . getmypid();
@mkdir($scratch);
$png = "$scratch/big.png";
$im = imagecreatetruecolor(2400, 1200);
imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
imagepng($im, $png);
$stored = hrStoreImage($png, 'cnic.png', filesize($png));
$path = hrImagePath($stored);
[$w, $h] = $path ? getimagesize($path) : [0, 0];
check('stored image is a resized jpeg', [$path ? mime_content_type($path) : '', max($w, $h) <= 1600, (bool)preg_match('/^[0-9a-f]{32}\.jpg$/', $stored)], ['image/jpeg', true, true]);
refused('a 6 MB file is refused', fn() => hrStoreImage($png, 'a.jpg', 6 * 1024 * 1024));
file_put_contents("$scratch/x.jpg", '<?php echo "hi"; ?>');
refused('a PHP file named .jpg is refused', fn() => hrStoreImage("$scratch/x.jpg", 'x.jpg', 20));
check('deny-all .htaccess written in the HR folder', str_contains((string)@file_get_contents(hrDir() . '/.htaccess'), 'Require all denied'), true);
check('path traversal names are refused', [hrImagePath('../config/credentials.php'), hrImagePath('..\\x.jpg'), hrImagePath('abc.jpg')], [null, null, null]);
db()->prepare('UPDATE staff SET photo = ?, cnic_front = ? WHERE id = ?')->execute([$stored, $stored, $chef]);
removePersonalFiles($chef);
check('removing personal files keeps the person', [getStaff($chef)['cnic_front'], getStaff($chef)['photo'], getStaff($chef)['full_name'], is_file($path)], [null, null, 'Chef Asif', false]);
// ── Task 4: attendance rules ─────────────────────────────
// Fixed times; staff "created" long ago so their month is fully employed
db()->exec("UPDATE staff SET created_at = '2026-01-01 00:00:00'");
$N = '2026-11-11 23:00:00';   // the test's clock
$rowsOn = fn(int $sid, string $d) => (int)db()->query("SELECT COUNT(*) FROM attendance WHERE staff_id = $sid AND work_date = '$d'")->fetchColumn();
check('first punch clocks in', clockPunch($chef, '4321', '2026-11-10 12:05:00', null, null, $N)['action'] ?? '', 'in');
check('double punch within 2 minutes is one punch', [clockPunch($chef, '4321', '2026-11-10 12:06:00', null, null, $N)['action'] ?? '', $rowsOn($chef, '2026-11-10')], ['in', 1]);
check('later punch clocks out', clockPunch($chef, '4321', '2026-11-10 20:00:00', null, null, $N)['action'] ?? '', 'out');
refused('third punch the same day refused', fn() => clockPunch($chef, '4321', '2026-11-10 21:00:00', null, null, $N));
$cook = saveStaff(['full_name' => 'Night Cook', 'role' => 'chef', 'duty_start' => '22:00'], null);
setStaffPin($cook, '1357');
db()->exec("UPDATE staff SET created_at = '2026-01-01 00:00:00' WHERE id = $cook");
check('night shift belongs to the start day', [clockPunch($cook, '1357', '2026-11-10 22:00:00', null, null, $N)['action'] ?? '', clockPunch($cook, '1357', '2026-11-11 03:00:00', null, null, $N)['action'] ?? '', $rowsOn($cook, '2026-11-10'), $rowsOn($cook, '2026-11-11')], ['in', 'out', 1, 0]);
refused('wrong PIN refused', fn() => clockPunch($chef, '0000', '2026-11-11 12:00:00', null, null, $N));
for ($i = 0; $i < 4; $i++) { try { clockPunch($chef, '0000', '2026-11-11 12:00:00', null, null, $N); } catch (HrError $e) {} }
refused('five wrong PINs lock the person', fn() => clockPunch($chef, '4321', '2026-11-11 12:00:00', null, null, $N));
db()->exec('DELETE FROM login_attempts');
refused('someone who left cannot clock in', fn() => clockPunch($riderStaff, '2468', '2026-11-10 12:00:00', null, null, $N));
$b2 = saveStaff(['full_name' => 'Branch Two Baker', 'role' => 'chef', 'branch_id' => 2], null);
setStaffPin($b2, '2222');
refused('another branch till refused', fn() => clockPunch($b2, '2222', '2026-11-10 12:00:00', 1, null, $N));
check('a whole-shop till takes anyone', clockPunch($b2, '2222', '2026-11-10 12:00:00', null, null, $N)['action'] ?? '', 'in');
refused('a punch older than 48 hours refused', fn() => clockPunch($cook, '1357', date('Y-m-d H:i:s', time() - 50 * 3600), null));
$fut = saveStaff(['full_name' => 'Fast Clock', 'role' => 'helper'], null);
setStaffPin($fut, '8642');
clockPunch($fut, '8642', date('Y-m-d H:i:s', time() + 3600), null);
check('a punch from the future is taken as now', db()->query("SELECT in_at FROM attendance WHERE staff_id = $fut")->fetchColumn() <= date('Y-m-d H:i:s'), true);
$s12 = getStaff($chef);   // duty 12:00
check('late after 10 minutes', [lateMinutes($s12, ['work_date' => '2026-11-10', 'in_at' => '2026-11-10 12:10:00']), lateMinutes($s12, ['work_date' => '2026-11-10', 'in_at' => '2026-11-10 12:25:00']), lateMinutes($s12, ['work_date' => '2026-11-10', 'in_at' => '2026-11-10 11:40:00'])], [0, 25, 0]);
check('today before duty+4h is not_yet', dayStatus($s12, '2026-11-12', null, '2026-11-12 15:59:00'), 'not_yet');
check('today after duty+4h is absent', dayStatus($s12, '2026-11-12', null, '2026-11-12 16:01:00'), 'absent');
check('future days are not absent', dayStatus($s12, '2026-11-14', null, '2026-11-12 16:01:00'), 'not_yet');
check('a past day with no clock-in is absent', dayStatus($s12, '2026-11-05', null, '2026-11-12 16:01:00'), 'absent');
check('clocked in late shows late', dayStatus($s12, '2026-11-10', ['work_date' => '2026-11-10', 'status' => 'present', 'in_at' => '2026-11-10 12:30:00'], '2026-11-12 10:00:00'), 'late');
$joined15 = getStaff(saveStaff(['full_name' => 'New Helper', 'role' => 'helper', 'joined_on' => '2026-11-15'], null));
check('days before joining are not_employed', dayStatus($joined15, '2026-11-14', null, '2026-11-30 23:00:00'), 'not_employed');
check('days after leaving are not_employed', dayStatus(getStaff($riderStaff), '2026-11-21', null, '2026-11-30 23:00:00'), 'not_employed');
$fresh = getStaff(saveStaff(['full_name' => 'No Join Date', 'role' => 'helper'], null));
check('without a joining date, days before the profile existed are not_employed', dayStatus($fresh, date('Y-m-d', strtotime('-3 days')), null, date('Y-m-d H:i:s')), 'not_employed');
refused('day edit needs a reason', fn() => setAttendanceDay($chef, '2026-11-09', 'leave', null, null, ' ', 'owner'));
refused('day edit needs a known status', fn() => setAttendanceDay($chef, '2026-11-09', 'holiday', null, null, 'x', 'owner'));
setAttendanceDay($chef, '2026-11-09', 'leave', null, null, 'Sick', 'owner');
$month = array_values(array_filter(attendanceMonth('2026-11', null, '2026-11-30 23:00:00'), fn($r) => (int)$r['staff']['id'] === $chef))[0] ?? null;
check('owner marks leave', $month['days']['2026-11-09']['status'] ?? '', 'leave');
setAttendanceDay($chef, '2026-11-08', 'present', '12:40', '21:00', 'Forgot to clock in', 'owner');
$day8 = array_values(array_filter(attendanceMonth('2026-11', null, '2026-11-30 23:00:00'), fn($r) => (int)$r['staff']['id'] === $chef))[0]['days']['2026-11-08'] ?? [];
check('owner fixes a missed clock-in', [$day8['status'] ?? '', $day8['in'] ?? '', $day8['late'] ?? 0], ['late', '12:40', 40]);
check('a month has every day', count((array_values(array_filter(attendanceMonth('2026-11', null, '2026-11-30 23:00:00'), fn($r) => (int)$r['staff']['id'] === $chef))[0]['days'] ?? [])), 30);
check('people who left before the month are not listed', in_array($riderStaff, array_map(fn($r) => (int)$r['staff']['id'], attendanceMonth('2026-12', null, '2026-12-31 23:00:00')), true), false);
$s3 = saveStaff(['full_name' => 'Ref Tester', 'role' => 'cleaner'], null);
setStaffPin($s3, '9999');
$t = date('Y-m-d H:i:s', time() - 600);
check('same client_ref twice is one punch', clockPunch($s3, '9999', $t, null, 'ck1') === clockPunch($s3, '9999', $t, null, 'ck1') && $rowsOn($s3, substr($t, 0, 10)) === 1, true);
$t2 = date('Y-m-d H:i:s', time() - 60);
check('a retried clock-out stays one clock-out', [clockPunch($s3, '9999', $t2, null, 'ck2', null, 'out')['action'] ?? '', clockPunch($s3, '9999', $t2, null, 'ck2', null, 'out')['action'] ?? ''], ['out', 'out']);
$ooo = saveStaff(['full_name' => 'Out Of Order', 'role' => 'helper'], null);
setStaffPin($ooo, '1212');
db()->exec("UPDATE staff SET created_at = '2026-01-01 00:00:00' WHERE id = $ooo");
clockPunch($ooo, '1212', '2026-11-11 12:00:00', null, 'oo1', $N);
refused('an offline punch older than one already saved is refused', fn() => clockPunch($ooo, '1212', '2026-11-11 09:00:00', null, 'oo2', $N));
check('the saved clock-in is kept', db()->query("SELECT in_at FROM attendance WHERE staff_id = $ooo")->fetchColumn(), '2026-11-11 12:00:00');
check('today label for the list', hrTodayLabel(getStaff($s3), date('Y-m-d H:i:s')) !== '', true);

// ── Task 6: advances and salary ──────────────────────────
$end = '2026-11-30 23:00:00';
// Marks every November day present (on time) except the ones given
$fillMonth = function (int $sid, array $except) {
    for ($d = 1; $d <= 30; $d++) {
        $day = sprintf('2026-11-%02d', $d);
        if (in_array($day, $except, true)) continue;
        db()->prepare("INSERT IGNORE INTO attendance (staff_id, work_date, in_at, out_at, in_source, status) VALUES (?,?,?,?,'till','present')")
            ->execute([$sid, $day, "$day 12:00:00", "$day 20:00:00"]);
    }
};
$sal = saveStaff(['full_name' => 'Salary Saima', 'role' => 'chef', 'monthly_salary' => 30000, 'joined_on' => '2026-01-01'], null);
$absentDays = ['2026-11-03', '2026-11-04', '2026-11-05']; $leaveDays = ['2026-11-10', '2026-11-11'];
$fillMonth($sal, array_merge($absentDays, $leaveDays));
foreach ($leaveDays as $d) setAttendanceDay($sal, $d, 'leave', null, null, 'Family wedding', 'owner');
$l = salaryLine(getStaff($sal), '2026-11', $end);
check('salary counts the month', [$l['base'], $l['present'], $l['absent'], $l['leave'], $l['allowance']], [30000.0, 25, 3, 2, 4]);
check('allowance covers absences first', [$l['covered'], $l['unpaid'], $l['suggested']], [4, 1, 1000.0]);
check('the suggestion is used until the owner changes it', [$l['deduction'], $l['net']], [1000.0, 29000.0]);
$offS = saveStaff(['full_name' => 'Off Days Omar', 'role' => 'chef', 'monthly_salary' => 30000, 'joined_on' => '2026-01-01'], null);
$fillMonth($offS, array_merge($absentDays, $leaveDays, ['2026-11-20', '2026-11-21']));
foreach ($leaveDays as $d) setAttendanceDay($offS, $d, 'leave', null, null, 'x', 'owner');
foreach (['2026-11-20', '2026-11-21'] as $d) setAttendanceDay($offS, $d, 'off', null, null, 'Shop closed', 'owner');
check('off days never use the allowance', salaryLine(getStaff($offS), '2026-11', $end)['unpaid'], 1);
$lateS = saveStaff(['full_name' => 'Late Lubna', 'role' => 'chef', 'monthly_salary' => 30000, 'joined_on' => '2026-01-01'], null);
$fillMonth($lateS, ['2026-11-02']);
setAttendanceDay($lateS, '2026-11-02', 'present', '12:45', '20:00', 'Bus late', 'owner');
check('late minutes are counted, not deducted', [salaryLine(getStaff($lateS), '2026-11', $end)['late_minutes'], salaryLine(getStaff($lateS), '2026-11', $end)['unpaid']], [45, 0]);
$j16 = saveStaff(['full_name' => 'Joined Javed', 'role' => 'chef', 'monthly_salary' => 30000, 'joined_on' => '2026-11-16'], null);
$fillMonth($j16, []);
check('joined on the 16th gets 15 days pay', [salaryLine(getStaff($j16), '2026-11', $end)['base'], salaryLine(getStaff($j16), '2026-11', $end)['employed_days']], [15000.0, 15]);
check('a month still running counts only days so far', salaryLine(getStaff($sal), '2026-11', '2026-11-12 23:00:00')['unpaid'], 1);
refused('an advance must be more than 0', fn() => addAdvance($sal, 0, '2026-11-05', 'x', 1, 'owner'));
addAdvance($sal, 6000, '2026-11-05', 'Family', 2, 'owner');
addAdvance($sal, 1000, '2026-11-20', 'Medicine', 1, 'owner');
check('advance split over two months', [advanceDueFor($sal, '2026-11'), advanceDueFor($sal, '2026-12'), advanceDueFor($sal, '2027-01')], [4000.0, 3000.0, 0.0]);
saveSalaryMonth($sal, '2026-11', 500, 0);
check('owner deduction and bonus used', salaryLine(getStaff($sal), '2026-11', $end)['net'], 30000.0 - 0 - 4000 + 500);
saveSalaryMonth($sal, '2026-11', 500, null);
check('clearing the deduction goes back to the suggestion', salaryLine(getStaff($sal), '2026-11', $end)['deduction'], 1000.0);
saveSalaryMonth($sal, '2026-11', 500, 0);
refused('paying needs a method', fn() => markSalaryPaid($sal, '2026-11', 'cheque', 'owner', $end));
markSalaryPaid($sal, '2026-11', 'cash', 'owner', $end);
check('marked paid', [salaryLine(getStaff($sal), '2026-11', $end)['status'], salaryMonthPaid($sal, '2026-11')], ['paid', true]);
refused('attendance edit in a paid month is refused', fn() => setAttendanceDay($sal, '2026-11-20', 'absent', null, null, 'x', 'owner'));
refused('bonus change in a paid month is refused', fn() => saveSalaryMonth($sal, '2026-11', 900, 0));
refused('an advance dated in a paid month is refused', fn() => addAdvance($sal, 500, '2026-11-25', 'x', 1, 'owner'));
db()->exec("UPDATE staff SET monthly_salary = 40000 WHERE id = $sal");
check('paid month keeps its numbers', salaryLine(getStaff($sal), '2026-11', $end)['net'], 26500.0);
refused('reopen needs a reason', fn() => reopenSalary($sal, '2026-11', ' ', 'owner'));
reopenSalary($sal, '2026-11', 'Wrong bonus', 'owner');
check('reopen is logged and unlocks the month', [(int)db()->query("SELECT COUNT(*) FROM hr_log WHERE what LIKE 'Reopened%'")->fetchColumn(), salaryMonthPaid($sal, '2026-11')], [1, false]);
$cs = saveStaff(['full_name' => 'Car Kamran', 'role' => 'salesman', 'phone' => '03217778888', 'monthly_salary' => 20000, 'joined_on' => '2026-01-01'], null);
linkLogin($cs, ['kind' => 'floor', 'phone_login' => 0, 'pin' => '']);
$csLogin = (int)getStaff($cs)['salesman_id'];
db()->exec("UPDATE salesmen SET commission_type = 'percent', commission_value = 10 WHERE id = $csLogin");
fixtureOrder(['order_source' => 'car', 'salesman_id' => $csLogin, 'subtotal' => 2000, 'total' => 2000, 'placed_at' => '2026-11-15 14:00:00']);
$fillMonth($cs, []);
$w = salaryLine(getStaff($cs), '2026-11', $end);
check('commission shown but not in net', [$w['commission'], $w['net']], [200.0, $w['base'] - $w['deduction'] - $w['advances'] + $w['bonus']]);
check('salary sheet lists everyone employed in the month', in_array('Salary Saima', array_column(array_column(salarySheet('2026-11', null, $end), 'staff'), 'full_name'), true), true);

// ── Task 8: salesmen take car orders on their phones ─────
db()->exec("INSERT INTO menu_items (name, price, category) VALUES ('Zinger', 500, 'burgers')");
$zinger = (int)db()->lastInsertId();
$smStaff = saveStaff(['full_name' => 'Road Rashid', 'role' => 'salesman', 'phone' => '0300 7778888'], null);
linkLogin($smStaff, ['kind' => 'floor', 'phone_login' => 1, 'pin' => '5555']);
$salesmanId = (int)getStaff($smStaff)['salesman_id'];
check('salesman can sign in with phone and PIN', (int)(waiterLogin('0300 7778888', '5555')['id'] ?? 0), $salesmanId);
check('salesman session is valid', waiterSessionValid($salesmanId), true);
$oid = placeSalesmanCarOrder(['cart' => [['id' => $zinger, 'qty' => 1]], 'car_number' => 'lea 1234', 'client_ref' => 'sm1'], $salesmanId, null, $now);
$o = db()->query('SELECT * FROM orders WHERE id = ' . db()->quote($oid))->fetch();
check('car order from the phone goes to the kitchen with the salesman', [$o['status'], (int)$o['salesman_id'], $o['order_source'], $o['payment_method']], ['preparing', $salesmanId, 'car', 'cod']);
check('car number saved in capitals', $o['customer_name'], 'Car LEA 1234');
check('a phone car order has no till cashier', $o['cashier_id'], null);
check('car order cash is with the salesman', cashDestination($o), 'salesman');
check('same client_ref twice is one car order', placeSalesmanCarOrder(['cart' => [['id' => $zinger, 'qty' => 1]], 'car_number' => 'LEA 1234', 'client_ref' => 'sm1'], $salesmanId, null, $now), $oid);
$wStaff = saveStaff(['full_name' => 'Table Tahir', 'role' => 'waiter', 'phone' => '0300 1110000'], null);
linkLogin($wStaff, ['kind' => 'floor', 'phone_login' => 1, 'pin' => '6666']);
refused('a waiter cannot place car orders', fn() => placeSalesmanCarOrder(['cart' => [['id' => $zinger, 'qty' => 1]], 'car_number' => 'X1'], (int)getStaff($wStaff)['salesman_id'], null, $now));
db()->exec("UPDATE salesmen SET phone_login = 0 WHERE id = $salesmanId");
refused('a salesman without phone login cannot place car orders', fn() => placeSalesmanCarOrder(['cart' => [['id' => $zinger, 'qty' => 1]], 'car_number' => 'X2'], $salesmanId, null, $now));
refused('a car order needs the car number', fn() => placeSalesmanCarOrder(['cart' => [['id' => $zinger, 'qty' => 1]], 'car_number' => ' '], (int)getStaff($wStaff)['salesman_id'], null, $now));

// ── Final review fixes ───────────────────────────────────
// #1 a profile made mid-month with no joining date (every existing employee on upgrade day) is paid the full month
$old = saveStaff(['full_name' => 'Long Serving Latif', 'role' => 'chef', 'monthly_salary' => 30000], null);
db()->exec("UPDATE staff SET created_at = '2026-11-12 10:00:00' WHERE id = $old");
$fillMonth($old, []);
$lo = salaryLine(getStaff($old), '2026-11', $end);
check('no joining date: the upgrade month is paid in full', [$lo['base'], $lo['absent']], [30000.0, 0]);
check('days before the profile existed are not absent', dayStatus(getStaff($old), '2026-11-05', null, $end), 'not_employed');
// #2 a second punch minutes after clocking in is the same clock-in, not a clock-out
$dp = saveStaff(['full_name' => 'Double Punch Danish', 'role' => 'helper'], null);
setStaffPin($dp, '3131');
db()->exec("UPDATE staff SET created_at = '2026-01-01 00:00:00' WHERE id = $dp");
clockPunch($dp, '3131', '2026-11-11 10:00:00', null, 'dp1', $N);
check('a punch 3 minutes after clocking in stays clocked in', clockPunch($dp, '3131', '2026-11-11 10:03:00', null, 'dp2', $N)['action'] ?? '', 'in');
check('a till that means "in" while already in does not clock out', clockPunch($dp, '3131', '2026-11-11 12:00:00', null, 'dp3', $N, 'in')['action'] ?? '', 'in');
check('still open after the duplicates', (int)db()->query("SELECT COUNT(*) FROM attendance WHERE staff_id = $dp AND out_at IS NULL")->fetchColumn(), 1);
check('an explicit clock-out works', clockPunch($dp, '3131', '2026-11-11 10:20:00', null, 'dp4', $N, 'out')['action'] ?? '', 'out');
$dq = saveStaff(['full_name' => 'Long Shift Laila', 'role' => 'helper'], null);
setStaffPin($dq, '3232');
db()->exec("UPDATE staff SET created_at = '2026-01-01 00:00:00' WHERE id = $dq");
clockPunch($dq, '3232', '2026-11-11 10:00:00', null, 'dq1', $N);
check('a punch after 30 minutes clocks out', clockPunch($dq, '3232', '2026-11-11 10:40:00', null, 'dq2', $N)['action'] ?? '', 'out');
refused('a clock-out when not clocked in is refused', fn() => clockPunch($dq, '3232', '2026-11-11 11:00:00', null, 'dq3', $N, 'out'));
// #3 a leaving date cannot be in the future (no cron to switch logins off later)
refused('a future leaving date is refused', fn() => staffLeft($dq, date('Y-m-d', strtotime('+5 days')), 'Notice'));
// #4 a wrong advance can be removed while none of its months are paid
$adv = addAdvance($dq, 50000, '2026-11-05', 'Typo', 1, 'owner');
deleteAdvance($adv, 'owner');
check('a wrong advance can be removed', advanceDueFor($dq, '2026-11'), 0.0);
$adv2 = addAdvance($dq, 2000, '2026-11-06', 'Real', 2, 'owner');
db()->prepare("INSERT INTO salary_months (staff_id, ym, status) VALUES (?, '2026-11', 'paid')")->execute([$dq]);
refused('an advance already partly taken from a paid month cannot be removed', fn() => deleteAdvance($adv2, 'owner'));
check('advances recovered in a month are listed for the sheet', count(monthAdvances('2026-11')) >= 1, true);

// ── Deleting an employee (only someone with no history; others are marked Left) ──
$dup = saveStaff(['full_name' => 'Duplicate Danyal', 'role' => 'salesman', 'phone' => '03211112233'], null);
linkLogin($dup, ['kind' => 'floor', 'phone_login' => 1, 'pin' => '1919']);
$dupLogin = (int)getStaff($dup)['salesman_id'];
check('someone with no history can be deleted', staffHistory($dup), []);
deleteStaff($dup, 'owner');
check('deleting removes the profile and their login', [getStaff($dup), (int)db()->query("SELECT COUNT(*) FROM salesmen WHERE id = $dupLogin")->fetchColumn()], [null, 0]);
check('delete is logged', (int)db()->query("SELECT COUNT(*) FROM hr_log WHERE what LIKE 'Deleted: Duplicate Danyal%'")->fetchColumn(), 1);
refused('someone with car orders cannot be deleted', fn() => deleteStaff($smStaff, 'owner'));
check('history says why', in_array('orders', staffHistory($smStaff), true), true);
refused('someone with attendance cannot be deleted', fn() => deleteStaff($chef, 'owner'));
refused('someone with salary or advances cannot be deleted', fn() => deleteStaff($sal, 'owner'));
refused('a missing person cannot be deleted', fn() => deleteStaff(999999, 'owner'));
// Floor staff: the same phone cannot be added twice (a refreshed form made duplicates on the live site)
check('a working floor-staff phone is taken', [floorPhoneTaken('0300 777 8888', 0), floorPhoneTaken('03007778888', $salesmanId), floorPhoneTaken('03009998877', 0)], [true, false, false]);

array_map('unlink', glob("$scratch/*") ?: []);
@rmdir($scratch);
array_map('unlink', array_filter(glob(HR_UPLOAD_DIR . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
@rmdir(HR_UPLOAD_DIR);

finish();
