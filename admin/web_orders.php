<?php
// admin/web_orders.php — The owner's one-click ordering switches (Settings and the dashboard):
//   key=web      all website orders (delivery, pickup, pre-orders)
//   key=delivery website delivery orders only
//   key=dinein   customers' own dine-in: the website's Dine in choice and ordering from a table's QR card
//   key=bookings table bookings on the website (staff can always add bookings)
// Orders taken by staff (till, waiters, salesmen) are never affected. Owner only.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/site_state.php';

if (empty($_SESSION['admin_id'])) { http_response_code(403); exit('Only the owner can change this.'); }
$keys = ['web' => 'web_orders_paused', 'delivery' => 'delivery_paused', 'dinein' => 'dinein_paused', 'bookings' => 'bookings_paused'];
$key  = $keys[$_POST['key'] ?? 'web'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $key) {
    $paused = ($_POST['paused'] ?? '') === '1';
    saveSetting($key, $paused ? '1' : '0');
    saveSetting($key . '_at', $paused ? date('Y-m-d H:i:s') : '');
}
header('Location: ' . (($_POST['back'] ?? '') === 'settings' ? 'settings.php?switch=1#orderSwitches' : 'dashboard.php#webOrders'));
