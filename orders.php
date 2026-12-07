<?php
/**
 * The Hide Out Cafe - Sales History & Orders Management
 */
require_once __DIR__ . '/config/functions.php';
requireAuth();
ensureOrderPaymentAllocationSchema();

$title = 'Orders & Sales';
$settings = getSettings();
$currency = $settings['currency_symbol'] ?? 'Rs.';
$currentUser = currentUser();
$isCashier = hasRole(ROLE_CASHIER);
ensurePromotionsSchema();
$activePaymentPromotions = array_values(array_filter(getActivePromotions(), static function ($promotion) {
    return !in_array($promotion['promotion_type'], ['bogo', 'buy_x_get_y', 'combo'], true);
}));
$paymentCustomers = db()->fetchAll(
    "SELECT id, name, phone, dob, loyalty_points
     FROM customers
     WHERE NOT (LOWER(TRIM(name)) = 'walk-in customer' OR LOWER(TRIM(name)) = 'walk-in')
     ORDER BY name ASC
     LIMIT 100"
);
$filterInput = $_GET;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    parse_str((string)($_POST['return_query'] ?? ''), $filterInput);
}
$normalizeFilterValues = static function ($value, array $allowed): array {
    if (!is_array($value)) {
        $value = $value === null || $value === '' || $value === 'all' ? [] : [$value];
    }
    return array_values(array_unique(array_filter($value, static function ($item) use ($allowed) {
        return is_string($item) && in_array($item, $allowed, true);
    })));
};
$startDate = $filterInput['start_date'] ?? date('Y-m-d');
$endDate = $filterInput['end_date'] ?? date('Y-m-d');
$startDate = is_string($startDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ? $startDate : date('Y-m-d');
$endDate = is_string($endDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ? $endDate : date('Y-m-d');
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$typeFilter = $normalizeFilterValues($filterInput['type'] ?? [], ['dine_in', 'takeaway', 'delivery']);
$payFilter = $normalizeFilterValues($filterInput['payment'] ?? [], ['cash', 'card', 'upi', 'qr', 'split']);
$statusFilter = $normalizeFilterValues($filterInput['status'] ?? [], ['paid', 'unpaid', 'refunded', 'partially_refunded']);
$userFilter = [];
foreach ((array)($filterInput['user_id'] ?? []) as $userId) {
    if ((is_string($userId) || is_int($userId)) && ctype_digit((string)$userId) && (int)$userId > 0) {
        $userFilter[] = (int)$userId;
    }
}
$userFilter = array_values(array_unique($userFilter));
$searchInput = $filterInput['q'] ?? null;
$search = is_string($searchInput) ? trim($searchInput) : '';
$page = max(1, (int)($filterInput['page'] ?? 1));
$filterParams = ['start_date' => $startDate, 'end_date' => $endDate];
foreach (['type' => $typeFilter, 'payment' => $payFilter, 'status' => $statusFilter, 'user_id' => $userFilter] as $filterName => $filterValues) {
    if ($filterValues) {
        $filterParams[$filterName] = $filterValues;
    }
}
if ($search !== '') {
    $filterParams['q'] = $search;
}
if ($page > 1) {
    $filterParams['page'] = $page;
}
$orderListQuery = http_build_query($filterParams);
$statusRedirect = '?' . $orderListQuery;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_payment') {
    $db = db();
    $orderId = (int)($_POST['order_id'] ?? 0);
    $paymentMethod = $_POST['payment_method'] ?? '';
    $paidAmountInput = $_POST['paid_amount'] ?? '';
    $allowedPaymentMethods = ['cash', 'card', 'upi', 'qr'];

    try {
        if (!hasRole([ROLE_ADMIN, ROLE_MANAGER, ROLE_CASHIER])) {
            throw new Exception('You do not have permission to record payments.');
        }
        if (!verify_csrf()) {
            throw new Exception('Invalid security token. Refresh the page and try again.');
        }
        if (!is_string($paymentMethod) || !in_array($paymentMethod, $allowedPaymentMethods, true)) {
            throw new Exception('Select a valid payment method.');
        }
        if (!is_string($paidAmountInput) || trim($paidAmountInput) === '' || !is_numeric($paidAmountInput)) {
            throw new Exception('Enter the amount received.');
        }
        $paidAmount = (float)$paidAmountInput;
        if ($paidAmount <= 0) {
            throw new Exception('The amount received must be greater than zero.');
        }

        ensureCustomerDobSchema();
        $db->beginTransaction();
        $orderParams = [':id' => $orderId];
        $ownerFilter = '';
        if (hasRole(ROLE_CASHIER)) {
            $ownerFilter = ' AND user_id = :user_id';
            $orderParams[':user_id'] = $currentUser['id'];
        }
        $order = $db->fetchOne("SELECT * FROM orders WHERE id = :id$ownerFilter FOR UPDATE", $orderParams);
        if (!$order) {
            throw new Exception('Order not found or access denied.');
        }
        if ($order['payment_status'] !== 'unpaid' || $order['order_status'] === 'cancelled') {
            throw new Exception('This order is not awaiting payment.');
        }

        $customerNameInput = $_POST['customer_name'] ?? '';
        $customerPhoneInput = $_POST['customer_phone'] ?? '';
        $customerDobInput = $_POST['customer_dob'] ?? '';
        $discountTypeInput = sanitize($_POST['discount_type'] ?? 'percentage');
        $discountValueInput = $_POST['discount_value'] ?? '0';
        $promotionIdInput = (int)($_POST['promotion_id'] ?? 0);
        $discountApplied = ($_POST['discount_applied'] ?? '0') === '1';
        if (!is_string($customerNameInput) || !is_string($customerPhoneInput) || !is_string($customerDobInput)) {
            throw new Exception('Enter valid customer details.');
        }
        $customerNameInput = sanitize($customerNameInput);
        $customerPhoneInput = sanitize($customerPhoneInput);
        $customerDobInput = sanitize($customerDobInput);
        $selectedCustomerInput = $_POST['customer_id'] ?? '';
        $selectedCustomerId = is_numeric($selectedCustomerInput) ? (int)$selectedCustomerInput : null;

        if ($selectedCustomerId === 0) {
            $customerId = null;
            $db->query("UPDATE orders SET customer_id = NULL WHERE id = :id", [':id' => $orderId]);
        } elseif ($selectedCustomerId !== null && $selectedCustomerId > 0) {
            $selectedCustomer = $db->fetchOne(
                "SELECT id FROM customers WHERE id = :id",
                [':id' => $selectedCustomerId]
            );
            if (!$selectedCustomer) {
                throw new Exception('The selected customer could not be found.');
            }
            $customerId = (int)$selectedCustomer['id'];
            $db->query(
                "UPDATE orders SET customer_id = :customer_id WHERE id = :id",
                [':customer_id' => $customerId, ':id' => $orderId]
            );
        } else {
            $customerId = !empty($order['customer_id']) && (int)$order['customer_id'] > 1
                ? (int)$order['customer_id']
                : null;
        }

        if ($selectedCustomerId === null && ($customerNameInput !== '' || $customerPhoneInput !== '' || $customerDobInput !== '')) {
            if ($customerNameInput === '' || $customerPhoneInput === '') {
                throw new Exception('Enter both the customer name and phone number.');
            }
            if (strlen($customerNameInput) > 400 || strlen($customerPhoneInput) > 25) {
                throw new Exception('Customer name or phone number is too long.');
            }
            try {
                $customerDobInput = normalizeCustomerDob($customerDobInput);
            } catch (InvalidArgumentException $e) {
                throw new Exception($e->getMessage());
            }

            $customer = $db->fetchOne(
                "SELECT id, dob FROM customers WHERE phone = :phone",
                [':phone' => $customerPhoneInput]
            );
            if ($customer && (int)$customer['id'] === 1) {
                throw new Exception('That phone number belongs to the walk-in customer.');
            }
            if (!$customer) {
                $db->query(
                    "INSERT INTO customers (name, phone, dob) VALUES (:name, :phone, :dob)",
                    [':name' => $customerNameInput, ':phone' => $customerPhoneInput, ':dob' => $customerDobInput !== '' ? $customerDobInput : null]
                );
                $customerId = (int)$db->lastInsertId();
            } else {
                $customerId = (int)$customer['id'];
                if ($customerDobInput !== '' && empty($customer['dob'])) {
                    $db->query(
                        "UPDATE customers SET dob = :dob WHERE id = :customer_id",
                        [':dob' => $customerDobInput, ':customer_id' => $customerId]
                    );
                }
            }
            $db->query(
                "UPDATE orders SET customer_id = :customer_id WHERE id = :id",
                [':customer_id' => $customerId, ':id' => $orderId]
            );
        }

        $grandTotal = (float)$order['grand_total'];

        if (!$discountApplied) {
            $grandTotal = (float)$order['grand_total'];
        } else {
        if (!is_numeric($discountValueInput)) {
            throw new Exception('Enter a valid discount value.');
        }
        if (!in_array($discountTypeInput, ['percentage', 'fixed'], true)) {
            throw new Exception('Select a valid discount mode.');
        }

        $discountValue = max(0, (float)$discountValueInput);
        $subtotal = (float)$order['subtotal'];
        $paymentItems = $db->fetchAll(
            "SELECT id, subtotal, promotion_discount FROM order_items WHERE order_id = :order_id",
            [':order_id' => $orderId]
        );
        $productPromotionDiscount = 0.0;
        $eligibleSubtotal = 0.0;
        $minimumEligibleLine = 0.0;
        foreach ($paymentItems as $paymentItem) {
            $itemSubtotal = (float)$paymentItem['subtotal'];
            $itemProductDiscount = (float)($paymentItem['promotion_discount'] ?? 0);
            $productPromotionDiscount += $itemProductDiscount;
            $eligibleSubtotal += max(0, $itemSubtotal - $itemProductDiscount);
            $itemEligible = max(0, $itemSubtotal - $itemProductDiscount);
            if ($itemEligible > 0) {
                $minimumEligibleLine = $minimumEligibleLine <= 0
                    ? $itemEligible
                    : min($minimumEligibleLine, $itemEligible);
            }
        }
        if (count($paymentItems) === 0) {
            $eligibleSubtotal = max(0, $subtotal - $productPromotionDiscount);
        }

        validateOrderDiscount(
            $discountTypeInput,
            $discountValue,
            $eligibleSubtotal,
            $minimumEligibleLine > 0 ? $minimumEligibleLine : 0.01
        );
        $normalDiscount = $discountTypeInput === 'percentage'
            ? ($eligibleSubtotal * $discountValue) / 100
            : $discountValue;
        $normalDiscount = min($eligibleSubtotal, max(0, $normalDiscount));

        $standalonePromotionDiscount = 0.0;
        if ($promotionIdInput > 0) {
            $promotion = $db->fetchOne(
                "SELECT * FROM promotions
                 WHERE id = :id AND status = 'active'
                   AND (start_at IS NULL OR start_at <= NOW())
                   AND (end_at IS NULL OR end_at >= NOW())
                   AND (day_of_week IS NULL OR day_of_week = WEEKDAY(NOW()) + 1)",
                [':id' => $promotionIdInput]
            );
            if ($promotion) {
                if (in_array($promotion['promotion_type'], ['bogo', 'buy_x_get_y', 'combo'], true)) {
                    throw new Exception('Product-based promotions must be selected when creating the order in POS.');
                }
                $promotionQualifies = $promotion['promotion_type'] !== 'minimum_spend'
                    || $subtotal >= (float)$promotion['minimum_spend'];
                if ($promotion['promotion_type'] === 'loyalty') {
                    $selectedLoyaltyPoints = $customerId ? (float)($db->fetchOne(
                        "SELECT loyalty_points FROM customers WHERE id = :id",
                        [':id' => $customerId]
                    )['loyalty_points'] ?? 0) : 0;
                    $promotionQualifies = $selectedLoyaltyPoints >= (float)$promotion['minimum_points'];
                }
                if ($promotion['promotion_type'] === 'first_order') {
                    $promotionQualifies = $customerId
                        ? !(bool)$db->fetchOne(
                            "SELECT id FROM orders WHERE customer_id = :customer_id AND id <> :order_id AND payment_status IN ('paid', 'unpaid') AND order_status <> 'cancelled' LIMIT 1",
                            [':customer_id' => $customerId, ':order_id' => $orderId]
                        )
                        : false;
                }
                if ($promotionQualifies) {
                    $standalonePromotionDiscount = $promotion['discount_type'] === 'percentage'
                        ? ($eligibleSubtotal * (float)$promotion['discount_value']) / 100
                        : (float)$promotion['discount_value'];
                    $standalonePromotionDiscount = min($eligibleSubtotal - $normalDiscount, max(0, $standalonePromotionDiscount));
                }
            }
        }

        $promotionDiscount = $productPromotionDiscount + $standalonePromotionDiscount;
        $discountAmount = $promotionDiscount + $normalDiscount;
        $netSubtotal = max(0, $subtotal - $discountAmount);
        if ($minimumEligibleLine > 0 && $netSubtotal + 0.009 < $minimumEligibleLine) {
            throw new InvalidArgumentException(
                'Discount is too high. The bill must remain at least ' . number_format($minimumEligibleLine, 2) . '.'
            );
        }
        $taxRate = max(0, (float)(getSettings('tax_rate') ?? 0));
        $serviceChargeRate = max(0, (float)(getSettings('service_charge') ?? 0));
        $taxAmount = $netSubtotal * $taxRate / 100;
        $serviceCharge = $netSubtotal * $serviceChargeRate / 100;
        $grandTotal = $netSubtotal + $taxAmount + $serviceCharge;

        $db->query(
            "UPDATE orders
             SET subtotal = :subtotal,
                 discount_amount = :discount_amount,
                 promotion_id = :promotion_id,
                 promotion_discount = :promotion_discount,
                 normal_discount = :normal_discount,
                 discount_percent = :discount_percent,
                 tax_amount = :tax_amount,
                 service_charge = :service_charge,
                 grand_total = :grand_total
             WHERE id = :order_id",
            [
                ':subtotal' => $subtotal,
                ':discount_amount' => $discountAmount,
                ':promotion_id' => $promotionIdInput > 0 ? $promotionIdInput : null,
                ':promotion_discount' => $promotionDiscount,
                ':normal_discount' => $normalDiscount,
                ':discount_percent' => $discountTypeInput === 'percentage' ? max(0, $discountValue) : 0,
                ':tax_amount' => $taxAmount,
                ':service_charge' => $serviceCharge,
                ':grand_total' => $grandTotal,
                ':order_id' => $orderId
            ]
        );

        if ($eligibleSubtotal > 0) {
            foreach ($paymentItems as $paymentItem) {
                $itemSubtotal = (float)$paymentItem['subtotal'];
                $itemProductDiscount = (float)($paymentItem['promotion_discount'] ?? 0);
                $itemEligible = max(0, $itemSubtotal - $itemProductDiscount);
                $allocatedNormal = $normalDiscount * $itemEligible / $eligibleSubtotal;
                $db->query(
                    "UPDATE order_items SET normal_discount = :normal_discount WHERE id = :id",
                    [':normal_discount' => $allocatedNormal, ':id' => (int)$paymentItem['id']]
                );
            }
        }
        }

        if ($paymentMethod === 'cash' && $paidAmount < $grandTotal) {
            throw new Exception('Cash received must cover the full bill amount.');
        }
        if ($paymentMethod !== 'cash' && abs($paidAmount - $grandTotal) > 0.009) {
            throw new Exception('For card, bank transfer, or QR payment, enter the exact bill amount.');
        }

        $changeAmount = $paymentMethod === 'cash' ? max(0, $paidAmount - $grandTotal) : 0;
        $db->query(
            "UPDATE orders
             SET payment_method = :payment_method,
                 paid_amount = :paid_amount,
                 change_amount = :change_amount,
                 cash_payment_amount = :cash_payment_amount,
                 card_payment_amount = :card_payment_amount,
                 bank_transfer_payment_amount = :bank_transfer_payment_amount,
                 qr_payment_amount = :qr_payment_amount,
                 payment_status = 'paid'
             WHERE id = :id",
            [
                ':payment_method' => $paymentMethod,
                ':paid_amount' => $paidAmount,
                ':change_amount' => $changeAmount,
                ':cash_payment_amount' => $paymentMethod === 'cash' ? $grandTotal : 0,
                ':card_payment_amount' => $paymentMethod === 'card' ? $grandTotal : 0,
                ':bank_transfer_payment_amount' => $paymentMethod === 'upi' ? $grandTotal : 0,
                ':qr_payment_amount' => $paymentMethod === 'qr' ? $grandTotal : 0,
                ':id' => $orderId
            ]
        );

        $activeShift = getOpenCashRegister();
        if ($activeShift) {
            $column = $paymentMethod === 'card'
                ? 'total_card_sales'
                : ($paymentMethod === 'upi'
                    ? 'total_upi_sales'
                    : ($paymentMethod === 'qr' ? 'total_qr_sales' : 'total_cash_sales'));
            $db->query(
                "UPDATE cash_registers SET $column = $column + :amount WHERE id = :shift_id",
                [':amount' => $grandTotal, ':shift_id' => $activeShift['id']]
            );
        }

        if ($customerId !== null) {
            $db->query(
                "UPDATE customers SET total_spent = total_spent + :spent, loyalty_points = ROUND(total_spent / 1000, 2) WHERE id = :customer_id",
                [':spent' => $grandTotal, ':customer_id' => $customerId]
            );
        }

        $db->commit();
        header("Location: " . BASE_URL . "/print_receipt.php?id=" . $orderId . "&copy=main&auto_print=1&refresh_orders=1");
        exit;
    } catch (Exception $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        setFlash('error', $e->getMessage());
        header("Location: " . BASE_URL . "/orders.php" . $statusRedirect);
        exit;
    }
}

ensureOrderRefundSchema();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireRole([ROLE_ADMIN, ROLE_MANAGER]);
    $action = $_POST['action'] ?? '';

    if ($action === 'refund_order') {
        if (!hasRole(ROLE_ADMIN)) {
            setFlash('error', 'Only Admin can refund orders.');
            header("Location: " . BASE_URL . "/orders.php" . $statusRedirect);
            exit;
        }
        $orderId = (int)$_POST['order_id'];
        $reason = sanitize($_POST['refund_reason'] ?? '');
        $refundAmountInput = $_POST['refund_amount'] ?? '';
        $db = db();

        try {
            if ($reason === '') {
                throw new Exception('A refund reason is required.');
            }
            if (!is_string($refundAmountInput) || !is_numeric($refundAmountInput)) {
                throw new Exception('Enter a valid refund amount.');
            }
            $db->beginTransaction();
            $order = $db->fetchOne("SELECT * FROM orders WHERE id = :id FOR UPDATE", [':id' => $orderId]);
            if (!$order) throw new Exception('Order not found.');
            if (!in_array($order['payment_status'], ['paid', 'partially_refunded'], true)) {
                throw new Exception('This order is not available for refund.');
            }

            $paidAmount = (float)$order['paid_amount'];
            $grandTotal = (float)$order['grand_total'];
            $alreadyRefunded = (float)($order['refund_amount'] ?? 0);
            $availableRefund = max(0, $grandTotal - $alreadyRefunded);
            $refundAmount = (float)$refundAmountInput;
            if ($refundAmount <= 0) {
                throw new Exception('Refund amount must be greater than zero.');
            }
            if ($refundAmount > $availableRefund + 0.009) {
                throw new Exception('Refund amount cannot exceed the remaining refundable amount of ' . number_format($availableRefund, 2) . '.');
            }

            $totalRefund = min($grandTotal, $alreadyRefunded + $refundAmount);
            $isFullRefund = $totalRefund >= $grandTotal - 0.009;

            if (!empty($order['customer_id']) && (int)$order['customer_id'] > 1) {
                $db->query(
                    "UPDATE customers
                     SET total_spent = GREATEST(0, total_spent - :refund),
                         loyalty_points = ROUND(GREATEST(0, total_spent - :refund) / 1000, 2)
                     WHERE id = :customer_id",
                    [':refund' => $refundAmount, ':customer_id' => $order['customer_id']]
                );
            }

            if ($isFullRefund) {
                $items = $db->fetchAll("SELECT * FROM order_items WHERE order_id = :id", [':id' => $orderId]);
                foreach ($items as $item) {
                    $db->query("UPDATE products SET stock_quantity = stock_quantity + :qty WHERE id = :pid AND track_stock = 1", [':qty' => $item['quantity'], ':pid' => $item['product_id']]);
                }
                if (!empty($order['table_id'])) {
                    $db->query("UPDATE tables SET status = 'available', current_order_id = NULL WHERE id = :table_id", [':table_id' => $order['table_id']]);
                }
            }

            $combinedReason = trim((string)($order['refund_reason'] ?? ''));
            $combinedReason = $combinedReason === '' ? $reason : $combinedReason . ' | ' . $reason;
            $db->query(
                "UPDATE orders
                 SET payment_status = :payment_status,
                     refund_amount = :refund_amount,
                     refund_reason = :refund_reason,
                     order_status = :order_status,
                     notes = CONCAT(COALESCE(notes, ''), ' [Refund ', :refund_amount_text, ': ', :reason_note, ']')
                 WHERE id = :id",
                [
                    ':payment_status' => $isFullRefund ? 'refunded' : 'partially_refunded',
                    ':refund_amount' => $totalRefund,
                    ':refund_reason' => $combinedReason,
                    ':order_status' => $isFullRefund ? 'cancelled' : $order['order_status'],
                    ':refund_amount_text' => number_format($refundAmount, 2),
                    ':reason_note' => $reason,
                    ':id' => $orderId
                ]
            );

            $shift = getOpenCashRegister();
            if ($shift && (int)$shift['user_id'] === (int)$order['user_id'] && strtotime($order['created_at']) >= strtotime($shift['opening_time'])) {
                $column = $order['payment_method'] === 'card'
                    ? 'total_card_sales'
                    : ($order['payment_method'] === 'upi'
                        ? 'total_upi_sales'
                        : ($order['payment_method'] === 'qr' ? 'total_qr_sales' : 'total_cash_sales'));
                $db->query("UPDATE cash_registers SET $column = GREATEST(0, $column - :amount) WHERE id = :shift_id", [':amount' => $refundAmount, ':shift_id' => $shift['id']]);
            }

            $db->commit();
            setFlash('success', $isFullRefund
                ? "Order #{$order['invoice_no']} fully refunded."
                : "Order #{$order['invoice_no']} partially refunded by " . number_format($refundAmount, 2) . '.');
        } catch (Exception $e) {
            if ($db->getConnection()->inTransaction()) $db->rollBack();
            setFlash('error', $e->getMessage());
        }
        header("Location: " . BASE_URL . "/orders.php" . $statusRedirect);
        exit;
    }

    if ($action === 'cancel_order') {
        $orderId = (int)$_POST['order_id'];
        $reason = sanitize($_POST['cancel_reason'] ?? 'Voided by manager');

        $order = db()->fetchOne("SELECT * FROM orders WHERE id = :id", [':id' => $orderId]);
        if ($order) {
            if ($order['payment_status'] === 'paid' && !hasRole(ROLE_ADMIN)) {
                setFlash('error', 'Only Admin can void or refund a paid order.');
                header("Location: " . BASE_URL . "/orders.php" . $statusRedirect);
                exit;
            }
            // Restore inventory
            $items = db()->fetchAll("SELECT * FROM order_items WHERE order_id = :id", [':id' => $orderId]);
            foreach ($items as $it) {
                db()->query(
                    "UPDATE products SET stock_quantity = stock_quantity + :qty WHERE id = :pid AND track_stock = 1",
                    [':qty' => $it['quantity'], ':pid' => $it['product_id']]
                );
            }

            if (!empty($order['customer_id']) && (int)$order['customer_id'] > 1) {
                db()->query("UPDATE customers SET total_spent = GREATEST(0, total_spent - :spent), loyalty_points = ROUND(GREATEST(0, total_spent - :spent_for_points) / 1000, 2) WHERE id = :customer_id", [':spent' => $order['grand_total'], ':spent_for_points' => $order['grand_total'], ':customer_id' => $order['customer_id']]);
            }

            // Free table
            if (!empty($order['table_id'])) {
                db()->query("UPDATE tables SET status = 'available', current_order_id = NULL WHERE id = :tid", [':tid' => $order['table_id']]);
            }

            // Mark cancelled
            db()->query(
                "UPDATE orders SET order_status = 'cancelled', payment_status = 'refunded', notes = CONCAT(COALESCE(notes,''), ' [Cancelled: ', :reason, ']') WHERE id = :id",
                [':reason' => $reason, ':id' => $orderId]
            );

            setFlash('success', "Order #{$order['invoice_no']} has been cancelled and stock restored.");
        }
        header("Location: " . BASE_URL . "/orders.php" . $statusRedirect);
        exit;
    }
}

