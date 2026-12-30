-- ============================================================================
-- Smart City Farm database upgrade (2026-12-21)
-- ============================================================================
-- For EXISTING smartcity_db installations. Run ONCE against the database.
-- Fresh installs should import app/Database/Schema/smartcity_db.sql instead.
--
-- MariaDB does not support "ADD CONSTRAINT IF NOT EXISTS", so running this
-- twice will fail on the duplicate foreign keys. That is expected.
-- ============================================================================

USE `smartcity_db`;

-- ----------------------------------------------------------------------------
-- 1) Fix: order_payments.recorded_by was varchar(10) but users.id is varchar(40),
--    which silently truncated longer user IDs. Widen it to match.
-- ----------------------------------------------------------------------------
ALTER TABLE `order_payments`
  MODIFY `recorded_by` varchar(40) DEFAULT NULL;

-- ----------------------------------------------------------------------------
-- 2) Remove unused denormalised columns. Product/customer/staff names are now
--    resolved with JOINs in DatabaseStateStore, and these columns are never
--    written or read by the application.
-- ----------------------------------------------------------------------------
ALTER TABLE `orders`
  DROP COLUMN `product_name`,
  DROP COLUMN `customer_name`,
  DROP COLUMN `updated_by_name`,
  DROP COLUMN `updated_by_role`,
  DROP COLUMN `cancelled_by_name`,
  DROP COLUMN `cancelled_role`;

ALTER TABLE `harvests`
  DROP COLUMN `product_name`,
  DROP COLUMN `staff_name`;

-- ----------------------------------------------------------------------------
-- 3) Link IoT rows to their devices. Remove orphan rows first so the foreign
--    keys can be added without errors.
-- ----------------------------------------------------------------------------
DELETE `sr` FROM `sensor_readings` `sr`
  LEFT JOIN `devices` `d` ON `d`.`id` = `sr`.`device_id`
  WHERE `sr`.`device_id` IS NOT NULL AND `d`.`id` IS NULL;

DELETE `dc` FROM `device_commands` `dc`
  LEFT JOIN `devices` `d` ON `d`.`id` = `dc`.`device_id`
  WHERE `d`.`id` IS NULL;

ALTER TABLE `sensor_readings`
  ADD CONSTRAINT `sensor_readings_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE SET NULL;

ALTER TABLE `device_commands`
  ADD CONSTRAINT `device_commands_device` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE;
