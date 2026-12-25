<?php
// config/deals_helper.php — QA-fixed version

function getActiveDeals(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $now   = date('H:i:s');
        $deals = db()->query('SELECT * FROM deals WHERE active=1 ORDER BY sort_order,id')->fetchAll();
        $cache = array_values(array_filter($deals, function($d) use ($now) {
            if (!$d['time_from'] && !$d['time_to']) return true;
            if ($d['time_from'] > $d['time_to'])
                return $now >= $d['time_from'] || $now <= $d['time_to'];
            return $now >= $d['time_from'] && $now <= $d['time_to'];
        }));
    } catch (Exception $e) { $cache = []; }
    return $cache;
}

function parseDealTargets(array $deal): array {
    $itemIds = []; $catSlugs = [];
    if (empty($deal['target_ids'])) return ['item_ids'=>[], 'cat_slugs'=>[]];
    $decoded = json_decode($deal['target_ids'], true) ?? [];
    foreach ($decoded as $v) {
        if (is_numeric($v)) $itemIds[] = (int)$v;
        else $catSlugs[] = (string)$v;
    }
    return ['item_ids'=>$itemIds, 'cat_slugs'=>$catSlugs];
}

function itemMatchesDeal(array $cartItem, array $itemIds, array $catSlugs): bool {
    if (empty($itemIds) && empty($catSlugs)) return true;
    $id  = (int)($cartItem['id'] ?? $cartItem['menu_item_id'] ?? 0);
    $cat = (string)($cartItem['category'] ?? '');
    if (!empty($itemIds) && in_array($id, $itemIds, true)) return true;
    if (!empty($catSlugs) && $cat !== '' && in_array($cat, $catSlugs, true)) return true;
    return false;
}

function effectivePrice(array $cartItem): float {
    $price     = (float)($cartItem['price']      ?? 0);
    $salePrice = isset($cartItem['sale_price']) ? (float)$cartItem['sale_price'] : 0;
    if ($salePrice > 0 && $salePrice < $price) return $salePrice;
    return $price;
}

function calculateDealDiscounts(array $cart): array {
    $deals   = getActiveDeals();
    $results = [];
    foreach ($deals as $deal) {
        ['item_ids'=>$itemIds, 'cat_slugs'=>$catSlugs] = parseDealTargets($deal);
        $saving = 0;
        $label  = $deal['name'];
        $dType  = $deal['discount_type'];
        $dVal   = (float)$deal['discount_value'];

        switch ($deal['deal_type']) {

            case 'bundle':
                $matched = array_values(array_filter($cart, fn($c) => itemMatchesDeal($c, $itemIds, $catSlugs)));
                if (empty($matched)) break;
                $totalQty = (int)array_sum(array_column($matched, 'qty'));
                $minQty   = max(1, (int)$deal['min_qty']);
                if ($totalQty < $minQty) break;
                $sets  = (int)floor($totalQty / $minQty);
                // Flatten units sorted ascending (cheapest first)
                $units = [];
                foreach ($matched as $item) {
                    $p = effectivePrice($item);
                    for ($i = 0; $i < (int)$item['qty']; $i++) $units[] = $p;
                }
                sort($units);
                $unitsInDeal = array_slice($units, 0, $sets * $minQty);
                $actualTotal = array_sum($unitsInDeal);
                if ($dType === 'fixed_price') {
                    $saving = max(0, $actualTotal - ($dVal * $sets));
                    $label  = $deal['name'].' (Rs '.number_format($dVal).' for '.$minQty.($sets>1?' ×'.$sets:'').')';
                } elseif ($dType === 'percent') {
                    $saving = round($actualTotal * $dVal / 100);
                    $label  = $deal['name'].' ('.$dVal.'% off)';
                } else {
                    $saving = $dVal * $sets;
                    $label  = $deal['name'].' (-Rs '.number_format($saving).')';
                }
                break;

            case 'product':
                foreach ($cart as $item) {
                    if (!itemMatchesDeal($item, $itemIds, $catSlugs)) continue;
                    $lineTotal = effectivePrice($item) * (int)$item['qty'];
                    if ($dType === 'percent')      $saving += round($lineTotal * $dVal / 100);
                    elseif ($dType === 'fixed')    $saving += $dVal * (int)$item['qty'];
                }
                if ($saving > 0)
                    $label = $deal['name'].' ('.($dType==='percent' ? $dVal.'% off' : '-Rs '.$dVal.' each').')';
                break;

            case 'category':
                $noTargets = empty($itemIds) && empty($catSlugs);
                foreach ($cart as $item) {
                    $cat = (string)($item['category'] ?? '');
                    if (!$noTargets) {
                        if (empty($catSlugs)) continue;
                        if ($cat === '' || !in_array($cat, $catSlugs, true)) continue;
                    }
                    $lineTotal = effectivePrice($item) * (int)$item['qty'];
                    if ($dType === 'percent')      $saving += round($lineTotal * $dVal / 100);
                    elseif ($dType === 'fixed')    $saving += $dVal * (int)$item['qty'];
                }
                if ($saving > 0) {
                    $catNames = !empty($catSlugs) ? implode(', ', $catSlugs) : 'all items';
                    $label    = $deal['name'].' ('.($dType==='percent' ? $dVal.'% off '.$catNames : '-Rs '.$dVal.' off '.$catNames).')';
                }
                break;
        }

        $cartTotal = array_sum(array_map(fn($c) => effectivePrice($c) * (int)$c['qty'], $cart));
        $saving    = min((float)$saving, $cartTotal);

        if ($saving > 0) {
            $results[] = [
                'deal'      => $deal,
                'saving'    => round($saving, 2),
                'label'     => $label,
                'stackable' => (bool)$deal['stackable'],
            ];
        }
    }
    return $results;
}

function getDealsForItem(int $itemId, string $category = ''): array {
    $result = [];
    foreach (getActiveDeals() as $d) {
        ['item_ids'=>$iids, 'cat_slugs'=>$cslugs] = parseDealTargets($d);
        $noTargets = empty($iids) && empty($cslugs);
        if ($noTargets || in_array($itemId, $iids, true)
            || ($category !== '' && in_array($category, $cslugs, true)))
            $result[] = $d;
    }
    return $result;
}
