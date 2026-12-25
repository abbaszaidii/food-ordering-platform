-- 006_reservations_floor.sql — Table bookings, the drawn floor plan and clock-in screens. Only adds things; safe to run twice.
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
