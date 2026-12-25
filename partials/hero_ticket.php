<?php
// partials/hero_ticket.php — "Order ticket": dark and bold; the hero dish hangs on the kitchen rail like an order ticket.
$tk = $heroPicks[0] ?? null;
?>
<section class="hs hs-ticket">
  <div class="hs-tx">
    <span class="hs-kick" id="heroEta"><?= shopIcon('clock', 16) ?><span></span></span>
    <h2><?= htmlspecialchars($hero['title']) ?><br><em><?= htmlspecialchars($hero['subtitle']) ?></em></h2>
    <?php require __DIR__ . '/hero_controls.php'; ?>
  </div>
  <div class="hs-pic">
    <div class="hs-tkt">
      <div class="hs-tkthead"><span><?= htmlspecialchars($store['store_name']) ?></span><span><?= $shopNow['open'] ? 'Kitchen open' : 'Order ahead' ?></span></div>
      <?php if ($hero['image']): ?><img src="<?= htmlspecialchars($hero['image']) ?>" alt=""><?php endif; ?>
      <?php if ($tk): ?><div class="hs-tktfoot"><b><?= htmlspecialchars($tk['name']) ?></b><span><?= shopMoney(shopItemPrice($tk)) ?></span></div><?php endif; ?>
    </div>
    <?php if ($heroSticker): ?><span class="hs-stamp"><span><b><?= htmlspecialchars($heroSticker[0]) ?></b><?= htmlspecialchars($heroSticker[1]) ?></span></span><?php endif; ?>
  </div>
</section>
