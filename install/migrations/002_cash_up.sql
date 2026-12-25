-- 002_cash_up.sql — Cash-up: shifts, drawer ledger, handovers, salesmen and Car orders. Only adds things.
CREATE TABLE IF NOT EXISTS `cash_shifts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) NOT NULL DEFAULT 0,
  `opened_by` int(11) NOT NULL,
  `opened_at` datetime NOT NULL,
  `opening_float` decimal(10,2) NOT NULL DEFAULT 0.00,
  `closed_by` int(11) DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `expected` decimal(10,2) DEFAULT NULL,
  `counted` decimal(10,2) DEFAULT NULL,
  `note_counts` text DEFAULT NULL,
  `owner_note` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `branch_open` (`branch_id`,`closed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cash_entries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) NOT NULL DEFAULT 0,
  `shift_id` int(11) DEFAULT NULL,
  `kind` enum('order','handover','paid_out','adjustment') NOT NULL,
  `order_id` varchar(10) DEFAULT NULL,
  `order_key` varchar(10) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `client_ref` varchar(32) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_key` (`order_key`),
  UNIQUE KEY `client_ref` (`client_ref`),
  KEY `shift_id` (`shift_id`),
  KEY `branch_unassigned` (`branch_id`,`shift_id`),
  KEY `order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cash_handovers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `person_type` enum('rider','salesman') NOT NULL,
  `person_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `received_by` enum('cashier','owner') NOT NULL,
  `cashier_id` int(11) DEFAULT NULL,
  `shift_id` int(11) DEFAULT NULL,
  `client_ref` varchar(32) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_ref` (`client_ref`),
  KEY `person` (`person_type`,`person_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `salesmen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `phone` varchar(20) NOT NULL DEFAULT '',
  `branch_id` int(11) DEFAULT NULL,
  `commission_type` enum('none','percent','fixed') NOT NULL DEFAULT 'none',
  `commission_value` decimal(8,2) NOT NULL DEFAULT 0.00,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `orders`
  MODIFY `order_source` enum('online','walk_in','whatsapp','foodpanda','car') NOT NULL DEFAULT 'online',
  ADD COLUMN IF NOT EXISTS `salesman_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `car_number` varchar(20) DEFAULT NULL;

-- Riders' deliveries before today were settled the old way; Cash-up counts from installation
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('cash_tracking_since', NOW());
