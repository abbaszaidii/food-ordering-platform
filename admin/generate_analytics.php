<?php
// admin/generate_analytics.php — Analytics snapshot engine
// Called via AJAX. Reads orders DB, computes all metrics, stores in analytics_snapshots.
require_once '../config/db.php';
require_once '../config/settings_helper.php';

header('Content-Type: application/json');

if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) {
    echo json_encode(['error' => 'Unauthorised']); exit;
}

$dateFrom  = $_POST['date_from']  ?? date('Y-m-d', strtotime('-7 days'));
$dateTo    = $_POST['date_to']    ?? date('Y-m-d');
$branchId  = ($_POST['branch_id'] ?? '') === '' ? null : (int)$_POST['branch_id'];
$force     = ($_POST['force']     ?? '0') === '1';

// ── 24-hour cooldown check ────────────────────────────────
if (!$force) {
    $s = settings();
    $lastGen  = $s['analytics_last_generated'] ?? '';
    $lastFrom = $s['analytics_last_generated_from'] ?? '';
    $lastTo   = $s['analytics_last_generated_to'] ?? '';
    $lastBr   = $s['analytics_last_branch_id'] ?? '';
    $samePeriod = $lastFrom === $dateFrom && $lastTo === $dateTo && (string)($branchId ?? '') === $lastBr;
    if ($lastGen && $samePeriod) {
        $hoursSince = (time() - strtotime($lastGen)) / 3600;
        if ($hoursSince < 24) {
            $nextRefresh = date('D d M \a\t g:i A', strtotime($lastGen) + 86400);
            echo json_encode([
                'cached'        => true,
                'next_refresh'  => $nextRefresh,
                'hours_left'    => round(24 - $hoursSince, 1),
            ]);
            exit;
        }
    }
}

