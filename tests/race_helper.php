<?php
// tests/race_helper.php — A second connection for race tests (started by reservations_test.php, never on its own).
// It locks a table row, writes something, waits, then commits, so the test can run a booking action in between.
//   php race_helper.php booking <table_id> <starts_at> <ends_at> <hold_seconds>   adds a confirmed booking on the table
//   php race_helper.php visit   <table_id> <now> <hold_seconds>                     seats a walk-in (open visit) on the table
if (PHP_SAPI !== 'cli') exit;
$pdo = new PDO('mysql:host=' . (getenv('FF_TEST_HOST') ?: '127.0.0.1') . ';port=' . (getenv('FF_TEST_PORT') ?: 3306) . ';dbname=' . (getenv('FF_TEST_DB') ?: 'foodflow_test') . ';charset=utf8mb4',
    getenv('FF_TEST_USER') ?: 'root', (string)getenv('FF_TEST_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
[$_, $mode, $table] = $argv;
$pdo->beginTransaction();
$pdo->prepare('SELECT id FROM dine_tables WHERE id = ? FOR UPDATE')->execute([(int)$table]);
if ($mode === 'booking') {
    $pdo->prepare("INSERT INTO reservations (table_id, name, phone, phone_key, party_size, starts_at, ends_at, status, source, created_at) VALUES (?, 'Race', '03009990000', '923009990000', 2, ?, ?, 'confirmed', 'phone', NOW())")
        ->execute([(int)$table, $argv[3], $argv[4]]);
    $hold = (float)$argv[5];
} else {
    $pdo->prepare("INSERT INTO table_visits (table_id, status, visit_token, opened_at) VALUES (?, 'open', ?, ?)")->execute([(int)$table, bin2hex(random_bytes(12)), $argv[3]]);
    $hold = (float)$argv[4];
}
echo "locked\n";
fflush(STDOUT);
usleep((int)($hold * 1e6));
$pdo->commit();
