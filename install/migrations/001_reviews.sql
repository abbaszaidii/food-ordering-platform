CREATE TABLE IF NOT EXISTS `reviews` (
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
