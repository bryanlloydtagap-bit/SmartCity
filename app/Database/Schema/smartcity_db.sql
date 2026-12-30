-- ============================================================================
-- Smart City Farm database schema
-- ============================================================================
-- Authoritative schema for smartcity_db.
--
-- This file is executed statement-by-statement by
-- App\Services\Storage\DatabaseStateStore::ensureSchema() when the database is
-- created from scratch. It is idempotent for table creation (IF NOT EXISTS),
-- but the foreign-key ALTER statements expect an EMPTY database.
--
-- For an existing installation, do NOT re-import this file. Run the matching
-- upgrade script instead: app/Database/Schema/upgrade_2026-12-21.sql
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";
SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- Table structure for table `users`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id` varchar(40) NOT NULL,
  `username` varchar(30) NOT NULL,
  `name` varchar(80) NOT NULL,
  `role` varchar(20) NOT NULL,
  `department` varchar(50) NOT NULL DEFAULT 'Community',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `password` varchar(255) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `products`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `products` (
  `id` varchar(50) NOT NULL,
  `name` varchar(80) NOT NULL,
  `unit` varchar(10) NOT NULL DEFAULT 'kg',
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `stock` int(11) NOT NULL DEFAULT 0,
  `reserved` int(11) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `image` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `archived_at` varchar(40) DEFAULT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `product_price_history`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `product_price_history` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` varchar(50) NOT NULL,
  `price` decimal(10,2) NOT NULL,
  `price_date` varchar(10) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `product_price_history_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `product_subscriptions`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `product_subscriptions` (
  `user_id` varchar(40) NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`user_id`,`product_id`),
  KEY `product_subscriptions_user` (`user_id`),
  KEY `product_subscriptions_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `orders`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `orders` (
  `id` varchar(40) NOT NULL,
  `reference` varchar(16) NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `quantity` int(11) NOT NULL,
  `unit` varchar(10) NOT NULL DEFAULT 'kg',
  `unit_price` decimal(10,2) NOT NULL,
  `total` decimal(10,2) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'order',
  `customer_id` varchar(40) NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'Pending',
  `placed_at` varchar(40) NOT NULL,
  `updated_by` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `cancelled_by` varchar(40) DEFAULT NULL,
  `cancelled_at` varchar(40) DEFAULT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `orders_customer` (`customer_id`),
  KEY `orders_product` (`product_id`),
  KEY `orders_updated_by` (`updated_by`),
  KEY `orders_cancelled_by` (`cancelled_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `order_payments`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `order_payments` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` varchar(40) NOT NULL,
  `method` varchar(20) NOT NULL,
  `reference` varchar(60) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `paid_at` varchar(40) NOT NULL,
  `proof` varchar(255) DEFAULT NULL,
  `account` varchar(60) DEFAULT NULL,
  `recorded_by` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `order_payments_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `harvests`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `harvests` (
  `id` varchar(40) NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `quantity` int(11) NOT NULL,
  `staff_id` varchar(40) DEFAULT NULL,
  `harvested_at` varchar(40) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `harvests_product` (`product_id`),
  KEY `harvests_staff` (`staff_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `devices`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `devices` (
  `id` varchar(40) NOT NULL,
  `name` varchar(80) NOT NULL,
  `type` varchar(40) NOT NULL,
  `module` varchar(40) DEFAULT NULL,
  `location` varchar(120) DEFAULT NULL,
  `token_hash` char(64) NOT NULL,
  `active` tinyint(1) UNSIGNED NOT NULL DEFAULT 1,
  `last_seen_at` datetime DEFAULT NULL,
  `last_ip` varchar(45) DEFAULT NULL,
  `firmware` varchar(40) DEFAULT NULL,
  `metadata` text DEFAULT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_devices_token` (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `sensor_readings`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sensor_readings` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `device_id` varchar(40) DEFAULT NULL,
  `module` varchar(40) NOT NULL,
  `metric` varchar(40) NOT NULL,
  `value` double NOT NULL,
  `recorded_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_readings_module_time` (`module`,`recorded_at`),
  KEY `idx_readings_device_time` (`device_id`,`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `device_commands`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `device_commands` (
  `id` varchar(40) NOT NULL,
  `device_id` varchar(40) NOT NULL,
  `module` varchar(40) NOT NULL,
  `action` varchar(40) NOT NULL,
  `payload` text DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `acked_at` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `result` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_commands_device_status` (`device_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `system_settings`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `system_settings` (
  `key_name` varchar(50) NOT NULL,
  `key_value` text NOT NULL,
  PRIMARY KEY (`key_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Foreign key constraints (all tables now exist)
-- ----------------------------------------------------------------------------
ALTER TABLE `harvests`
  ADD CONSTRAINT `harvests_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `harvests_staff_user` FOREIGN KEY (`staff_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

ALTER TABLE `orders`
  ADD CONSTRAINT `orders_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `orders_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `orders_updated_by_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `orders_cancelled_by_user` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

ALTER TABLE `order_payments`
  ADD CONSTRAINT `order_payments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE;

ALTER TABLE `product_price_history`
  ADD CONSTRAINT `product_price_history_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

ALTER TABLE `product_subscriptions`
  ADD CONSTRAINT `product_subscriptions_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `product_subscriptions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

ALTER TABLE `sensor_readings`
  ADD CONSTRAINT `sensor_readings_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE SET NULL;

ALTER TABLE `device_commands`
  ADD CONSTRAINT `device_commands_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE;
