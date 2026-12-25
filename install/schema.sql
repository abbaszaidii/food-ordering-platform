CREATE TABLE `addon_template_options` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `template_id` int(11) NOT NULL,
  `name` varchar(80) NOT NULL,
  `price_add` decimal(10,2) NOT NULL DEFAULT 0.00,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `template_id` (`template_id`),
  CONSTRAINT `addon_template_options_ibfk_1` FOREIGN KEY (`template_id`) REFERENCES `addon_templates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `addon_templates` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `type` enum('radio','checkbox') NOT NULL DEFAULT 'radio',
  `required` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `admins` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `email` varchar(120) NOT NULL,
  `password` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `analytics_snapshots` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `snapshot_date` date NOT NULL,
  `date_from` date NOT NULL,
  `date_to` date NOT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `total_revenue` decimal(12,2) NOT NULL DEFAULT 0.00,
  `total_orders` int(11) NOT NULL DEFAULT 0,
  `delivered_orders` int(11) NOT NULL DEFAULT 0,
  `avg_order_value` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_discount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `total_tax` decimal(12,2) NOT NULL DEFAULT 0.00,
  `new_customers` int(11) NOT NULL DEFAULT 0,
  `returning_customers` int(11) NOT NULL DEFAULT 0,
  `total_customers` int(11) NOT NULL DEFAULT 0,
  `prev_revenue` decimal(12,2) NOT NULL DEFAULT 0.00,
  `prev_orders` int(11) NOT NULL DEFAULT 0,
  `prev_customers` int(11) NOT NULL DEFAULT 0,
  `top_items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`top_items_json`)),
  `order_sources_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`order_sources_json`)),
  `peak_hours_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`peak_hours_json`)),
  `revenue_trend_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`revenue_trend_json`)),
  `deal_performance_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`deal_performance_json`)),
  `cashier_perf_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`cashier_perf_json`)),
  `branch_perf_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`branch_perf_json`)),
  `status_breakdown_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`status_breakdown_json`)),
  `health_score` int(11) NOT NULL DEFAULT 0,
  `health_breakdown_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`health_breakdown_json`)),
  `generated_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `snapshot_period` (`date_from`,`date_to`,`branch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `branches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `address` varchar(255) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `lat` decimal(10,7) NOT NULL,
  `lng` decimal(10,7) NOT NULL,
  `opening_time` time DEFAULT '11:00:00',
  `closing_time` time DEFAULT '23:00:00',
  `delivery_radius_km` decimal(5,2) NOT NULL DEFAULT 8.00,
  `dc_tier1_km` decimal(5,2) NOT NULL DEFAULT 5.00,
  `dc_tier1_fee` decimal(8,2) NOT NULL DEFAULT 80.00,
  `dc_tier2_fee` decimal(8,2) NOT NULL DEFAULT 150.00,
  `free_delivery_above` decimal(8,2) DEFAULT NULL,
  `prep_time_mins` int(11) NOT NULL DEFAULT 25,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `cashier_login_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `cashier_id` int(11) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `logged_in_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `cashier_id` (`cashier_id`),
  CONSTRAINT `cashier_login_log_ibfk_1` FOREIGN KEY (`cashier_id`) REFERENCES `cashiers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `cashiers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `name` varchar(80) NOT NULL,
  `username` varchar(40) NOT NULL,
  `password` varchar(255) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `customers` (
  `id` varchar(10) NOT NULL,
  `first_name` varchar(60) NOT NULL,
  `last_name` varchar(60) NOT NULL DEFAULT '',
  `email` varchar(120) DEFAULT NULL,
  `phone` varchar(30) NOT NULL DEFAULT '—',
  `address` varchar(255) NOT NULL DEFAULT '—',
  `password` varchar(255) NOT NULL,
  `loyalty_pts` int(11) NOT NULL DEFAULT 200,
  `tier` enum('Bronze','Silver','Gold','Platinum') NOT NULL DEFAULT 'Bronze',
  `joined_date` varchar(20) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_phone` (`phone`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `deals` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `description` varchar(200) DEFAULT NULL,
  `badge` varchar(30) DEFAULT '? Deal',
  `deal_type` enum('bundle','category','product') NOT NULL DEFAULT 'bundle',
  `discount_type` enum('percent','fixed','fixed_price') NOT NULL DEFAULT 'percent',
  `discount_value` decimal(10,2) NOT NULL DEFAULT 0.00,
  `min_qty` int(11) NOT NULL DEFAULT 1,
  `target_ids` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`target_ids`)),
  `time_from` time DEFAULT NULL,
  `time_to` time DEFAULT NULL,
  `stackable` tinyint(1) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `inventory` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `menu_item_id` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `category` enum('ingredients','packaged','packaging') NOT NULL DEFAULT 'ingredients',
  `unit` varchar(20) NOT NULL DEFAULT 'kg',
  `quantity` decimal(10,2) NOT NULL DEFAULT 0.00,
  `qty_per_sale` decimal(10,2) NOT NULL DEFAULT 1.00,
  `min_quantity` decimal(10,2) NOT NULL DEFAULT 0.00,
  `cost_per_unit` decimal(10,2) NOT NULL DEFAULT 0.00,
  `expiry_date` date DEFAULT NULL,
  `supplier` varchar(120) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `inventory_deductions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inventory_id` int(11) NOT NULL,
  `order_id` varchar(20) NOT NULL,
  `item_name` varchar(120) NOT NULL,
  `qty_deducted` decimal(10,2) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `inventory_id` (`inventory_id`),
  CONSTRAINT `inventory_deductions_ibfk_1` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `inventory_purchases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inventory_id` int(11) NOT NULL,
  `item_name` varchar(120) NOT NULL,
  `quantity` decimal(10,2) NOT NULL,
  `unit` varchar(20) NOT NULL,
  `cost_per_unit` decimal(10,2) NOT NULL,
  `total_cost` decimal(10,2) NOT NULL,
  `supplier` varchar(120) DEFAULT NULL,
  `purchase_date` date NOT NULL DEFAULT curdate(),
  `notes` varchar(255) DEFAULT NULL,
  `added_by` varchar(80) DEFAULT 'Admin',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `inventory_id` (`inventory_id`),
  CONSTRAINT `inventory_purchases_ibfk_1` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `login_attempts` (
  `id_hash` char(64) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `loyalty_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` varchar(10) NOT NULL,
  `type` enum('earn','spend','bonus') NOT NULL DEFAULT 'earn',
  `icon` varchar(10) NOT NULL DEFAULT '⭐',
  `description` varchar(120) NOT NULL,
  `points` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `loyalty_history_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `menu_categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `slug` varchar(60) NOT NULL,
  `label` varchar(80) NOT NULL,
  `emoji` varchar(10) NOT NULL DEFAULT '?',
  `sort_order` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `menu_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) NOT NULL DEFAULT '',
  `price` decimal(10,2) NOT NULL,
  `sale_price` decimal(10,2) DEFAULT NULL,
  `emoji` varchar(10) NOT NULL DEFAULT '?',
  `image` varchar(255) DEFAULT NULL,
  `category` varchar(60) NOT NULL DEFAULT 'sides',
  `badge` enum('hot','new','') NOT NULL DEFAULT '',
  `available` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `order_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` varchar(10) NOT NULL,
  `menu_item_id` int(11) DEFAULT NULL,
  `item_name` varchar(120) NOT NULL,
  `emoji` varchar(10) NOT NULL DEFAULT '?',
  `price` decimal(10,2) NOT NULL,
  `qty` int(11) NOT NULL DEFAULT 1,
  `variants_json` text DEFAULT NULL,
  `item_total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `cancelled_at` datetime DEFAULT NULL,
  `cancel_reason` varchar(160) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`),
  CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `orders` (
  `id` varchar(10) NOT NULL,
  `customer_id` varchar(10) DEFAULT NULL,
  `customer_name` varchar(120) NOT NULL,
  `customer_phone` varchar(30) NOT NULL DEFAULT '—',
  `customer_address` varchar(255) NOT NULL DEFAULT '—',
  `subtotal` decimal(10,2) NOT NULL DEFAULT 0.00,
  `discount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `tip_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `delivery_fee` decimal(10,2) NOT NULL DEFAULT 80.00,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `status` enum('pending','preparing','on_the_way','delivered','rejected','pre_order') NOT NULL DEFAULT 'pending',
  `order_source` enum('online','walk_in','whatsapp','foodpanda','car') NOT NULL DEFAULT 'online',
  `cashier_id` int(11) DEFAULT NULL,
  `offline_temp_id` varchar(32) DEFAULT NULL COMMENT 'OFFLINE-YYYYMMDD-XXX — set on sync to prevent duplicates',
  `rider_id` int(11) DEFAULT NULL,
  `rider_rejected_reason` varchar(100) DEFAULT NULL,
  `rider_assigned_at` datetime DEFAULT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `order_type` enum('delivery','pickup','dine_in') NOT NULL DEFAULT 'delivery',
  `scheduled_for` datetime DEFAULT NULL,
  `delivery_distance_km` decimal(5,2) DEFAULT NULL,
  `pts_earned` int(11) NOT NULL DEFAULT 0,
  `pts_redeemed` int(11) NOT NULL DEFAULT 0,
  `redeemed_reward` varchar(120) DEFAULT NULL,
  `promo_used` varchar(30) DEFAULT NULL,
  `payment_method` enum('cod','bank_transfer','jazzcash','stripe') NOT NULL DEFAULT 'cod',
  `payment_status` enum('pending','paid','failed') NOT NULL DEFAULT 'pending',
  `guest_name` varchar(120) DEFAULT NULL,
  `guest_phone` varchar(30) DEFAULT NULL,
  `guest_address` varchar(255) DEFAULT NULL,
  `placed_at` datetime NOT NULL DEFAULT current_timestamp(),
  `salesman_id` int(11) DEFAULT NULL,
  `car_number` varchar(20) DEFAULT NULL,
  `visit_id` int(11) DEFAULT NULL,
  `table_id` int(11) DEFAULT NULL,
  `served_at` datetime DEFAULT NULL,
  `cancel_reason` varchar(160) DEFAULT NULL,
  `cancelled_by` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `customer_id` (`customer_id`),
  KEY `idx_offline_temp_id` (`offline_temp_id`),
  KEY `visit_id` (`visit_id`),
  CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `promo_codes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `type` enum('percent','fixed') NOT NULL DEFAULT 'percent',
  `value` decimal(10,2) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `rider_deliveries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `rider_id` int(11) NOT NULL,
  `order_id` varchar(20) NOT NULL,
  `assigned_at` datetime NOT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `rejected_at` datetime DEFAULT NULL,
  `reject_reason` varchar(100) DEFAULT NULL,
  `earning` decimal(8,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `rider_id` (`rider_id`),
  CONSTRAINT `rider_deliveries_ibfk_1` FOREIGN KEY (`rider_id`) REFERENCES `riders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `riders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `phone` varchar(20) NOT NULL,
  `cnic` varchar(20) DEFAULT NULL,
  `vehicle_type` varchar(50) DEFAULT NULL,
  `vehicle_number` varchar(20) DEFAULT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `pin_hash` varchar(255) NOT NULL,
  `status` enum('available','on_delivery','off_duty') NOT NULL DEFAULT 'available',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `total_deliveries` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `settings` (
  `setting_key` varchar(80) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `store_holidays` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `reason` varchar(120) DEFAULT NULL,
  `all_day` tinyint(1) NOT NULL DEFAULT 1,
  `start_time` time DEFAULT NULL,
  `end_time` time DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `variant_groups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `menu_item_id` int(11) NOT NULL,
  `name` varchar(80) NOT NULL,
  `type` enum('radio','checkbox') NOT NULL DEFAULT 'radio',
  `required` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `template_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `menu_item_id` (`menu_item_id`),
  CONSTRAINT `variant_groups_ibfk_1` FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `variant_options` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` int(11) NOT NULL,
  `name` varchar(80) NOT NULL,
  `price_add` decimal(10,2) NOT NULL DEFAULT 0.00,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `group_id` (`group_id`),
  CONSTRAINT `variant_options_ibfk_1` FOREIGN KEY (`group_id`) REFERENCES `variant_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` varchar(10) NOT NULL,
  `customer_id` varchar(10) DEFAULT NULL,
  `customer_name` varchar(120) NOT NULL DEFAULT '',
  `rating` tinyint(1) NOT NULL,
  `comment` varchar(500) NOT NULL DEFAULT '',
  `status` enum('pending','approved','hidden') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_id` (`order_id`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;

CREATE TABLE `cash_shifts` (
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

CREATE TABLE `cash_entries` (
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

CREATE TABLE `cash_handovers` (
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

CREATE TABLE `salesmen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `phone` varchar(20) NOT NULL DEFAULT '',
  `branch_id` int(11) DEFAULT NULL,
  `commission_type` enum('none','percent','fixed') NOT NULL DEFAULT 'none',
  `commission_value` decimal(8,2) NOT NULL DEFAULT 0.00,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `staff_type` enum('salesman','waiter') NOT NULL DEFAULT 'salesman',
  `phone_login` tinyint(1) NOT NULL DEFAULT 0,
  `pin_hash` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;

CREATE TABLE `dine_areas` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `name` varchar(60) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `dine_tables` (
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

CREATE TABLE `table_visits` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;

-- HR (004_hr.sql)
CREATE TABLE IF NOT EXISTS `staff` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `full_name` varchar(80) NOT NULL,
  `father_name` varchar(80) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `cnic` varchar(15) DEFAULT NULL,
  `photo` varchar(40) DEFAULT NULL,
  `cnic_front` varchar(40) DEFAULT NULL,
  `cnic_back` varchar(40) DEFAULT NULL,
  `role` enum('manager','cashier','chef','waiter','rider','salesman','cleaner','helper','other') NOT NULL DEFAULT 'other',
  `branch_id` int(11) DEFAULT NULL,
  `joined_on` date DEFAULT NULL,
  `left_on` date DEFAULT NULL,
  `left_reason` varchar(160) DEFAULT NULL,
  `status` enum('active','left') NOT NULL DEFAULT 'active',
  `monthly_salary` decimal(10,2) NOT NULL DEFAULT 0.00,
  `paid_leave_days` tinyint(4) NOT NULL DEFAULT 4,
  `duty_start` time NOT NULL DEFAULT '12:00:00',
  `duty_hours` tinyint(4) NOT NULL DEFAULT 8,
  `emergency_name` varchar(80) DEFAULT NULL,
  `emergency_phone` varchar(20) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `pin_hash` varchar(255) DEFAULT NULL,
  `cashier_id` int(11) DEFAULT NULL,
  `rider_id` int(11) DEFAULT NULL,
  `salesman_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `cashier_id` (`cashier_id`),
  UNIQUE KEY `rider_id` (`rider_id`),
  UNIQUE KEY `salesman_id` (`salesman_id`),
  KEY `status_branch` (`status`,`branch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `staff_id` int(11) NOT NULL,
  `work_date` date NOT NULL,
  `in_at` datetime DEFAULT NULL,
  `out_at` datetime DEFAULT NULL,
  `in_source` enum('till','owner') DEFAULT NULL,
  `out_source` enum('till','owner') DEFAULT NULL,
  `status` enum('present','leave','absent','off') NOT NULL DEFAULT 'present',
  `note` varchar(160) DEFAULT NULL,
  `edited_by` varchar(60) DEFAULT NULL,
  `edit_reason` varchar(160) DEFAULT NULL,
  `client_ref` varchar(32) DEFAULT NULL,
  `out_ref` varchar(32) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `staff_day` (`staff_id`,`work_date`),
  UNIQUE KEY `client_ref` (`client_ref`),
  UNIQUE KEY `out_ref` (`out_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_advances` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `staff_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `given_on` date NOT NULL,
  `note` varchar(160) DEFAULT NULL,
  `months` tinyint(4) NOT NULL DEFAULT 1,
  `given_by` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `staff_id` (`staff_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `salary_months` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `staff_id` int(11) NOT NULL,
  `ym` char(7) NOT NULL,
  `bonus` decimal(10,2) NOT NULL DEFAULT 0.00,
  `deduction` decimal(10,2) DEFAULT NULL,
  `status` enum('open','paid') NOT NULL DEFAULT 'open',
  `paid_at` datetime DEFAULT NULL,
  `paid_method` enum('cash','bank','wallet') DEFAULT NULL,
  `paid_by` varchar(60) DEFAULT NULL,
  `snapshot` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `staff_month` (`staff_id`,`ym`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `hr_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `at` datetime NOT NULL,
  `actor` varchar(60) NOT NULL,
  `what` varchar(255) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Loyalty rewards and homepage style (005_rewards_and_home.sql)
CREATE TABLE IF NOT EXISTS `loyalty_rewards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `points` int(11) NOT NULL,
  `categories` varchar(255) DEFAULT NULL,
  `max_value` decimal(10,2) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO `loyalty_rewards` (`name`, `points`, `categories`, `max_value`, `active`, `sort_order`) VALUES ('Free Drink', 100, NULL, 150, 1, 1), ('Free Side', 250, NULL, 300, 1, 2), ('Free Sandwich/Burger', 500, NULL, 750, 1, 3);

-- How much of an order's discount came from points (shown on its own line on receipts)
ALTER TABLE `orders` ADD COLUMN IF NOT EXISTS `loyalty_discount` decimal(10,2) NOT NULL DEFAULT 0.00;

-- Bookings, floor plan, clock-in screens (006_reservations_floor.sql)
ALTER TABLE `dine_tables`
  ADD COLUMN IF NOT EXISTS `shape` enum('round','square','long','diamond') NOT NULL DEFAULT 'square',
  ADD COLUMN IF NOT EXISTS `pos_x` smallint(6) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `pos_y` smallint(6) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `width` smallint(6) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `height` smallint(6) DEFAULT NULL;

ALTER TABLE `table_visits`
  ADD COLUMN IF NOT EXISTS `party_size` tinyint(4) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `reservation_id` int(11) DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `reservations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `table_id` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `phone` varchar(30) NOT NULL,
  `phone_key` varchar(15) NOT NULL,
  `email` varchar(120) DEFAULT NULL,
  `party_size` tinyint(4) NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `status` enum('requested','confirmed','seated','completed','declined','cancelled','no_show') NOT NULL DEFAULT 'requested',
  `source` enum('website','phone','whatsapp','walk_in') NOT NULL,
  `note` varchar(300) DEFAULT NULL,
  `tags` varchar(60) DEFAULT NULL,
  `visit_id` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `confirmed_by` varchar(60) DEFAULT NULL,
  `decline_reason` varchar(160) DEFAULT NULL,
  `client_ref` varchar(32) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_ref` (`client_ref`),
  KEY `table_start` (`table_id`,`starts_at`),
  KEY `phone_key` (`phone_key`),
  KEY `status_start` (`status`,`starts_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `clock_devices` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `branch_id` int(11) DEFAULT NULL,
  `name` varchar(60) NOT NULL,
  `key_hash` char(64) NOT NULL,
  `created_by` varchar(60) NOT NULL,
  `created_at` datetime NOT NULL,
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `key_hash` (`key_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `cashiers` ADD COLUMN IF NOT EXISTS `can_setup_clock` tinyint(1) NOT NULL DEFAULT 0;

-- Bookings start switched off: each owner turns them on when ready
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('bookings_paused', '1');
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('booking_hold_minutes', '90');
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('booking_late_minutes', '15');
