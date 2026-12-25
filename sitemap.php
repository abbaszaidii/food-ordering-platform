<?php
// sitemap.php — served as /sitemap.xml, using each site's own domain
header('Content-Type: application/xml; charset=utf-8');
$url = 'https://' . htmlspecialchars($_SERVER['HTTP_HOST'] ?? '', ENT_XML1) . '/';
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . $url . '</loc><changefreq>weekly</changefreq></url></urlset>';
