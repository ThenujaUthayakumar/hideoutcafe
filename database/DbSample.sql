CREATE DATABASE IF NOT EXISTS `cafe_pos_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `cafe_pos_db`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `promotions`;
DROP TABLE IF EXISTS `product_discount_history`;
DROP TABLE IF EXISTS `order_items`;
DROP TABLE IF EXISTS `orders`;
DROP TABLE IF EXISTS `held_orders`;
DROP TABLE IF EXISTS `product_variants`;
DROP TABLE IF EXISTS `products`;
DROP TABLE IF EXISTS `modifiers`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `tables`;
DROP TABLE IF EXISTS `customers`;
DROP TABLE IF EXISTS `cash_registers`;
DROP TABLE IF EXISTS `expenses`;
DROP TABLE IF EXISTS `settings`;
DROP TABLE IF EXISTS `users`;
SET FOREIGN_KEY_CHECKS = 1;

-- Users
CREATE TABLE `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `username` VARCHAR(50) NOT NULL UNIQUE,
  `email` VARCHAR(100) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `role` ENUM('super_admin', 'admin', 'manager', 'cashier') NOT NULL DEFAULT 'cashier',
  `phone` VARCHAR(20) NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `users` (`id`, `name`, `username`, `email`, `password`, `role`, `phone`, `status`) VALUES
(1, 'Administrator', 'admin', 'admin@cafepos.com', '$2y$10$8t4I1eFSUJpbhNjdMkTAHeIHk.leX5ReNgXZBWY4mXqHei44FPJ82', 'admin', '+94 77 123 4567', 'active'),
(2, 'Sarah Manager', 'manager', 'manager@cafepos.com', '$2y$10$0gIpwrdaY9EQSViyxizqNeHfqBsznnwe253PSmeaPgCh6uK/LplCW', 'manager', '+94 71 987 6543', 'active'),
(3, 'Alex Cashier', 'cashier', 'cashier@cafepos.com', '$2y$10$JotmnJ0xQASLfpZ7yseX.erv4x6.fPUKPPz2theKSGeuP4/VC5kSy', 'cashier', '+94 76 555 1234', 'active'),
(4, 'Liam Barista', 'barista', 'barista@cafepos.com', '$2y$10$JotmnJ0xQASLfpZ7yseX.erv4x6.fPUKPPz2theKSGeuP4/VC5kSy', 'cashier', '+94 75 444 8899', 'active');

