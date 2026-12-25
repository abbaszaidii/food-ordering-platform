<?php
// partials/menu_data.php — Shared menu/category/variant data loader
// Requires: db() available.
// Sets $items, $variants, $categories, $catEmoji, $catLabels, $cat
// For "all" view also sets $itemsByCategory (ordered by category hierarchy)

$miCols     = db()->query('SHOW COLUMNS FROM menu_items')->fetchAll(PDO::FETCH_COLUMN);
$hasDeleted = in_array('deleted_at', $miCols);
$delClause  = $hasDeleted ? 'AND deleted_at IS NULL' : '';

// ── Dynamic categories from menu_categories table (fallback to fixed list) ──
$hasCatSort = false;
try {
    $catCols = db()->query('SHOW COLUMNS FROM menu_categories')->fetchAll(PDO::FETCH_COLUMN);
    $hasCatSort = in_array('sort_order', $catCols);

    if ($hasCatSort) {
        // Only visible categories (sort_order set) and ordered by hierarchy
        $catRows = db()->query('SELECT * FROM menu_categories WHERE sort_order IS NOT NULL ORDER BY sort_order, id')->fetchAll();
    } else {
        $catRows = db()->query('SELECT * FROM menu_categories ORDER BY id')->fetchAll();
    }

    $categories = array_merge(['all'], array_column($catRows, 'slug'));
    $catEmoji   = array_combine(array_column($catRows, 'slug'), array_column($catRows, 'emoji'));
    $catLabels  = array_combine(array_column($catRows, 'slug'), array_column($catRows, 'label'));
    $catEmoji['all']  = '🍽';
    $catLabels['all'] = 'All';
    $catOrderSlugs = array_column($catRows, 'slug'); // ordered list, used for grouping "all" view
} catch (Exception $e) {
    $categories = ['all','sandwiches','burgers','pizza','wraps','sides','drinks','desserts'];
    $catEmoji   = ['all'=>'🍽','sandwiches'=>'🥪','burgers'=>'🍔','pizza'=>'🍕','wraps'=>'🌯','sides'=>'🍟','drinks'=>'🥤','desserts'=>'🍰'];
    $catLabels  = array_combine($categories, array_map('ucfirst', $categories));
    $catOrderSlugs = array_slice($categories, 1);
}

// ── Load items ─────────────────────────────────────────────
$cat = $_GET['cat'] ?? 'all';
$itemsByCategory = [];

$allItems = db()->query("SELECT * FROM menu_items WHERE available=1 $delClause ORDER BY id")->fetchAll();

// Determine which category slugs actually have at least one active item
$activeSlugs = array_unique(array_column($allItems, 'category'));

// Filter the navbar category list down to only categories with active items
$catOrderSlugs = array_values(array_filter($catOrderSlugs, fn($slug) => in_array($slug, $activeSlugs)));
$categories = array_merge(['all'], $catOrderSlugs);
$catEmoji   = array_intersect_key($catEmoji, array_flip($categories));
$catLabels  = array_intersect_key($catLabels, array_flip($categories));

if ($cat === 'all') {
    // Group items by category, respecting hierarchy order, skip empty categories
    foreach ($catOrderSlugs as $slug) {
        $catItems = array_values(array_filter($allItems, fn($i) => $i['category'] === $slug));
        if (!empty($catItems)) {
            $itemsByCategory[$slug] = $catItems;
        }
    }
    // Catch any items whose category isn't in menu_categories (orphaned) — group under "Other"
    $orphans = array_values(array_filter($allItems, fn($i) => !in_array($i['category'], $catOrderSlugs)));
    if (!empty($orphans)) {
        $itemsByCategory['__other__'] = $orphans;
    }

    $items = $allItems; // flat list still used for variant-loading below
} else {
    // If the requested category is no longer active/visible, fall back to "all"
    if (!in_array($cat, $categories)) {
        $cat = 'all';
        $itemsByCategory = [];
        foreach ($catOrderSlugs as $slug) {
            $catItems = array_values(array_filter($allItems, fn($i) => $i['category'] === $slug));
            if (!empty($catItems)) $itemsByCategory[$slug] = $catItems;
        }
        $orphans = array_values(array_filter($allItems, fn($i) => !in_array($i['category'], $catOrderSlugs)));
        if (!empty($orphans)) $itemsByCategory['__other__'] = $orphans;
        $items = $allItems;
    } else {
        $items = array_values(array_filter($allItems, fn($i) => $i['category'] === $cat));
    }
}

// ── Load variants for all items ──────────────────────────────
$variants = [];
foreach ($items as $item) {
    $gs = db()->prepare('SELECT * FROM variant_groups WHERE menu_item_id=? ORDER BY sort_order');
    $gs->execute([$item['id']]);
    $groups = $gs->fetchAll();
    foreach ($groups as &$g) {
        $os = db()->prepare('SELECT * FROM variant_options WHERE group_id=? ORDER BY id');
        $os->execute([$g['id']]);
        $g['options'] = $os->fetchAll();
    }
    $variants[$item['id']] = $groups;
}
unset($g);

// Load active deals for display
$activeDeals = [];
try {
    require_once __DIR__ . '/../config/deals_helper.php';
    $activeDeals = getActiveDeals();
} catch (Exception $e) { $activeDeals = []; }

// ── Inject "Deals & Offers" virtual category if any deals are active ──
$dealItems = []; // items that belong to at least one active deal
if (!empty($activeDeals)) {
    $dealItemIds = [];
    foreach ($activeDeals as $deal) {
        $tids = !empty($deal['target_ids'])
            ? (json_decode($deal['target_ids'], true) ?? [])
            : [];

        if (empty($tids)) {
            // Deal applies to all items — add everything
            $dealItemIds = array_merge($dealItemIds, array_column($allItems, 'id'));
        } else {
            foreach ($allItems as $item) {
                if (in_array($item['id'], $tids) || in_array($item['category'], $tids)) {
                    $dealItemIds[] = $item['id'];
                }
            }
        }
    }
    $dealItemIds = array_unique($dealItemIds);

    // Build deal items array (preserve original item data, mark with deal info)
    foreach ($allItems as $item) {
        if (in_array($item['id'], $dealItemIds)) {
            $dealItems[] = $item;
        }
    }
}

// Add Deals & Offers to category nav if there are deal items
if (!empty($dealItems)) {
    // Prepend after 'all' — position 1
    array_splice($categories, 1, 0, ['deals']);
    $catEmoji['deals']  = '🔥';
    $catLabels['deals'] = 'Deals & Offers';

    // Add to itemsByCategory for "all" view (inject at the top)
    $itemsByCategory = array_merge(['deals' => $dealItems], $itemsByCategory);
}

// Make deal variants available
if (!empty($dealItems)) {
    foreach ($dealItems as $item) {
        if (!isset($variants[$item['id']])) {
            $gs = db()->prepare('SELECT * FROM variant_groups WHERE menu_item_id=? ORDER BY sort_order');
            $gs->execute([$item['id']]);
            $groups = $gs->fetchAll();
            foreach ($groups as &$g) {
                $os = db()->prepare('SELECT * FROM variant_options WHERE group_id=? ORDER BY id');
                $os->execute([$g['id']]);
                $g['options'] = $os->fetchAll();
            }
            unset($g);
            $variants[$item['id']] = $groups;
        }
    }
}

// Handle ?cat=deals filter
if ($cat === 'deals') {
    $items = $dealItems;
}
