-- 005_rewards_and_home.sql — Owner-set loyalty rewards (the customer picks the free item) and the homepage style. Only adds things.
CREATE TABLE IF NOT EXISTS `loyalty_rewards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `points` int(11) NOT NULL,
  `categories` varchar(255) DEFAULT NULL COMMENT 'menu categories the free item can come from, comma separated; empty = any item',
  `max_value` decimal(10,2) DEFAULT NULL COMMENT 'most the reward pays for the item; above it the customer pays the difference; empty = no limit',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The three rewards every site had, matched to this restaurant's own menu categories (once)
INSERT INTO `loyalty_rewards` (`name`, `points`, `categories`, `max_value`, `active`, `sort_order`)
SELECT * FROM (
  SELECT 'Free Drink' AS n, 100 AS p, (SELECT GROUP_CONCAT(DISTINCT `category` ORDER BY `category` SEPARATOR ',') FROM `menu_items` WHERE `deleted_at` IS NULL AND `category` LIKE '%drink%') AS c, 150 AS m, 1 AS a, 1 AS s
  UNION ALL
  SELECT 'Free Side', 250, (SELECT GROUP_CONCAT(DISTINCT `category` ORDER BY `category` SEPARATOR ',') FROM `menu_items` WHERE `deleted_at` IS NULL AND (`category` LIKE '%side%' OR `category` LIKE '%fries%' OR `category` LIKE '%chips%')), 300, 1, 2
  UNION ALL
  SELECT 'Free Sandwich/Burger', 500, (SELECT GROUP_CONCAT(DISTINCT `category` ORDER BY `category` SEPARATOR ',') FROM `menu_items` WHERE `deleted_at` IS NULL AND (`category` LIKE '%sandwich%' OR `category` LIKE '%burger%')), 750, 1, 3
) x WHERE NOT EXISTS (SELECT 1 FROM `loyalty_rewards`);

-- Homepage style: existing sites keep the look they have (classic) until the owner picks another
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('hero_style', 'classic');
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('hero_sticker', '');

-- How much of an order's discount came from points (shown on its own line on receipts)
ALTER TABLE `orders` ADD COLUMN IF NOT EXISTS `loyalty_discount` decimal(10,2) NOT NULL DEFAULT 0.00;
