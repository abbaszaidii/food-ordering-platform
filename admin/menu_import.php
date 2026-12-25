<?php
// admin/menu_import.php — Add a whole menu at once from a spreadsheet.
$activePage = 'menu';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/menu_import.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="menu-template.csv"');
    echo "\xEF\xBB\xBF" . implode(',', MENU_IMPORT_COLUMNS) . "\r\n";
    echo "Burgers,Zinger Burger,650,,Crispy chicken with our house sauce\r\n";
    echo "Burgers,Beef Burger,750,699,Grilled beef with cheese\r\n";
    echo "Drinks,Soft Drink,150,,Chilled 345 ml can\r\n";
    exit;
}

$errors = []; $done = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['menu_file'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 2000000) {
        $errors[] = 'Please choose a CSV file under 2 MB.';
    } else {
        [$rows, $errors] = parseMenuCsv($file['tmp_name']);
        if (!$errors) $done = importMenuRows($rows);
    }
}

require '_layout.php';
?>
<div class="set-card" style="max-width:640px">
  <h3>Add your menu from a spreadsheet</h3>
  <ol style="margin:8px 0 14px 18px;font-size:14px;line-height:1.7">
    <li><a href="menu_import.php?template=1" style="font-weight:700">Download the template</a> and open it in Excel or Google Sheets.</li>
    <li>Add one item per row. Leave <b>sale_price</b> and <b>description</b> blank if you don't need them.</li>
    <li>Save it as CSV and upload it here.</li>
  </ol>
  <?php if ($done): ?>
    <p role="status" style="background:#e2f4ea;color:#1f7a4c;padding:10px 14px;border-radius:10px;font-weight:600"><?= (int)$done[0] ?> items added<?= $done[1] ? ', ' . (int)$done[1] . ' already on your menu' : '' ?>. <a href="menu.php">Add photos on the Menu page</a>.</p>
  <?php endif; ?>
  <?php if ($errors): ?>
    <div role="alert" style="background:#fbe6e3;color:#b9332a;padding:10px 14px;border-radius:10px;margin-bottom:12px">
      <b>Nothing was added. Please fix these and upload again:</b>
      <ul style="margin:6px 0 0 18px">
        <?php foreach (array_slice($errors, 0, 15) as $err): ?><li><?= htmlspecialchars($err) ?></li><?php endforeach; ?>
        <?php if (count($errors) > 15): ?><li>And <?= count($errors) - 15 ?> more.</li><?php endif; ?>
      </ul>
    </div>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data">
    <div class="fg"><label class="fl" for="menu_file">Menu file (CSV)</label><input class="fi" id="menu_file" type="file" name="menu_file" accept=".csv,text/csv" required></div>
    <button class="btn-p" type="submit">Upload menu</button>
  </form>
</div>
<?php require '_layout_end.php'; ?>