-- Settings
CREATE TABLE `settings` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `setting_key` VARCHAR(100) NOT NULL UNIQUE,
  `setting_value` TEXT NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE `categories` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `slug` VARCHAR(100) NOT NULL UNIQUE,
  `icon` VARCHAR(50) DEFAULT 'fa-mug-hot',
  `sort_order` INT DEFAULT 0,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `website_status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Products
CREATE TABLE `products` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `category_id` INT NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `code` VARCHAR(50) NOT NULL UNIQUE,
  `description` TEXT NULL,
  `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `cost_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `image` VARCHAR(255) NULL,
  `track_stock` TINYINT(1) NOT NULL DEFAULT 1,
  `stock_quantity` INT NOT NULL DEFAULT 100,
  `alert_quantity` INT NOT NULL DEFAULT 15,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `website_status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `product_images` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL UNIQUE,
  `image_path` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_product_images_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `product_variants` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL,
  `variant_name` VARCHAR(50) NOT NULL,
  `extra_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE `modifiers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_category_id` INT NULL DEFAULT NULL,
  `name` VARCHAR(100) NOT NULL,
  `category` VARCHAR(50) NOT NULL DEFAULT 'General',
  `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  KEY `idx_modifiers_product_category_id` (`product_category_id`),
  CONSTRAINT `fk_modifiers_product_category` FOREIGN KEY (`product_category_id`) REFERENCES `categories`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `tables` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `table_number` VARCHAR(20) NOT NULL UNIQUE,
  `name` VARCHAR(50) NOT NULL,
  `floor_area` VARCHAR(50) NOT NULL DEFAULT 'Indoor Lounge',
  `seating_capacity` INT NOT NULL DEFAULT 2,
  `status` ENUM('available', 'occupied', 'billed', 'reserved') NOT NULL DEFAULT 'available',
  `current_order_id` INT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `customers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `phone` VARCHAR(25) NOT NULL UNIQUE,
  `email` VARCHAR(100) NULL,
  `dob` DATE NULL,
  `address` TEXT NULL,
    `discount_type` ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
    `discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `discount_start` DATETIME NULL,
    `discount_end` DATETIME NULL,
  `loyalty_points` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_spent` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `notes` TEXT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cash Registers
CREATE TABLE `cash_registers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `opening_cash` DECIMAL(10,2) NOT NULL DEFAULT 5000.00,
  `closing_cash` DECIMAL(10,2) NULL,
  `total_cash_sales` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_card_sales` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_upi_sales` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_qr_sales` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `difference_amount` DECIMAL(10,2) NULL,
  `opening_time` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `closing_time` TIMESTAMP NULL,
  `status` ENUM('open', 'closed') NOT NULL DEFAULT 'open',
  `notes` TEXT NULL,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Orders
CREATE TABLE `orders` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `invoice_no` VARCHAR(50) NOT NULL UNIQUE,
  `order_type` ENUM('dine_in', 'takeaway', 'delivery') NOT NULL DEFAULT 'dine_in',
  `table_id` INT NULL,
  `customer_id` INT NULL,
  `promotion_id` INT NULL,
  `user_id` INT NOT NULL,
  `subtotal` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `promotion_discount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `normal_discount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `discount_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `tax_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `service_charge` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `grand_total` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `refund_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `refund_reason` TEXT NULL,
  `change_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `payment_method` ENUM('cash', 'card', 'upi', 'qr', 'split') NOT NULL DEFAULT 'cash',
  `cash_payment_amount` DECIMAL(10,2) NULL DEFAULT NULL,
  `card_payment_amount` DECIMAL(10,2) NULL DEFAULT NULL,
  `bank_transfer_payment_amount` DECIMAL(10,2) NULL DEFAULT NULL,
  `qr_payment_amount` DECIMAL(10,2) NULL DEFAULT NULL,
  `payment_status` ENUM('paid', 'unpaid', 'refunded', 'partially_refunded') NOT NULL DEFAULT 'paid',
  `order_status` ENUM('pending', 'preparing', 'ready', 'completed', 'cancelled') NOT NULL DEFAULT 'completed',
  `notes` TEXT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`table_id`) REFERENCES `tables`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `order_payment_edit_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `order_id` INT NOT NULL,
  `action_type` ENUM('allocation', 'payment_type') NOT NULL,
  `old_accounting_payment_type` VARCHAR(32) NOT NULL,
  `new_accounting_payment_type` VARCHAR(32) NOT NULL,
  `old_cash_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `new_cash_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `old_card_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `new_card_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `old_bank_transfer_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `new_bank_transfer_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `old_qr_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `new_qr_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `remark` TEXT NOT NULL,
  `changed_by_user_id` INT NULL,
  `changed_by_name` VARCHAR(100) NOT NULL,
  `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_order_payment_edit_logs_order` (`order_id`, `changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Order Items
CREATE TABLE `order_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `order_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `product_name` VARCHAR(150) NOT NULL,
  `variant_name` VARCHAR(50) NULL,
  `unit_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `quantity` INT NOT NULL DEFAULT 1,
  `subtotal` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `promotion_discount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `normal_discount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `promotion_free_quantity` INT NOT NULL DEFAULT 0,
  `modifiers_json` TEXT NULL,
  `notes` VARCHAR(255) NULL,
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Held Orders
CREATE TABLE `held_orders` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `hold_reference` VARCHAR(50) NOT NULL,
  `customer_name` VARCHAR(100) NULL,
  `customer_id` INT NULL,
  `table_id` INT NULL,
  `order_type` VARCHAR(20) NOT NULL DEFAULT 'dine_in',
  `cart_json` LONGTEXT NOT NULL,
  `total_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `cashier_id` INT NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`cashier_id`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Expenses
CREATE TABLE `expenses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `category` VARCHAR(50) NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `description` TEXT NOT NULL,
  `request_note` TEXT NULL,
  `request_status` ENUM('not_requested', 'pending', 'resolved') NOT NULL DEFAULT 'not_requested',
  `attachment_name` VARCHAR(255) NULL,
  `attachment_mime` VARCHAR(100) NULL,
  `user_id` INT NOT NULL,
  `expense_date` DATE NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `product_discount_history` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL,
  `discount_type` ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
  `discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `discount_start` DATETIME NULL,
  `discount_end` DATETIME NULL,
  `recorded_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `promotions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `promotion_type` ENUM('percentage', 'fixed', 'bogo', 'buy_x_get_y', 'combo', 'happy_hour', 'day_based', 'loyalty', 'first_order', 'minimum_spend') NOT NULL DEFAULT 'percentage',
  `discount_type` ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
  `discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `buy_quantity` INT NOT NULL DEFAULT 1,
  `get_quantity` INT NOT NULL DEFAULT 1,
  `analysis_category_ids` TEXT NULL,
  `analysis_product_ids` TEXT NULL,
  `analysis_reward_product_ids` TEXT NULL,
  `analysis_buy_quantity` INT NOT NULL DEFAULT 1,
  `analysis_get_quantity` INT NOT NULL DEFAULT 1,
  `second_product_ids` TEXT NULL,
  `second_buy_quantity` INT NOT NULL DEFAULT 1,
  `minimum_spend` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `minimum_points` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `day_of_week` TINYINT NULL,
  `start_at` DATETIME NULL,
  `end_at` DATETIME NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;