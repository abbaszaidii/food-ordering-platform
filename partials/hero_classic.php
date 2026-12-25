<?php
// partials/hero_classic.php — The original homepage hero (text and choices on the left, photo on the right).
?>
<section class="c-hero">
  <div class="c-herotx">
    <span class="c-kick" id="heroEta"><?= shopIcon('clock', 16) ?><span></span></span>
    <h2><?= htmlspecialchars($hero['title']) ?><br><em><?= htmlspecialchars($hero['subtitle']) ?></em></h2>
    <?php require __DIR__ . '/hero_controls.php'; ?>
  </div>
  <div class="c-heroimg">
    <?php if ($hero['image']): ?><img src="<?= htmlspecialchars($hero['image']) ?>" alt=""><?php endif; ?>
    <?php if ($heroSticker): ?><span class="c-sticker"><b><?= htmlspecialchars($heroSticker[0]) ?></b><?= htmlspecialchars($heroSticker[1]) ?></span><?php endif; ?>
  </div>
</section>
