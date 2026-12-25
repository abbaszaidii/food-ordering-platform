-- 004_hr.sql — HR: staff profiles (linked to till, rider and floor-staff logins), attendance, advances, salary months.
-- Only adds things. Safe to run twice: profiles are made once for logins that existed before HR.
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

-- Profiles for logins made before HR. A switched-off login becomes a profile marked "left".
INSERT INTO `staff` (`full_name`, `role`, `branch_id`, `status`, `cashier_id`)
  SELECT c.`name`, 'cashier', c.`branch_id`, IF(c.`active`, 'active', 'left'), c.`id` FROM `cashiers` c
  WHERE NOT EXISTS (SELECT 1 FROM `staff` s WHERE s.`cashier_id` = c.`id`);

INSERT INTO `staff` (`full_name`, `phone`, `cnic`, `role`, `branch_id`, `status`, `rider_id`)
  SELECT r.`name`, r.`phone`, r.`cnic`, 'rider', r.`branch_id`, IF(r.`active`, 'active', 'left'), r.`id` FROM `riders` r
  WHERE NOT EXISTS (SELECT 1 FROM `staff` s WHERE s.`rider_id` = r.`id`);

-- A floor-staff login with the same phone number as a profile is the same person
UPDATE `staff` s JOIN (
    SELECT m.`id` AS mid, MIN(p.`id`) AS sid FROM `salesmen` m
    JOIN `staff` p ON p.`salesman_id` IS NULL AND p.`phone` IS NOT NULL
         AND REGEXP_REPLACE(p.`phone`, '[^0-9]', '') = REGEXP_REPLACE(m.`phone`, '[^0-9]', '') AND REGEXP_REPLACE(m.`phone`, '[^0-9]', '') <> ''
    WHERE NOT EXISTS (SELECT 1 FROM `staff` y WHERE y.`salesman_id` = m.`id`)
    GROUP BY m.`id`
  ) x ON x.`sid` = s.`id`
  SET s.`salesman_id` = x.`mid`
  WHERE s.`salesman_id` IS NULL;

INSERT INTO `staff` (`full_name`, `phone`, `role`, `branch_id`, `status`, `salesman_id`)
  SELECT m.`name`, NULLIF(m.`phone`, ''), m.`staff_type`, m.`branch_id`, IF(m.`active`, 'active', 'left'), m.`id` FROM `salesmen` m
  WHERE NOT EXISTS (SELECT 1 FROM `staff` s WHERE s.`salesman_id` = m.`id`);
