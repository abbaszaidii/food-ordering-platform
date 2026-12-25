<?php
// partials/shop_tabs.php — Bottom menu on phones, footer on every customer page.
// Needs $base, $store and $activeTab ('menu', 'orders', 'points' or 'account').
$whatsapp = preg_replace('/[^0-9]/', '', $store['whatsapp_number'] ?? '');
$socials  = ['Facebook' => 'social_facebook', 'Instagram' => 'social_instagram', 'TikTok' => 'social_tiktok', 'YouTube' => 'social_youtube'];
$tabs = [
    'menu'    => [$base . 'index.php',          'menu',    'Menu'],
    'orders'  => [$base . 'customer/orders.php', 'receipt', 'Orders'],
];
if (loyaltyEnabled()) $tabs['points'] = [$base . 'customer/loyalty.php', 'star', 'Points'];
$tabs['account'] = [$base . 'customer/account.php', 'user', 'Account'];
?>
<footer class="c-foot">
  <div>
    <b><?= htmlspecialchars($store['store_name']) ?></b>
    <?php if (!empty($store['shop_address'])): ?><span><?= htmlspecialchars($store['shop_address']) ?></span><?php endif; ?>
  </div>
  <nav class="c-footlinks" aria-label="Contact and social links">
    <?php if ($whatsapp): ?><a href="https://wa.me/<?= $whatsapp ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?>
    <?php foreach ($socials as $label => $key): if (!empty($store[$key])): ?>
      <a href="<?= htmlspecialchars($store[$key]) ?>" target="_blank" rel="noopener"><?= $label ?></a>
    <?php endif; endforeach; ?>
  </nav>
  <small>© <?= date('Y') ?> <?= htmlspecialchars($store['store_name']) ?></small>
</footer>
<nav class="c-tabs" aria-label="Main">
  <?php foreach ($tabs as $key => [$href, $icon, $label]): ?>
    <a href="<?= $href ?>" class="<?= ($activeTab ?? '') === $key ? 'on' : '' ?>" <?= ($activeTab ?? '') === $key ? 'aria-current="page"' : '' ?>><?= shopIcon($icon, 22) ?><span><?= $label ?></span></a>
  <?php endforeach; ?>
</nav>
<script>if('serviceWorker' in navigator){navigator.serviceWorker.register('/sw.js').catch(()=>{});}</script>
