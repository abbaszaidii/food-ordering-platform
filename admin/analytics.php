<?php
$activePage = 'analytics';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

// ── Load settings + branch list ───────────────────────────
$st = settings();
$aiInsight     = $st['ai_insight_text']         ?? '';
$aiGeneratedAt = $st['ai_insight_generated_at'] ?? '';
$aiConfigured  = defined('CLAUDE_API_KEY') && CLAUDE_API_KEY !== 'sk-ant-YOUR-KEY-HERE' && CLAUDE_API_KEY !== '';
$canGenAI      = !$aiGeneratedAt || (time()-strtotime($aiGeneratedAt))/86400 >= 7;
$aiNextDate    = $aiGeneratedAt ? date('D d M Y', strtotime($aiGeneratedAt)+7*86400) : '';

$anaLastGen   = $st['analytics_last_generated']      ?? '';
$anaLastFrom  = $st['analytics_last_generated_from'] ?? '';
$anaLastTo    = $st['analytics_last_generated_to']   ?? '';
$anaLastBr    = $st['analytics_last_branch_id']      ?? '';
$canRefreshAna = !$anaLastGen || (time()-strtotime($anaLastGen))/3600 >= 24;
$anaNextRefresh = $anaLastGen ? date('D d M \a\t g:i A', strtotime($anaLastGen)+86400) : '';

$branches = [];
try {
    require_once '../config/branches_helper.php';
    $branches = isMultiBranchEnabled() ? getActiveBranches() : [];
} catch (Exception $e) {}

// ── Default date range = last 7 days ─────────────────────
$dateFrom = date('Y-m-d', strtotime('-7 days'));
$dateTo   = date('Y-m-d');

// ── Load latest snapshot ──────────────────────────────────
$snap = null;
try {
    $stmt = db()->prepare("SELECT * FROM analytics_snapshots ORDER BY generated_at DESC LIMIT 1");
    $stmt->execute();
    $snap = $stmt->fetch() ?: null;
} catch (Exception $e) {}

// Decode JSON blobs
$topItems      = $snap ? (json_decode($snap['top_items_json']      ?? '[]', true) ?? []) : [];
$sources       = $snap ? (json_decode($snap['order_sources_json']  ?? '[]', true) ?? []) : [];
$heatmap       = $snap ? (json_decode($snap['peak_hours_json']     ?? '[]', true) ?? []) : [];
$revTrend      = $snap ? (json_decode($snap['revenue_trend_json']  ?? '{}', true) ?? []) : [];
$dealPerf      = $snap ? (json_decode($snap['deal_performance_json']?? '[]', true) ?? []) : [];
$cashierPerf   = $snap ? (json_decode($snap['cashier_perf_json']   ?? '[]', true) ?? []) : [];
$branchPerf    = $snap ? (json_decode($snap['branch_perf_json']    ?? '[]', true) ?? []) : [];
$statusBreak   = $snap ? (json_decode($snap['status_breakdown_json']?? '[]', true) ?? []) : [];
$healthBreak   = $snap ? (json_decode($snap['health_breakdown_json']?? '{}', true) ?? []) : [];

$hasData = $snap !== null;

