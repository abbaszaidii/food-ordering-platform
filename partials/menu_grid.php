<?php
// partials/menu_grid.php — Renders menu items.
// In "all" view: stacked per-category sections, each with a category banner + grid.
// Category tab click scrolls to that section (handled in menu_scripts.php).

function render_item_card($item, $variants, $imgBase) {
    global $activeDeals;
    $itemDeals = [];
    if (!empty($activeDeals)) {
        foreach ($activeDeals as $d) {
            $tids = !empty($d['target_ids']) ? (json_decode($d['target_ids'], true) ?? []) : [];
            if (empty($tids) || in_array($item['id'], $tids) || in_array($item['category'], $tids)) {
                $itemDeals[] = $d;
            }
        }
    }
    ob_start();
    ?>
    <div class="fc" data-name="<?= strtolower(htmlspecialchars($item['name'])) ?>">
      <div class="fi-img">
        <?php if (!empty($item['image'])): ?>
          <img src="<?= htmlspecialchars($imgBase ?? '') . htmlspecialchars($item['image']) ?>" loading="lazy" alt="<?= htmlspecialchars($item['name']) ?>" style="width:100%;height:100%;object-fit:cover">
        <?php else: ?>
          <?= $item['emoji'] ?>
        <?php endif; ?>
        <?php if ($item['badge']): ?>
          <div class="fbadge <?= $item['badge']==='hot'?'bh':'bn' ?>"><?= $item['badge']==='hot'?'🔥 Hot':'✨ New' ?></div>
        <?php endif; ?>
        <?php if (!empty($itemDeals)): ?>
          <div class="item-deal-tag"><?= htmlspecialchars($itemDeals[0]['badge']) ?></div>
        <?php endif; ?>
      </div>
      <div class="fb">
        <div class="fn"><?= htmlspecialchars($item['name']) ?></div>
        <div class="fd"><?= htmlspecialchars($item['description']) ?></div>
        <?php if (loyaltyEnabled()): ?>
        <div class="ftag">+<?= floor($item['price']/50) ?> pts if registered</div>
        <?php endif; ?>
        <div class="ff">
        <?php if (!empty($item['sale_price'])): ?>
          <div class="fp">
            <span style="text-decoration:line-through;color:var(--text3);font-size:12px;font-weight:400">Rs <?= number_format($item['price']) ?></span>
            <span style="color:var(--primary);font-weight:700"> Rs <?= number_format($item['sale_price']) ?></span>
          </div>
        <?php else: ?>
          <div class="fp">Rs <?= number_format($item['price']) ?></div>
        <?php endif; ?>
          <button class="add-btn-text" onclick='openVariantModal(<?= json_encode([
            "id"=>$item["id"],"name"=>$item["name"],"emoji"=>$item["emoji"],
            "desc"=>$item["description"],
            "price"=>!empty($item["sale_price"]) ? $item["sale_price"] : $item["price"],
            "regular_price"=>$item["price"],
            "category"=>$item["category"],
            "groups"=>$variants[$item["id"]]??[]
          ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Add to Cart</button>
        </div>
      </div>
    </div>
    <?php
    return ob_get_clean();
}

// ── Category banner colour palette (cycles through categories) ────────────
$catBannerColors = [
    'deals'      => ['#1A0A00','#3D1A08','🔥'],
    'sandwiches' => ['#1A0E08','#3D1A08','🥪'],
    'burgers'    => ['#0D1A0A','#1E3D12','🍔'],
    'pizza'      => ['#1A0A0A','#3D1010','🍕'],
    'wraps'      => ['#0A1420','#103050','🌯'],
    'platters'   => ['#1A1000','#3D2800','🍱'],
    'sides'      => ['#0A1A0A','#183318','🍟'],
    'drinks'     => ['#080E1A','#10203D','🥤'],
    'desserts'   => ['#1A0A16','#3D1030','🍰'],
];
$defaultColors = ['#121212','#2A2A2A','🍽'];

?>

