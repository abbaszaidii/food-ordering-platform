<?php
// tests/bootstrap.php — Builds a scratch database and gives tests check() and refused().
// Run tests with: php -d extension=pdo_mysql tests/cash_test.php
// The database server is set with FF_TEST_HOST, FF_TEST_PORT, FF_TEST_USER and FF_TEST_PASS. The scratch database
// (FF_TEST_DB, always starting foodflow_test) is dropped and rebuilt on every run.
if (PHP_SAPI !== 'cli') exit;

define('DB_HOST', getenv('FF_TEST_HOST') ?: '127.0.0.1');
define('DB_PORT', (int)(getenv('FF_TEST_PORT') ?: 3306));
define('DB_NAME', getenv('FF_TEST_DB') ?: 'foodflow_test');
define('DB_USER', getenv('FF_TEST_USER') ?: 'root');
define('DB_PASS', (string)getenv('FF_TEST_PASS'));
if (!preg_match('/^foodflow_test\w*$/', DB_NAME)) exit("FF_TEST_DB must start with foodflow_test\n");

function testServer(string $db = ''): PDO {
    return new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ($db ? ";dbname=$db" : '') . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

// The schema as it was just before a migration, so tests can prove the migration upgrades an older site
function schemaBefore(string $migration): string {
    return file_get_contents(__DIR__ . "/fixtures/schema_before_$migration.sql");
}

$root = testServer();
$root->exec('DROP DATABASE IF EXISTS ' . DB_NAME);
$root->exec('CREATE DATABASE ' . DB_NAME . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

require_once __DIR__ . '/../config/db.php';
db()->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../install/schema.sql'))) as $sql) {
    if (trim($sql) !== '') db()->exec($sql);
}
db()->exec('SET FOREIGN_KEY_CHECKS=1');

$pass = 0; $fail = 0;
function check(string $name, $got, $want = true): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; return; }
    $fail++;
    echo "FAIL $name: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
function refused(string $name, callable $fn): void {
    try { $fn(); check($name, 'no error', 'refused'); }
    catch (Throwable $e) {
        $ok = (class_exists('CashError') && $e instanceof CashError) || (class_exists('OrderError') && $e instanceof OrderError)
           || (class_exists('DineError') && $e instanceof DineError) || (class_exists('HrError') && $e instanceof HrError)
           || (class_exists('BookingError') && $e instanceof BookingError);
        check($name, $ok ? true : get_class($e) . ': ' . $e->getMessage(), true);
    }
}
function finish(): void {
    global $pass, $fail;
    echo "$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}

// Inserts an order with sensible defaults and returns its id
function fixtureOrder(array $over = []): string {
    static $n = 0;
    $n++;
    $row = $over + [
        'id' => 'T' . str_pad((string)$n, 5, '0', STR_PAD_LEFT), 'customer_name' => 'Test', 'subtotal' => 1000, 'discount' => 0,
        'total' => 1000, 'status' => 'preparing', 'order_source' => 'walk_in', 'order_type' => 'pickup',
        'payment_method' => 'cod', 'payment_status' => 'paid', 'branch_id' => null, 'placed_at' => date('Y-m-d H:i:s'),
    ];
    $cols = array_keys($row);
    db()->prepare('INSERT INTO orders (' . implode(',', $cols) . ') VALUES (' . rtrim(str_repeat('?,', count($cols)), ',') . ')')
        ->execute(array_values($row));
    return $row['id'];
}