$perPage = 10;

$users = [];
if (!$isCashier) {
    $users = db()->fetchAll("SELECT id, name, role FROM users ORDER BY name ASC");
}

$sql = "SELECT o.*,
               t.name as table_name,
               u.name as cashier_name,
               c.name as customer_name,
               (SELECT COALESCE(SUM(oi.promotion_discount), 0) FROM order_items oi WHERE oi.order_id = o.id) AS product_promotion_discount,
               (SELECT MIN(GREATEST(0, oi.subtotal - COALESCE(oi.promotion_discount, 0))) FROM order_items oi WHERE oi.order_id = o.id) AS minimum_eligible_line
        FROM orders o 
        LEFT JOIN tables t ON o.table_id = t.id 
        LEFT JOIN users u ON o.user_id = u.id 
        LEFT JOIN customers c ON o.customer_id = c.id 
        WHERE 1=1";
$params = [];

$userPlaceholders = [];
if ($isCashier) {
    $sql .= " AND o.user_id = :user_id";
    $params[':user_id'] = $currentUser['id'];
} elseif ($userFilter) {
    foreach ($userFilter as $index => $userId) {
        $placeholder = ':user_filter_' . $index;
        $userPlaceholders[] = $placeholder;
        $params[$placeholder] = $userId;
    }
    $sql .= ' AND o.user_id IN (' . implode(', ', $userPlaceholders) . ')';
}

