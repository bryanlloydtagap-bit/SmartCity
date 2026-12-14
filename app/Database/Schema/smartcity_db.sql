-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 14, 2026 at 10:04 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `smartcity_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `crop_readiness`
--

CREATE TABLE `crop_readiness` (
  `product_id` varchar(50) NOT NULL,
  `ready_percent` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `almost_percent` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `not_ready_percent` tinyint(3) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `harvests`
--

CREATE TABLE `harvests` (
  `id` varchar(40) NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `product_name` varchar(80) DEFAULT NULL,
  `quantity` int(11) NOT NULL,
  `staff_id` varchar(40) DEFAULT NULL,
  `staff_name` varchar(80) DEFAULT NULL,
  `harvested_at` varchar(40) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `module_history`
--

CREATE TABLE `module_history` (
  `id` int(10) UNSIGNED NOT NULL,
  `module` varchar(20) NOT NULL,
  `reading` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `orders`
--

CREATE TABLE `orders` (
  `id` varchar(40) NOT NULL,
  `reference` varchar(16) NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `product_name` varchar(80) DEFAULT NULL,
  `quantity` int(11) NOT NULL,
  `unit` varchar(10) NOT NULL DEFAULT 'kg',
  `unit_price` decimal(10,2) NOT NULL,
  `total` decimal(10,2) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'order',
  `customer_id` varchar(40) NOT NULL,
  `customer_name` varchar(80) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'Pending',
  `placed_at` varchar(40) NOT NULL,
  `updated_by` varchar(40) DEFAULT NULL,
  `updated_by_name` varchar(80) DEFAULT NULL,
  `updated_by_role` varchar(10) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `cancelled_by` varchar(40) DEFAULT NULL,
  `cancelled_by_name` varchar(80) DEFAULT NULL,
  `cancelled_role` varchar(10) DEFAULT NULL,
  `cancelled_at` varchar(40) DEFAULT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `order_payments`
--

CREATE TABLE `order_payments` (
  `id` int(10) UNSIGNED NOT NULL,
  `order_id` varchar(40) NOT NULL,
  `method` varchar(20) NOT NULL,
  `reference` varchar(60) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `paid_at` varchar(40) NOT NULL,
  `proof` varchar(255) DEFAULT NULL,
  `account` varchar(60) DEFAULT NULL,
  `recorded_by` varchar(10) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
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
  `display_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_price_history`
--

CREATE TABLE `product_price_history` (
  `id` int(10) UNSIGNED NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `price` decimal(10,2) NOT NULL,
  `price_date` varchar(10) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_subscriptions`
--

CREATE TABLE `product_subscriptions` (
  `user_id` varchar(40) NOT NULL,
  `product_id` varchar(50) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `system_settings`
--

CREATE TABLE `system_settings` (
  `key_name` varchar(50) NOT NULL,
  `key_value` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` varchar(40) NOT NULL,
  `username` varchar(30) NOT NULL,
  `name` varchar(80) NOT NULL,
  `role` varchar(20) NOT NULL,
  `department` varchar(50) NOT NULL DEFAULT 'Community',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `password` varchar(255) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `waste_bins`
--

CREATE TABLE `waste_bins` (
  `id` varchar(40) NOT NULL,
  `name` varchar(80) NOT NULL,
  `fill_percent` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'Clear',
  `assigned_to` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `waste_collection_history`
--

CREATE TABLE `waste_collection_history` (
  `id` int(10) UNSIGNED NOT NULL,
  `bin_id` varchar(40) NOT NULL,
  `status` varchar(20) NOT NULL,
  `collected_at` varchar(40) NOT NULL,
  `user_id` varchar(40) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `crop_readiness`
--
ALTER TABLE `crop_readiness`
  ADD PRIMARY KEY (`product_id`);

--
-- Indexes for table `harvests`
--
ALTER TABLE `harvests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `harvests_product` (`product_id`),
  ADD KEY `harvests_staff` (`staff_id`);

--
-- Indexes for table `module_history`
--
ALTER TABLE `module_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `module_history_module` (`module`);

--
-- Indexes for table `orders`
--
ALTER TABLE `orders`
  ADD PRIMARY KEY (`id`),
  ADD KEY `orders_customer` (`customer_id`),
  ADD KEY `orders_product` (`product_id`),
  ADD KEY `orders_updated_by` (`updated_by`),
  ADD KEY `orders_cancelled_by` (`cancelled_by`);

--
-- Indexes for table `order_payments`
--
ALTER TABLE `order_payments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_payments_order` (`order_id`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `product_price_history`
--
ALTER TABLE `product_price_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `product_price_history_product` (`product_id`);

--
-- Indexes for table `product_subscriptions`
--
ALTER TABLE `product_subscriptions`
  ADD PRIMARY KEY (`user_id`,`product_id`),
  ADD KEY `product_subscriptions_user` (`user_id`),
  ADD KEY `product_subscriptions_product` (`product_id`);

--
-- Indexes for table `system_settings`
--
ALTER TABLE `system_settings`
  ADD PRIMARY KEY (`key_name`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `users_username` (`username`);

--
-- Indexes for table `waste_bins`
--
ALTER TABLE `waste_bins`
  ADD PRIMARY KEY (`id`),
  ADD KEY `waste_bins_assigned` (`assigned_to`);

--
-- Indexes for table `waste_collection_history`
--
ALTER TABLE `waste_collection_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `waste_history_bin` (`bin_id`),
  ADD KEY `waste_history_user` (`user_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `module_history`
--
ALTER TABLE `module_history`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `order_payments`
--
ALTER TABLE `order_payments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_price_history`
--
ALTER TABLE `product_price_history`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `waste_collection_history`
--
ALTER TABLE `waste_collection_history`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `crop_readiness`
--
ALTER TABLE `crop_readiness`
  ADD CONSTRAINT `crop_readiness_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `harvests`
--
ALTER TABLE `harvests`
  ADD CONSTRAINT `harvests_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `harvests_staff_user` FOREIGN KEY (`staff_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `orders`
--
ALTER TABLE `orders`
  ADD CONSTRAINT `orders_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `orders_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `orders_updated_by_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `orders_cancelled_by_user` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `order_payments`
--
ALTER TABLE `order_payments`
  ADD CONSTRAINT `order_payments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `product_price_history`
--
ALTER TABLE `product_price_history`
  ADD CONSTRAINT `product_price_history_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `product_subscriptions`
--
ALTER TABLE `product_subscriptions`
  ADD CONSTRAINT `product_subscriptions_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `product_subscriptions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `waste_bins`
--
ALTER TABLE `waste_bins`
  ADD CONSTRAINT `waste_bins_user` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `waste_collection_history`
--
ALTER TABLE `waste_collection_history`
  ADD CONSTRAINT `waste_history_bin_fk` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `waste_history_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
