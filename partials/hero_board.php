<?php
// partials/hero_board.php — "Menu board": light and friendly, a changing headline word and three dishes fanned like menu cards.
?>
<section class="hs hs-board">
  <div class="hs-tx">
    <div class="hs-pills"><span class="hs-pill <?= $shopNow['open'] ? 'on' : '' ?>"><i></i><?= $shopNow['open'] ? 'Open now' : 'Closed now' ?></span><span class="hs-pill" id="heroEta"><?= shopIcon('clock', 15) ?><span></span></span></div>
    <h2><?= htmlspecialchars($hero['title']) ?></h2>
    <p class="hs-sub"><?= htmlspecialchars($hero['subtitle']) ?></p>
    <?php require __DIR__ . '/hero_controls.php'; ?>
  </div>
  <div class="hs-cards" aria-hidden="<?= $heroPicks ? 'false' : 'true' ?>">
    <?php if ($heroSticker): ?><span class="hs-badge"><?= htmlspecialchars(strtoupper(trim($heroSticker[0] . ' ' . $heroSticker[1]))) ?></span><?php endif; ?>
    <?php foreach (array_slice($heroPicks, 0, 3) as $i => $p): ?>
      <button type="button" class="hs-card" data-add="<?= (int)$p['id'] ?>" aria-label="Add <?= htmlspecialchars($p['name']) ?>"><img src="<?= htmlspecialchars($p['image']) ?>" alt=""><b><?= htmlspecialchars($p['name']) ?></b><span><?= shopMoney(shopItemPrice($p)) ?><i><?= $i === 1 ? 'Best seller' : 'Add +' ?></i></span></button>
    <?php endforeach; ?>
  </div>
</section>