<?php if ($cat === 'all' && !empty($itemsByCategory)): ?>

  <?php foreach ($itemsByCategory as $slug => $catItems):
    $label  = $slug === '__other__' ? 'Other' : ($catLabels[$slug] ?? ucfirst($slug));
    $emoji  = $slug === '__other__' ? '🍽' : ($catEmoji[$slug] ?? '🍽');
    $colors = $catBannerColors[$slug] ?? $defaultColors;

    // Try category-specific banner from DB (banner_image, banner_title, etc.)
    // These columns are optional — use them if they exist on the category row
    $catRow = null;
    foreach (($catRows ?? []) as $cr) {
        if ($cr['slug'] === $slug) { $catRow = $cr; break; }
    }
    $bannerImg      = $catRow['banner_image']    ?? '';
    $bannerEyebrow  = $catRow['banner_eyebrow']  ?? 'Our Signature';
    $bannerTitle    = $catRow['banner_title']     ?? $label;
    $bannerSubtitle = $catRow['banner_subtitle']  ?? '';
  ?>
    <div class="msec cat-section" id="cat-<?= htmlspecialchars($slug) ?>">

      <!-- Category banner -->
      <div class="cat-banner" style="background:linear-gradient(120deg,<?= $colors[0] ?>,<?= $colors[1] ?>)<?= $bannerImg ? ';padding:0' : '' ?>">
        <?php if ($bannerImg): ?>
          <img src="<?= htmlspecialchars($imgBase ?? '') . htmlspecialchars($bannerImg) ?>"
               alt="<?= htmlspecialchars($label) ?>"
               style="width:100%;height:100%;object-fit:cover;position:absolute;inset:0;border-radius:inherit">
        <?php endif; ?>
        <div class="cat-banner-overlay"></div>
        <div class="cat-banner-deco"><?= $colors[2] ?></div>
        <div class="cat-banner-content">
          <div class="cbc-eye"><?= htmlspecialchars($bannerEyebrow) ?></div>
          <div class="cbc-title"><?= htmlspecialchars($bannerTitle) ?></div>
          <?php if ($bannerSubtitle): ?>
            <div class="cbc-sub"><?= htmlspecialchars($bannerSubtitle) ?></div>
          <?php endif; ?>
        </div>
        <?php if ($slug === 'deals'): ?>
          <!-- Deal descriptions under banner -->
          <?php foreach ($activeDeals as $deal): ?>
            <div style="position:relative;z-index:3;margin:0 20px 12px;background:rgba(255,255,255,.12);border-radius:8px;padding:8px 12px;backdrop-filter:blur(4px)">
              <div style="font-size:13px;font-weight:700;color:#FFD000"><?= htmlspecialchars($deal['badge']) ?> <?= htmlspecialchars($deal['name']) ?></div>
              <?php if ($deal['description']): ?><div style="font-size:11.5px;color:rgba(255,255,255,.8);margin-top:2px"><?= htmlspecialchars($deal['description']) ?></div><?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div><!-- /cat-banner -->

      <div class="mgrid">
        <?php foreach ($catItems as $item): ?>
          <?= render_item_card($item, $variants, $imgBase ?? '') ?>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>

<?php else: ?>

  <!-- Single-category filter view (when ?cat=X is set) -->
  <div class="msec">
    <?php if ($cat === 'deals'): ?>
      <div class="mhdr" style="flex-direction:column;align-items:flex-start;gap:8px">
        <div style="display:flex;align-items:center;justify-content:space-between;width:100%">
          <div class="mtitle">🔥 Deals & Offers</div>
          <span style="font-size:12px;color:var(--text3)"><?= count($items) ?> items</span>
        </div>
        <?php foreach ($activeDeals as $deal): ?>
          <div style="background:linear-gradient(135deg,#fff8f0,#fff3e6);border:1.5px solid #FFD0A0;border-radius:10px;padding:10px 14px;width:100%">
            <div style="font-size:13.5px;font-weight:700;color:var(--primary)"><?= htmlspecialchars($deal['badge']) ?> <?= htmlspecialchars($deal['name']) ?></div>
            <?php if ($deal['description']): ?><div style="font-size:12px;color:var(--text2);margin-top:3px"><?= htmlspecialchars($deal['description']) ?></div><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="mhdr">
        <div class="mtitle"><?= $cat==='all'?"Today's Menu":($catLabels[$cat] ?? ucfirst($cat)) ?></div>
        <span style="font-size:12px;color:var(--text3)"><?= count($items) ?> items</span>
      </div>
    <?php endif; ?>
    <div class="mgrid" id="mgrid">
      <?php foreach ($items as $item): ?>
        <?= render_item_card($item, $variants, $imgBase ?? '') ?>
      <?php endforeach; ?>
    </div>
  </div>

<?php endif; ?>
