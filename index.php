<?php
require_once 'config/db.php';
require_once 'config/settings_helper.php';
require_once 'config/branches_helper.php';
require_once 'config/shop_helper.php';
require_once 'config/review_helper.php';

// Owners land on their orders, unless they are previewing a homepage style from Settings › Website look
if (!empty($_SESSION['admin_id']) && !isset($_GET['hero'])) { header('Location: admin/orders.php'); exit; }

require __DIR__ . '/partials/menu_data.php';

$base       = '';
$pageTitle  = settings()['store_name'] . ' — Order Online';
$activeTab  = 'menu';
$shopNow    = shopStatus();
$canOrder   = $shopNow['open'] || isPreOrderEnabled();
// Seated at a table (scanned its QR code): orders go to the table's bill, only while the shop is open
$dine = null;
if (!empty($_SESSION['dine']['table_id'])) {
    $ds = db()->prepare('SELECT t.name, a.name AS area FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id WHERE t.id = ? AND t.active = 1');
    $ds->execute([(int)$_SESSION['dine']['table_id']]);
    $dine = $ds->fetch() ?: null;
    if (!$dine) unset($_SESSION['dine']);
    else $canOrder = (bool)$shopNow['open'];
}
$webPaused  = !$dine && webOrdersPaused();
if ($webPaused) $canOrder = false;
$nextOpen   = $shopNow['open'] ? '' : getNextOpeningLabel();
$branches   = isMultiBranchEnabled() ? getActiveBranches() : [];
$allItems   = array_values(array_filter($allItems, fn($i) => $i['category'] !== '__none__'));
$slugs      = array_values(array_filter(array_keys($itemsByCategory), fn($s) => !in_array($s, ['deals'], true)));
$tray       = shopTrayConfig($allItems, array_values(array_filter($slugs, fn($s) => $s !== '__other__')));
$hero       = shopHero($allItems);

// Deal labels by item
$dealTags = [];
foreach ($allItems as $i) {
    $found = getDealsForItem((int)$i['id'], $i['category']);
    if ($found) $dealTags[$i['id']] = shopDealLabel($found[0]);
}

// Popular: anything marked hot or new first, then the rest of the main dishes
$popular = array_values(array_filter($allItems, fn($i) => in_array($i['category'], $tray['mainCats'], true)));
usort($popular, fn($a, $b) => (($b['badge'] === 'hot') <=> ($a['badge'] === 'hot')) ?: ((bool)$b['badge'] <=> (bool)$a['badge']));
$popular = array_slice($popular, 0, 6);

// What the page script needs about each item
$shopItems = [];
foreach ($allItems as $i) {
    $groups = [];
    foreach ($variants[$i['id']] ?? [] as $g) {
        $groups[] = [
            'id' => (int)$g['id'], 'name' => $g['name'], 'type' => $g['type'], 'required' => (int)$g['required'],
            'options' => array_map(fn($o) => ['id' => (int)$o['id'], 'name' => $o['name'], 'add' => (float)$o['price_add'], 'def' => (int)$o['is_default']], $g['options']),
        ];
    }
    $shopItems[$i['id']] = [
        'id' => (int)$i['id'], 'name' => $i['name'], 'desc' => $i['description'], 'price' => shopItemPrice($i),
        'img' => $i['image'] ?: '', 'emoji' => $i['emoji'], 'cat' => $i['category'], 'groups' => $groups,
    ];
}

function shopTile(array $i, array $dealTags, bool $canOrder): string {
    $name = htmlspecialchars($i['name']); $id = (int)$i['id'];
    $badge = '';
    if (isset($dealTags[$id]))      $badge = '<span class="c-badge deal">' . htmlspecialchars($dealTags[$id]) . '</span>';
    elseif ($i['badge'] === 'hot')  $badge = '<span class="c-badge">' . shopIcon('flame', 14) . 'Hot</span>';
    elseif ($i['badge'] === 'new')  $badge = '<span class="c-badge">New</span>';
    $photo = $i['image']
        ? '<img src="' . htmlspecialchars($i['image']) . '" alt="" loading="lazy">'
        : '<span class="c-noimg">' . htmlspecialchars($i['emoji']) . '</span>';
    $sale = (float)$i['sale_price'] > 0 && (float)$i['sale_price'] < (float)$i['price'];
    $price = ($sale ? '<s>' . shopMoney($i['price']) . '</s>' : '') . shopMoney(shopItemPrice($i));
    $ctl = $canOrder ? '<div class="c-ctl" data-ctl="' . $id . '"></div>' : '';
    return '<article class="c-tile" data-name="' . strtolower($name) . '">'
        . '<button class="c-photo" data-open="' . $id . '" aria-label="View ' . $name . '">' . $photo . $badge . '</button>'
        . '<div class="c-tb"><button class="c-name" data-open="' . $id . '">' . $name . '</button>'
        . '<p>' . htmlspecialchars($i['description']) . '</p>'
        . '<div class="c-tf"><span class="c-price">' . $price . '</span>' . $ctl . '</div></div></article>';
}

require __DIR__ . '/partials/shop_head.php';
require __DIR__ . '/partials/shop_header.php';
?>
<?php if ($dine): ?>
<div class="c-tablebar" role="region" aria-label="Your table">
  <div><b><?= htmlspecialchars($dine['name']) ?></b><?= $dine['area'] ? '<span> · ' . htmlspecialchars($dine['area']) . '</span>' : '' ?><?= $shopNow['open'] ? '' : '<em>We\'re closed right now</em>' ?></div>
  <nav><a href="<?= $base ?>customer/table_bill.php">View bill</a><form method="post" action="<?= $base ?>customer/table_action.php"><input type="hidden" name="action" value="ask_bill"><button type="submit">Ask for bill</button></form></nav>
