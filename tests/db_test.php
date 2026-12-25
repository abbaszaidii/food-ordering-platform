<?php
// tests/db_test.php — The database connection: reused between requests, retried when the host refuses a burst,
// and always handed over clean (no open transaction, no held lock). Run: php -d extension=pdo_mysql tests/db_test.php
require __DIR__ . '/bootstrap.php';

check('connections are reused between requests', db()->getAttribute(PDO::ATTR_PERSISTENT), true);

// Hostinger refuses new connections over 20 a second with error 2002 "Operation not permitted": wait and try again
$calls = 0;
$pdo = dbConnectRetry(function () use (&$calls) {
    $calls++;
    if ($calls < 3) throw new PDOException('SQLSTATE[HY000] [2002] Operation not permitted');
    return db();
}, 4, 1);
check('a refused connection is retried until it works', [$calls, $pdo instanceof PDO], [3, true]);

$calls = 0;
$threw = false;
try { dbConnectRetry(function () use (&$calls) { $calls++; throw new PDOException('SQLSTATE[HY000] [2002] Operation not permitted'); }, 4, 1); }
catch (PDOException $e) { $threw = true; }
check('it gives up after the last try', [$calls, $threw], [4, true]);

$calls = 0;
try { dbConnectRetry(function () use (&$calls) { $calls++; throw new PDOException('SQLSTATE[HY000] [1045] Access denied for user'); }, 4, 1); }
catch (PDOException $e) {}
check('a wrong password is not retried', $calls, 1);

$calls = 0;
dbConnectRetry(function () use (&$calls) { $calls++; if ($calls < 2) throw new PDOException('SQLSTATE[HY000] [1040] Too many connections'); return db(); }, 4, 1);
check('"too many connections" is retried too', $calls, 2);

// A request that stopped half way must not hand its transaction or lock to the next request on the same connection
db()->beginTransaction();
db()->query("SELECT GET_LOCK('ff_db_test', 0)");
dbCleanUp(db());
$other = testServer(DB_NAME);
check('clean-up ends the transaction and frees locks', [db()->inTransaction(), $other->query("SELECT IS_USED_LOCK('ff_db_test')")->fetchColumn()], [false, null]);

finish();
