<?php
// admin/table_cards.php — Printable QR cards for tables, four to an A4 page. The QR is drawn in the browser.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/dine_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$ids = array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))));
$sql = 'SELECT t.*, a.name AS area_name FROM dine_tables t LEFT JOIN dine_areas a ON a.id = t.area_id WHERE t.active = 1';
if ($ids) $sql .= ' AND t.id IN (' . implode(',', $ids) . ')';
$tables = db()->query($sql . ' ORDER BY a.sort_order, a.name, t.sort_order, t.id')->fetchAll();
$s = settings();
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . $_SERVER['HTTP_HOST'] . appRootFrom($_SERVER['SCRIPT_NAME'], 1) . '/t?k=';
$ink = $s['primary_color'] ?? '#1d1b16';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Table QR cards · <?= htmlspecialchars($s['store_name'] ?? 'FoodFlow') ?></title>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=Karla:wght@500;700;800&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;font-family:Karla,system-ui,sans-serif;color:#1d1b16;background:#eee}
.bar{position:sticky;top:0;display:flex;gap:10px;align-items:center;justify-content:space-between;padding:12px 18px;background:#1d1b16;color:#fff}
.bar button{min-height:44px;padding:0 18px;border:0;border-radius:10px;background:#fbce0b;font:800 16px Karla,sans-serif;cursor:pointer}
.sheet{display:grid;grid-template-columns:repeat(2,1fr);gap:8mm;padding:10mm;max-width:210mm;margin:0 auto;background:#fff}
.card{border:2px dashed #bbb;border-radius:6mm;padding:7mm 6mm;display:flex;flex-direction:column;align-items:center;gap:3mm;text-align:center;break-inside:avoid;page-break-inside:avoid;min-height:122mm}
.card img.logo{max-height:16mm;max-width:50mm;object-fit:contain}
.card .store{font:400 7mm/1 Anton,sans-serif;text-transform:uppercase;letter-spacing:.02em;color:<?= htmlspecialchars($ink) ?>}
.card .qr svg{width:58mm;height:58mm;display:block}
.card .scan{font:800 5mm Karla,sans-serif}
.card .table{font:400 11mm/1 Anton,sans-serif;text-transform:uppercase}
.card .area{font-size:4mm;color:#555}
.empty{padding:40px;text-align:center}
@media print{body{background:#fff}.bar{display:none}.sheet{padding:8mm;gap:8mm}@page{size:A4;margin:0}}
</style>
</head>
<body>
<div class="bar"><span><?= count($tables) ?> card<?= count($tables) === 1 ? '' : 's' ?> · cut along the dashed lines</span><button type="button" onclick="window.print()">Print</button></div>
<?php if (!$tables): ?><p class="empty">No active tables to print.</p><?php endif; ?>
<div class="sheet">
  <?php foreach ($tables as $t): ?>
    <div class="card">
      <?php if (!empty($s['store_logo'])): ?><img class="logo" src="../<?= htmlspecialchars($s['store_logo']) ?>" alt=""><?php endif; ?>
      <div class="store"><?= htmlspecialchars($s['store_name'] ?? '') ?></div>
      <div class="qr" data-url="<?= htmlspecialchars($base . $t['qr_token']) ?>" role="img" aria-label="QR code to order at <?= htmlspecialchars($t['name']) ?>"></div>
      <div class="scan">Scan to order</div>
      <div class="table"><?= htmlspecialchars($t['name']) ?></div>
      <?php if ($t['area_name']): ?><div class="area"><?= htmlspecialchars($t['area_name']) ?></div><?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<script src="../js/qrcode.js"></script>
<script>
document.querySelectorAll('.qr[data-url]').forEach(function (el) {
  var qr = qrcode(0, 'M');
  qr.addData(el.dataset.url);
  qr.make();
  el.innerHTML = qr.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
});
</script>
</body>
</html>