</div>
<?php endif; ?>
<main>
<h1 class="sr-only"><?= htmlspecialchars($store['store_name']) ?></h1>
<?php if ($webPaused): ?>
  <div class="c-closed c-paused" role="status"><?= shopIcon('store', 18) ?><span><b>Online orders are paused right now.</b> You can still order at the restaurant<?= !empty($store['whatsapp_number']) ? ' or call ' . htmlspecialchars($store['whatsapp_number']) : '' ?>.</span></div>
<?php endif; ?>
<?php if (!$shopNow['open']): ?>
  <div class="c-closed" role="status"><?= shopIcon('clock', 18) ?><span><b>We're closed right now.</b> Opens <?= htmlspecialchars($nextOpen) ?>.<?= isPreOrderEnabled() ? ' You can still order for later.' : '' ?></span></div>
<?php endif; ?>

<?php
  // Homepage style chosen in Settings › Website look (the owner can preview others with ?hero=)
  $heroStyle   = heroStyle();
  $heroPicks   = heroPicks($allItems, $popular, 3, $tray['mainCats'] ?? []);
  $stickerText = trim((string)(settings()['hero_sticker'] ?? ''));
  $firstDeal   = $dealTags ? (string)reset($dealTags) : '';
  $heroSticker = $stickerText !== '' ? [strtok($stickerText, ' '), trim((string)substr($stickerText, strlen(strtok($stickerText, ' '))))]
               : ($firstDeal !== '' ? [explode(' ', $firstDeal)[0], str_contains($firstDeal, '%') ? 'off deals' : ''] : null);
  require __DIR__ . '/partials/hero_' . $heroStyle . '.php';
?>

<div class="c-shell">
  <nav class="c-side" aria-label="Menu categories">
    <div class="c-search"><?= shopIcon('search', 18) ?><input id="menuSearch" type="search" placeholder="Search the menu" aria-label="Search the menu"></div>
    <div class="c-catlist">
      <?php foreach ($slugs as $s): ?><button data-jump="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s === '__other__' ? 'More' : ($catLabels[$s] ?? ucfirst($s))) ?></button><?php endforeach; ?>
    </div>
  </nav>
  <div class="c-menu" id="menu">
    <?php if ($popular): ?>
    <section id="popular"><div class="c-sech"><h3>Popular right now</h3></div>
      <div class="c-rail"><?php foreach ($popular as $i) echo shopTile($i, $dealTags, $canOrder); ?></div>
    </section>
    <?php endif; ?>
    <?php foreach ($slugs as $s): $list = $itemsByCategory[$s]; ?>
    <section id="sec-<?= htmlspecialchars($s) ?>" class="c-sec">
      <div class="c-sech"><h3><?= htmlspecialchars($s === '__other__' ? 'More' : ($catLabels[$s] ?? ucfirst($s))) ?></h3><span><?= count($list) ?> items</span></div>
      <div class="c-tiles"><?php foreach ($list as $i) echo shopTile($i, $dealTags, $canOrder); ?></div>
    </section>
    <?php endforeach; ?>
    <?php $rv = reviewsEnabled() ? approvedReviews() : null; if ($rv && $rv['count']): ?>
    <section id="reviews" class="c-revsec">
      <div class="c-sech"><h3>What customers say</h3><span class="c-revsum"><b><?= number_format($rv['avg'], 1) ?></b><?= reviewStars((int)round($rv['avg'])) ?> <?= $rv['count'] ?> review<?= $rv['count'] > 1 ? 's' : '' ?></span></div>
      <div class="c-revs">
        <?php foreach ($rv['list'] as $r): ?>
        <article class="c-rev"><?= reviewStars((int)$r['rating']) ?><?php if ($r['comment'] !== ''): ?><p><?= htmlspecialchars($r['comment']) ?></p><?php endif; ?><footer><b><?= htmlspecialchars($r['customer_name'] ?: 'Customer') ?></b> · <?= date('j M Y', strtotime($r['created_at'])) ?></footer></article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>
    <div class="c-empty" id="noResults" hidden><?= shopIcon('search', 30) ?><b>Nothing matches</b><span>Try a different word.</span></div>
  </div>
</div>
<div id="tray"></div>
</main>
<div id="sheet"></div>
<div id="toast" class="toast" role="status" hidden></div>
<script>
const FF = <?= json_encode([
    'base' => $base, 'items' => $shopItems, 'tray' => $tray, 'canOrder' => $canOrder, 'types' => websiteOrderTypes(),
    'table' => $dine ? ['name' => $dine['name']] : null,
    'branches' => array_map(fn($b) => ['id' => (int)$b['id'], 'name' => $b['name'], 'lat' => (float)$b['lat'], 'lng' => (float)$b['lng'], 'radius' => (float)$b['delivery_radius_km'], 'prep' => (int)($b['prep_time_mins'] ?? 25), 'fee' => (float)$b['dc_tier1_fee']], $branches ?: array_filter([getDefaultBranch()])),
], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
FF.icons = <?= json_encode(array_map(fn($n) => shopIcon($n, 18), ['plus'=>'plus','minus'=>'minus','trash'=>'trash','x'=>'x','up'=>'up','check'=>'check','menu'=>'menu','bag'=>'bag'])) ?>;
</script>
<script src="<?= $base ?>js/select.js?v=<?= filemtime(__DIR__ . '/js/select.js') ?>"></script>
<script src="<?= $base ?>js/shop.js?v=<?= filemtime(__DIR__ . '/js/shop.js') ?>"></script>
<?php require __DIR__ . '/partials/shop_tabs.php'; ?>
</body>
</html>
