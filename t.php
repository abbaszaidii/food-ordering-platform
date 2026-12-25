<?php
// t.php — Where a table's QR code lands (/t?k=…). Remembers the table on this phone and opens the menu.
require_once 'config/db.php';
require_once 'config/settings_helper.php';
require_once 'config/branches_helper.php';
require_once 'config/deals_helper.php';
require_once 'config/order_helper.php';
require_once 'config/dine_helper.php';

$root  = appRootFrom($_SERVER['SCRIPT_NAME'] ?? '/t.php', 0);   // '' at the web root, '/shop' in a folder
$table = tableByToken((string)($_GET['k'] ?? ''));
if ($table) {
    // Scanning the card joins the table's open bill (another phone at the same table, or a phone that lost its session)
    $_SESSION['dine'] = tableScan($_SESSION['dine'] ?? [], $table, time());
    header('Location: ' . $root . '/?table=1');
    exit;
}
$store = settings();
http_response_code(404);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Table card not valid · <?= htmlspecialchars($store['store_name'] ?? 'Menu') ?></title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,sans-serif;background:#f4f1e9;color:#1d1b16;padding:20px;box-sizing:border-box}
main{max-width:420px;text-align:center;background:#fff;border-radius:16px;padding:28px 22px;box-shadow:0 6px 20px rgba(0,0,0,.08)}
h1{margin:0 0 8px;font-size:24px}p{margin:0 0 18px;line-height:1.5;color:#5d584c}
a{display:inline-block;min-height:48px;line-height:48px;padding:0 20px;border-radius:12px;background:#1d1b16;color:#fff;font-weight:700;text-decoration:none}
</style>
</head>
<body>
<main>
  <h1>This table card is no longer valid</h1>
  <p>Please ask a waiter for help, or browse the menu below.</p>
  <a href="<?= htmlspecialchars($root) ?>/">See the menu</a>
</main>
</body>
</html>
