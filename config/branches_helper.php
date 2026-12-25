<?php
// config/branches_helper.php — Multi-branch logic: distance, fee tiers, ETA

function isMultiBranchEnabled(): bool {
    $s = settings();
    return ($s['multi_branch_enabled'] ?? '0') === '1';
}

function getReceiptWidth(): string {
    $s = settings();
    $w = $s['receipt_width'] ?? '58';
    return in_array($w, ['58','80']) ? $w : '58';
}

/** Haversine distance in km between two lat/lng points */
function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earthRadius = 6371; // km
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2) * sin($dLat/2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLng/2) * sin($dLng/2);
    $c = 2 * atan2(sqrt($a), sqrt(1-$a));
    return round($earthRadius * $c, 2);
}

/** Get all active branches */
function getActiveBranches(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $cache = db()->query('SELECT * FROM branches WHERE active=1 ORDER BY sort_order,id')->fetchAll();
    } catch (Exception $e) { $cache = []; }
    return $cache;
}

/** Get a single branch by ID */
function getBranch(int $id): ?array {
    try {
        $stmt = db()->prepare('SELECT * FROM branches WHERE id = ?');
        $stmt->execute([$id]);
        $b = $stmt->fetch();
        return $b ?: null;
    } catch (Exception $e) { return null; }
}

/** Default/primary branch (first active branch by sort order) — used as fallback */
function getDefaultBranch(): ?array {
    $branches = getActiveBranches();
    return $branches[0] ?? null;
}

/**
 * Find the nearest branch within delivery range for a given lat/lng.
 * Returns ['branch'=>array, 'distance_km'=>float] or null if none in range.
 */
function findNearestBranch(float $lat, float $lng): ?array {
    $branches = getActiveBranches();
    $best = null;
    $bestDist = null;

    foreach ($branches as $b) {
        $dist = distanceKm($lat, $lng, (float)$b['lat'], (float)$b['lng']);
        if ($dist <= (float)$b['delivery_radius_km']) {
            if ($bestDist === null || $dist < $bestDist) {
                $bestDist = $dist;
                $best = $b;
            }
        }
    }

    if ($best === null) return null;
    return ['branch' => $best, 'distance_km' => $bestDist];
}

/**
 * Calculate delivery fee for a branch given distance and order subtotal.
 * Returns ['fee'=>float, 'tier'=>string, 'free'=>bool]
 */
function calculateDeliveryFee(array $branch, float $distanceKm, float $subtotal = 0): array {
    // Free delivery threshold
    if (!empty($branch['free_delivery_above']) && $subtotal >= (float)$branch['free_delivery_above']) {
        return ['fee' => 0, 'tier' => 'free', 'free' => true];
    }

    $tier1Km = (float)($branch['dc_tier1_km'] ?? 5);
    if ($distanceKm <= $tier1Km) {
        return ['fee' => (float)$branch['dc_tier1_fee'], 'tier' => 'tier1', 'free' => false];
    }
    return ['fee' => (float)$branch['dc_tier2_fee'], 'tier' => 'tier2', 'free' => false];
}

/** Estimated delivery time string, e.g. "25-35 min" based on branch prep time + distance */
function estimateDeliveryTime(array $branch, float $distanceKm = 0): string {
    $prep = (int)($branch['prep_time_mins'] ?? 25);
    // Rough: 3 min per km travel time added on top of prep
    $travel = (int)ceil($distanceKm * 3);
    $low  = $prep + $travel;
    $high = $low + 10;
    return "{$low}-{$high} min";
}

/** Check if a branch is currently open based on its hours */
function isBranchOpen(array $branch): bool {
    $now = date('H:i:s');
    $open  = $branch['opening_time'] ?? '11:00:00';
    $close = $branch['closing_time'] ?? '23:00:00';
    if ($open > $close) { // crosses midnight
        return $now >= $open || $now <= $close;
    }
    return $now >= $open && $now <= $close;
}

// SQL to keep a staff or table list to one branch. People and tables with no branch belong to every branch;
// branch 0 (or none) means the whole shop, so nothing is filtered.
function atBranchSql(?int $branch, string $col = 'branch_id'): string {
    return $branch ? " AND ($col IS NULL OR $col = " . (int)$branch . ')' : '';
}
