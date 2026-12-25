<?php
// partials/hero_controls.php — Delivery / Pickup / Dine in, the branch picker and the note under them.
// Every homepage style includes this once; js/shop.js runs it (data-how, #branchPick, #locateBtn, #howNote).
?>
<?php if (!$dine): /* at a table there is nothing to choose: the order goes to the table */ ?>
<?php $howTypes = websiteOrderTypes(); ?>
<div class="c-how" role="group" aria-label="How do you want your order">
  <?php if (in_array('delivery', $howTypes, true)): ?><button data-how="delivery"><?= shopIcon('bike', 18) ?>Delivery</button><?php endif; ?>
  <button data-how="pickup"><?= shopIcon('bag', 18) ?>Pickup</button>
  <?php if (in_array('dine_in', $howTypes, true)): ?><button data-how="dine_in"><?= shopIcon('store', 18) ?>Dine in</button><?php endif; ?>
</div>
<?php endif; ?>
<?php if (!$dine && count($branches) > 1): ?>
  <div class="c-branch">
    <label for="branchPick">Branch</label>
    <select id="branchPick" class="ff-select">
      <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" data-sub="<?= htmlspecialchars($b['address'] ?? '') ?>"><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
    </select>
    <button id="locateBtn" class="c-mini ghost" type="button"><?= shopIcon('pin', 16) ?>Nearest</button>
  </div>
<?php endif; ?>
<p class="c-hownote" id="howNote"></p>
<?php if (!$dine && websiteBookingsOpen()): ?><a class="c-booklink" href="<?= htmlspecialchars($base ?? '') ?>book.php"><?= shopIcon('clock', 17) ?>Book a table</a><?php endif; ?>
