<?php
// config/menu_import.php — Adds menu items from a spreadsheet saved as CSV.

const MENU_IMPORT_COLUMNS = ['category', 'name', 'price', 'sale_price', 'description'];
const MENU_IMPORT_MAX_ROWS = 500;

function importMoney(string $v): ?float {
    $v = preg_replace('/^(rs\.?|pkr)\s*/i', '', trim($v));
    $v = str_replace([',', ' '], '', $v);
    return is_numeric($v) ? (float)$v : null;
}

// Returns [rows, errors]. Errors name the spreadsheet row so the owner can find it.
function parseMenuCsv(string $path): array {
    $f = fopen($path, 'r');
    if (!$f) return [[], ['The file could not be opened.']];
    $head = fgetcsv($f, 0, ',', '"', '');
    $head = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $head ?: []);
    $at = array_flip($head);
    foreach (['category', 'name', 'price'] as $need) {
        if (!isset($at[$need])) { fclose($f); return [[], ['This file needs the columns from the template: category, name and price. Please save it as CSV.']]; }
    }
    $rows = []; $errors = []; $seen = []; $line = 1;
    while (($cols = fgetcsv($f, 0, ',', '"', '')) !== false) {
        $line++;
        if (!array_filter($cols, fn($c) => trim((string)$c) !== '')) continue;
        if (count($rows) >= MENU_IMPORT_MAX_ROWS) { $errors[] = 'This file has too many rows. The most at once is ' . MENU_IMPORT_MAX_ROWS . '.'; break; }
        $get = fn($k) => isset($at[$k]) ? trim((string)($cols[$at[$k]] ?? '')) : '';
        $cat = $get('category'); $name = $get('name');
        $price = importMoney($get('price'));
        $saleRaw = $get('sale_price');
        $sale = $saleRaw === '' ? null : importMoney($saleRaw);
        if ($cat === '')  $errors[] = "Row $line: category is missing.";
        if ($name === '') $errors[] = "Row $line: name is missing.";
        if ($price === null || $price <= 0) $errors[] = "Row $line: price must be a number above zero.";
        if ($saleRaw !== '' && ($sale === null || $sale <= 0 || ($price !== null && $sale >= $price))) $errors[] = "Row $line: sale price must be lower than the price.";
        if (mb_strlen($name) > 120) $errors[] = "Row $line: name is too long.";
        if (mb_strlen($cat) > 60)   $errors[] = "Row $line: category is too long.";
        $key = mb_strtolower("$cat|$name");
        if (isset($seen[$key])) $errors[] = "Row $line: this item is already on row {$seen[$key]}.";
        $seen[$key] = $line;
        $rows[] = ['category' => $cat, 'name' => $name, 'price' => $price, 'sale_price' => $sale, 'description' => mb_substr($get('description'), 0, 255)];
    }
    fclose($f);
    if (!$rows && !$errors) $errors[] = 'This file has no menu items in it.';
    return [$rows, $errors];
}

function menuCategorySlug(string $label): string {
    return trim(strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $label)), '_') ?: 'menu';
}

// All or nothing. Items already on the menu are skipped, not doubled.
function importMenuRows(array $rows): array {
    $pdo = db();
    $added = 0; $skipped = 0;
    $pdo->beginTransaction();
    try {
        $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM menu_categories')->fetchColumn();
        $cat   = $pdo->prepare('INSERT IGNORE INTO menu_categories (slug, label, emoji, sort_order) VALUES (?, ?, ?, ?)');
        $exist = $pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE name = ? AND category = ? AND deleted_at IS NULL');
        $item  = $pdo->prepare('INSERT INTO menu_items (name, description, price, sale_price, emoji, category, badge) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $r) {
            $slug = menuCategorySlug($r['category']);
            $cat->execute([$slug, $r['category'], '🍽', $order + 1]);
            if ($cat->rowCount()) $order++;
            $exist->execute([$r['name'], $slug]);
            if ($exist->fetchColumn()) { $skipped++; continue; }
            $item->execute([$r['name'], $r['description'], $r['price'], $r['sale_price'], '🍽', $slug, '']);
            $added++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return [$added, $skipped];
}
