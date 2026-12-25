<?php
// ── Discount bar (from settings) ─────────────────────────────
$discActive = !empty($store['discount_active']) && $store['discount_active'] === '1';
$discValue  = htmlspecialchars($store['discount_value']  ?? '20% OFF');
$discLabel  = htmlspecialchars($store['discount_label']  ?? 'Flat discount on your entire order — On Delivery Orders Only');
?>
<h1 style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)"><?= htmlspecialchars($store['store_name']) ?></h1>
<?php if ($discActive): ?>
<div class="disc-bar">
  <div class="disc-bar-inner">
    <div class="disc-pill">🏷️ <?= $discValue ?></div>
    <div class="disc-msg"><?= $discLabel ?></div>
  </div>
</div>
<?php endif; ?>

<!-- Banner Carousel (replaces hero) — hidden when shop is closed -->
<?php if ($shopStatus['open']): ?>
  <?php if (!empty($banners)): ?>
  <div class="banner-carousel">
    <div class="banner-track" id="bannerTrack">
      <?php foreach ($banners as $i => $b): ?>
        <div class="banner-slide"><img src="<?= htmlspecialchars($bannerBase ?? '') . htmlspecialchars($b) ?>" alt="Banner <?= $i+1 ?>"></div>
      <?php endforeach; ?>
    </div>
    <?php if (count($banners) > 1): ?>
    <div class="banner-dots">
      <?php foreach ($banners as $i => $b): ?>
        <div class="banner-dot <?= $i===0?'active':'' ?>" onclick="goToBanner(<?= $i ?>)"></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <!-- Fallback hero if no banners uploaded -->
  <div class="hero">
    <h2><?= htmlspecialchars($store['store_name']) ?> — Fresh Food, Fast Delivery 🔥</h2>
    <p><?= htmlspecialchars($store['store_description']) ?></p>
    <div class="hero-stats">
      <div><div class="hs-val">25 min</div><div class="hs-lbl">Avg Delivery</div></div>
      <div><div class="hs-val">4.8★</div><div class="hs-lbl">Rating</div></div>
      <div><div class="hs-val">Free</div><div class="hs-lbl">on Rs 1500+</div></div>
    </div>
  </div>
  <?php endif; ?>
<?php endif; ?>

<!-- Sticky Categories + Search -->
<div class="cats-wrap" id="catsWrap">
  <!-- Row 1: Search -->
  <div class="cats-search">
    <input id="searchInput" placeholder="Search menu..." oninput="filterSearch(this.value)"/>
    <button onclick="filterSearch(document.getElementById('searchInput').value)">🔍</button>
  </div>
  <!-- Row 2: Arrows + Categories (scroll-to-section tabs) -->
  <div class="cats-row2">
    <button class="cat-arrow cat-arrow-left" id="catArrowLeft" onclick="scrollCats(-1)">‹</button>
    <div class="cats" id="catsTrack">
      <?php foreach ($categories as $i => $c):
        if ($c === 'all') continue; // "All" tab not needed in scroll-nav mode
      ?>
        <button class="cc cat-tab <?= $i <= 1 ? 'active' : '' ?>"
                data-slug="<?= htmlspecialchars($c) ?>"
                onclick="scrollToSection('<?= htmlspecialchars($c) ?>', this)">
          <?= $catEmoji[$c] ?? '🍽' ?> <?= htmlspecialchars($catLabels[$c] ?? ucfirst($c)) ?>
        </button>
      <?php endforeach; ?>
    </div>
    <button class="cat-arrow cat-arrow-right" id="catArrowRight" onclick="scrollCats(1)">›</button>
  </div>
</div>
