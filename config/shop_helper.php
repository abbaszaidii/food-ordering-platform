<?php
// config/shop_helper.php — Everything that makes the customer website one restaurant's own.
// Requires settings_helper.php. Nothing here is specific to any one restaurant.

function hexToRgb(string $hex): array {
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
    if (!ctype_xdigit($hex) || strlen($hex) !== 6) return [27, 164, 172];
    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
}

function rgbToHex(array $c): string {
    return sprintf('#%02x%02x%02x', ...array_map(fn($v) => max(0, min(255, (int)round($v))), $c));
}

function mixColours(array $a, array $b, float $amount): array {
    return [$a[0] + ($b[0] - $a[0]) * $amount, $a[1] + ($b[1] - $a[1]) * $amount, $a[2] + ($b[2] - $a[2]) * $amount];
}

function colourLuminance(array $c): float {
    $parts = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, $c);
    return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
}

function contrastRatio(array $a, array $b): float {
    $la = colourLuminance($a); $lb = colourLuminance($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

// Darkens a colour until white text on it is easy to read
function readableDark(array $c): array {
    for ($i = 0; $i < 20 && contrastRatio($c, [255, 255, 255]) < 5.5; $i++) $c = mixColours($c, [0, 0, 0], 0.09);
    return $c;
}

// Colours are worked out from the two the owner picks, so any brand stays readable
function shopThemeCSS(): string {
    $s      = settings();
    $brand  = hexToRgb($s['primary_color'] ?: '#1ba4ac');
    $accent = hexToRgb($s['secondary_color'] ?: '#fbce0b');
    // A dark accent would make the main buttons hard to see, so swap in a bright one
    if (colourLuminance($accent) < 0.3) $accent = [251, 206, 11];
    $vars = [
        '--brand'      => rgbToHex($brand),
        '--brand-ink'  => rgbToHex(readableDark($brand)),
        '--brand-soft' => rgbToHex(mixColours($brand, [255, 255, 255], 0.88)),
        '--accent'     => rgbToHex($accent),
        '--accent-ink' => rgbToHex(mixColours($accent, [0, 0, 0], 0.72)),
        '--paper'      => rgbToHex(mixColours($accent, [255, 255, 255], 0.95)),
    ];
    $css = '';
    foreach ($vars as $k => $v) $css .= "$k:$v;";
    return "<style>:root{{$css}}</style>";
}

function csvSetting(string $key, array $fallback): array {
    $v = array_filter(array_map('trim', explode(',', settings()[$key] ?? '')));
    return $v ? array_values($v) : $fallback;
}

// The first category an item belongs to in the tray: main, drink or side
function shopTrayConfig(array $items, array $catOrder): array {
    $s = settings();
    $drinkCats = csvSetting('tray_drink_categories', array_values(array_filter($catOrder, fn($c) => str_contains($c, 'drink'))));
    $sideCats  = csvSetting('tray_side_categories',  array_values(array_filter($catOrder, fn($c) => in_array($c, ['ips','dips','sides','sauces'], true))));
    $mainCats  = csvSetting('tray_main_categories',  array_values(array_diff($catOrder, $drinkCats, $sideCats)));

    $cheapest = function (array $cats) use ($items) {
        $found = array_values(array_filter($items, fn($i) => in_array($i['category'], $cats, true)));
        usort($found, fn($a, $b) => shopItemPrice($a) <=> shopItemPrice($b));
        return $found ? (int)$found[0]['id'] : null;
    };
    $pairs = json_decode($s['tray_pairings'] ?? '', true);

    return [
        'mainCats'  => $mainCats,
        'drinkCats' => $drinkCats,
        'sideCats'  => $sideCats,
        'labels'    => [
            'main'  => $s['tray_main_label']  ?? '' ?: 'Main',
            'drink' => $s['tray_drink_label'] ?? '' ?: 'Drink',
            'side'  => $s['tray_side_label']  ?? '' ?: 'Side',
        ],
        'drinkItem' => $cheapest($drinkCats),
        'sideItem'  => $cheapest($sideCats),
        'pairs'     => is_array($pairs) ? $pairs : [],
    ];
}

function shopItemPrice(array $item): float {
    $price = (float)$item['price'];
    $sale  = (float)($item['sale_price'] ?? 0);
    return ($sale > 0 && $sale < $price) ? $sale : $price;
}

// Short label for a deal, e.g. "25% off"
function shopDealLabel(array $deal): string {
    if ($deal['discount_type'] === 'percent') return rtrim(rtrim(number_format((float)$deal['discount_value'], 2), '0'), '.') . '% off';
    return 'Deal';
}

function shopHero(array $items): array {
    $s = settings();
    $image = $s['hero_image'] ?? '';
    if (!$image) {
        foreach ($items as $i) {
            if (!empty($i['image'])) { $image = $i['image']; if ($i['badge']) break; }
        }
    }
    return [
        'image'    => $image,
        'title'    => ($s['hero_title'] ?? '') ?: 'Fresh to order.',
        'subtitle' => ($s['hero_subtitle'] ?? '') ?: 'Ready when you are.',
    ];
}

// Opening hours written the way people say them
function shopHoursLabel(): string {
    $s = settings();
    return date('g:i a', strtotime($s['shop_close_time'] ?? '23:00'));
}

const SHOP_ICONS = [
    'up'=>'<path d="m6 15 6-6 6 6"/>','menu'=>'<path d="M4 3v7a3 3 0 0 0 6 0V3M7 3v18M17 3c-2 1-3 4-3 7 0 2 1 3 3 3v8"/>',
    'receipt'=>'<path d="M5 3v18l2.500-1.500L10 21l2-1.500 2 1.500 2.500-1.500L19 21V3l-2.500 1.500L14 3l-2 1.500L10 3 7.500 4.500Z"/><path d="M9 9h6M9 13h6"/>',
    'star'=>'<path d="m12 3 2.800 5.800 6.200.9-4.500 4.400 1.100 6.400L12 17.500l-5.600 3 1.100-6.400L3 9.700l6.200-.9Z"/>',
    'user'=>'<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/>','search'=>'<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
    'plus'=>'<path d="M12 5v14M5 12h14"/>','minus'=>'<path d="M5 12h14"/>','x'=>'<path d="M6 6l12 12M18 6 6 18"/>',
    'pin'=>'<path d="M12 21s7-6.200 7-12a7 7 0 1 0-14 0c0 5.800 7 12 7 12Z"/><circle cx="12" cy="9" r="2.500"/>',
    'clock'=>'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'bike'=>'<circle cx="6" cy="17" r="3.500"/><circle cx="18" cy="17" r="3.500"/><path d="M6 17l4-8h5l3 8M10 9 9 6H6M15 9h3"/>',
    'check'=>'<path d="m5 12 5 5 9-10"/>',
    'phone'=>'<path d="M5 3h4l2 5-3 2a12 12 0 0 0 6 6l2-3 5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 3 5a2 2 0 0 1 2-2Z"/>',
    'bag'=>'<path d="M5 8h14l-1 13H6L5 8Z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>',
    'flame'=>'<path d="M12 3c1 4 6 6 6 11a6 6 0 0 1-12 0c0-3 2-4 3-6 1 1 1 2 2 2 1-2 1-4 1-7Z"/>',
    'cash'=>'<rect x="3" y="7" width="18" height="11" rx="2"/><circle cx="12" cy="12.500" r="2.500"/>',
    'bank'=>'<path d="M3 10 12 4l9 6M5 10v8M10 10v8M14 10v8M19 10v8M3 20h18"/>',
    'trash'=>'<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>','arrow'=>'<path d="M5 12h14M13 6l6 6-6 6"/>',
    'store'=>'<path d="M4 9l2-5h12l2 5M5 9v11h14V9M4 9a3 3 0 0 0 5 1 3 3 0 0 0 6 0 3 3 0 0 0 5-1"/>',
];

function shopIcon(string $name, int $size = 20): string {
    return '<svg class="ic" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.SHOP_ICONS[$name].'</svg>';
}

function shopMoney($n): string {
    return 'Rs ' . number_format(round((float)$n));
}

// ── Homepage style (Settings › Website look) ─────────────
// classic = the original hero; ticket, photo and board are the newer looks. The owner can preview any style
// (?hero=board) before saving it; customers always see the saved one. New sites start on "photo".
const HERO_STYLES = ['classic' => 'Classic', 'ticket' => 'Order ticket', 'photo' => 'Big photo', 'board' => 'Menu board'];

function heroStyle(): string {
    $preview = (string)($_GET['hero'] ?? '');
    if ($preview !== '' && !empty($_SESSION['admin_id']) && isset(HERO_STYLES[$preview])) return $preview;
    $saved = (string)(settings()['hero_style'] ?? 'photo');
    return isset(HERO_STYLES[$saved]) ? $saved : 'photo';
}

// The three dishes shown on the hero: best sellers of the last 30 days that have a photo, then the popular list
function heroPicks(array $allItems, array $popular, int $n = 3, array $mainCats = []): array {
    $byId = [];
    foreach ($allItems as $i) {   // main dishes only (no drinks or dips), when the menu says which those are
        if (!empty($i['image']) && (!$mainCats || in_array($i['category'], $mainCats, true))) $byId[(int)$i['id']] = $i;
    }
    $picks = [];
    try {
        $rows = db()->query("SELECT oi.menu_item_id, SUM(oi.qty) q FROM order_items oi JOIN orders o ON o.id = oi.order_id
                             WHERE o.placed_at >= NOW() - INTERVAL 30 DAY AND o.status <> 'rejected' AND oi.item_name NOT LIKE '%— FREE (%'
                             GROUP BY oi.menu_item_id ORDER BY q DESC LIMIT 20")->fetchAll();
        foreach ($rows as $r) if (isset($byId[(int)$r['menu_item_id']]) && count($picks) < $n) $picks[(int)$r['menu_item_id']] = $byId[(int)$r['menu_item_id']];
    } catch (PDOException $e) {}
    foreach (array_merge($popular, array_values($byId)) as $i) {
        if (count($picks) >= $n) break;
        if (!empty($i['image']) && isset($byId[(int)$i['id']]) && !isset($picks[(int)$i['id']])) $picks[(int)$i['id']] = $i;
    }
    return array_values($picks);
}
