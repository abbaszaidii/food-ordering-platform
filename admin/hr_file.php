<?php
// admin/hr_file.php — Sends a staff photo or CNIC picture to the owner. Nobody else can open these files.
require_once '../config/db.php';
require_once '../config/hr_helper.php';

if (empty($_SESSION['admin_id'])) { http_response_code(403); exit; }
$path = hrImagePath((string)($_GET['f'] ?? ''));
if (!$path) { http_response_code(404); exit; }
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