require '_layout.php';
?>
<style>
/* ── Analytics Layout ──────────────────────────────────── */
@media print {
  /* ── Hide all UI chrome ─────────────────────────────────── */
  .admin-sidebar, .admin-nav, .sidebar, nav, .nav,
  .ana-header, .ana-kpis, .export-bar, .freshness-bar,
  .compare-toggle, button, .btn-p, .btn-g,
  #insightRefreshBtn, .bib-change, #branchFilter,
  .chart-title > div, /* hide action buttons inside card titles */
  #aiInsightContent > div:last-child /* hide timestamp */ {
    display: none !important;
  }

  /* ── Reset body/layout ───────────────────────────────────── */
  *, *::before, *::after { box-shadow: none !important; }
  body, html { height: auto !important; overflow: visible !important; background: #fff !important; margin: 0 !important; }
  .admin-wrap, .admin-content, .main-content, .content-area {
    margin: 0 !important; padding: 0 !important; width: 100% !important; display: block !important;
  }
  .ana-wrap   { display: block !important; height: auto !important; overflow: visible !important; }
  .ana-scroll { overflow: visible !important; height: auto !important; padding: 0 !important; }

  /* ── Page setup ──────────────────────────────────────────── */
  @page { margin: 12mm 15mm; size: A4 portrait; }
  @page :first { margin-top: 20mm; }

  /* ── Report cover: KPI summary on page 1 ────────────────── */
  .print-cover {
    display: block !important;
    page-break-after: always;
    padding: 20px 0;
  }
  .print-cover h1 { font-size: 22px; font-weight: 700; margin-bottom: 4px; }
  .print-cover p  { font-size: 13px; color: #666; margin-bottom: 20px; }
  .print-kpi-grid {
    display: grid !important;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    margin-bottom: 20px;
  }
  .print-kpi-box {
    border: 1px solid #ddd;
    border-radius: 8px;
    padding: 12px 16px;
    text-align: center;
  }
  .print-kpi-label { font-size: 11px; color: #666; text-transform: uppercase; letter-spacing: .05em; }
  .print-kpi-val   { font-size: 22px; font-weight: 700; margin: 4px 0; }
  .print-kpi-sub   { font-size: 11px; color: #888; }

  /* ── Each chart card = its own page ─────────────────────── */
  .chart-card {
    display: block !important;
    page-break-before: always !important;
    page-break-inside: avoid !important;
    border: none !important;
    margin: 0 !important;
    padding: 0 !important;
    width: 100% !important;
    max-width: 100% !important;
  }

  /* First card (AI insight) starts after cover */
  .chart-card:first-of-type { page-break-before: always !important; }

  /* ── Card title styling for print ───────────────────────── */
  .chart-title {
    font-size: 16px !important;
    font-weight: 700 !important;
    margin-bottom: 8px !important;
    padding-bottom: 8px !important;
    border-bottom: 2px solid #333 !important;
  }
  .chart-sub { font-size: 12px !important; color: #666 !important; margin-bottom: 16px !important; }

  /* ── Grid: each card full width (not side by side) ──────── */
  .chart-grid, .chart-grid-2, .chart-grid-3 {
    display: block !important;
    grid-template-columns: 1fr !important;
  }

  /* ── Charts: full width, reasonable height ───────────────── */
  canvas {
    max-width: 100% !important;
    height: 280px !important;
  }

  /* ── Heatmap: show as table instead of grid ─────────────── */
  .heatmap-wrap { overflow: visible !important; }
  .heatmap { min-width: unset !important; gap: 1px !important; }
  .hm-cell { height: 14px !important; }
  .hm-hour { font-size: 7px !important; }
  .hm-label { font-size: 8px !important; }

  /* ── Order sources: show legend below donut ─────────────── */
  #sourcesChart { display: block !important; margin: 0 auto 16px !important; width: 200px !important; height: 200px !important; }
  #sourcesLegend { display: block !important; font-size: 12px !important; }
  div:has(#sourcesChart) { flex-direction: column !important; align-items: center !important; }

  /* ── Health breakdown: full width grid ───────────────────── */
  .health-bar-wrap + div,
  div[style*="grid-template-columns: repeat(3"] {
    grid-template-columns: repeat(2, 1fr) !important;
  }

  /* ── Tables ──────────────────────────────────────────────── */
  .ana-table { width: 100% !important; font-size: 12px !important; }
  .ana-table th { background: #f0f0f0 !important; color: #000 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .ana-table tr:nth-child(even) td { background: #fafafa !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }

  /* ── KPI row: hidden (replaced by print-cover) ───────────── */
  .ana-kpis { display: none !important; }

  /* ── Colours must print ──────────────────────────────────── */
  * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
}

.ana-wrap{display:flex;flex-direction:column;height:calc(100vh - 56px);overflow:hidden}
.ana-header{flex-shrink:0;background:var(--bg2);border-bottom:1px solid var(--border);padding:10px 20px}
.ana-kpis{flex-shrink:0;padding:12px 20px;background:var(--bg2);border-bottom:1px solid var(--border);display:grid;grid-template-columns:repeat(5,1fr);gap:10px}
.ana-scroll{flex:1;overflow-y:auto;padding:16px 20px}
.ana-scroll::-webkit-scrollbar{width:6px}
.ana-scroll::-webkit-scrollbar-track{background:var(--bg3)}
.ana-scroll::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px}

/* Date range */
.dr-chips{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.dr-chip{padding:5px 13px;border-radius:20px;font-size:12px;font-weight:600;cursor:pointer;border:1.5px solid var(--border);background:#fff;color:var(--text2);transition:.15s}
.dr-chip:hover,.dr-chip.active{background:var(--primary);border-color:var(--primary);color:#fff}
.dr-custom{display:none;align-items:center;gap:6px;margin-left:4px}
.dr-custom.show{display:flex}
.dr-custom input{padding:5px 10px;border:1.5px solid var(--border);border-radius:8px;font-size:12px;outline:none}

/* KPI cards */
.kpi{background:#fff;border:1px solid var(--border);border-radius:10px;padding:12px 14px}
.kpi-label{font-size:11px;font-weight:600;color:var(--text3);text-transform:uppercase;letter-spacing:.05em;margin-bottom:4px}
.kpi-val{font-size:20px;font-weight:700;color:var(--text);margin-bottom:3px}
.kpi-change{font-size:11.5px;font-weight:600;display:flex;align-items:center;gap:3px}
.kpi-up{color:var(--st-good)}.kpi-down{color:var(--st-bad)}.kpi-flat{color:var(--text3)}
.health-ring{width:52px;height:52px;position:relative;flex-shrink:0}
.health-ring svg{width:52px;height:52px;transform:rotate(-90deg)}
.health-ring-num{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700}

/* Charts grid */
.chart-grid{display:grid;gap:14px}
.chart-grid-2{grid-template-columns:1fr 1fr}
.chart-grid-3{grid-template-columns:1fr 1fr 1fr}
.chart-card{background:#fff;border:1px solid var(--border);border-radius:10px;padding:16px}
.chart-title{font-size:13px;font-weight:700;color:var(--text);margin-bottom:3px;display:flex;align-items:center;justify-content:space-between}
.chart-sub{font-size:11.5px;color:var(--text3);margin-bottom:12px}
.compare-toggle{display:flex;align-items:center;gap:5px;font-size:11px;color:var(--text3);cursor:pointer;font-weight:600}
.compare-toggle input{accent-color:var(--primary)}

/* Heatmap */
.heatmap-wrap{overflow-x:auto}
.heatmap{display:grid;grid-template-columns:40px repeat(24,1fr);gap:2px;font-size:9px;min-width:600px}
.hm-cell{height:18px;border-radius:2px;background:var(--bg3)}
.hm-label{display:flex;align-items:center;font-size:10px;color:var(--text3);font-weight:500}
.hm-hour{text-align:center;color:var(--text3);font-size:9px;padding:2px 0}

/* Tables */
.ana-table{width:100%;font-size:12.5px;border-collapse:collapse}
.ana-table th{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--text3);padding:6px 10px;text-align:left;border-bottom:2px solid var(--border)}
.ana-table td{padding:8px 10px;border-bottom:1px solid var(--border)}
.ana-table tr:last-child td{border-bottom:none}
.ana-table tr:hover td{background:var(--bg3)}

/* Freshness bar */
.freshness-bar{background:var(--bluel);border:1px solid var(--border);border-radius:8px;padding:8px 14px;font-size:12px;display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:12px}

/* Health breakdown */
.health-bar-wrap{margin-bottom:6px}
.health-bar-label{display:flex;justify-content:space-between;font-size:11px;margin-bottom:2px;color:var(--text2)}
.health-bar-track{height:6px;background:var(--bg3);border-radius:3px;overflow:hidden}
.health-bar-fill{height:100%;border-radius:3px;transition:.6s}

/* No data */
.no-data{text-align:center;padding:40px 20px;color:var(--text3)}
.no-data-icon{font-size:36px;margin-bottom:10px}

/* Export */
.export-bar{background:var(--bg3);border-radius:10px;padding:12px 16px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:4px}
</style>

<div class="ana-wrap">

  <!-- ── STICKY HEADER: controls ──────────────────────── -->
  <div class="ana-header">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <h2 class="pg-h">Analytics</h2>
        <div style="font-size:11.5px;color:var(--text3);margin-top:1px">Pre-computed snapshots · <?= $hasData ? 'Last generated: '.date('D d M, g:i A', strtotime($snap['generated_at'])) : 'No data yet' ?></div>
      </div>

      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <!-- Date range chips -->
        <div class="dr-chips" id="drChips">
          <div class="dr-chip active" data-range="7" onclick="setRange(this,7)">Last 7 Days</div>
          <div class="dr-chip" data-range="30" onclick="setRange(this,30)">Last 30 Days</div>
          <div class="dr-chip" data-range="90" onclick="setRange(this,90)">Last 90 Days</div>
          <div class="dr-chip" data-range="0" onclick="toggleCustom(this)">Custom ▾</div>
          <div class="dr-custom" id="drCustom">
            <input type="date" id="drFrom" value="<?= $dateFrom ?>">
            <span style="color:var(--text3);font-size:12px">to</span>
            <input type="date" id="drTo" value="<?= $dateTo ?>">
          </div>
        </div>

        <!-- Branch filter -->
        <?php if (!empty($branches)): ?>
        <select id="branchFilter" class="fi" style="font-size:12px;padding:6px 10px;width:auto;border-radius:8px" onchange="onBranchChange()">
          <option value="">All Branches</option>
          <?php foreach ($branches as $b): ?>
            <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>

        <!-- Refresh button -->
        <?php if ($canRefreshAna): ?>
          <button id="refreshBtn" onclick="generateAnalytics(false)"
            style="padding:7px 16px;background:var(--primary);color:#fff;border:none;border-radius:8px;font-size:12.5px;font-weight:700;cursor:pointer">
            <?= $hasData ? 'Refresh' : 'Generate' ?> Analytics
          </button>
        <?php else: ?>
          <div style="display:flex;gap:6px;align-items:center">
            <button disabled style="padding:7px 16px;background:var(--bg3);color:var(--text3);border:1px solid var(--border);border-radius:8px;font-size:12px;cursor:not-allowed">
              Next: <?= $anaNextRefresh ?>
            </button>
            <button onclick="generateAnalytics(true)" style="padding:7px 10px;border:1px solid var(--border);border-radius:8px;font-size:12px;cursor:pointer;background:#fff;color:var(--text3)" title="Force refresh">↺</button>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- ── STICKY KPI CARDS ─────────────────────────────── -->
  <div class="ana-kpis" id="kpiRow">
    <?php
    function pctChange($curr, $prev): string {
        if ($prev <= 0) return '';
        $pct = (($curr - $prev) / $prev) * 100;
        $cls = $pct > 0 ? 'kpi-up' : ($pct < 0 ? 'kpi-down' : 'kpi-flat');
        $arrow = $pct > 0 ? '↑' : ($pct < 0 ? '↓' : '→');
        return "<span class='kpi-change {$cls}'>{$arrow} " . abs(round($pct, 1)) . "% vs prev</span>";
    }
    $hs = $snap['health_score'] ?? 0;
    $hsColor = $hs >= 80 ? 'var(--st-good)' : ($hs >= 50 ? '#e8a020' : 'var(--st-bad)');
    $hsBg    = $hs >= 80 ? '#e8f8e8' : ($hs >= 50 ? '#fff8e8' : 'var(--st-bad-soft)');
    $hsCirc  = round(($hs/100)*138, 1);
    ?>
    <div class="kpi">
      <div class="kpi-label">Revenue</div>
      <div class="kpi-val" style="color:var(--primary)">Rs <?= $hasData ? number_format($snap['total_revenue']) : '—' ?></div>
      <?= $hasData ? pctChange($snap['total_revenue'], $snap['prev_revenue']) : '<span class="kpi-change kpi-flat">No data</span>' ?>
    </div>
    <div class="kpi">
      <div class="kpi-label">Orders</div>
      <div class="kpi-val"><?= $hasData ? number_format($snap['total_orders']) : '—' ?></div>
      <?= $hasData ? pctChange($snap['total_orders'], $snap['prev_orders']) : '<span class="kpi-change kpi-flat">No data</span>' ?>
    </div>
    <div class="kpi">
      <div class="kpi-label">Avg Order</div>
      <div class="kpi-val">Rs <?= $hasData ? number_format($snap['avg_order_value']) : '—' ?></div>
      <span class="kpi-change kpi-flat"><?= $hasData ? 'per order' : '' ?></span>
    </div>
    <div class="kpi">
      <div class="kpi-label">New Customers</div>
      <div class="kpi-val"><?= $hasData ? $snap['new_customers'] : '—' ?></div>
      <?= $hasData ? pctChange($snap['new_customers'], $snap['prev_customers']) : '<span class="kpi-change kpi-flat">No data</span>' ?>
    </div>
    <div class="kpi" style="display:flex;align-items:center;gap:12px">
      <div style="flex:1">
        <div class="kpi-label">Health Score</div>
        <div class="kpi-val" style="color:<?= $hsColor ?>"><?= $hs ?><span style="font-size:13px;font-weight:500;color:var(--text3)">/100</span></div>
        <span class="kpi-change" style="color:<?= $hsColor ?>"><?= $hs >= 80 ? 'Great' : ($hs >= 50 ? 'Average' : 'Needs work') ?></span>
      </div>
      <?php if ($hasData): ?>
      <div class="health-ring">
        <svg viewBox="0 0 46 46"><circle cx="23" cy="23" r="22" fill="none" stroke="var(--bg3)" stroke-width="4"/>
          <circle cx="23" cy="23" r="22" fill="none" stroke="<?= $hsColor ?>" stroke-width="4"
            stroke-dasharray="<?= $hsCirc ?> 138" stroke-linecap="round"/>
        </svg>
        <div class="health-ring-num" style="color:<?= $hsColor ?>"><?= $hs ?></div>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ── PRINT COVER (hidden on screen, shows on print) ─── -->
  <div class="print-cover" style="display:none">
    <h1 id="printTitle">Analytics Report</h1>
    <p id="printPeriod"></p>
    <?php if ($hasData): ?>
    <div class="print-kpi-grid">
      <div class="print-kpi-box">
        <div class="print-kpi-label">Total Revenue</div>
        <div class="print-kpi-val">Rs <?= number_format($snap['total_revenue']) ?></div>
        <div class="print-kpi-sub"><?php $rc = $snap['prev_revenue'] > 0 ? round(($snap['total_revenue']-$snap['prev_revenue'])/$snap['prev_revenue']*100,1) : 0; echo ($rc >= 0 ? '↑' : '↓').abs($rc).'% vs prev period'; ?></div>
      </div>
      <div class="print-kpi-box">
        <div class="print-kpi-label">Total Orders</div>
        <div class="print-kpi-val"><?= number_format($snap['total_orders']) ?></div>
        <div class="print-kpi-sub"><?php $oc = $snap['prev_orders'] > 0 ? round(($snap['total_orders']-$snap['prev_orders'])/$snap['prev_orders']*100,1) : 0; echo ($oc >= 0 ? '↑' : '↓').abs($oc).'% vs prev period'; ?></div>
      </div>
      <div class="print-kpi-box">
        <div class="print-kpi-label">Avg Order Value</div>
        <div class="print-kpi-val">Rs <?= number_format($snap['avg_order_value']) ?></div>
        <div class="print-kpi-sub">per order</div>
      </div>
      <div class="print-kpi-box">
        <div class="print-kpi-label">New Customers</div>
        <div class="print-kpi-val"><?= $snap['new_customers'] ?></div>
        <div class="print-kpi-sub">this period</div>
      </div>
      <div class="print-kpi-box">
        <div class="print-kpi-label">Returning Customers</div>
        <div class="print-kpi-val"><?= $snap['returning_customers'] ?></div>
        <div class="print-kpi-sub">this period</div>
      </div>
      <div class="print-kpi-box">
        <div class="print-kpi-label">Health Score</div>
        <div class="print-kpi-val" style="color:<?= $hsColor ?>"><?= $hs ?>/100</div>
        <div class="print-kpi-sub"><?= $hs >= 80 ? 'Great' : ($hs >= 50 ? 'Average' : 'Needs work') ?></div>
      </div>
    </div>
    <p style="font-size:12px;color:#666;margin-top:16px;border-top:1px solid #eee;padding-top:12px">
      Generated: <?= date('D d M Y \a\t g:i A', strtotime($snap['generated_at'])) ?> &nbsp;·&nbsp;
      Period: <?= date('d M Y', strtotime($snap['date_from'])) ?> – <?= date('d M Y', strtotime($snap['date_to'])) ?>
    </p>
    <?php endif; ?>
  </div>

  <!-- ── SCROLLABLE INSIGHTS AREA ────────────────────── -->
  <div class="ana-scroll" id="anaScroll">

    <?php if (!$hasData): ?>
    <!-- No data state -->
    <div class="no-data" style="max-width:460px;margin:60px auto">
      <div class="no-data-icon"></div>
      <div style="font-size:16px;font-weight:700;margin-bottom:8px;color:var(--text)">No analytics yet</div>
      <div style="font-size:13.5px;margin-bottom:20px">Click <b>Generate Analytics</b> above to compute your first snapshot. It takes about 3 seconds.</div>
      <button onclick="generateAnalytics(false)" style="padding:11px 24px;background:var(--primary);color:#fff;border:none;border-radius:9px;font-size:14px;font-weight:700;cursor:pointer">
        Generate Analytics Now
      </button>
    </div>
    <?php else: ?>

    <!-- Freshness notice -->
    <div class="freshness-bar">
      <span style="color:var(--blue)">Data from <?= date('d M Y', strtotime($snap['date_from'])) ?> to <?= date('d M Y', strtotime($snap['date_to'])) ?> · Generated <?= date('D d M, g:i A', strtotime($snap['generated_at'])) ?></span>
      <?php if (!$canRefreshAna): ?>
        <span style="color:var(--text3);font-size:11.5px">Analytics refresh every 24 hours · Next: <b><?= $anaNextRefresh ?></b></span>
      <?php endif; ?>
    </div>

    <!-- ── AI INSIGHT ─────────────────────────────── -->
    <div class="chart-card" style="margin-bottom:14px;border-left:4px solid var(--primary)">
      <div class="chart-title">
        AI Weekly Insight
        <div style="display:flex;gap:7px">
          <?php if ($aiInsight): ?>
            <button onclick="shareInsightWhatsApp()" style="padding:5px 11px;border:1px solid #25D366;border-radius:6px;font-size:11.5px;font-weight:600;cursor:pointer;background:#e8fff1;color:var(--st-good)">WhatsApp</button>
            <button onclick="copyInsight()" style="padding:5px 11px;border:1px solid var(--border);border-radius:6px;font-size:11.5px;font-weight:600;cursor:pointer;background:var(--bg3);color:var(--text2)">Copy</button>
          <?php endif; ?>
          <?php if ($aiConfigured): ?>
            <?php if ($canGenAI): ?>
              <button onclick="generateAIInsight(false)" style="padding:5px 12px;background:var(--primary);color:#fff;border:none;border-radius:6px;font-size:11.5px;font-weight:700;cursor:pointer">
                <?= $aiInsight ? 'Refresh' : 'Generate' ?>
              </button>
            <?php else: ?>
              <button disabled title="Next: <?= $aiNextDate ?>" style="padding:5px 12px;background:var(--bg3);color:var(--text3);border:1px solid var(--border);border-radius:6px;font-size:11.5px;cursor:not-allowed">
                <?= $aiNextDate ?>
              </button>
              <button onclick="generateAIInsight(true)" style="padding:5px 10px;border:1px solid var(--border);border-radius:6px;font-size:11px;cursor:pointer;background:#fff;color:var(--text3)" title="Force">↺</button>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div id="aiInsightContent">
        <?php if (!$aiConfigured): ?>
          <div style="background:var(--gl);border:1px solid var(--tk-rule);border-radius:8px;padding:12px;font-size:12.5px;color:#7a5c00">Add Claude API key to <code>config/db.php</code> to enable AI insights.</div>
        <?php elseif ($aiInsight): ?>
          <div id="aiInsightText" style="font-size:13.5px;line-height:1.8;color:var(--text);background:var(--bg3);border-radius:8px;padding:14px 16px"><?= htmlspecialchars($aiInsight) ?></div>
          <div style="margin-top:6px;font-size:11px;color:var(--text3)">Generated <?= date('D d M Y \a\t g:i A', strtotime($aiGeneratedAt)) ?></div>
        <?php else: ?>
          <div style="background:var(--bg3);border-radius:8px;padding:16px;text-align:center;color:var(--text3);font-size:13px">Click <b>Generate</b> to create your first AI insight.</div>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── REVENUE TREND + PEAK HOURS ─────────────── -->
    <div class="chart-grid chart-grid-2" style="margin-bottom:14px">
      <div class="chart-card">
        <div class="chart-title">
          Revenue Trend
          <label class="compare-toggle"><input type="checkbox" id="compareToggle" onchange="toggleCompare()"> Compare previous</label>
        </div>
        <div class="chart-sub">Daily revenue for selected period</div>
        <canvas id="revChart" height="160"></canvas>
      </div>
      <div class="chart-card">
        <div class="chart-title">Peak Hours</div>
        <div class="chart-sub">Order volume by day × hour (darker = busier)</div>
        <div class="heatmap-wrap">
          <div class="heatmap" id="heatmapGrid"></div>
        </div>
      </div>
    </div>

    <!-- ── TOP ITEMS + ORDER SOURCES ──────────────── -->
    <div class="chart-grid chart-grid-2" style="margin-bottom:14px">
      <div class="chart-card">
        <div class="chart-title">Top Items This Period</div>
        <div class="chart-sub">By revenue · growth vs previous period</div>
        <canvas id="topItemsChart" height="200"></canvas>
      </div>
      <div class="chart-card">
        <div class="chart-title">Order Sources</div>
        <div class="chart-sub">Revenue contribution per channel</div>
        <div style="display:flex;align-items:center;gap:16px">
          <canvas id="sourcesChart" width="160" height="160" style="flex-shrink:0"></canvas>
          <div id="sourcesLegend" style="flex:1;font-size:12px"></div>
        </div>
      </div>
    </div>

    <!-- ── NEW vs RETURNING + DEAL PERFORMANCE ────── -->
    <div class="chart-grid chart-grid-2" style="margin-bottom:14px">
      <div class="chart-card">
        <div class="chart-title">Customer Retention</div>
        <div class="chart-sub">New vs returning customers this period</div>
        <canvas id="retentionChart" height="180"></canvas>
        <div style="margin-top:10px;font-size:12px;color:var(--text2);background:var(--bg3);border-radius:7px;padding:8px 12px">
          Retention rate: <b style="color:var(--primary)"><?= $hasData ? round($snap['returning_customers']/max(1,$snap['new_customers']+$snap['returning_customers'])*100,1).'%' : '—' ?></b>
          &nbsp;·&nbsp; Returning: <b><?= $snap['returning_customers'] ?? '—' ?></b> &nbsp;·&nbsp; New: <b><?= $snap['new_customers'] ?? '—' ?></b>
        </div>
      </div>
      <div class="chart-card">
        <div class="chart-title">Deal Performance</div>
        <div class="chart-sub">Discount-based orders this period</div>
        <?php if (!empty($dealPerf)): ?>
        <table class="ana-table">
          <thead><tr><th>Deal</th><th>Uses</th><th>Revenue</th><th>Discount</th></tr></thead>
          <tbody>
            <?php foreach ($dealPerf as $d): ?>
              <tr>
                <td style="font-weight:600"><?= htmlspecialchars($d['name']) ?></td>
                <td><?= $d['uses'] ?></td>
                <td>Rs <?= number_format($d['revenue']) ?></td>
                <td style="color:var(--primary)">-Rs <?= number_format($d['discount']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php else: ?>
          <div class="no-data" style="padding:20px"><div class="no-data-icon" style="font-size:24px"></div><div>No deal data for this period</div></div>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── HEALTH SCORE BREAKDOWN ─────────────────── -->
    <div class="chart-card" style="margin-bottom:14px">
      <div class="chart-title">Health Score Breakdown <span style="font-size:18px;font-weight:700;color:<?= $hsColor ?>"><?= $hs ?>/100</span></div>
      <div class="chart-sub">What's driving your business health score this period</div>
      <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px">
        <?php foreach ($healthBreak as $k => $h): ?>
          <?php $pct = $h['max'] > 0 ? round($h['points']/$h['max']*100) : 0;
                $fc  = $pct >= 80 ? 'var(--st-good)' : ($pct >= 50 ? '#e8a020' : 'var(--st-bad)'); ?>
          <div style="background:var(--bg3);border-radius:8px;padding:10px 12px">
            <div style="font-size:11.5px;font-weight:600;color:var(--text2);margin-bottom:6px"><?= $h['label'] ?></div>
            <div class="health-bar-track"><div class="health-bar-fill" style="width:<?= $pct ?>%;background:<?= $fc ?>"></div></div>
            <div style="display:flex;justify-content:space-between;margin-top:4px;font-size:11px">
              <span style="color:<?= $fc ?>;font-weight:600"><?= $h['points'] ?>/<?= $h['max'] ?> pts</span>
              <?php if (isset($h['pct_change'])): ?>
                <span style="color:var(--text3)"><?= $h['pct_change'] >= 0 ? '↑' : '↓' ?><?= abs($h['pct_change']) ?>%</span>
              <?php elseif (isset($h['rate'])): ?>
                <span style="color:var(--text3)"><?= $h['rate'] ?>%</span>
              <?php elseif (isset($h['count'])): ?>
                <span style="color:var(--text3)"><?= $h['count'] ?> new</span>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- ── ORDER STATUS BREAKDOWN ─────────────────── -->
    <?php if (!empty($statusBreak)): ?>
    <div class="chart-card" style="margin-bottom:14px">
      <div class="chart-title">Order Status Breakdown</div>
      <div class="chart-sub">Distribution of order outcomes for the selected period</div>
      <canvas id="statusChart" height="120"></canvas>
    </div>
    <?php endif; ?>

    <!-- ── CASHIER PERFORMANCE ─────────────────────── -->
    <?php if (!empty($cashierPerf)): ?>
    <div class="chart-card" style="margin-bottom:14px">
      <div class="chart-title">Cashier Performance <span style="font-size:11px;color:var(--text3);font-weight:500">Admin only</span></div>
      <div class="chart-sub">Orders and revenue handled per cashier this period</div>
      <table class="ana-table">
        <thead><tr><th>Cashier</th><th>Branch</th><th>Orders</th><th>Revenue</th><th>Avg Order</th></tr></thead>
        <tbody>
          <?php foreach ($cashierPerf as $c): ?>
          <tr>
            <td style="font-weight:600"><?= htmlspecialchars($c['name']) ?></td>
            <td><span style="font-size:11px;background:var(--bluel);color:var(--blue);padding:2px 8px;border-radius:8px"><?= htmlspecialchars($c['branch']) ?></span></td>
            <td><?= $c['orders'] ?></td>
            <td>Rs <?= number_format($c['revenue']) ?></td>
            <td>Rs <?= number_format($c['avg_order']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <!-- ── BRANCH PERFORMANCE ──────────────────────── -->
    <?php if (!empty($branchPerf) && count($branchPerf) > 1): ?>
    <div class="chart-card" style="margin-bottom:14px">
      <div class="chart-title">Branch Performance</div>
      <div class="chart-sub">Orders and revenue per branch this period</div>
      <canvas id="branchChart" height="120"></canvas>
    </div>
    <?php endif; ?>

    <!-- ── EXPORT BAR ───────────────────────────────── -->
    <div class="export-bar">
      <span style="font-size:12.5px;font-weight:600;color:var(--text2)">Export:</span>
      <button onclick="exportAllExcel()" style="padding:7px 14px;background:var(--green);color:#fff;border:none;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer">All → Excel</button>
      <button onclick="exportCSV('top_items')" style="padding:7px 12px;background:#fff;border:1px solid var(--border);border-radius:7px;font-size:12px;cursor:pointer">Top Items CSV</button>
      <button onclick="exportCSV('sources')" style="padding:7px 12px;background:#fff;border:1px solid var(--border);border-radius:7px;font-size:12px;cursor:pointer">Sources CSV</button>
      <button onclick="exportCSV('cashiers')" style="padding:7px 12px;background:#fff;border:1px solid var(--border);border-radius:7px;font-size:12px;cursor:pointer">Cashiers CSV</button>
      <button onclick="printReport()" style="padding:7px 12px;background:#fff;border:1px solid var(--border);border-radius:7px;font-size:12px;cursor:pointer">Print Report</button>
    </div>

    <?php endif; // hasData ?>
  </div><!-- end ana-scroll -->
</div><!-- end ana-wrap -->

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
const INK = getComputedStyle(document.documentElement).getPropertyValue("--brand-ink").trim() || "#14666b";
const inkA = a => INK + Math.round(a * 255).toString(16).padStart(2, "0");
// ── Data from PHP ─────────────────────────────────────────
const SNAP = <?= json_encode($snap ? [
  'top_items'    => $topItems,
  'sources'      => $sources,
  'heatmap'      => $heatmap,
  'rev_trend'    => $revTrend,
  'deal_perf'    => $dealPerf,
  'cashier_perf' => $cashierPerf,
  'branch_perf'  => $branchPerf,
  'status_break' => $statusBreak,
  'health_break' => $healthBreak,
  'health_score' => $snap['health_score'],
  'summary'      => [
    'total_revenue'    => $snap['total_revenue'],
    'total_orders'     => $snap['total_orders'],
    'new_customers'    => $snap['new_customers'],
    'returning'        => $snap['returning_customers'],
    'avg_order'        => $snap['avg_order_value'],
    'prev_revenue'     => $snap['prev_revenue'],
    'prev_orders'      => $snap['prev_orders'],
    'date_from'        => $snap['date_from'],
    'date_to'          => $snap['date_to'],
    'generated_at'     => $snap['generated_at'],
  ],
] : null) ?>;

const HAS_DATA = <?= $hasData ? 'true' : 'false' ?>;

// ── Date range ────────────────────────────────────────────
let currentFrom = '<?= $dateFrom ?>';
let currentTo   = '<?= $dateTo ?>';
let currentBranch = '';

function setRange(el, days) {
  document.querySelectorAll('.dr-chip').forEach(c=>c.classList.remove('active'));
  el.classList.add('active');
  document.getElementById('drCustom').classList.remove('show');
  if (days > 0) {
    currentTo   = new Date().toISOString().slice(0,10);
    const from  = new Date(); from.setDate(from.getDate()-days);
    currentFrom = from.toISOString().slice(0,10);
    document.getElementById('drFrom').value = currentFrom;
    document.getElementById('drTo').value   = currentTo;
  }
}

function toggleCustom(el) {
  document.querySelectorAll('.dr-chip').forEach(c=>c.classList.remove('active'));
  el.classList.add('active');
  const wrap = document.getElementById('drCustom');
  wrap.classList.toggle('show');
}

document.getElementById('drFrom')?.addEventListener('change', e => { currentFrom = e.target.value; });
document.getElementById('drTo')?.addEventListener('change', e => { currentTo = e.target.value; });

function onBranchChange() {
  currentBranch = document.getElementById('branchFilter')?.value || '';
}

// ── Generate analytics ────────────────────────────────────
async function generateAnalytics(force) {
  if (force && !(await ffConfirm('This recalculates everything from your orders.', { title: 'Refresh analytics?', ok: 'Refresh' }))) return;
  const btn = document.getElementById('refreshBtn');
  if (btn) { btn.disabled=true; btn.textContent='Generating...'; }
  const scroll = document.getElementById('anaScroll');
  if (scroll) scroll.innerHTML = `<div class="no-data" style="margin-top:60px"><div class="no-data-icon"></div><div style="font-size:15px;font-weight:600;color:var(--text);margin-bottom:6px">Computing your analytics...</div><div style="font-size:13px">Reading orders, calculating metrics, building charts. Takes about 3 seconds.</div></div>`;

  fetch('generate_analytics.php', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: `date_from=${currentFrom}&date_to=${currentTo}&branch_id=${currentBranch}&force=${force?'1':'0'}`
  })
  .then(r => {
    if (!r.ok) throw new Error('HTTP '+r.status);
    return r.text();
  })
  .then(txt => {
    let d;
    try { d = JSON.parse(txt); }
    catch(e) { showToast('Server error: '+txt.substring(0,120)); if(btn){btn.disabled=false;btn.textContent='Refresh Analytics';} return; }
    if (d.error === 'Unauthorised') {
      showToast('Session expired — please refresh the page and try again');
      if (btn) { btn.disabled=false; btn.textContent='Refresh Analytics'; }
    } else if (d.cached) {
      showToast(`Snapshot is fresh — next refresh: ${d.next_refresh}`);
      if (btn) { btn.disabled=false; btn.textContent='Refresh Analytics'; }
    } else if (d.success) {
      showToast('Analytics generated!');
      setTimeout(()=>window.location.reload(), 800);
    } else {
      showToast('Error: '+(d.message||d.error||'Unknown error'));
      if (btn) { btn.disabled=false; btn.textContent='Refresh Analytics'; }
    }
  })
  .catch(e=>{ showToast('Network error: '+e.message); if(btn){btn.disabled=false;btn.textContent='Refresh Analytics';} });
}

// ── AI Insight ────────────────────────────────────────────
async function generateAIInsight(force) {
  if (force && !(await ffConfirm('This uses one of your AI reports.', { title: 'New AI insight?', ok: 'Generate' }))) return;
  const content = document.getElementById('aiInsightContent');
  content.innerHTML = '<div style="padding:16px;text-align:center;color:var(--text3);font-size:13px">Claude is analysing your data...</div>';
  fetch('generate_insights.php', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'force='+(force?'1':'0')})
  .then(r=>r.json())
  .then(d=>{
    if (d.success) {
      content.innerHTML = `<div id="aiInsightText" style="font-size:13.5px;line-height:1.8;color:var(--text);background:var(--bg3);border-radius:8px;padding:14px 16px">${escHtml(d.insight)}</div><div style="margin-top:6px;font-size:11px;color:var(--text3)">Generated ${d.formatted_at}</div>`;
    } else {
      content.innerHTML = `<div style="background:var(--st-bad-soft);border:1px solid var(--st-bad-soft);border-radius:8px;padding:12px;font-size:12.5px;color:#c00">${escHtml(d.error||'Error')}</div>`;
    }
  });
}

function copyInsight() {
  const el = document.getElementById('aiInsightText');
  if (!el) return;
  navigator.clipboard.writeText(el.textContent.trim()).then(()=>showToast('Copied!'));
}

function shareInsightWhatsApp() {
  const el = document.getElementById('aiInsightText');
  if (!el) return;
  const s = SNAP?.summary;
  const text = `📊 Weekly Business Insight\n\n${el.textContent.trim()}\n\n📈 Revenue: Rs ${s ? Number(s.total_revenue).toLocaleString() : '—'} · Orders: ${s?.total_orders||'—'}\nPowered by FoodFlow AI`;
  window.open('https://wa.me/?text='+encodeURIComponent(text), '_blank');
}

// ── Charts ────────────────────────────────────────────────
let revChart, topChart, srcChart, retChart, statChart, branchChart;

function initCharts() {
  if (!HAS_DATA || !SNAP) return;

  // Revenue trend
  const trend = SNAP.rev_trend?.current || [];
  const prevTrend = SNAP.rev_trend?.previous || [];
  const labels = trend.map(d => d.date.slice(5));
  const datasets = [{
    label: 'This Period',
    data: trend.map(d=>d.revenue),
    borderColor: INK, backgroundColor: inkA(.08),
    tension: .4, fill: true, pointRadius: 2,
  }];
  if (document.getElementById('compareToggle')?.checked && prevTrend.length) {
    datasets.push({label:'Previous Period',data:prevTrend.map(d=>d.revenue),borderColor:'#aaa',backgroundColor:'transparent',borderDash:[4,4],tension:.4,pointRadius:1});
  }
  if (revChart) revChart.destroy();
  revChart = new Chart(document.getElementById('revChart'), {
    type:'line', data:{labels, datasets},
    options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{ticks:{callback:v=>'Rs '+Number(v).toLocaleString()}}}}
  });

  // Top items
  const items = SNAP.top_items?.slice(0,7) || [];
  if (topChart) topChart.destroy();
  topChart = new Chart(document.getElementById('topItemsChart'), {
    type:'bar',
    data:{
      labels: items.map(i=>i.name.length>18?i.name.slice(0,16)+'…':i.name),
      datasets:[{label:'Revenue (Rs)',data:items.map(i=>i.revenue),backgroundColor:inkA(.75),borderRadius:5}]
    },
    options:{indexAxis:'y',responsive:true,plugins:{legend:{display:false}},scales:{x:{ticks:{callback:v=>'Rs '+Number(v).toLocaleString()}}}}
  });

  // Order sources donut
  const srcs = SNAP.sources || [];
  const srcLabels = {'online':'Online','walk_in':'Walk-in','whatsapp':'WhatsApp','foodpanda':'FoodPanda'};
  const srcColors = [INK,'#1a9ed4','#25D366','#d9006b','#8a1aa8'];
  if (srcChart) srcChart.destroy();
  if (srcs.length) {
    srcChart = new Chart(document.getElementById('sourcesChart'), {
      type:'doughnut',
      data:{labels:srcs.map(s=>srcLabels[s.source]||s.source),datasets:[{data:srcs.map(s=>s.revenue),backgroundColor:srcColors,borderWidth:0}]},
      options:{cutout:'68%',plugins:{legend:{display:false}},responsive:false}
    });
    const legend = document.getElementById('sourcesLegend');
    legend.innerHTML = srcs.map((s,i)=>`<div style="display:flex;justify-content:space-between;padding:3px 0;border-bottom:1px solid var(--border)"><span><span style="color:${srcColors[i]};font-weight:700">■</span> ${srcLabels[s.source]||s.source}</span><span style="font-weight:600">Rs ${Number(s.revenue).toLocaleString()}</span></div>`).join('');
  }

  // Retention
  const ret = SNAP.summary;
  if (retChart) retChart.destroy();
  retChart = new Chart(document.getElementById('retentionChart'), {
    type:'bar',
    data:{labels:['New Customers','Returning Customers'],datasets:[{data:[ret.new_customers,ret.returning],backgroundColor:['#1a9ed4',INK],borderRadius:6}]},
    options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true}}}
  });

  // Status breakdown
  if (SNAP.status_break?.length && document.getElementById('statusChart')) {
    const sColors = {pending:'#e8a020',preparing:'#1a9ed4',on_the_way:'#8a1aa8',delivered:'var(--st-good)',rejected:'var(--st-bad)'};
    if (statChart) statChart.destroy();
    statChart = new Chart(document.getElementById('statusChart'), {
      type:'bar',
      data:{labels:SNAP.status_break.map(s=>s.status),datasets:[{data:SNAP.status_break.map(s=>s.count),backgroundColor:SNAP.status_break.map(s=>sColors[s.status]||'#aaa'),borderRadius:5}]},
      options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true}}}
    });
  }

  // Branch performance
  if (SNAP.branch_perf?.length > 1 && document.getElementById('branchChart')) {
    if (branchChart) branchChart.destroy();
    branchChart = new Chart(document.getElementById('branchChart'), {
      type:'bar',
      data:{labels:SNAP.branch_perf.map(b=>b.name),datasets:[{label:'Revenue',data:SNAP.branch_perf.map(b=>b.revenue),backgroundColor:INK,borderRadius:5}]},
      options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{ticks:{callback:v=>'Rs '+Number(v).toLocaleString()}}}}
    });
  }

  buildHeatmap();
}

