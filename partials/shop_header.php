<?php
// partials/shop_header.php — Top bar of every customer page. Needs $store, $base.
$shopNow = shopStatus();
?>
<header class="c-head">
  <a class="c-logo" href="<?= $base ?>index.php" aria-label="<?= htmlspecialchars($store['store_name']) ?> home">
    <?php if (!empty($store['store_logo'])): ?>
      <img class="c-logoimg" src="<?= $base . htmlspecialchars($store['store_logo']) ?>" alt="">
    <?php else: ?>
      <span class="c-logotx"><?= htmlspecialchars($store['store_name']) ?></span>
    <?php endif; ?>
  </a>
  <div class="c-where" id="whereLabel"><?= shopIcon('pin', 16) ?><span><?= htmlspecialchars($store['shop_address'] ?: $store['store_name']) ?></span></div>
  <span class="c-open <?= $shopNow['open'] ? '' : 'shut' ?>" style="margin-left:auto"><i></i><?= $shopNow['open'] ? 'Open till ' . shopHoursLabel() : 'Closed now' ?></span>
  <?php // Desktop: the phone's bottom menu is hidden, so the account links live in the top bar ?>
  <nav class="c-headnav" aria-label="Your account">
    <a href="<?= $base ?>customer/orders.php">My orders</a>
    <?php if (function_exists('loyaltyEnabled') && loyaltyEnabled()): ?><a href="<?= $base ?>customer/loyalty.php">Points</a><?php endif; ?>
    <?php if (!empty($_SESSION['customer_id'])): ?>
      <a class="c-headacct" href="<?= $base ?>customer/account.php"><?= shopIcon('user', 16) ?><?= htmlspecialchars($_SESSION['customer_name'] ?? 'Account') ?></a>
      <a href="<?= $base ?>customer/logout.php">Sign out</a>
    <?php else: ?>
      <a class="c-headacct" href="<?= $base ?>customer/auth.php"><?= shopIcon('user', 16) ?>Sign in</a>
    <?php endif; ?>
  </nav>
  <button class="c-cartbtn" id="headCart" hidden aria-label="Open your order"><?= shopIcon('bag') ?><b id="headCount">0</b></button>
</header>
