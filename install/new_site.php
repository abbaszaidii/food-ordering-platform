<?php
// install/new_site.php — Fills an empty database for a new restaurant.
// Run with: php install/new_site.php "Restaurant name" owner@email.com <private-file>
// The owner's first password goes only into that file, never on screen.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../config/db.php';

[$script, $name, $email, $outFile] = array_pad($argv, 4, null);
if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$outFile) {
    exit("Usage: php install/new_site.php \"Restaurant name\" owner@email.com <private-file>\n");
}

$pdo = db();
if ($pdo->query("SHOW TABLES LIKE 'settings'")->fetch()) exit("This database already has a restaurant in it. Nothing was changed.\n");

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/schema.sql'))) as $sql) {
    if (trim($sql) !== '') $pdo->exec($sql);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

$setting = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)');
$dbVersion = 0;
foreach (glob(__DIR__ . '/migrations/*.sql') ?: [] as $file) $dbVersion = max($dbVersion, (int)basename($file));
foreach (['store_name' => $name, 'site_state' => 'live', 'db_version' => (string)$dbVersion] as $k => $v) $setting->execute([$k, $v]);

$password = bin2hex(random_bytes(9));
$pdo->prepare('INSERT INTO admins (name, email, password) VALUES (?, ?, ?)')
    ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);

file_put_contents($outFile, "Owner login: $email\nFirst password: $password\n");
chmod($outFile, 0600);
echo "Site ready. Login saved to the private file.\n";
