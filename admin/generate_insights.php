<?php
// admin/generate_insights.php
// Server-side only — the API key never leaves this file.
// Called via AJAX from the Analytics tab. Returns JSON.
require_once '../config/db.php';
require_once '../config/settings_helper.php';

header('Content-Type: application/json');

// ── Auth: admin only ──────────────────────────────────────
if (empty($_SESSION['admin_id'])) {
    echo json_encode(['error' => 'Unauthorised']); exit;
}

// ── API key check ─────────────────────────────────────────
if (!defined('CLAUDE_API_KEY') || CLAUDE_API_KEY === 'sk-ant-YOUR-KEY-HERE' || CLAUDE_API_KEY === '') {
    echo json_encode(['error' => 'api_key_missing']); exit;
}

// ── One report a week per restaurant ──────────────────────
$s = settings();
$lastGenAt = $s['ai_insight_generated_at'] ?? '';
if ($lastGenAt) {
    $diffDays = (time() - strtotime($lastGenAt)) / 86400;
    if ($diffDays < 7) {
        $nextDate = date('D d M', strtotime($lastGenAt) + 7 * 86400);
        echo json_encode([
            'error'     => 'cooldown',
            'next_date' => $nextDate,
            'days_left' => (int)ceil(7 - $diffDays),
        ]);
        exit;
    }
}

// ── Gather data for the past 7 days ───────────────────────
try {
    $now      = date('Y-m-d H:i:s');
    $week1Start = date('Y-m-d 00:00:00', strtotime('-7 days'));
    $week2Start = date('Y-m-d 00:00:00', strtotime('-14 days'));

    // This week
    $wk1 = db()->prepare("SELECT COUNT(*) AS orders, COALESCE(SUM(total),0) AS revenue, COALESCE(AVG(total),0) AS avg_order FROM orders WHERE placed_at BETWEEN ? AND ? AND status NOT IN ('rejected')");
    $wk1->execute([$week1Start, $now]);
    $thisWeek = $wk1->fetch();

    // Last week
    $wk2 = db()->prepare("SELECT COUNT(*) AS orders, COALESCE(SUM(total),0) AS revenue, COALESCE(AVG(total),0) AS avg_order FROM orders WHERE placed_at BETWEEN ? AND ? AND status NOT IN ('rejected')");
    $wk2->execute([$week2Start, $week1Start]);
    $lastWeek = $wk2->fetch();

    // Top 3 items this week
    $topItems = db()->prepare("SELECT oi.item_name, SUM(oi.qty) AS total_sold FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.placed_at >= ? AND o.status NOT IN ('rejected') GROUP BY oi.item_name ORDER BY total_sold DESC LIMIT 3");
    $topItems->execute([$week1Start]);
    $top3 = $topItems->fetchAll();

    // Busiest day
    $busiestDay = db()->prepare("SELECT DAYNAME(placed_at) AS day_name, COUNT(*) AS cnt FROM orders WHERE placed_at >= ? AND status NOT IN ('rejected') GROUP BY DAYNAME(placed_at) ORDER BY cnt DESC LIMIT 1");
    $busiestDay->execute([$week1Start]);
    $busiest = $busiestDay->fetch();

    // Busiest hour
    $busiestHour = db()->prepare("SELECT HOUR(placed_at) AS hr, COUNT(*) AS cnt FROM orders WHERE placed_at >= ? AND status NOT IN ('rejected') GROUP BY HOUR(placed_at) ORDER BY cnt DESC LIMIT 1");
    $busiestHour->execute([$week1Start]);
    $peakHour = $busiestHour->fetch();

    // Order source breakdown
    $sources = [];
    $colCheck = db()->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('order_source', $colCheck)) {
        $srcStmt = db()->prepare("SELECT order_source, COUNT(*) AS cnt FROM orders WHERE placed_at >= ? AND status NOT IN ('rejected') GROUP BY order_source");
        $srcStmt->execute([$week1Start]);
        $sources = $srcStmt->fetchAll();
    }

    // Active deals this week
    $dealsRan = [];
    try {
        $dealStmt = db()->query("SELECT name FROM deals WHERE active=1 LIMIT 5");
        $dealsRan = $dealStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {}

    $storeName = $s['store_name'] ?? 'this restaurant';

} catch (Exception $e) {
    echo json_encode(['error' => 'db_error', 'message' => $e->getMessage()]); exit;
}