$sql .= " AND DATE(o.created_at) BETWEEN :start_date AND :end_date";
$params[':start_date'] = $startDate;
$params[':end_date'] = $endDate;
if ($typeFilter) {
    $placeholders = [];
    foreach ($typeFilter as $index => $type) {
        $placeholder = ':type_' . $index;
        $placeholders[] = $placeholder;
        $params[$placeholder] = $type;
    }
    $sql .= ' AND o.order_type IN (' . implode(', ', $placeholders) . ')';
}
if ($payFilter) {
    $placeholders = [];
    foreach ($payFilter as $index => $payment) {
        $placeholder = ':payment_' . $index;
        $placeholders[] = $placeholder;
        $params[$placeholder] = $payment;
    }
    $sql .= ' AND o.payment_method IN (' . implode(', ', $placeholders) . ')';
}
if ($statusFilter) {
    $placeholders = [];
    foreach ($statusFilter as $index => $status) {
        $placeholder = ':status_' . $index;
        $placeholders[] = $placeholder;
        $params[$placeholder] = $status;
    }
    $sql .= ' AND o.payment_status IN (' . implode(', ', $placeholders) . ')';
}
if (!empty($search)) {
    $sql .= " AND (o.invoice_no LIKE :order_invoice OR c.name LIKE :order_customer OR c.phone LIKE :order_phone)";
    $params[':order_invoice'] = "%$search%";
    $params[':order_customer'] = "%$search%";
    $params[':order_phone'] = "%$search%";
}

$countRow = db()->fetchOne("SELECT COUNT(*) AS total FROM ($sql) filtered_orders", $params);
$totalOrders = (int)($countRow['total'] ?? 0);
$totalPages = max(1, (int)ceil($totalOrders / $perPage));
$page = min($page, $totalPages);
$sql .= " ORDER BY o.id DESC LIMIT " . (($page - 1) * $perPage) . ", " . $perPage;
$orders = db()->fetchAll($sql, $params);

// Summary uses the same filters as the orders table.
$summarySql = "SELECT COUNT(o.id) as total_count,
                      COALESCE(SUM(o.subtotal), 0) as total_sales,
                      COALESCE(SUM(o.discount_amount), 0) as total_discount,
                      COALESCE(SUM(o.refund_amount), 0) as total_refund,
                      COALESCE(SUM(o.grand_total - o.refund_amount), 0) as net_sales
               FROM orders o
               LEFT JOIN customers c ON o.customer_id = c.id
               WHERE DATE(o.created_at) BETWEEN :summary_start_date AND :summary_end_date
                 AND o.order_status != 'cancelled'";
$summaryParams = [':summary_start_date' => $startDate, ':summary_end_date' => $endDate];
if (!$statusFilter) {
    $summarySql .= " AND o.payment_status IN ('paid', 'partially_refunded')";
}
if ($isCashier) {
    $summarySql .= " AND o.user_id = :summary_user_id";
    $summaryParams[':summary_user_id'] = $currentUser['id'];
} elseif ($userFilter) {
    $placeholders = [];
    foreach ($userFilter as $index => $userId) {
        $placeholder = ':summary_user_filter_' . $index;
        $placeholders[] = $placeholder;
        $summaryParams[$placeholder] = $userId;
    }
    $summarySql .= ' AND o.user_id IN (' . implode(', ', $placeholders) . ')';
}
if ($typeFilter) {
    $placeholders = [];
    foreach ($typeFilter as $index => $type) {
        $placeholder = ':summary_type_' . $index;
        $placeholders[] = $placeholder;
        $summaryParams[$placeholder] = $type;
    }
    $summarySql .= ' AND o.order_type IN (' . implode(', ', $placeholders) . ')';
}
if ($payFilter) {
    $placeholders = [];
    foreach ($payFilter as $index => $payment) {
        $placeholder = ':summary_payment_' . $index;
        $placeholders[] = $placeholder;
        $summaryParams[$placeholder] = $payment;
    }
    $summarySql .= ' AND o.payment_method IN (' . implode(', ', $placeholders) . ')';
}
if ($statusFilter) {
    $placeholders = [];
    foreach ($statusFilter as $index => $status) {
        $placeholder = ':summary_status_' . $index;
        $placeholders[] = $placeholder;
        $summaryParams[$placeholder] = $status;
    }
    $summarySql .= ' AND o.payment_status IN (' . implode(', ', $placeholders) . ')';
}
if (!empty($search)) {
    $summarySql .= " AND (o.invoice_no LIKE :summary_invoice OR c.name LIKE :summary_customer OR c.phone LIKE :summary_phone)";
    $summaryParams[':summary_invoice'] = "%$search%";
    $summaryParams[':summary_customer'] = "%$search%";
    $summaryParams[':summary_phone'] = "%$search%";
}
$dailySummary = db()->fetchOne($summarySql, $summaryParams);

