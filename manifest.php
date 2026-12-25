<?php
// manifest.php — Dynamic PWA manifest using admin settings
require_once 'config/db.php';
require_once 'config/settings_helper.php';
header('Content-Type: application/manifest+json');
header('Cache-Control: public, max-age=3600');

$s = settings();
$name       = $s['store_name']       ?? 'FoodFlow';
$shortName  = mb_substr($name, 0, 12); // keep it short for home screen
$themeColor = $s['primary_color']    ?? '#E8450A';
$bgColor    = $s['secondary_color']  ?? '#ffffff';
$logo       = !empty($s['store_logo']) ? $s['store_logo'] : null;

$icons = [];
if ($logo) {
    $icons[] = ['src'=>$logo,'sizes'=>'192x192','type'=>'image/png','purpose'=>'any maskable'];
    $icons[] = ['src'=>$logo,'sizes'=>'512x512','type'=>'image/png','purpose'=>'any maskable'];
} else {
    $icons[] = ['src'=>'uploads/pwa-icon-192.png','sizes'=>'192x192','type'=>'image/png','purpose'=>'any maskable'];
    $icons[] = ['src'=>'uploads/pwa-icon-512.png','sizes'=>'512x512','type'=>'image/png','purpose'=>'any maskable'];
}

echo json_encode([
    'name'             => $name,
    'short_name'       => $shortName,
    'description'      => $s['store_description'] ?? 'Order fresh food online',
    'start_url'        => '/',
    'display'          => 'standalone',
    'orientation'      => 'portrait',
    'theme_color'      => $themeColor,
    'background_color' => $bgColor,
    'icons'            => $icons,
    'categories'       => ['food', 'shopping'],
    'screenshots'      => [],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
