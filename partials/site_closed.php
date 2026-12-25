<?php
// partials/site_closed.php — What customers see before launch or while a site is paused.
// Needs $state and $base.
$store    = settings();
$soon     = $state === 'setup';
$heading  = $soon ? 'Coming soon' : 'Temporarily closed';
$whatsapp = preg_replace('/[^0-9]/', '', $store['whatsapp_number'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= htmlspecialchars($store['store_name']) ?> — <?= $heading ?></title>
<link rel="stylesheet" href="<?= $base ?>css/shop.css">
<?= shopThemeCSS() ?>
</head>
<body class="c-gate">
<main>
  <?php if (!empty($store['store_logo'])): ?><div class="plate"><img src="<?= $base . htmlspecialchars($store['store_logo']) ?>" alt=""></div><?php endif; ?>
  <p><?= htmlspecialchars($store['store_name']) ?></p>
  <h1><?= $heading ?></h1>
  <p><?= $soon ? 'We are getting our menu ready. Please check back soon.' : 'We are not taking online orders right now. Please check back soon.' ?></p>
  <?php if ($whatsapp): ?><a class="c-closedlink" href="https://wa.me/<?= $whatsapp ?>">Message us on WhatsApp</a><?php endif; ?>
</main>
<script src="<?= $base ?>js/logo-plate.js" defer></script>
</body>
</html>