$netAmount = (float)($dailySummary['net_sales'] ?? 0);
$renderFilterDropdown = static function (string $fieldName, string $allLabel, array $options, array $selected): string {
    $selectedValues = array_map('strval', $selected);
    $selectedCount = count($selectedValues);
    $buttonLabel = $selectedCount === 0
        ? $allLabel
        : ($selectedCount === 1 ? ($options[$selectedValues[0]] ?? '1 selected') : $selectedCount . ' selected');

    ob_start();
    ?>
    <details class="order-filter-dropdown relative">
        <summary class="flex w-full cursor-pointer list-none items-center justify-between gap-2 rounded-xl border border-stone-700 bg-stone-800 px-3 py-2 text-left text-white">
            <span data-filter-label data-all-label="<?= e($allLabel) ?>" class="truncate"><?= e($buttonLabel) ?></span>
            <i class="fa-solid fa-chevron-down shrink-0 text-[10px] text-stone-400"></i>
        </summary>
        <div class="order-filter-menu absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-y-auto rounded-xl border border-stone-700 bg-stone-900 p-2 shadow-xl">
            <?php foreach ($options as $value => $label): ?>
            <label class="flex cursor-pointer items-center gap-2 rounded-lg px-2.5 py-2 text-xs text-stone-200 transition hover:bg-stone-800">
                <input type="checkbox" name="<?= e($fieldName) ?>[]" value="<?= e((string)$value) ?>" <?= in_array((string)$value, $selectedValues, true) ? 'checked' : '' ?> class="h-4 w-4 rounded border-stone-600 bg-stone-800 text-red-600 focus:ring-red-600">
                <span><?= e($label) ?></span>
            </label>
            <?php endforeach; ?>
            <p class="px-2.5 pb-1 pt-2 text-[10px] text-stone-500">Choose none for all</p>
        </div>
    </details>
    <?php
    return (string)ob_get_clean();
};

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8 bg-[#0c0c0e]">
    <div class="max-w-7xl mx-auto space-y-6">

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-black tracking-tight text-white">Orders & Sales History</h2>
                <p class="text-xs text-stone-400">View transactions, reprint thermal slips, and view invoices</p>
            </div>
            <div class="flex items-center gap-3">
                <a href="<?= BASE_URL ?>/pos.php" class="inline-flex items-center gap-2 px-4 py-2.5 bg-red-600 hover:bg-red-500 text-white font-bold rounded-2xl text-xs shadow-lg shadow-red-900/40 transition">
                    <i class="fa-solid fa-plus"></i> New POS Order
                </a>
            </div>
        </div>

        <!-- Filter Bar -->
        <div class="bg-stone-900 border border-stone-800 p-4 rounded-2xl shadow-lg">
            <style>
                .order-filter-dropdown:not([open]) .order-filter-menu { display: none; }
                .order-filter-dropdown > summary::-webkit-details-marker { display: none; }
            </style>
            <form method="GET" action="orders.php" class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-6 gap-3 text-xs">
                <div>
                    <label class="block font-bold text-stone-300 mb-1">From</label>
                    <input type="date" name="start_date" value="<?= e($startDate) ?>" class="w-full px-3 py-2 bg-stone-800 border border-stone-700 rounded-xl text-white">
                </div>
                <div>
                    <label class="block font-bold text-stone-300 mb-1">To</label>
                    <input type="date" name="end_date" value="<?= e($endDate) ?>" class="w-full px-3 py-2 bg-stone-800 border border-stone-700 rounded-xl text-white">
                </div>
                <div>
                    <label class="block font-bold text-stone-300 mb-1">Order Type</label>
                    <?= $renderFilterDropdown('type', 'All Types', [
                        'dine_in' => 'Dine-In',
                        'takeaway' => 'Takeaway',
                        'delivery' => 'Delivery'
                    ], $typeFilter) ?>
                </div>
                <div>
                    <label class="block font-bold text-stone-300 mb-1">Payment</label>
                    <?= $renderFilterDropdown('payment', 'All Payments', [
                        'cash' => 'Cash',
                        'card' => 'Card',
                        'upi' => 'Bank Transfer',
                        'qr' => 'QR Payment',
                        'split' => 'Split'
                    ], $payFilter) ?>
                </div>
                <div>
                    <label class="block font-bold text-stone-300 mb-1">Payment Status</label>
                    <?= $renderFilterDropdown('status', 'All Payment Statuses', [
                        'paid' => 'Paid',
                        'unpaid' => 'Unpaid',
                        'partially_refunded' => 'Partially Refunded',
                        'refunded' => 'Refunded'
                    ], $statusFilter) ?>
                </div>
                <?php if (!$isCashier): ?>
                <div>
                    <label class="block font-bold text-stone-300 mb-1">User</label>
                    <?php
                    $userFilterOptions = [];
                    foreach ($users as $user) {
                        $userFilterOptions[(string)(int)$user['id']] = $user['name'] . ' (' . ucfirst($user['role']) . ')';
                    }
                    ?>
                    <?= $renderFilterDropdown('user_id', 'All Users', $userFilterOptions, $userFilter) ?>
                </div>
                <?php endif; ?>
                <div>
                    <label class="block font-bold text-stone-300 mb-1">Search Invoice/Customer</label>
                    <input type="text" name="q" value="<?= e($search) ?>" placeholder="e.g. HOC-..." class="w-full px-3 py-2 bg-stone-800 border border-stone-700 rounded-xl text-white">
                </div>
                <div class="flex items-end">
                    <button type="submit" class="w-full py-2 bg-red-600 hover:bg-red-500 text-white font-bold rounded-xl shadow-md transition">
                        <i class="fa-solid fa-filter mr-1"></i> Filter
                    </button>
                    <?php if ($search !== '' || $typeFilter || $payFilter || $statusFilter || $userFilter || $startDate !== date('Y-m-d') || $endDate !== date('Y-m-d')): ?>
                        <a href="<?= BASE_URL ?>/orders.php" class="w-full py-2 bg-stone-800 hover:bg-stone-700 text-stone-300 font-bold rounded-xl text-center transition">Clear</a>
                    <?php endif; ?>
                </div>
            </form>
            <script>
                (function () {
                    const dropdowns = Array.from(document.querySelectorAll('.order-filter-dropdown'));
                    dropdowns.forEach(dropdown => {
                        const label = dropdown.querySelector('[data-filter-label]');
                        const checkboxes = Array.from(dropdown.querySelectorAll('input[type="checkbox"]'));
                        const updateLabel = () => {
                            const selected = checkboxes.filter(checkbox => checkbox.checked);
                            label.textContent = selected.length === 0
                                ? label.dataset.allLabel
                                : selected.length === 1
                                    ? selected[0].parentElement.querySelector('span').textContent
                                    : `${selected.length} selected`;
                        };

                        checkboxes.forEach(checkbox => checkbox.addEventListener('change', updateLabel));
                        dropdown.addEventListener('toggle', () => {
                            if (dropdown.open) {
                                dropdowns.forEach(other => {
                                    if (other !== dropdown) other.open = false;
                                });
                            }
                        });
                    });

                    document.addEventListener('click', event => {
                        dropdowns.forEach(dropdown => {
                            if (!dropdown.contains(event.target)) dropdown.open = false;
                        });
                    });
                    document.addEventListener('keydown', event => {
                        if (event.key === 'Escape') {
                            dropdowns.forEach(dropdown => {
                                if (dropdown.open) {
                                    dropdown.open = false;
                                    dropdown.querySelector('summary').focus();
                                }
                            });
                        }
                    });
                })();
            </script>
        </div>

        <!-- KPI Strip -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div data-order-summary-card class="bg-stone-900 border border-stone-800 p-4 rounded-2xl">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold text-stone-400 uppercase">Total Sales</span>
                    <button type="button" data-order-summary-toggle data-label="Total Sales" aria-label="Show Total Sales" title="Show Total Sales" aria-pressed="false" class="inline-flex items-center justify-center rounded-lg p-1 text-stone-400 transition hover:bg-stone-800 hover:text-white">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div data-order-summary-value aria-hidden="true" class="text-lg font-black text-red-400 mt-0.5 select-none blur-sm transition-all"><?= $currency ?> <?= number_format($dailySummary['total_sales'] ?? 0, 2) ?></div>
            </div>
            <div data-order-summary-card class="bg-stone-900 border border-stone-800 p-4 rounded-2xl">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold text-stone-400 uppercase">Total Orders</span>
                    <button type="button" data-order-summary-toggle data-label="Total Orders" aria-label="Show Total Orders" title="Show Total Orders" aria-pressed="false" class="inline-flex items-center justify-center rounded-lg p-1 text-stone-400 transition hover:bg-stone-800 hover:text-white">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div data-order-summary-value aria-hidden="true" class="text-lg font-black text-white mt-0.5 select-none blur-sm transition-all"><?= (int)($dailySummary['total_count'] ?? 0) ?></div>
            </div>
            <div data-order-summary-card class="bg-stone-900 border border-stone-800 p-4 rounded-2xl">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold text-stone-400 uppercase">Discounts Given</span>
                    <button type="button" data-order-summary-toggle data-label="Discounts Given" aria-label="Show Discounts Given" title="Show Discounts Given" aria-pressed="false" class="inline-flex items-center justify-center rounded-lg p-1 text-stone-400 transition hover:bg-stone-800 hover:text-white">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div data-order-summary-value aria-hidden="true" class="text-lg font-black text-rose-400 mt-0.5 select-none blur-sm transition-all">-<?= $currency ?> <?= number_format($dailySummary['total_discount'] ?? 0, 2) ?></div>
            </div>
            <div data-order-summary-card class="bg-stone-900 border border-stone-800 p-4 rounded-2xl">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold text-stone-400 uppercase">Net Amount</span>
                    <button type="button" data-order-summary-toggle data-label="Net Amount" aria-label="Show Net Amount" title="Show Net Amount" aria-pressed="false" class="inline-flex items-center justify-center rounded-lg p-1 text-stone-400 transition hover:bg-stone-800 hover:text-white">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div data-order-summary-value aria-hidden="true" class="text-lg font-black text-white mt-0.5 select-none blur-sm transition-all"><?= $currency ?> <?= number_format($netAmount, 2) ?></div>
            </div>
        </div>

        <!-- Orders Table -->
        <div class="bg-stone-900 border border-stone-800 rounded-3xl overflow-hidden shadow-xl">
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left">
                    <thead class="bg-stone-950 text-stone-400 font-bold uppercase text-[10px] tracking-wider border-b border-stone-800">
                        <tr>
                            <th class="p-3.5">Invoice & Time</th>
                            <th class="p-3.5">Type & Table</th>
                            <th class="p-3.5">Customer</th>
                            <th class="p-3.5">Cashier</th>
                            <th class="p-3.5">Payment</th>
                            <th class="p-3.5">Status</th>
                            <th class="p-3.5 text-right">Grand Total</th>
                            <th class="p-3.5 text-right">Refund Amount</th>
                            <th class="p-3.5 text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-800">
                        <?php if (empty($orders)): ?>
                            <tr>
                                <td colspan="9" class="p-8 text-center text-stone-500 font-medium">No orders found matching the filter criteria.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($orders as $o): ?>
                            <?php
                            $isWalkInCustomer = (int)($o['customer_id'] ?? 0) === 1
                                && strcasecmp(trim((string)($o['customer_name'] ?? '')), 'Walk-in Customer') === 0;
                            $orderHasCustomer = !empty($o['customer_id']) && !$isWalkInCustomer;
                            ?>
                            <tr class="hover:bg-stone-950/80 transition">
                                <td class="p-3.5">
                                    <span class="font-bold text-white"><?= e($o['invoice_no']) ?></span>
                                    <span class="block text-[10px] text-stone-500"><?= date('M d, Y h:i A', strtotime($o['created_at'])) ?></span>
                                </td>
                                <td class="p-3.5">
                                    <span class="font-bold uppercase text-[11px] text-stone-300"><?= e(str_replace('_', ' ', $o['order_type'])) ?></span>
                                    <?php if (!empty($o['table_name'])): ?>
                                        <span class="block text-[10px] text-red-400 font-medium"><i class="fa-solid fa-chair mr-1"></i><?= e($o['table_name']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-3.5 text-stone-300"><?= e($o['customer_name'] ?? 'Walk-in') ?></td>
                                <td class="p-3.5 text-stone-400"><?= e($o['cashier_name'] ?? 'Staff') ?></td>
                                <td class="p-3.5">
                                    <?php
                                    $paymentStatusClass = 'bg-amber-950 text-amber-300 border border-amber-800';
                                    $paymentStatusLabel = 'unpaid';
                                    $gridPaymentAllocation = [];
                                    if ($o['payment_status'] === 'paid') {
                                        $paymentStatusClass = 'bg-stone-800 text-stone-300 border border-stone-700';
                                        $paymentStatusLabel = getPaymentMethodLabel($o['payment_method']);
                                        $hasSavedAllocation = $o['cash_payment_amount'] !== null
                                            || $o['card_payment_amount'] !== null
                                            || $o['bank_transfer_payment_amount'] !== null
                                            || $o['qr_payment_amount'] !== null;
                                        if ($hasSavedAllocation) {
                                            $gridPaymentAllocation = [
                                                'Cash' => (float)($o['cash_payment_amount'] ?? 0),
                                                'Card' => (float)($o['card_payment_amount'] ?? 0),
                                                'Bank Transfer' => (float)($o['bank_transfer_payment_amount'] ?? 0),
                                                'QR Payment' => (float)($o['qr_payment_amount'] ?? 0)
                                            ];
                                        } elseif ($o['payment_method'] === 'cash') {
                                            $gridPaymentAllocation = ['Cash' => (float)$o['grand_total']];
                                        } elseif ($o['payment_method'] === 'card') {
                                            $gridPaymentAllocation = ['Card' => (float)$o['grand_total']];
                                        } elseif ($o['payment_method'] === 'upi') {
                                            $gridPaymentAllocation = ['Bank Transfer' => (float)$o['grand_total']];
                                        } elseif ($o['payment_method'] === 'qr') {
                                            $gridPaymentAllocation = ['QR Payment' => (float)$o['grand_total']];
                                        }
                                    } elseif ($o['payment_status'] === 'partially_refunded') {
                                        $paymentStatusClass = 'bg-orange-950 text-orange-300 border border-orange-800';
                                        $paymentStatusLabel = 'Partially Refunded';
                                    } elseif ($o['payment_status'] === 'refunded') {
                                        $paymentStatusClass = 'bg-rose-950 text-rose-300 border border-rose-800';
                                        $paymentStatusLabel = 'Refunded';
                                    }
                                    ?>
                                    <?php if ($o['payment_status'] === 'paid' && array_filter($gridPaymentAllocation)): ?>
                                        <div class="space-y-1">
                                            <?php foreach ($gridPaymentAllocation as $methodLabel => $allocatedAmount): ?>
                                                <?php if ($allocatedAmount > 0): ?>
                                                <span class="block rounded border border-stone-700 bg-stone-800 px-2 py-1 text-[10px] font-extrabold uppercase text-stone-200">
                                                    <?= e($methodLabel) ?> <?= e($currency) ?> <?= number_format($allocatedAmount, 2) ?>
                                                </span>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded text-[10px] font-extrabold uppercase <?= $paymentStatusClass ?>"><?= e($paymentStatusLabel) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-3.5">
                                    <?php
                                    $stClass = 'bg-stone-800 text-stone-300';
                                    if ($o['order_status'] === 'preparing') $stClass = 'bg-amber-950 text-amber-300 border border-amber-800';
                                    if ($o['order_status'] === 'ready') $stClass = 'bg-emerald-950 text-emerald-300 border border-emerald-800';
                                    if ($o['order_status'] === 'completed') $stClass = 'bg-emerald-900/60 text-emerald-300 border border-emerald-700';
                                    if ($o['order_status'] === 'cancelled') $stClass = 'bg-rose-950 text-rose-300 border border-rose-800';
                                    ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase <?= $stClass ?>"><?= e($o['order_status']) ?></span>
                                </td>
                                <td class="p-3.5 text-right font-black text-red-400 text-sm"><?= $currency ?> <?= number_format($o['grand_total'], 2) ?></td>
                                <td class="p-3.5 text-right font-black text-orange-400 text-sm">
                                    <?= (float)($o['refund_amount'] ?? 0) > 0 ? '- ' . $currency . ' ' . number_format((float)$o['refund_amount'], 2) : $currency . ' 0.00' ?>
                                </td>
                                <td class="p-3.5 text-center">
                                    <div class="flex items-center justify-center gap-1">
                                        <a href="<?= e(BASE_URL . '/order_view.php?id=' . (int)$o['id'] . '&' . $orderListQuery) ?>" class="p-1.5 hover:bg-stone-800 rounded-lg text-stone-300 transition" title="View Full Invoice">
                                            <i class="fa-solid fa-eye"></i>
                                        </a>
                                        <?php if (in_array($o['payment_status'], ['paid', 'partially_refunded'], true) && $o['order_status'] !== 'cancelled' && hasRole(ROLE_ADMIN)): ?>
                                            <a href="<?= e(BASE_URL . '/order_payment_edit.php?id=' . (int)$o['id'] . '&' . $orderListQuery) ?>" class="p-1.5 hover:bg-sky-950/60 rounded-lg text-sky-400 transition" title="Edit Accounting Payment" aria-label="Edit accounting payment for invoice <?= e($o['invoice_no']) ?>">
                                                <i class="fa-solid  fa-wallet"></i>
                                            </a>
                                        <?php endif; ?>
                                        <a href="<?= BASE_URL ?>/print_receipt.php?id=<?= $o['id'] ?>&amp;copy=<?= $o['payment_status'] === 'paid' ? 'main' : 'kitchen' ?>" target="_blank" class="p-1.5 hover:bg-stone-800 rounded-lg text-red-400 transition" title="<?= $o['payment_status'] === 'paid' ? 'Reprint Customer Bill' : 'Reprint Kitchen Ticket' ?>">
                                            <i class="fa-solid fa-print"></i>
                                        </a>
                                        <?php if ($o['payment_status'] === 'unpaid' && $o['order_status'] !== 'cancelled'): ?>
                                            <button type="button" onclick="openOrderPaymentModal(this)" data-order-id="<?= (int)$o['id'] ?>" data-invoice-no="<?= e($o['invoice_no']) ?>" data-grand-total="<?= e(number_format((float)$o['grand_total'], 2, '.', '')) ?>" data-subtotal="<?= e(number_format((float)$o['subtotal'], 2, '.', '')) ?>" data-minimum-payable="<?= e(number_format((float)($o['minimum_eligible_line'] ?? 0), 2, '.', '')) ?>" data-discount-amount="<?= e(number_format((float)($o['discount_amount'] ?? 0), 2, '.', '')) ?>" data-promotion-discount="<?= e(number_format((float)($o['product_promotion_discount'] ?? 0), 2, '.', '')) ?>" data-normal-discount="<?= e(number_format((float)($o['normal_discount'] ?? 0), 2, '.', '')) ?>" data-discount-percent="<?= e(number_format((float)($o['discount_percent'] ?? 0), 2, '.', '')) ?>" data-has-customer="<?= $orderHasCustomer ? 'true' : 'false' ?>" data-customer-name="<?= e($o['customer_name'] ?? '') ?>" class="inline-flex items-center gap-1 rounded-lg p-1.5 text-[10px] font-bold text-emerald-400 transition hover:bg-emerald-950/60" title="Pay Later / Collect Payment" aria-label="Pay later for invoice <?= e($o['invoice_no']) ?>">
                                                <i class="fa-solid fa-money-bill-wave"></i>
                                                <span>Pay Later</span>
                                            </button>
                                        <?php endif; ?>
                                        <?php if (in_array($o['payment_status'], ['paid', 'partially_refunded'], true) && $o['order_status'] !== 'cancelled' && hasRole(ROLE_ADMIN)): ?>
                                            <button onclick="promptRefundOrder(<?= $o['id'] ?>, '<?= addslashes($o['invoice_no']) ?>', '<?= number_format($o['grand_total'], 2, '.', '') ?>', '<?= number_format((float)($o['refund_amount'] ?? 0), 2, '.', '') ?>')" class="p-1.5 hover:bg-amber-950/60 text-amber-400 rounded-lg transition" title="Refund Order">
                                                <i class="fa-solid fa-money-bill-transfer"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if ($o['order_status'] !== 'cancelled' && hasRole([ROLE_ADMIN, ROLE_MANAGER]) && ($o['payment_status'] !== 'paid' || hasRole(ROLE_ADMIN))): ?>
                                            <button onclick="promptVoidOrder(<?= $o['id'] ?>, '<?= addslashes($o['invoice_no']) ?>')" class="p-1.5 hover:bg-rose-950/60 text-rose-400 rounded-lg transition" title="Void / Cancel">
                                                <i class="fa-solid fa-ban"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= renderPagination($page, $totalOrders, $perPage, $filterParams, true) ?>
        </div>

    </div>
</main>

<div id="order-payment-modal" class="modal-overlay fixed inset-0 z-50 hidden items-center justify-center bg-black/80 p-4 backdrop-blur-xs">
    <div class="flex max-h-[90vh] w-full max-w-lg flex-col rounded-3xl border border-stone-800 bg-stone-900 p-6 shadow-2xl">
        <div class="flex items-center justify-between border-b border-stone-800 pb-3">
            <div>
                <h3 class="text-lg font-extrabold text-white">Payment Checkout</h3>
                <p class="text-xs text-stone-400">Invoice <span id="order-payment-invoice" class="font-bold text-stone-200"></span></p>
            </div>
            <button type="button" onclick="closeModal('order-payment-modal')" class="p-2 text-stone-400 hover:text-white" aria-label="Close payment dialog">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>
        <form id="order-payment-form" method="POST" action="orders.php" class="flex-1 overflow-y-auto">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="record_payment">
            <input type="hidden" name="return_query" value="<?= e($orderListQuery) ?>">
            <input type="hidden" name="order_id" id="order-payment-id">
            <input type="hidden" name="payment_method" id="order-payment-method" value="cash">
            <input type="hidden" name="customer_id" id="order-payment-customer-id" value="">
            <div id="order-payment-customer-fields" class="mt-4 hidden rounded-2xl border border-stone-700 bg-stone-950/60 p-4">
                <div class="mb-3 flex items-center justify-between">
                    <div>
                        <p class="text-xs font-bold text-stone-200">Customer <span class="font-normal text-stone-500">(Optional)</span></p>
                        <p id="order-payment-selected-customer" class="mt-0.5 text-[10px] font-bold text-red-400">No Customer Selected</p>
                    </div>
                    <button type="button" onclick="clearPaymentCustomer()" class="rounded-lg border border-stone-700 px-2.5 py-1.5 text-[10px] font-bold text-stone-300 hover:border-stone-500 hover:text-white">No Customer Selected</button>
                </div>
                <div class="flex rounded-xl bg-stone-800 p-1">
                    <button type="button" id="payment-customer-search-tab" onclick="switchPaymentCustomerTab('search')" class="flex-1 rounded-lg bg-stone-950 px-2 py-2 text-xs font-bold text-white shadow">Existing Customer</button>
                    <button type="button" id="payment-customer-new-tab" onclick="switchPaymentCustomerTab('new')" class="flex-1 rounded-lg px-2 py-2 text-xs font-bold text-stone-400 hover:text-white">+ New Customer</button>
                </div>
                <div id="payment-customer-search-section" class="mt-3 space-y-2">
                    <input type="text" id="payment-customer-search" oninput="searchPaymentCustomers(this.value)" placeholder="Search by name or phone..." class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm text-white focus:border-red-600 focus:outline-none">
                    <div id="payment-customer-results" class="max-h-44 space-y-2 overflow-y-auto">
                        <?php foreach ($paymentCustomers as $customer): ?>
                            <button type="button" onclick="selectPaymentCustomer(<?= (int)$customer['id'] ?>, <?= json_encode($customer['name']) ?>, <?= json_encode($customer['phone']) ?>, <?= json_encode($customer['dob']) ?>)" class="flex w-full items-center justify-between rounded-xl border border-stone-800 p-3 text-left transition hover:border-red-600 hover:bg-stone-800/80">
                                <div>
                                    <h4 class="text-xs font-bold text-white"><?= e($customer['name']) ?></h4>
                                    <p class="text-[11px] text-stone-400"><?= e($customer['phone']) ?></p>
                                    <?php if (substr((string)($customer['dob'] ?? ''), 5, 5) === date('m-d')): ?>
                                        <span class="mt-1 block text-[10px] font-bold text-amber-300"><i class="fa-solid fa-cake-candles mr-1"></i>Happy Birthday!</span>
                                    <?php endif; ?>
                                </div>
                                <span class="text-[10px] font-bold text-red-400"><?= number_format((float)$customer['loyalty_points'], 2) ?> pts</span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <input type="hidden" name="discount_type" id="order-payment-discount-type" value="percentage">
                <input type="hidden" name="discount_value" id="order-payment-discount-value" value="0">
                <input type="hidden" name="promotion_id" id="order-payment-promotion-id" value="0">
                <input type="hidden" name="discount_applied" id="order-payment-discount-applied" value="0">
                <div id="order-payment-discount-container" class="mt-4 rounded-2xl border border-stone-700 bg-stone-950/60 p-4">
                    <button type="button" onclick="togglePaymentDiscount()" class="flex w-full items-center justify-between text-xs font-bold text-stone-300">
                        <span><i class="fa-solid fa-tag mr-1.5 text-red-500"></i>Add Discount</span>
                        <i id="order-payment-discount-chevron" class="fa-solid fa-chevron-down text-stone-500"></i>
                    </button>
                    <div id="order-payment-discount-section" class="mt-3 hidden space-y-3">
                        <div>
                            <label for="order-payment-promotion-select" class="mb-1 block text-[11px] font-bold text-stone-400">Standalone Promotion</label>
                            <select id="order-payment-promotion-select" onchange="updateGridPaymentTotal()" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2 text-xs text-white">
                                <option value="">No promotion</option>
                                <?php foreach ($activePaymentPromotions as $promotion): ?>
                                    <option value="<?= (int)$promotion['id'] ?>" data-discount-type="<?= e($promotion['discount_type']) ?>" data-discount-value="<?= e((string)(float)$promotion['discount_value']) ?>">
                                        <?= e($promotion['name']) ?> (<?= e($promotion['discount_type'] === 'fixed' ? $currency . ' ' . number_format((float)$promotion['discount_value'], 2) : number_format((float)$promotion['discount_value'], 2) . '%') ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="order-payment-discount-mode" class="mb-1 block text-[11px] font-bold text-stone-400">Discount Mode</label>
                            <select id="order-payment-discount-mode" onchange="updateGridPaymentTotal()" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2 text-xs text-white">
                                <option value="percentage">Percentage (%)</option>
                                <option value="fixed">Fixed Amount (<?= e($currency) ?>)</option>
                            </select>
                        </div>
                        <div>
                            <label for="order-payment-discount-input" class="mb-1 block text-[11px] font-bold text-stone-400">Discount Value</label>
                            <input type="number" id="order-payment-discount-input" value="0" step="0.01" min="0" oninput="updateGridPaymentTotal()" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm font-bold text-white">
                        </div>
                        <div class="space-y-1 rounded-xl border border-stone-800 bg-stone-900 p-3 text-xs">
                            <div class="flex justify-between text-stone-400"><span>Subtotal:</span><span id="order-payment-discount-subtotal">0.00</span></div>
                            <div class="flex justify-between font-bold text-red-400"><span>Discount:</span><span id="order-payment-total-discount">-0.00</span></div>
                        </div>
                    </div>
                </div>
                <div id="payment-customer-new-section" class="mt-3 hidden grid grid-cols-1 gap-3">
                    <div>
                        <label for="order-payment-customer-name" class="mb-1 block text-[11px] font-bold text-stone-400">Full Name *</label>
                        <input type="text" name="customer_name" id="order-payment-customer-name" maxlength="100" autocomplete="name" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm text-white focus:border-red-600 focus:outline-none">
                    </div>
                    <div>
                        <label for="order-payment-customer-phone" class="mb-1 block text-[11px] font-bold text-stone-400">Phone Number *</label>
                        <input type="tel" name="customer_phone" id="order-payment-customer-phone" maxlength="25" autocomplete="tel" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm text-white focus:border-red-600 focus:outline-none">
                    </div>
                    <div>
                        <label for="order-payment-customer-dob" class="mb-1 block text-[11px] font-bold text-stone-400">Date of Birth (Optional)</label>
                        <input type="date" name="customer_dob" id="order-payment-customer-dob" min="1900-01-01" max="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm text-white focus:border-red-600 focus:outline-none">
                    </div>
                </div>
            </div>
            <div class="mt-4 rounded-2xl border border-red-900/60 bg-gradient-to-r from-red-950 via-stone-900 to-black p-4 text-center text-white shadow-lg">
                <span class="text-xs font-bold uppercase tracking-widest text-red-400">Total Payable</span>
                <h2 class="mt-1 text-3xl font-black"><?= e($currency) ?> <span id="order-payment-total">0.00</span></h2>
            </div>
            <div class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
                <button type="button" onclick="setGridPaymentMethod('cash')" data-payment-method="cash" class="grid-payment-method rounded-2xl border-2 border-red-600 bg-red-950/60 py-3 text-xs font-bold text-white transition">
                    <i class="fa-solid fa-money-bill-wave mb-1 block text-lg text-red-400"></i>Cash
                </button>
                <button type="button" onclick="setGridPaymentMethod('card')" data-payment-method="card" class="grid-payment-method rounded-2xl border-2 border-stone-800 bg-stone-800 py-3 text-xs font-bold text-stone-300 transition hover:border-red-600">
                    <i class="fa-solid fa-credit-card mb-1 block text-lg"></i>Card
                </button>
                <button type="button" onclick="setGridPaymentMethod('upi')" data-payment-method="upi" class="grid-payment-method rounded-2xl border-2 border-stone-800 bg-stone-800 py-3 text-xs font-bold text-stone-300 transition hover:border-red-600">
                    <i class="fa-solid fa-building-columns mb-1 block text-lg"></i>Bank Transfer
                </button>
                <button type="button" onclick="setGridPaymentMethod('qr')" data-payment-method="qr" class="grid-payment-method rounded-2xl border-2 border-stone-800 bg-stone-800 py-3 text-xs font-bold text-stone-300 transition hover:border-red-600">
                    <i class="fa-solid fa-qrcode mb-1 block text-lg"></i>QR Payment
                </button>
            </div>
            <label id="order-payment-amount-label" for="order-payment-amount" class="mb-1 mt-4 block text-xs font-bold text-stone-300">Cash Given (<?= e($currency) ?>)</label>
            <input type="number" name="paid_amount" id="order-payment-amount" min="0.01" step="0.01" inputmode="decimal" required oninput="updateGridPaymentChange()" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-4 py-3 text-xl font-black text-white focus:border-red-600 focus:outline-none focus:ring-2 focus:ring-red-600">
            <div id="grid-payment-change-box" class="mt-3 flex items-center justify-between rounded-2xl border border-emerald-800 bg-emerald-950/60 p-3.5">
                <span id="grid-payment-change-label" class="text-xs font-bold text-stone-300">Change to Return:</span>
                <span id="grid-payment-change" class="text-2xl font-black text-emerald-400"><?= e($currency) ?> 0.00</span>
            </div>
            <p id="grid-payment-help" class="mt-2 text-center text-[11px] text-stone-500">Enter the cash received. Any extra amount is calculated as change.</p>
            <div class="mt-4 flex gap-2 border-t border-stone-800 pt-3">
                <button type="button" onclick="closeModal('order-payment-modal')" class="flex-1 rounded-xl bg-stone-800 py-3.5 text-xs font-bold text-stone-300 transition hover:bg-stone-700">Cancel</button>
                <button type="submit" class="flex-1 rounded-xl bg-red-600 py-3.5 text-sm font-black text-white shadow-xl shadow-red-900/50 transition hover:bg-red-500">
                    <i class="fa-solid fa-check mr-2"></i>Record Payment &amp; Print
                </button>
            </div>
        </form>
    </div>
</div>

<form id="void-order-form" method="POST" action="orders.php" class="hidden">
    <input type="hidden" name="action" value="cancel_order">
    <input type="hidden" name="order_id" id="void_order_id">
    <input type="hidden" name="cancel_reason" id="void_cancel_reason">
    <input type="hidden" name="return_query" value="<?= e($orderListQuery) ?>">
</form>

<form id="refund-order-form" method="POST" action="orders.php" class="hidden">
    <input type="hidden" name="action" value="refund_order">
    <input type="hidden" name="order_id" id="refund_order_id">
    <input type="hidden" name="refund_amount" id="refund_amount">
    <input type="hidden" name="refund_reason" id="refund_reason">
    <input type="hidden" name="return_query" value="<?= e($orderListQuery) ?>">
</form>

<div id="refund-order-modal" class="modal-overlay fixed inset-0 z-[70] hidden items-center justify-center bg-black/80 p-4 backdrop-blur-sm">
    <div class="flex max-h-[92vh] w-full max-w-md flex-col rounded-3xl border border-stone-700 bg-stone-900 shadow-2xl">
        <div class="flex items-start justify-between border-b border-stone-800 px-5 py-4">
            <div class="flex items-center gap-3">
                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-orange-950 text-orange-400">
                    <i class="fa-solid fa-money-bill-transfer"></i>
                </div>
                <div>
                    <h3 class="text-base font-black text-white">Process Refund</h3>
                    <p class="mt-0.5 text-xs text-stone-400">Invoice <span id="refund-modal-invoice" class="font-bold text-stone-200"></span></p>
                </div>
            </div>
            <button type="button" onclick="closeModal('refund-order-modal')" class="rounded-lg p-2 text-stone-400 transition hover:bg-stone-800 hover:text-white" aria-label="Close refund dialog">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="space-y-4 px-5 py-5">
            <div class="rounded-2xl border border-orange-900/70 bg-gradient-to-r from-orange-950/80 to-stone-900 p-4">
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <p class="text-[11px] font-bold uppercase tracking-wider text-orange-300">Actual Bill Amount</p>
                        <p id="refund-modal-bill-amount" class="mt-1 text-2xl font-black text-white"></p>
                    </div>
                    <i class="fa-solid fa-wallet text-3xl text-orange-700"></i>
                </div>
            </div>

            <div>
                <label for="refund-modal-amount" class="mb-2 block text-xs font-bold text-stone-300">Refund Amount <span class="text-orange-400">*</span></label>
                <div class="flex overflow-hidden rounded-xl border border-stone-700 bg-stone-800 focus-within:border-orange-500 focus-within:ring-2 focus-within:ring-orange-500/20">
                    <span class="flex items-center border-r border-stone-700 px-4 text-sm font-black text-orange-400"><?= e($currency) ?></span>
                    <input type="number" id="refund-modal-amount" min="0.01" step="0.01" inputmode="decimal" placeholder="0.00" class="min-w-0 flex-1 border-0 bg-transparent px-4 py-3.5 text-lg font-black text-white outline-none">
                </div>
                <p id="refund-modal-amount-error" class="mt-1.5 hidden text-xs font-semibold text-rose-400"></p>
            </div>

            <div>
                <label for="refund-modal-reason" class="mb-2 block text-xs font-bold text-stone-300">Reason / Remark <span class="text-orange-400">*</span></label>
                <textarea id="refund-modal-reason" rows="3" placeholder="Example: Customer returned one item" class="w-full resize-none rounded-xl border border-stone-700 bg-stone-800 px-4 py-3 text-sm text-white placeholder-stone-500 outline-none focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20"></textarea>
                <p id="refund-modal-reason-error" class="mt-1.5 hidden text-xs font-semibold text-rose-400"></p>
            </div>
        </div>

        <div class="flex gap-3 border-t border-stone-800 px-5 py-4">
            <button type="button" onclick="closeModal('refund-order-modal')" class="flex-1 rounded-xl border border-stone-700 bg-stone-800 py-3 text-sm font-bold text-stone-300 transition hover:bg-stone-700">Cancel</button>
            <button type="button" onclick="submitRefundOrder()" class="flex-1 rounded-xl bg-orange-600 py-3 text-sm font-black text-white shadow-lg shadow-orange-950/40 transition hover:bg-orange-500">
                <i class="fa-solid fa-check mr-2"></i>Confirm Refund
            </button>
        </div>
    </div>
</div>

<script>
let activeGridPaymentTotal = 0;
let activeGridPaymentSubtotal = 0;
let activeGridProductPromotionDiscount = 0;
let activeGridMinimumPayable = 0.01;
const gridPaymentCurrency = <?= json_encode($currency) ?>;
const gridPaymentBaseUrl = <?= json_encode(rtrim(BASE_URL, '/')) ?>;
const gridPaymentTaxRate = <?= json_encode((float)($settings['tax_rate'] ?? 0)) ?>;
const gridPaymentServiceRate = <?= json_encode((float)($settings['service_charge'] ?? 0)) ?>;
let paymentCustomerSearchSequence = 0;

document.getElementById('order-payment-form').addEventListener('submit', function () {
    closeModal('order-payment-modal');
    const submitButton = this.querySelector('button[type="submit"]');
    if (submitButton) {
        submitButton.disabled = true;
        submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-2"></i>Processing Payment...';
    }
});

document.querySelectorAll('[data-order-summary-toggle]').forEach(button => {
    button.addEventListener('click', function () {
        const isVisible = this.getAttribute('aria-pressed') !== 'true';
        const card = this.closest('[data-order-summary-card]');
        const value = card.querySelector('[data-order-summary-value]');
        const label = `${isVisible ? 'Hide' : 'Show'} ${this.dataset.label}`;

        this.setAttribute('aria-pressed', String(isVisible));
        this.setAttribute('aria-label', label);
        this.setAttribute('title', label);
        this.querySelector('i').className = `fa-solid ${isVisible ? 'fa-eye-slash' : 'fa-eye'}`;
        value.classList.toggle('blur-sm', !isVisible);
        value.classList.toggle('select-none', !isVisible);
        value.setAttribute('aria-hidden', String(!isVisible));
    });
});

function openOrderPaymentModal(button) {
    const form = document.getElementById('order-payment-form');
    form.reset();
    activeGridPaymentTotal = Number(button.dataset.grandTotal) || 0;
    activeGridPaymentSubtotal = Number(button.dataset.subtotal) || activeGridPaymentTotal;
    activeGridProductPromotionDiscount = Number(button.dataset.promotionDiscount) || 0;
    activeGridMinimumPayable = Number(button.dataset.minimumPayable) || 0.01;
    const existingNormalDiscount = Number(button.dataset.normalDiscount) || 0;
    const existingDiscountPercent = Number(button.dataset.discountPercent) || 0;
    const existingDiscountAmount = Number(button.dataset.discountAmount) || 0;
    document.getElementById('order-payment-id').value = button.dataset.orderId;
    document.getElementById('order-payment-invoice').textContent = button.dataset.invoiceNo;
    document.getElementById('order-payment-discount-section').classList.add('hidden');
    document.getElementById('order-payment-discount-chevron').className = 'fa-solid fa-chevron-down text-stone-500';
    document.getElementById('order-payment-discount-container').classList.toggle('hidden', existingDiscountAmount > 0);
    document.getElementById('order-payment-discount-applied').value = '0';
    document.getElementById('order-payment-promotion-select').value = '';
    document.getElementById('order-payment-discount-mode').value = existingDiscountPercent > 0 ? 'percentage' : 'fixed';
    document.getElementById('order-payment-discount-input').value = existingDiscountAmount > 0
        ? '0'
        : '0';
    document.getElementById('order-payment-discount-type').value = 'percentage';
    document.getElementById('order-payment-discount-value').value = '0';
    document.getElementById('order-payment-promotion-id').value = '0';
    document.getElementById('order-payment-total').textContent = activeGridPaymentTotal.toFixed(2);
    document.getElementById('order-payment-customer-id').value = '';
    switchPaymentCustomerTab('search');
    document.getElementById('payment-customer-search').value = '';
    document.getElementById('order-payment-customer-name').value = '';
    document.getElementById('order-payment-customer-phone').value = '';
    document.getElementById('order-payment-customer-dob').value = '';
    const hasCustomer = button.dataset.hasCustomer === 'true';
    document.getElementById('order-payment-selected-customer').textContent =
        hasCustomer && button.dataset.customerName ? button.dataset.customerName : 'No Customer Selected';
    document.getElementById('order-payment-customer-fields').classList.toggle('hidden', hasCustomer);
    document.getElementById('order-payment-amount').value = activeGridPaymentTotal.toFixed(2);
    setGridPaymentMethod('cash');
    searchPaymentCustomers('');
    openModal('order-payment-modal');
}

function togglePaymentDiscount() {
    const section = document.getElementById('order-payment-discount-section');
    const chevron = document.getElementById('order-payment-discount-chevron');
    const isHidden = section.classList.toggle('hidden');
    chevron.className = `fa-solid fa-chevron-${isHidden ? 'down' : 'up'} text-stone-500`;
}

function updateGridPaymentTotal() {
    const promotionSelect = document.getElementById('order-payment-promotion-select');
    const discountMode = document.getElementById('order-payment-discount-mode');
    const discountInput = document.getElementById('order-payment-discount-input');
    document.getElementById('order-payment-discount-applied').value = '1';
    const mode = discountMode.value === 'fixed' ? 'fixed' : 'percentage';
    let discountValue = Math.max(0, Number(discountInput.value) || 0);
    const eligibleSubtotal = Math.max(0, activeGridPaymentSubtotal - activeGridProductPromotionDiscount);

    if (mode === 'percentage' && discountValue >= 100) {
        discountInput.value = '99';
        discountValue = 99;
        Swal.fire({ toast: true, position: 'top-end', icon: 'error', title: 'Discount cannot make the bill amount zero', showConfirmButton: false, timer: 2500 });
    }
    if (mode === 'fixed') {
        const maximumFixedDiscount = Math.max(0, eligibleSubtotal - activeGridMinimumPayable);
        discountInput.max = maximumFixedDiscount.toFixed(2);
        if (discountValue > maximumFixedDiscount + 0.009) {
            Swal.fire({ toast: true, position: 'top-end', icon: 'error', title: `Fixed discount is too high. Minimum payable: ${gridPaymentCurrency} ${activeGridMinimumPayable.toFixed(2)}`, showConfirmButton: false, timer: 3000 });
            discountInput.value = maximumFixedDiscount.toFixed(2);
            discountValue = maximumFixedDiscount;
            document.getElementById('order-payment-discount-applied').value = '1';
        }
    } else {
        discountInput.max = '99.99';
    }

    let normalDiscount = mode === 'percentage'
        ? eligibleSubtotal * discountValue / 100
        : discountValue;
    normalDiscount = Math.min(eligibleSubtotal, normalDiscount);

    let standalonePromotionDiscount = 0;
    if (promotionSelect.value) {
        const selectedOption = promotionSelect.options[promotionSelect.selectedIndex];
        const promotionType = selectedOption.dataset.discountType;
        const promotionValue = Math.max(0, Number(selectedOption.dataset.discountValue) || 0);
        standalonePromotionDiscount = promotionType === 'percentage'
            ? eligibleSubtotal * promotionValue / 100
            : promotionValue;
        standalonePromotionDiscount = Math.min(
            Math.max(0, eligibleSubtotal - normalDiscount),
            Math.max(0, standalonePromotionDiscount)
        );
    }

    let promotionDiscount = activeGridProductPromotionDiscount + standalonePromotionDiscount;
    let totalDiscount = promotionDiscount + normalDiscount;
    let netSubtotal = Math.max(0, activeGridPaymentSubtotal - totalDiscount);
    if (netSubtotal + 0.009 < activeGridMinimumPayable) {
        promotionSelect.value = '';
        standalonePromotionDiscount = 0;
        promotionDiscount = activeGridProductPromotionDiscount;
        totalDiscount = promotionDiscount + normalDiscount;
        Swal.fire({ toast: true, position: 'top-end', icon: 'error', title: `Discount is too high. Minimum payable: ${gridPaymentCurrency} ${activeGridMinimumPayable.toFixed(2)}`, showConfirmButton: false, timer: 3000 });
        const safeTotalDiscount = normalDiscount + activeGridProductPromotionDiscount;
        netSubtotal = Math.max(activeGridMinimumPayable, activeGridPaymentSubtotal - safeTotalDiscount);
    }
    const taxAmount = netSubtotal * gridPaymentTaxRate / 100;
    const serviceCharge = netSubtotal * gridPaymentServiceRate / 100;
    activeGridPaymentTotal = netSubtotal + taxAmount + serviceCharge;

    document.getElementById('order-payment-discount-type').value = mode;
    document.getElementById('order-payment-discount-value').value = discountValue.toFixed(2);
    document.getElementById('order-payment-promotion-id').value = promotionSelect.value || '0';
    document.getElementById('order-payment-discount-subtotal').textContent = `${gridPaymentCurrency} ${activeGridPaymentSubtotal.toFixed(2)}`;
    document.getElementById('order-payment-total-discount').textContent = `-${gridPaymentCurrency} ${totalDiscount.toFixed(2)}`;
    document.getElementById('order-payment-total').textContent = activeGridPaymentTotal.toFixed(2);
    document.getElementById('order-payment-amount').value = activeGridPaymentTotal.toFixed(2);
    setGridPaymentMethod(document.getElementById('order-payment-method').value || 'cash');
}

function switchPaymentCustomerTab(tab) {
    const searchSection = document.getElementById('payment-customer-search-section');
    const newSection = document.getElementById('payment-customer-new-section');
    const searchTab = document.getElementById('payment-customer-search-tab');
    const newTab = document.getElementById('payment-customer-new-tab');
    document.getElementById('order-payment-customer-id').value = '';

    if (tab === 'new') {
        document.getElementById('order-payment-customer-id').value = '';
        document.getElementById('order-payment-customer-name').value = '';
        document.getElementById('order-payment-customer-phone').value = '';
        document.getElementById('order-payment-customer-dob').value = '';
        document.getElementById('order-payment-selected-customer').textContent = 'No Customer Selected';
        searchSection.classList.add('hidden');
        newSection.classList.remove('hidden');
        newTab.className = 'flex-1 rounded-lg bg-stone-950 px-2 py-2 text-xs font-bold text-white shadow';
        searchTab.className = 'flex-1 rounded-lg px-2 py-2 text-xs font-bold text-stone-400 hover:text-white';
    } else {
        newSection.classList.add('hidden');
        searchSection.classList.remove('hidden');
        searchTab.className = 'flex-1 rounded-lg bg-stone-950 px-2 py-2 text-xs font-bold text-white shadow';
        newTab.className = 'flex-1 rounded-lg px-2 py-2 text-xs font-bold text-stone-400 hover:text-white';
    }
}

function selectPaymentCustomer(id, name, phone, dob) {
    document.getElementById('order-payment-customer-id').value = String(id);
    document.getElementById('order-payment-customer-name').value = name || '';
    document.getElementById('order-payment-customer-phone').value = phone || '';
    document.getElementById('order-payment-customer-dob').value = dob || '';
    document.getElementById('order-payment-selected-customer').textContent = name || 'No Customer Selected';
    Swal.fire({
        toast: true,
        position: 'top-end',
        icon: 'success',
        title: `Customer selected: ${name}`,
        showConfirmButton: false,
        timer: 1800
    });
}

function clearPaymentCustomer() {
    document.getElementById('order-payment-customer-id').value = '0';
    document.getElementById('order-payment-customer-name').value = '';
    document.getElementById('order-payment-customer-phone').value = '';
    document.getElementById('order-payment-customer-dob').value = '';
    document.getElementById('order-payment-selected-customer').textContent = 'No Customer Selected';
    Swal.fire({
        toast: true,
        position: 'top-end',
        icon: 'success',
        title: 'No customer selected',
        showConfirmButton: false,
        timer: 1800
    });
}

async function searchPaymentCustomers(query) {
    const results = document.getElementById('payment-customer-results');
    const sequence = ++paymentCustomerSearchSequence;
    try {
        const response = await fetch(`${gridPaymentBaseUrl}/api/get_customers.php?q=${encodeURIComponent(query.trim())}`, {
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        });
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.message || 'Could not search customers');
        if (sequence !== paymentCustomerSearchSequence) return;
        results.replaceChildren();
        if (!data.customers || data.customers.length === 0) {
            results.textContent = 'No customers found.';
            results.className = 'text-xs text-stone-400';
            return;
        }
        results.className = 'max-h-44 space-y-2 overflow-y-auto';
        data.customers.forEach(customer => {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'flex w-full items-center justify-between rounded-xl border border-stone-800 p-3 text-left transition hover:border-red-600 hover:bg-stone-800/80';
            row.onclick = () => selectPaymentCustomer(customer.id, customer.name, customer.phone, customer.dob || '');
            const details = document.createElement('div');
            const name = document.createElement('h4');
            name.className = 'text-xs font-bold text-white';
            name.textContent = customer.name;
            const phone = document.createElement('p');
            phone.className = 'text-[11px] text-stone-400';
            phone.textContent = customer.phone || '';
            details.append(name, phone);
            if (customer.is_birthday) {
                const birthday = document.createElement('span');
                birthday.className = 'mt-1 block text-[10px] font-bold text-amber-300';
                birthday.innerHTML = '<i class="fa-solid fa-cake-candles mr-1"></i>Happy Birthday!';
                details.appendChild(birthday);
            }
            const points = document.createElement('span');
            points.className = 'text-[10px] font-bold text-red-400';
            points.textContent = `${Number(customer.loyalty_points || 0).toFixed(2)} pts`;
            row.append(details, points);
            results.appendChild(row);
        });
    } catch (error) {
        if (sequence !== paymentCustomerSearchSequence) return;
        results.textContent = 'Could not load customers.';
    }
}

function setGridPaymentMethod(method) {
    document.getElementById('order-payment-method').value = method;
    const amountInput = document.getElementById('order-payment-amount');
    amountInput.min = activeGridPaymentTotal.toFixed(2);
    if (method === 'cash') {
        amountInput.readOnly = false;
        amountInput.removeAttribute('max');
    } else {
        amountInput.readOnly = true;
        amountInput.max = activeGridPaymentTotal.toFixed(2);
        amountInput.value = activeGridPaymentTotal.toFixed(2);
    }
    document.querySelectorAll('.grid-payment-method').forEach(button => {
        const active = button.dataset.paymentMethod === method;
        button.className = `grid-payment-method rounded-2xl border-2 ${active ? 'border-red-600 bg-red-950/60 text-white' : 'border-stone-800 bg-stone-800 text-stone-300 hover:border-red-600'} py-3 text-xs font-bold transition`;
    });
    document.getElementById('order-payment-amount-label').textContent =
        method === 'cash' ? `Cash Given (<?= e($currency) ?>)` : `Amount Charged (<?= e($currency) ?>)`;
    document.getElementById('grid-payment-help').textContent = method === 'cash'
        ? 'Enter the cash received. Any extra amount is calculated as change.'
        : 'Enter the amount paid by card, bank transfer, or QR. It must match the bill total.';
    updateGridPaymentChange();
}

function updateGridPaymentChange() {
    const method = document.getElementById('order-payment-method').value;
    const received = Number(document.getElementById('order-payment-amount').value) || 0;
    const changeBox = document.getElementById('grid-payment-change-box');
    const changeLabel = document.getElementById('grid-payment-change-label');
    const changeAmount = document.getElementById('grid-payment-change');

    if (method === 'cash' && received >= activeGridPaymentTotal) {
        changeBox.className = 'mt-3 flex items-center justify-between rounded-2xl border border-emerald-800 bg-emerald-950/60 p-3.5';
        changeLabel.textContent = 'Change to Return:';
        changeAmount.className = 'text-2xl font-black text-emerald-400';
        changeAmount.textContent = `${gridPaymentCurrency} ${(received - activeGridPaymentTotal).toFixed(2)}`;
    } else if (method === 'cash') {
        changeBox.className = 'mt-3 flex items-center justify-between rounded-2xl border border-rose-800 bg-rose-950/60 p-3.5';
        changeLabel.textContent = 'Amount Still Due:';
        changeAmount.className = 'text-2xl font-black text-rose-400';
        changeAmount.textContent = `${gridPaymentCurrency} ${Math.max(0, activeGridPaymentTotal - received).toFixed(2)}`;
    } else {
        changeBox.className = 'mt-3 flex items-center justify-between rounded-2xl border border-stone-700 bg-stone-800 p-3.5';
        changeLabel.textContent = 'Bill Total:';
        changeAmount.className = 'text-2xl font-black text-white';
        changeAmount.textContent = `${gridPaymentCurrency} ${activeGridPaymentTotal.toFixed(2)}`;
    }
}

async function promptVoidOrder(id, inv) {
  const { value: reason } = await Swal.fire({
    title: `Void Order #${inv}?`,
    input: 'text',
    inputLabel: 'Reason for cancellation',
    inputPlaceholder: 'e.g. Wrong items entered / Customer request',
    showCancelButton: true,
    confirmButtonColor: '#dc2626',
    confirmButtonText: 'Yes, Cancel Order'
  });

  if (reason) {
    document.getElementById('void_order_id').value = id;
    document.getElementById('void_cancel_reason').value = reason;
    document.getElementById('void-order-form').submit();
  }
}

let refundOrderId = 0;
let refundableAmount = 0;

function promptRefundOrder(id, inv, grandTotal, alreadyRefunded) {
    refundOrderId = Number(id);
    refundableAmount = Math.max(0, Number(grandTotal) - Number(alreadyRefunded || 0));
    const actualBillAmount = Number(grandTotal) || 0;

    document.getElementById('refund-modal-invoice').textContent = inv;
    document.getElementById('refund-modal-bill-amount').textContent =
        `<?= e($currency) ?> ${actualBillAmount.toFixed(2)}`;
    document.getElementById('refund-modal-amount').value = '';
    document.getElementById('refund-modal-amount').max = refundableAmount.toFixed(2);
    document.getElementById('refund-modal-reason').value = '';
    document.getElementById('refund-modal-amount-error').classList.add('hidden');
    document.getElementById('refund-modal-reason-error').classList.add('hidden');
    openModal('refund-order-modal');
    window.setTimeout(() => document.getElementById('refund-modal-amount').focus(), 100);
}

function submitRefundOrder() {
    const amountInput = document.getElementById('refund-modal-amount');
    const reasonInput = document.getElementById('refund-modal-reason');
    const amountError = document.getElementById('refund-modal-amount-error');
    const reasonError = document.getElementById('refund-modal-reason-error');
    const amount = Number(amountInput.value);
    const reason = reasonInput.value.trim();
    let valid = true;

    amountError.classList.add('hidden');
    reasonError.classList.add('hidden');

    if (!Number.isFinite(amount) || amount <= 0) {
        amountError.textContent = 'Enter a refund amount greater than zero.';
        amountError.classList.remove('hidden');
        amountInput.focus();
        valid = false;
    } else if (amount > refundableAmount + 0.009) {
        amountError.textContent =
            `Refund cannot exceed <?= e($currency) ?> ${refundableAmount.toFixed(2)}.`;
        amountError.classList.remove('hidden');
        amountInput.focus();
        valid = false;
    }

    if (!reason) {
        reasonError.textContent = 'Please enter a reason or remark.';
        reasonError.classList.remove('hidden');
        if (valid) reasonInput.focus();
        valid = false;
    }

    if (!valid) return;

    document.getElementById('refund_order_id').value = String(refundOrderId);
    document.getElementById('refund_amount').value = amount.toFixed(2);
    document.getElementById('refund_reason').value = reason;
    document.getElementById('refund-order-form').submit();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
