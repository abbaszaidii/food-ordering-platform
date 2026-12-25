-- 003_dine_in.sql — Dine-in: areas, tables with QR codes, table visits (one bill each), waiters. Only adds things.
CREATE TABLE IF NOT EXISTS `dine_areas` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `name` varchar(60) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dine_tables` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `area_id` int(11) DEFAULT NULL,
  `name` varchar(30) NOT NULL,
  `seats` tinyint(4) NOT NULL DEFAULT 2,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `qr_token` char(24) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `qr_token` (`qr_token`),
  KEY `area_id` (`area_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `table_visits` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `table_id` int(11) NOT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `status` enum('reserved','open','bill_requested','closed','cancelled') NOT NULL DEFAULT 'open',
  `visit_token` char(24) NOT NULL,
  `waiter_id` int(11) DEFAULT NULL,
  `opened_at` datetime NOT NULL,
  `closed_at` datetime DEFAULT NULL,
  `bill_requested_at` datetime DEFAULT NULL,
  `reserved_name` varchar(120) DEFAULT NULL,
  `reserved_phone` varchar(30) DEFAULT NULL,
  `reserved_for` datetime DEFAULT NULL,
  `pay_method` enum('cod','bank_transfer','jazzcash','stripe') DEFAULT NULL,
  `subtotal` decimal(10,2) DEFAULT NULL,
  `discount` decimal(10,2) DEFAULT NULL,
  `tax_amount` decimal(10,2) DEFAULT NULL,
  `tip_amount` decimal(10,2) DEFAULT NULL,
  `total` decimal(10,2) DEFAULT NULL,
  `transfer_ref` varchar(40) DEFAULT NULL,
  `transfer_method` varchar(20) DEFAULT NULL,
  `transfer_status` enum('none','claimed','confirmed') NOT NULL DEFAULT 'none',
  `closed_by` int(11) DEFAULT NULL,
  `client_ref` varchar(32) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `visit_token` (`visit_token`),
  UNIQUE KEY `client_ref` (`client_ref`),
  KEY `table_status` (`table_id`,`status`),
  KEY `waiter_id` (`waiter_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `orders`
  ADD COLUMN IF NOT EXISTS `visit_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `table_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `served_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `cancel_reason` varchar(160) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `cancelled_by` varchar(60) DEFAULT NULL,
  ADD INDEX IF NOT EXISTS `visit_id` (`visit_id`);

ALTER TABLE `order_items`
  ADD COLUMN IF NOT EXISTS `cancelled_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `cancel_reason` varchar(160) DEFAULT NULL;

ALTER TABLE `salesmen`
  ADD COLUMN IF NOT EXISTS `staff_type` enum('salesman','waiter') NOT NULL DEFAULT 'salesman',
  ADD COLUMN IF NOT EXISTS `phone_login` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `pin_hash` varchar(255) DEFAULT NULL;

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('qr_orders_need_accept', '1');
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('waiter_commission_enabled', '0');

-- Website dine-in orders placed before this update keep working the old way (no table needed)
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('dine_since', NOW());
