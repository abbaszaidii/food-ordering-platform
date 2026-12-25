<?php
// partials/hero_photo.php — "Big photo": the food fills the screen, one white bar holds the choices, best sellers below.
?>
<section class="hs hs-photo">
  <div class="hs-bg"<?= $hero['image'] ? ' style="background-image:url(\'' . htmlspecialchars($hero['image']) . '\')"' : '' ?> role="img" aria-label="<?= htmlspecialchars($heroPicks[0]['name'] ?? $store['store_name']) ?>"></div>
  <div class="hs-in">
    <div class="hs-chips"><span class="hs-chip" id="heroEta"><?= shopIcon('clock', 15) ?><span></span></span><?php if ($heroSticker): ?><span class="hs-chip y"><?= htmlspecialchars(trim($heroSticker[0] . ' ' . $heroSticker[1])) ?></span><?php endif; ?></div>
    <h2><?= htmlspecialchars($hero['title']) ?></h2>
    <p class="hs-sub"><?= htmlspecialchars($hero['subtitle']) ?></p>
  </div>
  <div class="hs-bar"><?php require __DIR__ . '/hero_controls.php'; ?></div>
</section>
<?php if ($heroPicks): ?>
<div class="hs-picks">
  <?php foreach ($heroPicks as $i => $p): ?>
    <div class="hs-pick"><img src="<?= htmlspecialchars($p['image']) ?>" alt="" loading="lazy"><div><small><?= $i === 0 ? 'Best seller' : ($p['badge'] === 'hot' ? 'Hot' : ($p['badge'] === 'new' ? 'New' : 'Popular')) ?></small><b><?= htmlspecialchars($p['name']) ?></b><em><?= shopMoney(shopItemPrice($p)) ?></em></div><button type="button" data-add="<?= (int)$p['id'] ?>" aria-label="Add <?= htmlspecialchars($p['name']) ?>"><?= shopIcon('plus', 20) ?></button></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