try {
    $db = db();
    $cols = $db->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
    $hasBranch    = in_array('branch_id',    $cols);
    $hasSource    = in_array('order_source', $cols);
    $hasCashier   = in_array('cashier_id',   $cols);
    $hasTax       = in_array('tax_amount',   $cols);
    $hasDiscount  = in_array('discount',     $cols);

    // Branch WHERE clause
    $bWhere  = '';
    $bParams = [];
    if ($hasBranch && $branchId !== null) {
        $bWhere  = 'AND branch_id = ?';
        $bParams = [$branchId];
    }

    $dtFrom = $dateFrom . ' 00:00:00';
    $dtTo   = $dateTo   . ' 23:59:59';

    // ── Previous period (same length) ───────────────────────
    $days    = (strtotime($dateTo) - strtotime($dateFrom)) / 86400 + 1;
    $prevTo  = date('Y-m-d', strtotime($dateFrom) - 86400);
    $prevFrom= date('Y-m-d', strtotime($prevTo) - ($days-1) * 86400);
    $prevDtFrom = $prevFrom . ' 00:00:00';
    $prevDtTo   = $prevTo   . ' 23:59:59';

    // ── Helper: parameterised query ─────────────────────────
    function aq($db, $sql, $params) {
        $s = $db->prepare($sql); $s->execute($params); return $s;
    }

    // ── Core metrics: current period ────────────────────────
    $rev = aq($db,
        "SELECT COUNT(*) AS orders,
                COALESCE(SUM(total),0) AS revenue,
                COALESCE(SUM(CASE WHEN status='delivered' THEN total ELSE 0 END),0) AS del_rev,
                COALESCE(AVG(total),0) AS avg_order,
                COALESCE(SUM(CASE WHEN status NOT IN('rejected') THEN total ELSE 0 END),0) AS gross,
                COUNT(CASE WHEN status='delivered' THEN 1 END) AS delivered
         FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere",
        array_merge([$dtFrom, $dtTo], $bParams)
    )->fetch();

    $totalRevenue    = (float)$rev['revenue'];
    $totalOrders     = (int)$rev['orders'];
    $deliveredOrders = (int)$rev['delivered'];
    $avgOrderValue   = (float)$rev['avg_order'];

    $totalDiscount = 0;
    if ($hasDiscount) {
        $totalDiscount = (float)aq($db,
            "SELECT COALESCE(SUM(discount),0) FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere",
            array_merge([$dtFrom,$dtTo],$bParams)
        )->fetchColumn();
    }
    $totalTax = 0;
    if ($hasTax) {
        $totalTax = (float)aq($db,
            "SELECT COALESCE(SUM(tax_amount),0) FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere",
            array_merge([$dtFrom,$dtTo],$bParams)
        )->fetchColumn();
    }

    // ── Previous period metrics ─────────────────────────────
    $prevRev = aq($db,
        "SELECT COUNT(*) AS orders, COALESCE(SUM(total),0) AS revenue FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere",
        array_merge([$prevDtFrom,$prevDtTo],$bParams)
    )->fetch();

    // ── Customers ───────────────────────────────────────────
    $custCols = $db->query('SHOW COLUMNS FROM customers')->fetchAll(PDO::FETCH_COLUMN);
    $newCust = (int)aq($db,
        "SELECT COUNT(*) FROM customers WHERE joined_date BETWEEN ? AND ?",
        [$dtFrom, $dtTo]
    )->fetchColumn();

    $totalCust = (int)$db->query("SELECT COUNT(*) FROM customers")->fetchColumn();

    // Returning = placed order in current period AND had order before period
    $returning = (int)aq($db,
        "SELECT COUNT(DISTINCT o1.customer_id) FROM orders o1
         WHERE o1.placed_at BETWEEN ? AND ? AND o1.customer_id IS NOT NULL $bWhere
         AND EXISTS (SELECT 1 FROM orders o2 WHERE o2.customer_id=o1.customer_id AND o2.placed_at < ?)",
        array_merge([$dtFrom,$dtTo],$bParams,[$dtFrom])
    )->fetchColumn();

    $prevCust = (int)aq($db,
        "SELECT COUNT(*) FROM customers WHERE joined_date BETWEEN ? AND ?",
        [$prevDtFrom,$prevDtTo]
    )->fetchColumn();

    // ── Top items ───────────────────────────────────────────
    $topItemsRows = aq($db,
        "SELECT oi.item_name, SUM(oi.qty) AS qty,
                COALESCE(SUM(oi.item_total), SUM(oi.price*oi.qty)) AS revenue
         FROM order_items oi
         JOIN orders o ON o.id=oi.order_id
         WHERE o.placed_at BETWEEN ? AND ? AND o.status NOT IN('rejected') $bWhere
         GROUP BY oi.item_name ORDER BY revenue DESC LIMIT 10",
        array_merge([$dtFrom,$dtTo],$bParams)
    )->fetchAll();

    // Top items previous period for growth calc
    $prevTopRows = aq($db,
        "SELECT oi.item_name, SUM(oi.qty) AS qty FROM order_items oi
         JOIN orders o ON o.id=oi.order_id
         WHERE o.placed_at BETWEEN ? AND ? AND o.status NOT IN('rejected') $bWhere
         GROUP BY oi.item_name",
        array_merge([$prevDtFrom,$prevDtTo],$bParams)
    )->fetchAll();
    $prevTopMap = [];
    foreach ($prevTopRows as $r) $prevTopMap[$r['item_name']] = (int)$r['qty'];

    $topItems = array_map(function($r) use ($prevTopMap) {
        $prevQty = $prevTopMap[$r['item_name']] ?? 0;
        $growth  = $prevQty > 0 ? round((($r['qty']-$prevQty)/$prevQty)*100,1) : null;
        return ['name'=>$r['item_name'],'qty'=>(int)$r['qty'],'revenue'=>(float)$r['revenue'],'growth'=>$growth];
    }, $topItemsRows);

    // ── Order sources ────────────────────────────────────────
    $sources = [];
    if ($hasSource) {
        $srcRows = aq($db,
            "SELECT order_source, COUNT(*) AS cnt, COALESCE(SUM(total),0) AS revenue
             FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere
             GROUP BY order_source",
            array_merge([$dtFrom,$dtTo],$bParams)
        )->fetchAll();
        foreach ($srcRows as $r) {
            $sources[] = ['source'=>$r['order_source'],'count'=>(int)$r['cnt'],'revenue'=>(float)$r['revenue']];
        }
    }

    // ── Peak hours heatmap (day 0=Sun, hour 0-23) ───────────
    $heatRows = aq($db,
        "SELECT DAYOFWEEK(placed_at)-1 AS day, HOUR(placed_at) AS hour, COUNT(*) AS cnt
         FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere
         GROUP BY DAYOFWEEK(placed_at), HOUR(placed_at)",
        array_merge([$dtFrom,$dtTo],$bParams)
    )->fetchAll();
    $heatmap = array_map(fn($r) => ['day'=>(int)$r['day'],'hour'=>(int)$r['hour'],'count'=>(int)$r['cnt']], $heatRows);

    // ── Revenue trend (daily) ────────────────────────────────
    $trendRows = aq($db,
        "SELECT DATE(placed_at) AS d, COUNT(*) AS orders, COALESCE(SUM(total),0) AS revenue
         FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere
         GROUP BY DATE(placed_at) ORDER BY d",
        array_merge([$dtFrom,$dtTo],$bParams)
    )->fetchAll();
    // Fill missing days with 0
    $trend = [];
    $cur = strtotime($dateFrom);
    $end = strtotime($dateTo);
    $trendMap = [];
    foreach ($trendRows as $r) $trendMap[$r['d']] = $r;
    while ($cur <= $end) {
        $d = date('Y-m-d', $cur);
        $trend[] = ['date'=>$d,'revenue'=>(float)($trendMap[$d]['revenue']??0),'orders'=>(int)($trendMap[$d]['orders']??0)];
        $cur += 86400;
    }
    // Previous trend for comparison
    $prevTrendRows = aq($db,
        "SELECT DATE(placed_at) AS d, COUNT(*) AS orders, COALESCE(SUM(total),0) AS revenue
         FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere
         GROUP BY DATE(placed_at) ORDER BY d",
        array_merge([$prevDtFrom,$prevDtTo],$bParams)
    )->fetchAll();
    $prevTrendMap = [];
    foreach ($prevTrendRows as $r) $prevTrendMap[$r['d']] = $r;
    $prevTrend = [];
    $cur = strtotime($prevFrom);
    $end = strtotime($prevTo);
    while ($cur <= $end) {
        $d = date('Y-m-d', $cur);
        $prevTrend[] = ['date'=>$d,'revenue'=>(float)($prevTrendMap[$d]['revenue']??0),'orders'=>(int)($prevTrendMap[$d]['orders']??0)];
        $cur += 86400;
    }

    // ── Deal performance ─────────────────────────────────────
    $dealPerf = [];
    try {
        $dealRows = $db->query("SELECT id, name FROM deals WHERE active=1")->fetchAll();
        foreach ($dealRows as $dr) {
            // Count orders that mention this deal name in promo_used or discount > 0
            $uses = (int)aq($db,
                "SELECT COUNT(*) FROM orders WHERE placed_at BETWEEN ? AND ? AND discount > 0 $bWhere",
                array_merge([$dtFrom,$dtTo],$bParams)
            )->fetchColumn();
            $rev = (float)aq($db,
                "SELECT COALESCE(SUM(total),0) FROM orders WHERE placed_at BETWEEN ? AND ? AND discount > 0 $bWhere",
                array_merge([$dtFrom,$dtTo],$bParams)
            )->fetchColumn();
            $disc = (float)aq($db,
                "SELECT COALESCE(SUM(discount),0) FROM orders WHERE placed_at BETWEEN ? AND ? AND discount > 0 $bWhere",
                array_merge([$dtFrom,$dtTo],$bParams)
            )->fetchColumn();
            $dealPerf[] = ['name'=>$dr['name'],'uses'=>$uses,'revenue'=>$rev,'discount'=>$disc];
            break; // simplified: aggregate all deals together for now
        }
    } catch (Exception $e) {}

    // ── Cashier performance ──────────────────────────────────
    $cashierPerf = [];
    if ($hasCashier) {
        $cashierRows = aq($db,
            "SELECT c.name, b.name AS branch_name, COUNT(o.id) AS orders,
                    COALESCE(SUM(o.total),0) AS revenue,
                    COALESCE(AVG(o.total),0) AS avg_order
             FROM orders o
             JOIN cashiers c ON c.id = o.cashier_id
             LEFT JOIN branches b ON b.id = c.branch_id
             WHERE o.placed_at BETWEEN ? AND ? AND o.cashier_id IS NOT NULL
             GROUP BY c.id, c.name, b.name ORDER BY revenue DESC",
            [$dtFrom, $dtTo]
        )->fetchAll();
        foreach ($cashierRows as $r) {
            $cashierPerf[] = [
                'name'     => $r['name'],
                'branch'   => $r['branch_name'] ?? 'Unassigned',
                'orders'   => (int)$r['orders'],
                'revenue'  => (float)$r['revenue'],
                'avg_order'=> (float)$r['avg_order'],
            ];
        }
    }

    // ── Branch performance ───────────────────────────────────
    $branchPerf = [];
    if ($hasBranch) {
        try {
            $branchRows = aq($db,
                "SELECT b.name, COUNT(o.id) AS orders, COALESCE(SUM(o.total),0) AS revenue
                 FROM orders o LEFT JOIN branches b ON b.id=o.branch_id
                 WHERE o.placed_at BETWEEN ? AND ?
                 GROUP BY o.branch_id, b.name ORDER BY revenue DESC",
                [$dtFrom,$dtTo]
            )->fetchAll();
            foreach ($branchRows as $r) {
                $branchPerf[] = ['name'=>$r['name']??'Unknown','orders'=>(int)$r['orders'],'revenue'=>(float)$r['revenue']];
            }
        } catch (Exception $e) {}
    }

    // ── Status breakdown ─────────────────────────────────────
    $statusRows = aq($db,
        "SELECT status, COUNT(*) AS cnt FROM orders WHERE placed_at BETWEEN ? AND ? $bWhere GROUP BY status",
        array_merge([$dtFrom,$dtTo],$bParams)
    )->fetchAll();
    $statusBreakdown = array_map(fn($r) => ['status'=>$r['status'],'count'=>(int)$r['cnt']], $statusRows);

    // ── Health Score (0-100) ─────────────────────────────────
    $healthBreakdown = [];
    $healthScore = 0;

    // Revenue trend (25pts): up = full, flat = half, down = 0
    $revChange = $prevRev['revenue'] > 0 ? (($totalRevenue - $prevRev['revenue'])/$prevRev['revenue'])*100 : 0;
    $revPts = $revChange >= 10 ? 25 : ($revChange >= 0 ? 15 : ($revChange >= -10 ? 8 : 0));
    $healthBreakdown['revenue_trend'] = ['label'=>'Revenue Trend','points'=>$revPts,'max'=>25,'pct_change'=>round($revChange,1)];
    $healthScore += $revPts;

    // Order growth (20pts)
    $ordChange = $prevRev['orders'] > 0 ? (($totalOrders - $prevRev['orders'])/$prevRev['orders'])*100 : 0;
    $ordPts = $ordChange >= 10 ? 20 : ($ordChange >= 0 ? 12 : ($ordChange >= -10 ? 6 : 0));
    $healthBreakdown['order_growth'] = ['label'=>'Order Growth','points'=>$ordPts,'max'=>20,'pct_change'=>round($ordChange,1)];
    $healthScore += $ordPts;

    // Customer retention (20pts): returning/(total_ordering) ratio
    $totalOrdering = $newCust + $returning;
    $retentionRate = $totalOrdering > 0 ? ($returning / $totalOrdering) * 100 : 0;
    $retPts = $retentionRate >= 60 ? 20 : ($retentionRate >= 40 ? 14 : ($retentionRate >= 20 ? 8 : 3));
    $healthBreakdown['retention'] = ['label'=>'Customer Retention','points'=>$retPts,'max'=>20,'rate'=>round($retentionRate,1)];
    $healthScore += $retPts;

    // Avg order value (15pts)
    $avgPts = $avgOrderValue >= 1000 ? 15 : ($avgOrderValue >= 600 ? 10 : ($avgOrderValue >= 300 ? 6 : 2));
    $healthBreakdown['avg_order'] = ['label'=>'Avg Order Value','points'=>$avgPts,'max'=>15,'value'=>round($avgOrderValue)];
    $healthScore += $avgPts;

    // Delivery rate (10pts): delivered/total
    $deliveryRate = $totalOrders > 0 ? ($deliveredOrders/$totalOrders)*100 : 0;
    $delPts = $deliveryRate >= 85 ? 10 : ($deliveryRate >= 70 ? 7 : ($deliveryRate >= 50 ? 4 : 1));
    $healthBreakdown['delivery_rate'] = ['label'=>'Delivery Success','points'=>$delPts,'max'=>10,'rate'=>round($deliveryRate,1)];
    $healthScore += $delPts;

    // New customers (10pts)
    $newCustPts = $newCust >= 20 ? 10 : ($newCust >= 10 ? 7 : ($newCust >= 5 ? 4 : ($newCust > 0 ? 2 : 0)));
    $healthBreakdown['new_customers'] = ['label'=>'New Customers','points'=>$newCustPts,'max'=>10,'count'=>$newCust];
    $healthScore += $newCustPts;

    $healthScore = min(100, $healthScore);

    // ── Store snapshot ────────────────────────────────────────
    $db->prepare("INSERT INTO analytics_snapshots
        (snapshot_date, date_from, date_to, branch_id,
         total_revenue, total_orders, delivered_orders, avg_order_value, total_discount, total_tax,
         new_customers, returning_customers, total_customers,
         prev_revenue, prev_orders, prev_customers,
         top_items_json, order_sources_json, peak_hours_json, revenue_trend_json,
         deal_performance_json, cashier_perf_json, branch_perf_json, status_breakdown_json,
         health_score, health_breakdown_json, generated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE
         total_revenue=VALUES(total_revenue), total_orders=VALUES(total_orders),
         delivered_orders=VALUES(delivered_orders), avg_order_value=VALUES(avg_order_value),
         total_discount=VALUES(total_discount), total_tax=VALUES(total_tax),
         new_customers=VALUES(new_customers), returning_customers=VALUES(returning_customers),
         total_customers=VALUES(total_customers), prev_revenue=VALUES(prev_revenue),
         prev_orders=VALUES(prev_orders), prev_customers=VALUES(prev_customers),
         top_items_json=VALUES(top_items_json), order_sources_json=VALUES(order_sources_json),
         peak_hours_json=VALUES(peak_hours_json), revenue_trend_json=VALUES(revenue_trend_json),
         deal_performance_json=VALUES(deal_performance_json), cashier_perf_json=VALUES(cashier_perf_json),
         branch_perf_json=VALUES(branch_perf_json), status_breakdown_json=VALUES(status_breakdown_json),
         health_score=VALUES(health_score), health_breakdown_json=VALUES(health_breakdown_json),
         generated_at=NOW()")
    ->execute([
        date('Y-m-d'), $dateFrom, $dateTo, $branchId,
        $totalRevenue, $totalOrders, $deliveredOrders, $avgOrderValue, $totalDiscount, $totalTax,
        $newCust, $returning, $totalCust,
        (float)$prevRev['revenue'], (int)$prevRev['orders'], $prevCust,
        json_encode($topItems), json_encode($sources), json_encode($heatmap),
        json_encode(['current'=>$trend,'previous'=>$prevTrend]),
        json_encode($dealPerf), json_encode($cashierPerf), json_encode($branchPerf),
        json_encode($statusBreakdown), $healthScore, json_encode($healthBreakdown),
    ]);

    // ── Update settings ────────────────────────────────────────
    $genAt = date('Y-m-d H:i:s');
    foreach ([
        'analytics_last_generated'      => $genAt,
        'analytics_last_generated_from' => $dateFrom,
        'analytics_last_generated_to'   => $dateTo,
        'analytics_last_branch_id'      => (string)($branchId ?? ''),
    ] as $key => $val) {
        $db->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?')
           ->execute([$key,$val,$val]);
    }

    echo json_encode([
        'success'       => true,
        'generated_at'  => $genAt,
        'formatted_at'  => date('D d M Y \a\t g:i A', strtotime($genAt)),
        'next_refresh'  => date('D d M Y \a\t g:i A', strtotime($genAt) + 86400),
        'health_score'  => $healthScore,
        'summary' => [
            'total_revenue'  => $totalRevenue,
            'total_orders'   => $totalOrders,
            'avg_order'      => $avgOrderValue,
            'new_customers'  => $newCust,
            'rev_change'     => round($revChange, 1),
            'ord_change'     => round($ordChange, 1),
            'retention_rate' => round($retentionRate, 1),
        ],
    ]);

} catch (Exception $e) {
    echo json_encode(['error' => 'db_error', 'message' => $e->getMessage()]);
}
