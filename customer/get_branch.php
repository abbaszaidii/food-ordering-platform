<?php
// customer/get_branch.php — API: find nearest branch by lat/lng or list all
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? 'list';

if ($action === 'nearest') {
    $lat = (float)($_GET['lat'] ?? 0);
    $lng = (float)($_GET['lng'] ?? 0);
    if (!$lat || !$lng) { echo json_encode(['error'=>'Invalid coordinates']); exit; }

    $result = findNearestBranch($lat, $lng);
    if (!$result) {
        // No branch in range — return all branches sorted by distance
        $branches = getActiveBranches();
        $sorted   = [];
        foreach ($branches as $b) {
            $d = distanceKm($lat, $lng, (float)$b['lat'], (float)$b['lng']);
            $sorted[] = array_merge($b, ['distance_km'=>round($d,1), 'in_range'=>false]);
        }
        usort($sorted, fn($a,$b) => $a['distance_km'] <=> $b['distance_km']);
        echo json_encode(['in_range'=>false, 'branches'=>$sorted]);
        exit;
    }

    $branch = $result['branch'];
    $dist   = round($result['distance_km'], 1);
    $dcInfo = calculateDeliveryFee($branch, $dist);
    $eta    = estimateDeliveryTime($branch, $dist);
    $isOpen = isBranchOpen($branch);

    echo json_encode([
        'in_range'    => true,
        'branch'      => $branch,
        'distance_km' => $dist,
        'delivery_fee'=> $dcInfo['fee'],
        'fee_label'   => $dcInfo['free'] ? 'Free Delivery!' : 'Rs '.number_format($dcInfo['fee']),
        'eta'         => $eta,
        'is_open'     => $isOpen,
    ]);

} elseif ($action === 'fee') {
    // Calculate fee for a known branch + distance
    $branchId = (int)($_GET['branch_id'] ?? 0);
    $dist     = (float)($_GET['distance'] ?? 0);
    $subtotal = (float)($_GET['subtotal'] ?? 0);
    $branch   = getBranch($branchId);
    if (!$branch) { echo json_encode(['error'=>'Branch not found']); exit; }
    $dcInfo   = calculateDeliveryFee($branch, $dist, $subtotal);
    $eta      = estimateDeliveryTime($branch, $dist);
    echo json_encode([
        'fee'       => $dcInfo['fee'],
        'fee_label' => $dcInfo['free'] ? 'Free Delivery!' : 'Rs '.number_format($dcInfo['fee']),
        'eta'       => $eta,
        'is_open'   => isBranchOpen($branch),
    ]);

} else {
    // List all active branches
    $branches = getActiveBranches();
    echo json_encode(['branches' => $branches]);
}
