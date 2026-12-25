<?php
// partials/shop_head.php — Opens every customer page.
// Set $pageTitle and $base ('' at the site root, '../' inside customer/) before including.
$store = settings();
showSiteGate($base);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?= htmlspecialchars($pageTitle) ?></title>
<meta name="description" content="<?= htmlspecialchars($store['store_description']) ?>">
<?php if (!empty($store['store_logo'])): ?>
<link rel="icon" type="image/png" href="<?= $base . htmlspecialchars($store['store_logo']) ?>">
<link rel="apple-touch-icon" href="<?= $base . htmlspecialchars($store['store_logo']) ?>">
<?php endif; ?>
<link rel="manifest" href="/manifest.php">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?= htmlspecialchars($store['store_name']) ?>">
<meta name="theme-color" content="<?= htmlspecialchars($store['primary_color'] ?? '#1ba4ac') ?>">
<?= marketingScripts() ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=Karla:wght@400;500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= $base ?>css/shop.css?v=<?= filemtime(__DIR__ . '/../css/shop.css') ?>">
<?= shopThemeCSS() ?>
</head>
<body>
