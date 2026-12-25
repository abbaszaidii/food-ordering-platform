<?php
// ── Timezone ──────────────────────────────────────────────
// Pakistan Standard Time (UTC+5)
date_default_timezone_set('Asia/Karachi');
// =========================================================
// config/db.php  —  FoodFlow Database Connection
// =========================================================
// Each site keeps its own login details in config/credentials.php
// (DB_HOST, DB_NAME, DB_USER, DB_PASS). That file is never part of
// a code update, so this file is the same on every site.
// =========================================================

// Tests define their own scratch database first
if (!defined('DB_NAME')) require_once __DIR__ . '/credentials.php';
if (!defined('DB_PORT')) define('DB_PORT', 3306);
define('DB_CHAR', 'utf8mb4');

// ── Create a PDO connection (used by all PHP files) ──────
// The host allows only 20 NEW database connections a second for the whole account (every site on it), so a busy
// moment used to fail pages with "Operation not permitted". Two things keep FoodFlow under that:
//   1. Connections are persistent: each PHP worker keeps its connection and reuses it for the next request.
//   2. A refused connection is retried a few times after a short, slightly random wait, instead of failing the page.
// A reused connection may still carry a transaction or lock from a request that stopped half way, so every request
// starts and ends with dbCleanUp().

// $make opens the connection. Only "refused for now" errors are retried (2002 refused, 1040/1203 too many connections).
function dbConnectRetry(callable $make, int $tries = 4, int $waitMs = 150): PDO {
    for ($i = 1; ; $i++) {
        try {
            return $make();
        } catch (PDOException $e) {
            $busy = (bool)preg_match('/\[(2002|1040|1203)\]|Too many connections|Operation not permitted/i', $e->getMessage());
            if (!$busy || $i >= $tries) throw $e;
            usleep(($waitMs * $i + random_int(0, $waitMs)) * 1000);   // waits grow, and differ so retries don't arrive together
        }
    }
}

// Ends anything a request left open on its connection: an unfinished transaction and named locks (GET_LOCK)
function dbCleanUp(PDO $pdo): void {
    try {
        if ($pdo->inTransaction()) $pdo->rollBack();
        else $pdo->exec('ROLLBACK');   // a transaction PDO does not know about (left by an earlier request)
        $pdo->query('DO RELEASE_ALL_LOCKS()');
    } catch (Throwable $e) {}
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST
             . ';port=' . DB_PORT
             . ';dbname=' . DB_NAME
             . ';charset=' . DB_CHAR;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => true,
        ];
        try {
            $pdo = dbConnectRetry(function () use ($dsn, $options) {
                $p = new PDO($dsn, DB_USER, DB_PASS, $options);
                dbCleanUp($p);
                // Set MySQL session timezone to match PHP (Pakistan Standard Time UTC+5)
                $p->exec("SET time_zone = '+05:00'");
                return $p;
            });
            register_shutdown_function(fn() => dbCleanUp($pdo));   // runs after a fatal error or die() too
        } catch (PDOException $e) {
            error_log('FoodFlow DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            die(json_encode(['error' => 'The site is temporarily unavailable. Please try again shortly.']));
        }
    }
    return $pdo;
}

// ── Session helper ────────────────────────────────────────
function isHttpsRequest(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ── Reject form posts sent from other websites ────────────
function blockCrossSitePost(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $source = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($source === '') return;
    $sourceHost = strtolower((string)parse_url($source, PHP_URL_HOST));
    $port       = parse_url($source, PHP_URL_PORT);
    if ($port) $sourceHost .= ':' . $port;
    if ($sourceHost !== strtolower($_SERVER['HTTP_HOST'] ?? '')) {
        http_response_code(403);
        die('Request blocked.');
    }
}
blockCrossSitePost();

// ── Helper: JSON response ─────────────────────────────────
function json_response(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ── Login protection: 5 wrong tries locks that login for 15 minutes ──
const LOGIN_MAX_TRIES    = 5;
const LOGIN_LOCK_MINUTES = 15;

function loginKey(string $portal, string $identifier): string {
    return hash('sha256', $portal . '|' . strtolower(trim($identifier)) . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
}

function loginLocked(string $portal, string $identifier): bool {
    try {
        $s = db()->prepare('SELECT 1 FROM login_attempts WHERE id_hash = ? AND locked_until > NOW()');
        $s->execute([loginKey($portal, $identifier)]);
        return (bool)$s->fetchColumn();
    } catch (Exception $e) { return false; }
}

function loginFailed(string $portal, string $identifier): void {
    try {
        db()->prepare('INSERT INTO login_attempts (id_hash, attempts, updated_at) VALUES (?, 1, NOW())
            ON DUPLICATE KEY UPDATE
              attempts     = IF(updated_at < NOW() - INTERVAL ' . LOGIN_LOCK_MINUTES . ' MINUTE, 1, attempts + 1),
              locked_until = IF(attempts >= ' . LOGIN_MAX_TRIES . ', NOW() + INTERVAL ' . LOGIN_LOCK_MINUTES . ' MINUTE, locked_until),
              updated_at   = NOW()')
           ->execute([loginKey($portal, $identifier)]);
    } catch (Exception $e) {}
}

function loginSucceeded(string $portal, string $identifier): void {
    try {
        db()->prepare('DELETE FROM login_attempts WHERE id_hash = ?')->execute([loginKey($portal, $identifier)]);
    } catch (Exception $e) {}
    session_regenerate_id(true);
}