function toggleCompare() {
  if (revChart) revChart.destroy();
  revChart = null;
  initCharts();
}

// ── Heatmap ───────────────────────────────────────────────
function buildHeatmap() {
  const grid = document.getElementById('heatmapGrid');
  if (!grid || !SNAP?.heatmap) return;
  const days = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
  const heatMap = {};
  let maxVal = 1;
  SNAP.heatmap.forEach(h => {
    const key = `${h.day}-${h.hour}`;
    heatMap[key] = h.count;
    if (h.count > maxVal) maxVal = h.count;
  });
  let html = '<div class="hm-label"></div>';
  for (let h=0;h<24;h++) html += `<div class="hm-hour">${h}</div>`;
  days.forEach((d,di) => {
    html += `<div class="hm-label">${d}</div>`;
    for (let h=0;h<24;h++) {
      const cnt = heatMap[`${di}-${h}`] || 0;
      const intensity = cnt > 0 ? Math.max(0.1, cnt/maxVal) : 0;
      const bg = cnt > 0 ? inkA(intensity) : 'var(--bg3)';
      html += `<div class="hm-cell" style="background:${bg}" title="${d} ${h}:00 — ${cnt} orders"></div>`;
    }
  });
  grid.innerHTML = html;
}

// ── Export ────────────────────────────────────────────────
function exportCSV(type) {
  if (!SNAP) return;
  let rows = [], filename = '';
  if (type === 'top_items') {
    rows = [['Item','Qty Sold','Revenue (Rs)','Growth %'],...(SNAP.top_items||[]).map(i=>[i.name,i.qty,i.revenue,i.growth??'N/A'])];
    filename = 'top_items.csv';
  } else if (type === 'sources') {
    rows = [['Source','Orders','Revenue (Rs)'],...(SNAP.sources||[]).map(s=>[s.source,s.count,s.revenue])];
    filename = 'order_sources.csv';
  } else if (type === 'cashiers') {
    rows = [['Cashier','Branch','Orders','Revenue (Rs)','Avg Order (Rs)'],...(SNAP.cashier_perf||[]).map(c=>[c.name,c.branch,c.orders,c.revenue,Math.round(c.avg_order)])];
    filename = 'cashier_performance.csv';
  }
  if (!rows.length) { showToast('No data to export'); return; }
  const csv = rows.map(r=>r.map(v=>'"'+String(v).replace(/"/g,'""')+'"').join(',')).join('\n');
  const a = document.createElement('a');
  a.href = 'data:text/csv;charset=utf-8,' + encodeURIComponent(csv);
  a.download = filename; a.click();
}

function exportAllExcel() {
  if (!SNAP) { showToast('No data to export'); return; }
  const s = SNAP.summary;
  const period = `${s.date_from} to ${s.date_to}`;
  let html = `<html><head><meta charset="utf-8"><style>table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:6px 10px;font-size:12px}th{background:var(--brand-ink);color:#fff;font-weight:bold}h2{font-size:14px;margin:16px 0 4px}</style></head><body>`;
  html += `<h1 style="font-size:18px">Analytics Report — ${period}</h1>`;
  html += `<p>Generated: ${new Date().toLocaleString()}</p>`;
  // Summary
  html += `<h2>Summary</h2><table><tr><th>Metric</th><th>Value</th></tr><tr><td>Revenue</td><td>Rs ${Number(s.total_revenue).toLocaleString()}</td></tr><tr><td>Orders</td><td>${s.total_orders}</td></tr><tr><td>Avg Order</td><td>Rs ${Number(s.avg_order).toLocaleString()}</td></tr><tr><td>New Customers</td><td>${s.new_customers}</td></tr><tr><td>Health Score</td><td>${SNAP.health_score}/100</td></tr></table>`;
  // Top items
  html += `<h2>Top Items</h2><table><tr><th>Item</th><th>Qty</th><th>Revenue</th><th>Growth</th></tr>`;
  (SNAP.top_items||[]).forEach(i=>{ html+=`<tr><td>${i.name}</td><td>${i.qty}</td><td>Rs ${Number(i.revenue).toLocaleString()}</td><td>${i.growth!=null?i.growth+'%':'N/A'}</td></tr>`; });
  html += '</table>';
  // Sources
  html += `<h2>Order Sources</h2><table><tr><th>Source</th><th>Orders</th><th>Revenue</th></tr>`;
  (SNAP.sources||[]).forEach(s=>{ html+=`<tr><td>${s.source}</td><td>${s.count}</td><td>Rs ${Number(s.revenue).toLocaleString()}</td></tr>`; });
  html += '</table>';
  // Cashiers
  if ((SNAP.cashier_perf||[]).length) {
    html += `<h2>Cashier Performance</h2><table><tr><th>Cashier</th><th>Branch</th><th>Orders</th><th>Revenue</th><th>Avg Order</th></tr>`;
    SNAP.cashier_perf.forEach(c=>{ html+=`<tr><td>${c.name}</td><td>${c.branch}</td><td>${c.orders}</td><td>Rs ${Number(c.revenue).toLocaleString()}</td><td>Rs ${Math.round(c.avg_order).toLocaleString()}</td></tr>`; });
    html += '</table>';
  }
  // Deal perf
  if ((SNAP.deal_perf||[]).length) {
    html += `<h2>Deal Performance</h2><table><tr><th>Deal</th><th>Uses</th><th>Revenue</th><th>Discount</th></tr>`;
    SNAP.deal_perf.forEach(d=>{ html+=`<tr><td>${d.name}</td><td>${d.uses}</td><td>Rs ${Number(d.revenue).toLocaleString()}</td><td>Rs ${Number(d.discount).toLocaleString()}</td></tr>`; });
    html += '</table>';
  }
  if (SNAP.ai_insight) html += `<h2>AI Weekly Insight</h2><p>${SNAP.ai_insight}</p>`;
  html += '</body></html>';
  const a = document.createElement('a');
  a.href = 'data:application/vnd.ms-excel;charset=utf-8,' + encodeURIComponent(html);
  a.download = `analytics_${period.replace(/ /g,'_')}.xls`; a.click();
}

// ── Toast ─────────────────────────────────────────────────
function showToast(msg) {
  let t = document.getElementById('adminToast');
  if (!t) { t=document.createElement('div');t.id='adminToast';t.style.cssText='position:fixed;bottom:24px;right:24px;background:#1a1a1a;color:#fff;padding:11px 18px;border-radius:8px;font-size:13px;font-weight:500;z-index:9999;opacity:0;transform:translateY(8px);transition:.3s;pointer-events:none;max-width:300px';document.body.appendChild(t); }
  t.textContent=msg;t.style.opacity='1';t.style.transform='translateY(0)';
  setTimeout(()=>{t.style.opacity='0';t.style.transform='translateY(8px)';},3000);
}
function printReport() {
  if (!HAS_DATA) { showToast('No analytics data to print. Generate analytics first.'); return; }
  const s = SNAP?.summary;
  const from = s?.date_from ? new Date(s.date_from).toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'}) : '';
  const to   = s?.date_to   ? new Date(s.date_to).toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'}) : '';
  const storeName = document.title.replace(' — Analytics','') || 'FoodFlow';
  const el = document.getElementById('printTitle');
  const ep = document.getElementById('printPeriod');
  if (el) el.textContent = storeName + ' — Analytics Report';
  if (ep) ep.textContent = from + ' to ' + to;
  window.print();
}

function escHtml(s){return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

document.addEventListener('DOMContentLoaded', initCharts);
</script>
<?php require '_layout_end.php'; ?>