// ── Build context for Claude ──────────────────────────────
$revenueChange = $lastWeek['revenue'] > 0
    ? round((($thisWeek['revenue'] - $lastWeek['revenue']) / $lastWeek['revenue']) * 100, 1)
    : null;
$ordersChange  = $lastWeek['orders'] > 0
    ? round((($thisWeek['orders'] - $lastWeek['orders']) / $lastWeek['orders']) * 100, 1)
    : null;

$top3Text = !empty($top3)
    ? implode(', ', array_map(fn($i) => $i['item_name'].' ('.$i['total_sold'].' sold)', $top3))
    : 'no data';

$sourceText = !empty($sources)
    ? implode(', ', array_map(fn($s) => $s['order_source'].': '.$s['cnt'], $sources))
    : 'not tracked';

$peakText = '';
if ($busiest)  $peakText .= $busiest['day_name'];
if ($peakHour) $peakText .= ' around '.date('g A', mktime($peakHour['hr'], 0, 0));

$dealsText = !empty($dealsRan) ? implode(', ', $dealsRan) : 'none';

$prompt = "You are a restaurant business analyst for {$storeName}, a food ordering business in Pakistan.

Here is this week's performance data (last 7 days):
- Orders: {$thisWeek['orders']}" . ($ordersChange !== null ? " ({$ordersChange}% vs last week)" : '') . "
- Revenue: Rs " . number_format($thisWeek['revenue']) . ($revenueChange !== null ? " ({$revenueChange}% vs last week)" : '') . "
- Average order value: Rs " . number_format($thisWeek['avg_order']) . "
- Top 3 items: {$top3Text}
- Busiest time: {$peakText}
- Order sources: {$sourceText}
- Active deals/offers: {$dealsText}

Write a weekly insight summary in exactly 3 short, specific, actionable sentences:
1. Overall performance (mention the key metric change — revenue or orders).
2. A specific observation about what's working (top item or peak time).
3. One concrete, actionable suggestion the owner can act on this week.

Keep it concise, positive but honest, and relevant to a Pakistani food business. Do not use bullet points — write as flowing prose. Do not start with 'Here is' or similar preamble.";

// ── Call Claude API ───────────────────────────────────────
$payload = json_encode([
    'model'      => 'claude-sonnet-4-6',
    'max_tokens' => 300,
    'messages'   => [['role' => 'user', 'content' => $prompt]],
]);

$ch = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'x-api-key: ' . CLAUDE_API_KEY,
        'anthropic-version: 2023-06-01',
    ],
    CURLOPT_TIMEOUT        => 30,
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

if ($curlErr) {
    echo json_encode(['error' => 'curl_error', 'message' => $curlErr]); exit;
}
if ($httpCode !== 200) {
    echo json_encode(['error' => 'api_error', 'code' => $httpCode, 'response' => $response]); exit;
}

$data    = json_decode($response, true);
$insight = trim($data['content'][0]['text'] ?? '');

if (empty($insight)) {
    echo json_encode(['error' => 'empty_response']); exit;
}

// ── Store insight in settings table ──────────────────────
$genAt = date('Y-m-d H:i:s');
$db = db();
foreach ([
    'ai_insight_text'         => $insight,
    'ai_insight_generated_at' => $genAt,
] as $key => $val) {
    $db->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?')
       ->execute([$key, $val, $val]);
}

echo json_encode([
    'success'      => true,
    'insight'      => $insight,
    'generated_at' => $genAt,
    'formatted_at' => date('D d M Y, g:i A', strtotime($genAt)),
]);
