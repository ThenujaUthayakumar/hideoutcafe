<?php
/**
 * The Hide Out Cafe - Core Functions & Security Helpers
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

if (!defined('ROLE_SUPER_ADMIN')) {
    define('ROLE_SUPER_ADMIN', 'super_admin');
}

function e(?string $string): string {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

function sanitize($data) {
    if (is_array($data)) {
        return array_map('sanitize', $data);
    }
    return trim(strip_tags((string)$data));
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

function verify_csrf(?string $token = null): bool {
    $token = $token ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function isLoggedIn(): bool {
    return !empty($_SESSION['user_id']) && !empty($_SESSION['user_role']);
}

function currentUser(): ?array {
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id'    => $_SESSION['user_id'],
        'name'  => $_SESSION['user_name'] ?? 'User',
        'email' => $_SESSION['user_email'] ?? '',
        'role'  => $_SESSION['user_role'] ?? ROLE_CASHIER,
        'phone' => $_SESSION['user_phone'] ?? ''
    ];
}

function hasRole($roles): bool {
    if (!isLoggedIn()) return false;
    $userRole = $_SESSION['user_role'] ?? '';
    if (is_string($roles)) {
        $roles = [$roles];
    }
    if ($userRole === ROLE_SUPER_ADMIN && in_array(ROLE_ADMIN, $roles, true)) {
        return true;
    }
    return in_array($userRole, $roles, true);
}

function requireAuth(string $redirect = 'login.php'): void {
    if (!isLoggedIn()) {
        $_SESSION['flash_error'] = 'Please log in to continue.';
        header("Location: " . BASE_URL . "/$redirect");
        exit;
    }
}

function requireRole($roles, string $redirect = 'pos.php'): void {
    requireAuth();
    if (!hasRole($roles)) {
        $_SESSION['flash_error'] = 'Access denied. You do not have permission to view this page.';
        header("Location: " . BASE_URL . "/$redirect");
        exit;
    }
}

function setFlash(string $type, string $message): void {
    $_SESSION['flash_' . $type] = $message;
}

function getFlash(string $type): ?string {
    $key = 'flash_' . $type;
    if (!empty($_SESSION[$key])) {
        $msg = $_SESSION[$key];
        unset($_SESSION[$key]);
        return $msg;
    }
    return null;
}

function getSettings(?string $key = null) {
    static $settings = null;
    if ($settings === null) {
        try {
            $rows = db()->fetchAll("SELECT setting_key, setting_value FROM settings");
            $settings = [];
            foreach ($rows as $row) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {
            $settings = [
                'cafe_name' => 'The Hide Out Cafe',
                'cafe_tagline' => 'Artisan Coffee & Bistro - Sri Lanka',
                'cafe_phone' => '+94 77 123 4567',
                'cafe_email' => 'hello@thehideoutcafe.lk',
                'cafe_address' => 'No. 45 Beach Road, Colombo 03, Sri Lanka',
                'currency_symbol' => 'Rs.',
                'currency_code' => 'LKR',
                'tax_rate' => '0.00',
                'service_charge' => '0.00',
                'receipt_header' => "THE HIDE OUT CAFE\nSpecialty Coffee & Kitchen\nColombo, Sri Lanka",
                'receipt_footer' => "Thank you for visiting The Hide Out Cafe!\nFollow us on Instagram @TheHideOutCafeLK\nFree Wi-Fi: HideOutGuest / Pass: CoffeeTime",
                'invoice_prefix' => 'HOC-',
                'enable_loyalty' => '1',
                'points_per_dollar' => '1'
            ];
        }
    }

    if ($key !== null) {
        return $settings[$key] ?? null;
    }
    return $settings;
}

function updateSetting(string $key, string $value): bool {
    try {
        db()->query(
            "INSERT INTO settings (setting_key, setting_value) VALUES (:key, :val) 
             ON DUPLICATE KEY UPDATE setting_value = :val2",
            [':key' => $key, ':val' => $value, ':val2' => $value]
        );
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function formatCurrency($amount): string {
    $symbol = getSettings('currency_symbol') ?? 'Rs.';
    return $symbol . ' ' . number_format((float)$amount, 2);
}

function formatDate(?string $date, string $format = 'M d, Y h:i A'): string {
    if (empty($date)) return '-';
    return date($format, strtotime($date));
}

function ensureProductDiscountSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $columns = db()->fetchAll("SHOW COLUMNS FROM products");
        $existing = array_column($columns, 'Field');
        $definitions = [
            'discount_type' => "ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage'",
            'discount_value' => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
            'discount_start' => 'DATETIME NULL',
            'discount_end' => 'DATETIME NULL'
        ];
        foreach ($definitions as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                db()->query("ALTER TABLE products ADD COLUMN `$column` $definition");
            }
        }
    } catch (Exception $e) {
        // The schema file remains the source of truth for fresh installations.
    }
}

function ensureProductWebsiteStatusSchema(): void {
    static $checked = false;
    if ($checked) return;

    if (!db()->fetchOne("SHOW COLUMNS FROM products LIKE 'website_status'")) {
        db()->query("ALTER TABLE products ADD COLUMN website_status ENUM('active', 'inactive') NOT NULL DEFAULT 'active' AFTER status");
    }

    $checked = true;
}

function ensureModifierCategorySchema(): void {
    static $checked = false;
    if ($checked) return;

    $columns = db()->fetchAll("SHOW COLUMNS FROM modifiers");
    $existing = array_column($columns, 'Field');
    if (!in_array('product_category_id', $existing, true)) {
        db()->query("ALTER TABLE modifiers ADD COLUMN product_category_id INT NULL DEFAULT NULL AFTER id");
    }

    $categoryIndex = db()->fetchOne("SHOW INDEX FROM modifiers WHERE Key_name = 'idx_modifiers_product_category_id'");
    if (!$categoryIndex) {
        db()->query("ALTER TABLE modifiers ADD INDEX idx_modifiers_product_category_id (product_category_id)");
    }

    $categoryForeignKey = db()->fetchOne(
        "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'modifiers'
         AND COLUMN_NAME = 'product_category_id' AND REFERENCED_TABLE_NAME = 'categories' LIMIT 1"
    );
    if (!$categoryForeignKey) {
        db()->query(
            "ALTER TABLE modifiers ADD CONSTRAINT fk_modifiers_product_category
             FOREIGN KEY (product_category_id) REFERENCES categories(id) ON DELETE SET NULL"
        );
    }

    $checked = true;
}

function getActiveProductDiscount(array $product, ?int $timestamp = null): float {
    $value = max(0, (float)($product['discount_value'] ?? 0));
    if ($value <= 0) return 0.0;

    $now = $timestamp ?? time();
    $start = !empty($product['discount_start']) ? strtotime($product['discount_start']) : null;
    $end = !empty($product['discount_end']) ? strtotime($product['discount_end']) : null;
    if (($start !== null && $now < $start) || ($end !== null && $now > $end)) return 0.0;

    return $value;
}

function ensureCustomerDobSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        if (!db()->fetchOne("SHOW COLUMNS FROM customers LIKE 'dob'")) {
            db()->query("ALTER TABLE customers ADD COLUMN dob DATE NULL AFTER email");
        }
    } catch (Exception $e) {
        // The schema file remains the source of truth for fresh installations.
    }
}

function normalizeCustomerDob($value): ?string {
    $value = sanitize($value);
    if ($value === '') {
        return null;
    }

    if (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/', $value, $parts)) {
        throw new InvalidArgumentException('Enter a valid date of birth using a 4-digit year.');
    }

    $year = (int)$parts[1];
    $month = (int)$parts[2];
    $day = (int)$parts[3];
    if ($year < 1900 || $year > (int)date('Y') || !checkdate($month, $day, $year)) {
        throw new InvalidArgumentException('Enter a valid date of birth using a 4-digit year.');
    }

    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

function validateOrderDiscount(string $discountType, float $discountValue, float $eligibleSubtotal, float $minimumPayable): void {
    $discountValue = max(0, $discountValue);
    if (!in_array($discountType, ['percentage', 'fixed'], true)) {
        throw new InvalidArgumentException('Select a valid discount mode.');
    }
    if ($eligibleSubtotal <= 0) {
        throw new InvalidArgumentException('Discount cannot make the bill amount zero.');
    }

    if ($discountType === 'percentage') {
        if ($discountValue >= 100) {
            throw new InvalidArgumentException('Discount must leave an amount greater than zero.');
        }
    } else {
        $maximumFixedDiscount = max(0, $eligibleSubtotal - $minimumPayable);
        if ($discountValue > $maximumFixedDiscount + 0.009) {
            throw new InvalidArgumentException(
                'Fixed discount is too high. The bill must remain at least ' . number_format($minimumPayable, 2) . '.'
            );
        }
    }
}

function ensureCategoryWebsiteStatusSchema(): void {
    static $checked = false;
    if ($checked) return;

    if (!db()->fetchOne("SHOW COLUMNS FROM categories LIKE 'website_status'")) {
        db()->query("ALTER TABLE categories ADD COLUMN website_status ENUM('active', 'inactive') NOT NULL DEFAULT 'active' AFTER status");
    }

    $checked = true;
}

function ensureUserUsernameSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $columns = db()->fetchAll("SHOW COLUMNS FROM users");
        $existing = array_column($columns, 'Field');
        if (!in_array('username', $existing, true)) {
            db()->query("ALTER TABLE users ADD COLUMN username VARCHAR(50) NULL AFTER name");
        }
        $emailIndex = db()->fetchOne("SHOW INDEX FROM users WHERE Column_name = 'email' AND Non_unique = 0");
        if ($emailIndex) {
            db()->query("ALTER TABLE users DROP INDEX `{$emailIndex['Key_name']}`");
        }

        $users = db()->fetchAll("SELECT id, email FROM users WHERE username IS NULL OR username = ''");
        foreach ($users as $user) {
            $base = strtolower((string)preg_replace('/[^a-zA-Z0-9_]/', '', (string)strstr($user['email'], '@', true)));
            $base = substr($base ?: 'user', 0, 44);
            $username = $base;
            $suffix = 1;
            while (db()->fetchOne("SELECT id FROM users WHERE username = :username AND id != :id LIMIT 1", [':username' => $username, ':id' => $user['id']])) {
                $username = $base . $suffix++;
            }
            db()->query("UPDATE users SET username = :username WHERE id = :id", [':username' => $username, ':id' => $user['id']]);
        }
        $usernameIndex = db()->fetchOne("SHOW INDEX FROM users WHERE Column_name = 'username' AND Non_unique = 0");
        if (!$usernameIndex) {
            db()->query("ALTER TABLE users MODIFY username VARCHAR(50) NOT NULL");
            db()->query("ALTER TABLE users ADD UNIQUE KEY `uq_users_username` (username)");
        }
    } catch (Exception $e) {
        // The schema files remain the source of truth for fresh installations.
    }
}

function ensureUserSuperAdminRoleSchema(): void {
    static $checked = false;
    if ($checked) return;

    $roleColumn = db()->fetchOne("SHOW COLUMNS FROM users LIKE 'role'");
    if (!$roleColumn) {
        throw new RuntimeException('The users table does not have a role column.');
    }
    if (strpos((string)$roleColumn['Type'], "'super_admin'") === false) {
        db()->query(
            "ALTER TABLE users MODIFY role ENUM('super_admin', 'admin', 'manager', 'cashier') NOT NULL DEFAULT 'cashier'"
        );
    }

    $checked = true;
}

function ensureProductImagesSchema(): void {
    static $checked = false;
    if ($checked) return;

    db()->query(
        "CREATE TABLE IF NOT EXISTS product_images (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL UNIQUE,
            image_path VARCHAR(255) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_product_images_product FOREIGN KEY (product_id)
                REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $checked = true;
}

function ensurePromotionsSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        db()->query(
            "CREATE TABLE IF NOT EXISTS promotions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                promotion_type ENUM('percentage', 'fixed', 'bogo', 'buy_x_get_y', 'combo', 'happy_hour', 'day_based', 'loyalty', 'first_order', 'minimum_spend') NOT NULL DEFAULT 'percentage',
                discount_type ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
                discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                buy_quantity INT NOT NULL DEFAULT 1,
                get_quantity INT NOT NULL DEFAULT 1,
                analysis_category_ids TEXT NULL,
                analysis_product_ids TEXT NULL,
                analysis_reward_product_ids TEXT NULL,
                analysis_buy_quantity INT NOT NULL DEFAULT 1,
                analysis_get_quantity INT NOT NULL DEFAULT 1,
                second_product_ids TEXT NULL,
                second_buy_quantity INT NOT NULL DEFAULT 1,
                minimum_spend DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                minimum_points DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                day_of_week TINYINT NULL,
                start_at DATETIME NULL,
                end_at DATETIME NULL,
                status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $columns = db()->fetchAll('SHOW COLUMNS FROM promotions');
        $existing = array_column($columns, 'Field');
        $definitions = [
            'promotion_type' => "ENUM('percentage', 'fixed', 'bogo', 'buy_x_get_y', 'combo', 'happy_hour', 'day_based', 'loyalty', 'first_order', 'minimum_spend') NOT NULL DEFAULT 'percentage'",
            'buy_quantity' => 'INT NOT NULL DEFAULT 1',
            'get_quantity' => 'INT NOT NULL DEFAULT 1',
            'analysis_category_ids' => 'TEXT NULL',
            'analysis_product_ids' => 'TEXT NULL',
            'analysis_reward_product_ids' => 'TEXT NULL',
            'analysis_buy_quantity' => 'INT NOT NULL DEFAULT 1',
            'analysis_get_quantity' => 'INT NOT NULL DEFAULT 1',
            'second_product_ids' => 'TEXT NULL',
            'second_buy_quantity' => 'INT NOT NULL DEFAULT 1',
            'minimum_spend' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
            'minimum_points' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
            'day_of_week' => 'TINYINT NULL'
        ];
        foreach ($definitions as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                db()->query("ALTER TABLE promotions ADD COLUMN `$column` $definition");
            }
        }
        $orderColumns = db()->fetchAll('SHOW COLUMNS FROM orders');
        $orderExisting = array_column($orderColumns, 'Field');
        if (!in_array('promotion_id', $orderExisting, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN promotion_id INT NULL AFTER customer_id");
        }
        if (!in_array('promotion_ids', $orderExisting, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN promotion_ids TEXT NULL AFTER promotion_id");
        }
        if (!in_array('promotion_names', $orderExisting, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN promotion_names TEXT NULL AFTER promotion_ids");
        }
        if (!in_array('promotion_breakdown', $orderExisting, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN promotion_breakdown TEXT NULL AFTER promotion_names");
        }
    } catch (Exception $e) {
        // The schema files remain the source of truth for fresh installations.
    }
}

function getPromotionTypeLabel(string $type): string {
    return [
        'percentage' => 'Percentage Discount', 'fixed' => 'Fixed Amount Discount',
        'bogo' => 'Buy One Get One', 'buy_x_get_y' => 'Buy X Get Y',
        'combo' => 'Combo / Meal Deal', 'happy_hour' => 'Happy Hour',
        'day_based' => 'Day-Based Promotion', 'loyalty' => 'Customer / Loyalty',
        'first_order' => 'First Order / New Customer', 'minimum_spend' => 'Minimum Spend'
    ][$type] ?? 'Promotion';
}

function getPromotionOfferSummary(array $promotion, string $currency = 'Rs.'): string {
    $type = (string)($promotion['promotion_type'] ?? '');
    if ($type === 'combo') {
        return 'Bundle price ' . $currency . ' ' . number_format((float)($promotion['discount_value'] ?? 0), 2);
    }
    if (in_array($type, ['bogo', 'buy_x_get_y'], true)) {
        $buy = max(1, (int)($promotion['analysis_buy_quantity'] ?? $promotion['buy_quantity'] ?? 1));
        $get = max(1, (int)($promotion['analysis_get_quantity'] ?? $promotion['get_quantity'] ?? 1));
        return 'Buy ' . $buy . ', get ' . $get . ' free';
    }
    return ($promotion['discount_type'] ?? 'percentage') === 'fixed'
        ? $currency . ' ' . number_format((float)($promotion['discount_value'] ?? 0), 2)
        : number_format((float)($promotion['discount_value'] ?? 0), 2) . '%';
}

function calculateProductPromotionDiscount(array $promotion, array $lines): float {
    $readIds = static function ($value): array {
        if ($value === null || $value === '') return [];
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$value)), static function ($id) {
            return $id > 0;
        })));
    };
    $countFor = static function (array $ids, ?int $promotionId = null) use ($lines): int {
        if (!$ids) return 0;
        $hasTaggedLines = $promotionId !== null && array_filter($lines, static function ($line) use ($ids, $promotionId) {
            return in_array((int)$line['product_id'], $ids, true) && (int)($line['promotion_id'] ?? 0) === $promotionId;
        });
        $count = 0;
        foreach ($lines as $line) {
            if (in_array((int)$line['product_id'], $ids, true)
                && (!$hasTaggedLines || (int)($line['promotion_id'] ?? 0) === $promotionId)) {
                $count += max(0, (int)$line['quantity']);
            }
        }
        return $count;
    };
    $unitPricesFor = static function (array $ids, ?int $promotionId = null) use ($lines): array {
        $prices = [];
        $taggedRewardsExist = $promotionId !== null && array_filter($lines, static function ($line) use ($ids, $promotionId) {
            return in_array((int)$line['product_id'], $ids, true)
                && (int)($line['promotion_id'] ?? 0) === $promotionId;
        });
        foreach ($lines as $line) {
            if (!in_array((int)$line['product_id'], $ids, true)) continue;
            if ($taggedRewardsExist && (int)($line['promotion_id'] ?? 0) !== $promotionId) continue;
            $quantity = max(0, (int)$line['quantity']);
            $subtotal = max(0, (float)$line['subtotal'] - (float)($line['promotion_discount'] ?? 0));
            if ($quantity < 1) continue;
            $unitPrice = $subtotal / $quantity;
            for ($i = 0; $i < $quantity; $i++) $prices[] = $unitPrice;
        }
        rsort($prices, SORT_NUMERIC);
        return $prices;
    };

    $type = (string)($promotion['promotion_type'] ?? '');
    $buyIds = $readIds($promotion['analysis_product_ids'] ?? null);
    $rewardIds = $readIds($promotion['analysis_reward_product_ids'] ?? null);
    $secondIds = $readIds($promotion['second_product_ids'] ?? null);
    $buyQuantity = max(1, (int)($promotion['analysis_buy_quantity'] ?? $promotion['buy_quantity'] ?? 1));
    $secondBuyQuantity = max(1, (int)($promotion['second_buy_quantity'] ?? 1));
    if (!$buyIds || !in_array($type, ['bogo', 'buy_x_get_y', 'combo'], true)) return 0.0;
    if ($type === 'combo' && array_intersect($buyIds, $secondIds)) return 0.0;

    if ($type === 'combo') {
        if (!$secondIds) return 0.0;
        $promotionId = isset($promotion['id']) ? (int)$promotion['id'] : null;
        $groups = intdiv($countFor($buyIds, $promotionId), $buyQuantity);
        $groups = min($groups, intdiv($countFor($secondIds, $promotionId), $secondBuyQuantity));
        if ($groups < 1) return 0.0;
        $firstPrices = $unitPricesFor($buyIds, $promotionId);
        $firstNeeded = $buyQuantity * $groups;
        $secondPrices = $unitPricesFor($secondIds, $promotionId);
        $secondNeeded = $secondBuyQuantity * $groups;
        if (count($firstPrices) < $firstNeeded || count($secondPrices) < $secondNeeded) return 0.0;
        $bundleGross = array_sum(array_slice($firstPrices, 0, $firstNeeded))
            + array_sum(array_slice($secondPrices, 0, $secondNeeded));
        $addonTotal = 0.0;
        $taggedLinesExist = $promotionId !== null && array_filter($lines, static function ($line) use ($buyIds, $secondIds, $promotionId) {
            return in_array((int)$line['product_id'], array_merge($buyIds, $secondIds), true)
                && (int)($line['promotion_id'] ?? 0) === $promotionId;
        });
        foreach ($lines as $line) {
            if (!in_array((int)$line['product_id'], array_merge($buyIds, $secondIds), true)) continue;
            if ($taggedLinesExist && (int)($line['promotion_id'] ?? 0) !== $promotionId) continue;
            $modifiers = is_array($line['modifiers'] ?? null)
                ? $line['modifiers']
                : (json_decode((string)($line['modifiers_json'] ?? '[]'), true) ?: []);
            $perItemAddons = array_sum(array_map(static function ($modifier) {
                return max(0, (float)($modifier['price'] ?? 0));
            }, is_array($modifiers) ? $modifiers : []));
            $addonTotal += $perItemAddons * max(0, (int)$line['quantity']);
        }
        return max(0.0, $bundleGross - (max(0.0, (float)($promotion['discount_value'] ?? 0)) * $groups + $addonTotal));
    }

    if (!$rewardIds || array_intersect($buyIds, $rewardIds)) return 0.0;
    // Eligible products are alternatives within one offer, not separate group counters.
    $groups = intdiv($countFor($buyIds, isset($promotion['id']) ? (int)$promotion['id'] : null), $buyQuantity);
    if ($groups < 1) return 0.0;

    $freeQuantity = max(1, (int)($promotion['analysis_get_quantity'] ?? $promotion['get_quantity'] ?? 1)) * $groups;
    $rewardPrices = $unitPricesFor($rewardIds, isset($promotion['id']) ? (int)$promotion['id'] : null);
    if (count($rewardPrices) < $freeQuantity) return 0.0;
    return array_sum(array_slice($rewardPrices, 0, $freeQuantity));
}

function calculateProductPromotionFreeQuantities(array $promotion, array $lines, float $discountLimit): array {
    $readIds = static function ($value): array {
        if ($value === null || $value === '') return [];
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$value)), static function ($id) {
            return $id > 0;
        })));
    };
    $buyIds = $readIds($promotion['analysis_product_ids'] ?? null);
    $rewardIds = $readIds($promotion['analysis_reward_product_ids'] ?? null);
    $type = (string)($promotion['promotion_type'] ?? '');
    if (!$buyIds || !$rewardIds || !in_array($type, ['bogo', 'buy_x_get_y'], true)
        || array_intersect($buyIds, $rewardIds)) {
        return [];
    }

    $buyQuantity = max(1, (int)($promotion['analysis_buy_quantity'] ?? $promotion['buy_quantity'] ?? 1));
    $getQuantity = max(1, (int)($promotion['analysis_get_quantity'] ?? $promotion['get_quantity'] ?? 1));
    $buyQuantityTotal = 0;
    $taggedBuyLinesExist = !empty($promotion['id']) && array_filter($lines, static function ($line) use ($buyIds, $promotion) {
        return in_array((int)$line['product_id'], $buyIds, true)
            && (int)($line['promotion_id'] ?? 0) === (int)$promotion['id'];
    });
    foreach ($lines as $line) {
        if (in_array((int)$line['product_id'], $buyIds, true)
            && (!$taggedBuyLinesExist || (int)($line['promotion_id'] ?? 0) === (int)$promotion['id'])) {
            $buyQuantityTotal += max(0, (int)$line['quantity']);
        }
    }
    $groups = intdiv($buyQuantityTotal, $buyQuantity);
    $remainingFreeQuantity = $groups * $getQuantity;
    if ($remainingFreeQuantity < 1) return [];

    $availableRewardQuantity = 0;
    $rewardCandidates = [];
    $taggedRewardsExist = !empty($promotion['id']) && array_filter($lines, static function ($line) use ($rewardIds, $promotion) {
        return in_array((int)$line['product_id'], $rewardIds, true)
            && (int)($line['promotion_id'] ?? 0) === (int)$promotion['id'];
    });
    foreach ($lines as $line) {
        if (!in_array((int)$line['product_id'], $rewardIds, true)) continue;
        if ($taggedRewardsExist && (int)($line['promotion_id'] ?? 0) !== (int)$promotion['id']) continue;
        $quantity = max(0, (int)$line['quantity']);
        if ($quantity < 1) continue;
        $availableRewardQuantity += $quantity;
        $lineSubtotal = max(0, (float)$line['subtotal'] - (float)($line['promotion_discount'] ?? 0));
        $rewardCandidates[] = [
            'item_id' => (int)($line['item_id'] ?? 0),
            'quantity' => $quantity,
            'unit_price' => $lineSubtotal / $quantity,
        ];
    }
    if ($availableRewardQuantity < $remainingFreeQuantity) return [];

    usort($rewardCandidates, static function ($a, $b) {
        return $b['unit_price'] <=> $a['unit_price'];
    });
    $freeQuantities = [];
    $discountUsed = 0.0;
    foreach ($rewardCandidates as $candidate) {
        if ($remainingFreeQuantity < 1) break;
        $unitPrice = $candidate['unit_price'];
        $affordableQuantity = $unitPrice <= 0
            ? $candidate['quantity']
            : max(0, (int)floor(($discountLimit - $discountUsed + 0.009) / $unitPrice));
        $freeQuantity = min($remainingFreeQuantity, $candidate['quantity'], $affordableQuantity);
        if ($freeQuantity < 1) continue;

        $itemId = $candidate['item_id'];
        if ($itemId > 0) {
            $freeQuantities[$itemId] = ($freeQuantities[$itemId] ?? 0) + $freeQuantity;
        }
        $discountUsed += $unitPrice * $freeQuantity;
        $remainingFreeQuantity -= $freeQuantity;
    }

    return $freeQuantities;
}

function aggregatePromotionFreeItems(array $items): array {
    $aggregated = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;

        $productName = trim((string)($item['product_name'] ?? 'Item'));
        $productId = (int)($item['product_id'] ?? 0);
        $key = $productId > 0 ? 'product:' . $productId : 'name:' . strtolower($productName);
        $quantity = array_key_exists('promotion_free_quantity', $item)
            ? max(0, (int)$item['promotion_free_quantity'])
            : max(0, (int)($item['quantity'] ?? 0));
        if ($quantity === 0) continue;

        if (!isset($aggregated[$key])) {
            $item['product_name'] = $productName;
            $item['quantity'] = 0;
            unset($item['item_id']);
            $aggregated[$key] = $item;
        }
        $aggregated[$key]['quantity'] += $quantity;
    }

    return array_values($aggregated);
}

function getOrderBillPresentation(array $order, array $items, ?array $promotion): array {
    $readIds = static function ($value): array {
        if ($value === null || $value === '') return [];
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$value)), static function ($id) {
            return $id > 0;
        })));
    };

    $combo = null;
    $comboQuantities = [];
    if (($promotion['promotion_type'] ?? '') === 'combo') {
        $buyIds = $readIds($promotion['analysis_product_ids'] ?? null);
        $secondIds = $readIds($promotion['second_product_ids'] ?? null);
        $buyQuantity = max(1, (int)($promotion['analysis_buy_quantity'] ?? $promotion['buy_quantity'] ?? 1));
        $secondBuyQuantity = max(1, (int)($promotion['second_buy_quantity'] ?? 1));
        if ($buyIds && $secondIds && !array_intersect($buyIds, $secondIds)) {
            $countFor = static function (array $ids) use ($items): int {
                $count = 0;
                foreach ($items as $item) {
                    if (in_array((int)$item['product_id'], $ids, true)) {
                        $count += max(0, (int)$item['quantity']);
                    }
                }
                return $count;
            };
            $groups = min(
                intdiv($countFor($buyIds), $buyQuantity),
                intdiv($countFor($secondIds), $secondBuyQuantity)
            );
            if ($groups > 0) {
                $allocate = static function (array $ids, int $needed) use ($items, &$comboQuantities): ?array {
                    $candidates = [];
                    foreach ($items as $index => $item) {
                        $quantity = max(0, (int)$item['quantity']);
                        if ($quantity < 1 || !in_array((int)$item['product_id'], $ids, true)) continue;
                        $unitPrice = max(
                            0,
                            (float)$item['subtotal'] - (float)($item['promotion_discount'] ?? 0)
                        ) / $quantity;
                        $candidates[] = ['index' => $index, 'quantity' => $quantity, 'unit_price' => $unitPrice];
                    }
                    usort($candidates, static function ($a, $b) {
                        return $b['unit_price'] <=> $a['unit_price'];
                    });

                    $included = [];
                    $includedValue = 0.0;
                    foreach ($candidates as $candidate) {
                        if ($needed < 1) break;
                        $quantity = min($needed, $candidate['quantity']);
                        $included[$candidate['index']] = $quantity;
                        $comboQuantities[$candidate['index']] = ($comboQuantities[$candidate['index']] ?? 0) + $quantity;
                        $includedValue += $candidate['unit_price'] * $quantity;
                        $needed -= $quantity;
                    }
                    return $needed === 0 ? ['quantities' => $included, 'value' => $includedValue] : null;
                };

                $first = $allocate($buyIds, $buyQuantity * $groups);
                $second = $allocate($secondIds, $secondBuyQuantity * $groups);
                if ($first !== null && $second !== null) {
                    $contents = [];
                    foreach ([$first['quantities'], $second['quantities']] as $includedItems) {
                        foreach ($includedItems as $index => $quantity) {
                            $item = $items[$index];
                            $label = (string)$item['product_name'];
                            if (!empty($item['variant_name'])) {
                                $label .= ' (' . $item['variant_name'] . ')';
                            }
                            $contents[$label] = ($contents[$label] ?? 0) + $quantity;
                        }
                    }
                    $itemPromotionDiscount = array_sum(array_map(static function ($item) {
                        return max(0, (float)($item['promotion_discount'] ?? 0));
                    }, $items));
                    $orderPromotionDiscount = max(
                        $itemPromotionDiscount,
                        (float)($order['promotion_discount'] ?? 0)
                    );
                    if (!empty($order['promotion_breakdown'])) {
                        $savedBreakdown = json_decode((string)$order['promotion_breakdown'], true);
                        $bundleSavings = is_array($savedBreakdown)
                            ? array_sum(array_map(static function ($savedPromotion) {
                                return ($savedPromotion['type'] ?? '') === 'combo'
                                    ? max(0, (float)($savedPromotion['discount'] ?? 0))
                                    : 0;
                            }, $savedBreakdown))
                            : 0;
                    } else {
                        $bundleSavings = max(0, $orderPromotionDiscount - $itemPromotionDiscount);
                    }
                    $comboGross = $first['value'] + $second['value'];
                    $bundleTotal = max(0, $comboGross - min($comboGross, $bundleSavings));
                    $combo = [
                        'name' => (string)($promotion['name'] ?? 'Combo Meal'),
                        'quantity' => $groups,
                        'total' => $bundleTotal,
                        'contents' => $contents
                    ];
                } else {
                    $comboQuantities = [];
                }
            }
        }
    }

    $itemPromotionDiscount = array_sum(array_map(static function ($item) {
        return max(0, (float)($item['promotion_discount'] ?? 0));
    }, $items));
    $orderPromotionDiscount = max(
        $itemPromotionDiscount,
        (float)($order['promotion_discount'] ?? 0)
    );
    $orderLevelPromotionDiscount = max(0, $orderPromotionDiscount - $itemPromotionDiscount);
    $presentationItems = [];
    $eligibleForOrderPromotion = 0.0;
    foreach ($items as $index => $item) {
        $quantity = max(0, (int)$item['quantity']);
        $freeQuantity = min($quantity, max(0, (int)($item['promotion_free_quantity'] ?? 0)));
        $comboQuantity = min(
            max(0, $quantity - $freeQuantity),
            max(0, (int)($comboQuantities[$index] ?? 0))
        );
        $billQuantity = max(0, $quantity - $freeQuantity - $comboQuantity);
        $unitSubtotal = $quantity > 0
            ? max(0, (float)$item['subtotal'] - (float)($item['promotion_discount'] ?? 0)) / $quantity
            : 0;
        $billSubtotal = $unitSubtotal * $billQuantity;
        $presentationItems[] = [
            'item' => $item,
            'quantity' => $billQuantity,
            'subtotal' => $billSubtotal,
            'free_quantity' => $freeQuantity,
            'combo_quantity' => $comboQuantity
        ];
        if ((float)($item['promotion_discount'] ?? 0) <= 0) {
            $eligibleForOrderPromotion += $billSubtotal;
        }
    }

    // New orders list every configured offer set below by its saved promotion
    // name, so do not also render the legacy single-combo summary row.
    if (!empty($order['promotion_breakdown'])) {
        $combo = null;
        $comboQuantities = [];
    }

    $promotionType = (string)($promotion['promotion_type'] ?? '');
    $hasSavedPromotionBreakdown = !empty($order['promotion_breakdown']);
    $hasSeparateOrderPromotion = !$hasSavedPromotionBreakdown
        && $promotionType !== 'combo'
        && !in_array($promotionType, ['bogo', 'buy_x_get_y'], true);
    if ($hasSeparateOrderPromotion && $eligibleForOrderPromotion > 0 && $orderLevelPromotionDiscount > 0) {
        foreach ($presentationItems as &$presentationItem) {
            $item = $presentationItem['item'];
            if ((float)($item['promotion_discount'] ?? 0) > 0 || $presentationItem['subtotal'] <= 0) continue;
            $allocatedDiscount = $orderLevelPromotionDiscount
                * $presentationItem['subtotal'] / $eligibleForOrderPromotion;
            $presentationItem['subtotal'] = max(0, $presentationItem['subtotal'] - $allocatedDiscount);
        }
        unset($presentationItem);
    }

    $displaySubtotal = array_sum(array_column($presentationItems, 'subtotal')) + (float)($combo['total'] ?? 0);
    if (!empty($order['promotion_breakdown'])) {
        $displaySubtotal = max(0.0, (float)($order['subtotal'] ?? 0) - $orderPromotionDiscount);
    }
    $normalDiscount = max(0.0, (float)($order['normal_discount'] ?? 0));
    if ($normalDiscount <= 0) {
        $normalDiscount = max(0.0, (float)($order['discount_amount'] ?? 0) - $orderPromotionDiscount);
    }

    return [
        'items' => $presentationItems,
        'combo' => $combo,
        'subtotal' => $displaySubtotal,
        'normal_discount' => $normalDiscount
    ];
}

function getPaymentMethodLabel(string $method): string {
    if ($method === 'upi') return 'Bank Transfer';
    if ($method === 'qr') return 'QR Payment';
    return $method;
}

function getActivePromotionForProduct(array $product, ?int $timestamp = null): ?array {
    return null;
}

function getActivePromotions(?int $timestamp = null): array {
    ensurePromotionsSchema();
    $now = date('Y-m-d H:i:s', $timestamp ?? time());
    try {
        return db()->fetchAll(
            "SELECT * FROM promotions WHERE status = 'active'
             AND (start_at IS NULL OR start_at <= :start_at)
             AND (end_at IS NULL OR end_at >= :end_at)
             AND (day_of_week IS NULL OR day_of_week = WEEKDAY(:day_check) + 1)
             ORDER BY id DESC",
            [':start_at' => $now, ':end_at' => $now, ':day_check' => $now]
        );
    } catch (Exception $e) {
        return [];
    }
}

function ensureOrderRefundSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $columns = db()->fetchAll("SHOW COLUMNS FROM orders");
        $existing = array_column($columns, 'Field');
        if (!in_array('refund_amount', $existing, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN refund_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER paid_amount");
        }
        if (!in_array('refund_reason', $existing, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN refund_reason TEXT NULL AFTER refund_amount");
        }
        db()->query("ALTER TABLE orders MODIFY payment_status ENUM('paid','unpaid','refunded','partially_refunded') NOT NULL DEFAULT 'paid'");
    } catch (Exception $e) {
        // Schema upgrades are best-effort for older installations.
    }
}

function ensureOrderPaymentAllocationSchema(): void {
    static $checked = false;
    if ($checked) return;

    $columns = db()->fetchAll("SHOW COLUMNS FROM orders");
    $existing = array_column($columns, 'Field');
    $definitions = [
        'cash_payment_amount' => 'DECIMAL(10,2) NULL DEFAULT NULL',
        'card_payment_amount' => 'DECIMAL(10,2) NULL DEFAULT NULL',
        'bank_transfer_payment_amount' => 'DECIMAL(10,2) NULL DEFAULT NULL',
        'qr_payment_amount' => 'DECIMAL(10,2) NULL DEFAULT NULL'
    ];
    foreach ($definitions as $column => $definition) {
        if (!in_array($column, $existing, true)) {
            db()->query("ALTER TABLE orders ADD COLUMN `$column` $definition");
        }
    }
    foreach ($columns as $column) {
        if ($column['Field'] === 'payment_method' && strpos((string)$column['Type'], "'qr'") === false) {
            db()->query("ALTER TABLE orders MODIFY payment_method ENUM('cash', 'card', 'upi', 'qr', 'split') NOT NULL DEFAULT 'cash'");
            break;
        }
    }

    ensureCashRegisterQrSalesSchema();

    $checked = true;
}

function ensureCashRegisterQrSalesSchema(): void {
    static $checked = false;
    if ($checked) return;

    $columns = db()->fetchAll("SHOW COLUMNS FROM cash_registers");
    if (!in_array('total_qr_sales', array_column($columns, 'Field'), true)) {
        db()->query("ALTER TABLE cash_registers ADD COLUMN total_qr_sales DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER total_upi_sales");
    }

    $checked = true;
}

function ensureOrderPaymentEditLogSchema(): void {
    static $checked = false;
    if ($checked) return;

    db()->query(
        "CREATE TABLE IF NOT EXISTS order_payment_edit_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            action_type ENUM('allocation', 'payment_type') NOT NULL,
            old_accounting_payment_type VARCHAR(32) NOT NULL,
            new_accounting_payment_type VARCHAR(32) NOT NULL,
            old_cash_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            new_cash_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            old_card_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            new_card_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            old_bank_transfer_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            new_bank_transfer_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            old_qr_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            new_qr_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            remark TEXT NOT NULL,
            changed_by_user_id INT NULL,
            changed_by_name VARCHAR(100) NOT NULL,
            changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_order_payment_edit_logs_order (order_id, changed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $columns = db()->fetchAll("SHOW COLUMNS FROM order_payment_edit_logs");
    $existing = array_column($columns, 'Field');
    foreach ([
        'old_qr_amount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'new_qr_amount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00'
    ] as $column => $definition) {
        if (!in_array($column, $existing, true)) {
            db()->query("ALTER TABLE order_payment_edit_logs ADD COLUMN `$column` $definition");
        }
    }

    $checked = true;
}

function ensureOrderDiscountSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $columns = db()->fetchAll("SHOW COLUMNS FROM orders");
        $existing = array_column($columns, 'Field');
        foreach (['promotion_discount', 'normal_discount'] as $column) {
            if (!in_array($column, $existing, true)) {
                db()->query("ALTER TABLE orders ADD COLUMN `$column` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER discount_amount");
            }
        }
        $itemColumns = db()->fetchAll("SHOW COLUMNS FROM order_items");
        $itemExisting = array_column($itemColumns, 'Field');
        foreach (['promotion_discount', 'normal_discount'] as $column) {
            if (!in_array($column, $itemExisting, true)) {
                db()->query("ALTER TABLE order_items ADD COLUMN `$column` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER subtotal");
            }
        }
        if (!in_array('promotion_free_quantity', $itemExisting, true)) {
            db()->query("ALTER TABLE order_items ADD COLUMN promotion_free_quantity INT NOT NULL DEFAULT 0 AFTER normal_discount");
        }
        db()->query(
            "CREATE TABLE IF NOT EXISTS product_discount_history (
                id INT AUTO_INCREMENT PRIMARY KEY,
                product_id INT NOT NULL,
                discount_type ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
                discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                discount_start DATETIME NULL,
                discount_end DATETIME NULL,
                recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Exception $e) {
        // The schema files remain the source of truth for fresh installations.
    }
}

function paginationUrl(array $params, int $page): string {
    $params['page'] = $page;
    return '?' . http_build_query(array_filter($params, static function ($value) {
        return $value !== '' && $value !== null && $value !== 'all' && $value !== 0;
    }));
}

function renderPagination(int|string $page, int $total, int $perPage, array $params = [], bool $dark = false): string {
    if (is_string($page)) {
        $page = max(1, (int)($_GET['page'] ?? 1));
    }
    $totalPages = max(1, (int)ceil($total / $perPage));
    if ($totalPages <= 1) return '';

    $page = min(max(1, $page), $totalPages);
    $buttonClass = $dark
        ? 'border-stone-700 bg-stone-800 text-stone-300 hover:bg-stone-700'
        : 'border-stone-200 bg-white text-stone-700 hover:bg-stone-50';
    $activeClass = $dark ? 'border-red-600 bg-red-600 text-white' : 'border-amber-800 bg-amber-800 text-white';
    $disabledClass = 'pointer-events-none opacity-40';
    $html = '<nav class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-xs" aria-label="Pagination">';
    $first = (($page - 1) * $perPage) + 1;
    $last = min($page * $perPage, $total);
    $html .= '<span class="font-semibold ' . ($dark ? 'text-stone-400' : 'text-stone-500') . '">Showing ' . $first . '-' . $last . ' of ' . $total . '</span>';
    $html .= '<div class="flex items-center gap-1">';
    $html .= '<a class="inline-flex h-8 min-w-8 items-center justify-center rounded-lg border px-2 ' . $buttonClass . ' ' . ($page === 1 ? $disabledClass : '') . '" href="' . e(paginationUrl($params, $page - 1)) . '" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>';

    $start = max(1, min($page - 2, $totalPages - 4));
    $end = min($totalPages, $start + 4);
    for ($number = $start; $number <= $end; $number++) {
        $html .= '<a class="inline-flex h-8 min-w-8 items-center justify-center rounded-lg border px-2 font-bold ' . ($number === $page ? $activeClass : $buttonClass) . '" href="' . e(paginationUrl($params, $number)) . '">' . $number . '</a>';
    }
    $html .= '<a class="inline-flex h-8 min-w-8 items-center justify-center rounded-lg border px-2 ' . $buttonClass . ' ' . ($page === $totalPages ? $disabledClass : '') . '" href="' . e(paginationUrl($params, $page + 1)) . '" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>';
    return $html . '</div></nav>';
}

function generateInvoiceNo(): string {
    $datePart = date('ymd');
    try {
        $row = db()->fetchOne("SELECT COUNT(id) as total FROM orders WHERE DATE(created_at) = CURDATE()");
        $sequence = ($row['total'] ?? 0) + 1;
        return $datePart . '-' . str_pad((string)$sequence, 3, '0', STR_PAD_LEFT);
    } catch (Exception $e) {
        return $datePart . '-' . str_pad((string)rand(1, 999), 3, '0', STR_PAD_LEFT);
    }
}

function getActiveCashRegister(int $userId): ?array {
    try {
        return db()->fetchOne(
            "SELECT * FROM cash_registers WHERE user_id = :uid AND status = 'open' ORDER BY id DESC LIMIT 1",
            [':uid' => $userId]
        );
    } catch (Exception $e) {
        return null;
    }
}

function getOpenCashRegister(): ?array {
    try {
        return db()->fetchOne(
            "SELECT cr.*, u.name as cashier_name, u.role as cashier_role
             FROM cash_registers cr
             JOIN users u ON cr.user_id = u.id
             WHERE cr.status = 'open'
             ORDER BY cr.id DESC LIMIT 1"
        );
    } catch (Exception $e) {
        return null;
    }
}

    function getCashRegisterExpenseTotal(array $shift): float {
        try {
            $result = db()->fetchOne(
                "SELECT COALESCE(SUM(amount), 0) as total
                 FROM expenses
                 WHERE user_id = :user_id
                 AND expense_date BETWEEN DATE(:opening_time) AND DATE(COALESCE(:closing_time, NOW()))",
                [
                    ':user_id' => $shift['user_id'],
                    ':opening_time' => $shift['opening_time'],
                    ':closing_time' => $shift['closing_time'] ?? null
                ]
            );
            return (float)($result['total'] ?? 0);
        } catch (Exception $e) {
            return 0.0;
        }
    }

function jsonResponse(array $data, int $statusCode = 200): void {
    if (ob_get_length()) ob_clean();
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getCashRegisterSalesSummary(array $shift): array {
    try {
        ensureOrderRefundSchema();
        ensureOrderPaymentAllocationSchema();
        return db()->fetchOne(
            "SELECT
                COALESCE(SUM(subtotal), 0) as total_sales,
                COALESCE(SUM(discount_amount), 0) as total_discount,
                COALESCE(SUM(subtotal - discount_amount - refund_amount), 0) as net_sales,
                COALESCE(SUM(CASE
                    WHEN cash_payment_amount IS NOT NULL OR card_payment_amount IS NOT NULL OR bank_transfer_payment_amount IS NOT NULL OR qr_payment_amount IS NOT NULL
                        THEN COALESCE(cash_payment_amount, 0) * GREATEST(grand_total - COALESCE(refund_amount, 0), 0) / NULLIF(grand_total, 0)
                    WHEN payment_method = 'cash' THEN GREATEST(grand_total - COALESCE(refund_amount, 0), 0)
                    ELSE 0
                END), 0) as cash_sales,
                COALESCE(SUM(CASE
                    WHEN cash_payment_amount IS NOT NULL OR card_payment_amount IS NOT NULL OR bank_transfer_payment_amount IS NOT NULL OR qr_payment_amount IS NOT NULL
                        THEN COALESCE(card_payment_amount, 0) * GREATEST(grand_total - COALESCE(refund_amount, 0), 0) / NULLIF(grand_total, 0)
                    WHEN payment_method = 'card' THEN GREATEST(grand_total - COALESCE(refund_amount, 0), 0)
                    ELSE 0
                END), 0) as card_sales,
                COALESCE(SUM(CASE
                    WHEN cash_payment_amount IS NOT NULL OR card_payment_amount IS NOT NULL OR bank_transfer_payment_amount IS NOT NULL OR qr_payment_amount IS NOT NULL
                        THEN COALESCE(bank_transfer_payment_amount, 0) * GREATEST(grand_total - COALESCE(refund_amount, 0), 0) / NULLIF(grand_total, 0)
                    WHEN payment_method = 'upi' THEN GREATEST(grand_total - COALESCE(refund_amount, 0), 0)
                    ELSE 0
                END), 0) as bank_transfer_sales,
                COALESCE(SUM(CASE
                    WHEN cash_payment_amount IS NOT NULL OR card_payment_amount IS NOT NULL OR bank_transfer_payment_amount IS NOT NULL OR qr_payment_amount IS NOT NULL
                        THEN COALESCE(qr_payment_amount, 0) * GREATEST(grand_total - COALESCE(refund_amount, 0), 0) / NULLIF(grand_total, 0)
                    WHEN payment_method = 'qr' THEN GREATEST(grand_total - COALESCE(refund_amount, 0), 0)
                    ELSE 0
                END), 0) as qr_sales
             FROM orders
             WHERE user_id = :user_id
             AND created_at >= :opening_time
             AND created_at <= COALESCE(:closing_time, NOW())
             AND payment_status IN ('paid', 'partially_refunded')
             AND order_status != 'cancelled'",
            [
                ':user_id' => $shift['user_id'],
                ':opening_time' => $shift['opening_time'],
                ':closing_time' => $shift['closing_time'] ?? null
            ]
        ) ?: [];
    } catch (Exception $e) {
        return [];
    }
}
