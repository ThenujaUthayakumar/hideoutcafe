<?php
/**
 * API - POS Checkout Endpoint
 */
require_once __DIR__ . '/../config/functions.php';

if (!isLoggedIn()) {
    jsonResponse(['success' => false, 'message' => 'Unauthorized session. Please login.'], 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'message' => 'Invalid request method'], 405);
}

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

if (empty($data) || empty($data['items'])) {
    jsonResponse(['success' => false, 'message' => 'Cart is empty or invalid data provided.'], 400);
}

try {
    ensureProductDiscountSchema();
    ensureCustomerDobSchema();
    ensureOrderDiscountSchema();
    ensurePromotionsSchema();
    $db = db();
    $db->beginTransaction();

    $currentUser = currentUser();

    $invoiceNo = generateInvoiceNo();
    
    $orderType     = sanitize($data['order_type'] ?? ORDER_DINE_IN);
    $tableId       = !empty($data['table_id']) ? (int)$data['table_id'] : null;
    $customerId    = !empty($data['customer_id']) ? (int)$data['customer_id'] : null;

    // Support multiple promotion IDs
    $rawPromotionIds = [];
    if (!empty($data['promotion_ids']) && is_array($data['promotion_ids'])) {
        foreach ($data['promotion_ids'] as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) $rawPromotionIds[] = $pid;
        }
        $rawPromotionIds = array_values(array_unique($rawPromotionIds));
    } elseif (!empty($data['promotion_id'])) {
        $rawPromotionIds = [(int)$data['promotion_id']];
    }
    // Keep single promotion_id for backward compat (use first valid applied one)
    $promotionId   = !empty($rawPromotionIds) ? $rawPromotionIds[0] : null;

    $customer = $customerId ? $db->fetchOne("SELECT id, loyalty_points, created_at FROM customers WHERE id = :id", [':id' => $customerId]) : null;
    $isFirstOrder = $customer && !(bool)$db->fetchOne("SELECT id FROM orders WHERE customer_id = :customer_id AND payment_status IN ('paid', 'unpaid') AND order_status <> 'cancelled' LIMIT 1", [':customer_id' => $customerId]);
    $paymentMethod = 'cash';
    $subtotal      = (float)($data['subtotal'] ?? 0);
    $discountAmt   = (float)($data['discount_amount'] ?? 0);
    $discountVal   = (float)($data['discount_value'] ?? 0);
    $discountType  = sanitize($data['discount_type'] ?? 'percentage');
    $taxAmount     = 0.0;
    $serviceCharge = 0.0;
    $grandTotal    = (float)($data['grand_total'] ?? 0);
    $paidAmount    = 0.0;
    $changeAmount  = 0.0;
    $notes         = sanitize($data['notes'] ?? '');
    $orderStatus   = STATUS_PENDING;
    $productDiscountAmount = 0.0;
    $grossSubtotal = 0.0;
    $eligibleSubtotal = 0.0;
    $minimumEligibleLine = 0.0;
    $itemDiscounts = [];
    $cartLines = [];

    // Insert Order Record
    $orderSql = "INSERT INTO orders (
        invoice_no, order_type, table_id, customer_id, promotion_id, user_id,
        subtotal, discount_amount, discount_percent, tax_amount, service_charge, 
        grand_total, paid_amount, change_amount, payment_method, payment_status, 
        order_status, notes, created_at
    ) VALUES (
        :invoice_no, :order_type, :table_id, :customer_id, :promotion_id, :user_id,
        :subtotal, :discount_amount, :discount_percent, :tax_amount, :service_charge,
        :grand_total, :paid_amount, :change_amount, :payment_method, 'unpaid',
        :order_status, :notes, NOW()
    )";

    $db->query($orderSql, [
        ':invoice_no'       => $invoiceNo,
        ':order_type'       => $orderType,
        ':table_id'         => $tableId,
        ':customer_id'      => $customerId,
        ':promotion_id'     => $promotionId,
        ':user_id'          => $currentUser['id'],
        ':subtotal'         => $subtotal,
        ':discount_amount'  => $discountAmt,
        ':discount_percent' => ($discountType === 'percentage' ? $discountVal : 0),
        ':tax_amount'       => $taxAmount,
        ':service_charge'   => $serviceCharge,
        ':grand_total'      => $grandTotal,
        ':paid_amount'      => $paidAmount,
        ':change_amount'    => $changeAmount,
        ':payment_method'   => $paymentMethod,
        ':order_status'     => $orderStatus,
        ':notes'            => $notes
    ]);

    $orderId = (int)$db->lastInsertId();

    // Insert Order Items & Deduct Stock
    $itemSql = "INSERT INTO order_items (
        order_id, product_id, product_name, variant_name, unit_price, quantity, subtotal, promotion_discount, normal_discount, modifiers_json, notes
    ) VALUES (
        :order_id, :product_id, :product_name, :variant_name, :unit_price, :quantity, :subtotal, 0, 0, :modifiers_json, :notes
    )";

    foreach ($data['items'] as $item) {
        $prodId      = (int)$item['product_id'];
        $prodName    = sanitize($item['product_name']);
        $variantName = !empty($item['variant_name']) ? sanitize($item['variant_name']) : null;
        $unitPrice   = (float)$item['unit_price'];
        $qty         = max(1, (int)$item['quantity']);
        $itemSubtotal= (float)$item['subtotal'];
        $product = $db->fetchOne("SELECT discount_type, discount_value, discount_start, discount_end FROM products WHERE id = :pid AND status = 'active'", [':pid' => $prodId]);
        if (!$product) throw new Exception('A product in this order is no longer available.');
        $grossSubtotal += $itemSubtotal;
        $promotionValue = getActiveProductDiscount($product);
        if ($promotionValue > 0) {
            $lineDiscount = $product['discount_type'] === 'fixed' ? $promotionValue * $qty : ($itemSubtotal * $promotionValue) / 100;
            $lineDiscount = min($itemSubtotal, $lineDiscount);
            $productDiscountAmount += $lineDiscount;
        } else {
            $lineDiscount = 0.0;
            if (empty($item['promotion_id'])) {
                $eligibleSubtotal += $itemSubtotal;
                $eligibleUnitValue = $itemSubtotal / $qty;
                $minimumEligibleLine = $minimumEligibleLine <= 0
                    ? $eligibleUnitValue
                    : min($minimumEligibleLine, $eligibleUnitValue);
            }
        }
        $modifiers   = !empty($item['modifiers']) ? json_encode($item['modifiers']) : '[]';
        $itemNotes   = sanitize($item['notes'] ?? '');

        $db->query($itemSql, [
            ':order_id'       => $orderId,
            ':product_id'     => $prodId,
            ':product_name'   => $prodName,
            ':variant_name'   => $variantName,
            ':unit_price'     => $unitPrice,
            ':quantity'       => $qty,
            ':subtotal'       => $itemSubtotal,
            ':modifiers_json' => $modifiers,
            ':notes'          => $itemNotes
        ]);
        $orderItemId = (int)$db->lastInsertId();
        $itemDiscounts[] = ['id' => $orderItemId, 'subtotal' => $itemSubtotal, 'promotion' => $lineDiscount];
        $cartLines[] = [
            'item_id' => $orderItemId,
            'product_id' => $prodId,
            'product_name' => $prodName,
            'quantity' => $qty,
            'subtotal' => $itemSubtotal,
            'promotion_discount' => $lineDiscount,
            'promotion_id' => !empty($item['promotion_id']) ? (int)$item['promotion_id'] : null,
            'modifiers_json' => $modifiers,
            'modifiers' => is_array($item['modifiers'] ?? null) ? $item['modifiers'] : []
        ];

        // Deduct inventory if track_stock is enabled
        $db->query(
            "UPDATE products SET stock_quantity = stock_quantity - :qty WHERE id = :pid AND track_stock = 1",
            [':qty' => $qty, ':pid' => $prodId]
        );
    }

    // Update Table status
    if ($orderType === ORDER_DINE_IN && $tableId) {
        if ($orderStatus === STATUS_COMPLETED) {
            $db->query("UPDATE tables SET status = 'available', current_order_id = NULL WHERE id = :tid", [':tid' => $tableId]);
        } else {
            $db->query("UPDATE tables SET status = 'occupied', current_order_id = :oid WHERE id = :tid", [':oid' => $orderId, ':tid' => $tableId]);
        }
    }

    $orderDiscountBase = max(0, $eligibleSubtotal);
    $promotionSpendSubtotal = $grossSubtotal;
    foreach ($cartLines as $line) {
        if (!empty($line['promotion_id'])) {
            $promotionSpendSubtotal -= max(0, (float)$line['subtotal']);
        }
    }
    $promotionSpendSubtotal = max(0, $promotionSpendSubtotal);

    // --- Process ALL selected promotions ---
    $appliedPromotions = []; // ['id' => X, 'name' => Y, 'discount' => Z, 'free_quantities' => [...]]
    $totalPromotionDiscountAmount = 0.0;
    $allFreeQuantities = [];
    $appliedPromotionId = null; // backward compat single field

    if (!empty($rawPromotionIds)) {
        if ($discountVal > 0) {
            $discountVal = 0.0;
            $discountType = 'fixed';
        }
        foreach ($rawPromotionIds as $pid) {
            $promo = $db->fetchOne(
                "SELECT * FROM promotions WHERE id = :id AND status = 'active' AND (start_at IS NULL OR start_at <= NOW()) AND (end_at IS NULL OR end_at >= NOW()) AND (day_of_week IS NULL OR day_of_week = WEEKDAY(NOW()) + 1)",
                [':id' => $pid]
            );
            if (!$promo) continue;

            $promoQualifies = true;
            if ($promo['promotion_type'] === 'minimum_spend') $promoQualifies = $promotionSpendSubtotal >= (float)$promo['minimum_spend'];
            if ($promo['promotion_type'] === 'loyalty') $promoQualifies = $customer && (float)$customer['loyalty_points'] >= (float)$promo['minimum_points'];
            if ($promo['promotion_type'] === 'first_order') $promoQualifies = (bool)$isFirstOrder;
            if (!$promoQualifies) continue;

            $promoDiscountAmount = 0.0;
            $promoFreeQuantities = [];

            if (in_array($promo['promotion_type'], ['bogo', 'buy_x_get_y', 'combo'], true)) {
                $promoDiscountAmount = min(
                    calculateProductPromotionDiscount($promo, $cartLines),
                    max(0, $grossSubtotal - $productDiscountAmount - $totalPromotionDiscountAmount)
                );
                if (in_array($promo['promotion_type'], ['bogo', 'buy_x_get_y'], true)) {
                    $promoFreeQuantities = calculateProductPromotionFreeQuantities($promo, $cartLines, $promoDiscountAmount);
                    // Merge free quantities
                    foreach ($promoFreeQuantities as $itemId => $qty) {
                        $allFreeQuantities[$itemId] = ($allFreeQuantities[$itemId] ?? 0) + $qty;
                    }
                }
            } else {
                $promoDiscountAmount = $promo['discount_type'] === 'percentage'
                    ? $orderDiscountBase * (float)$promo['discount_value'] / 100
                    : (float)$promo['discount_value'];
                $promoDiscountAmount = min(
                    $promoDiscountAmount,
                    max(0, $orderDiscountBase - $totalPromotionDiscountAmount)
                );
            }

            $promoDiscountAmount = max(0, $promoDiscountAmount);
            if ($promoDiscountAmount > 0 || !empty($promoFreeQuantities)) {
                $promotionItems = [];
                if (in_array($promo['promotion_type'], ['bogo', 'buy_x_get_y', 'combo'], true)) {
                    $taggedPromotionLines = array_values(array_filter($cartLines, static function ($line) use ($pid) {
                        return (int)($line['promotion_id'] ?? 0) === (int)$pid;
                    }));
                    $promotionLines = $taggedPromotionLines ?: $cartLines;
                    $buyIds = array_values(array_filter(array_map('intval', explode(',', (string)($promo['analysis_product_ids'] ?? '')))));
                    $secondIds = array_values(array_filter(array_map('intval', explode(',', (string)($promo['second_product_ids'] ?? '')))));
                    $buyQty = max(1, (int)($promo['analysis_buy_quantity'] ?? $promo['buy_quantity'] ?? 1));
                    $secondQty = max(1, (int)($promo['second_buy_quantity'] ?? 1));
                    $eligibleCount = static function (array $ids) use ($promotionLines): int {
                        $count = 0;
                        foreach ($promotionLines as $line) if (in_array((int)$line['product_id'], $ids, true)) $count += (int)$line['quantity'];
                        return $count;
                    };
                    $groups = $buyIds ? intdiv($eligibleCount($buyIds), $buyQty) : 0;
                    if ($promo['promotion_type'] === 'combo' && $secondIds) $groups = min($groups, intdiv($eligibleCount($secondIds), $secondQty));
                    $appendQualifiedItems = static function (array $ids, int $needed) use ($promotionLines, &$promotionItems): void {
                        foreach ($promotionLines as $line) {
                            if ($needed < 1) break;
                            if (!in_array((int)$line['product_id'], $ids, true)) continue;
                            $qty = min($needed, (int)$line['quantity']);
                            $productName = (string)$line['product_name'];
                            $lineModifiers = !empty($line['modifiers_json']) ? json_decode((string)$line['modifiers_json'], true) : [];
                            $modifierNames = [];
                            foreach (is_array($lineModifiers) ? $lineModifiers : [] as $modifier) {
                                if (!empty($modifier['name'])) $modifierNames[] = (string)$modifier['name'];
                            }
                            if ($modifierNames) $productName .= ' (' . implode(', ', $modifierNames) . ')';
                            $promotionItems[] = [
                                'item_id' => (int)$line['item_id'],
                                'product_id' => (int)$line['product_id'],
                                'product_name' => $productName,
                                'quantity' => $qty
                            ];
                            $needed -= $qty;
                        }
                    };
                    if ($groups > 0) {
                        $appendQualifiedItems($buyIds, $buyQty * $groups);
                        if ($promo['promotion_type'] === 'combo') $appendQualifiedItems($secondIds, $secondQty * $groups);
                    }
                }
                $offerTotal = 0.0;
                $offerAddons = [];
                foreach ($promotionItems as $promotionItemIndex => $promotionItem) {
                    foreach ($cartLines as $line) {
                        if ((int)$line['item_id'] !== (int)$promotionItem['item_id']) continue;
                        $lineQuantity = max(1, (int)$line['quantity']);
                        $unitAmount = max(0, (float)$line['subtotal'] - (float)($line['promotion_discount'] ?? 0)) / $lineQuantity;
                        $itemModifiers = is_array($line['modifiers'] ?? null) ? $line['modifiers'] : [];
                        $addonPerUnit = array_sum(array_map(static function ($modifier) {
                            return max(0, (float)($modifier['price'] ?? 0));
                        }, $itemModifiers));
                        $itemAddonTotal = $addonPerUnit * (int)$promotionItem['quantity'];
                        $promotionItems[$promotionItemIndex]['addon_total'] = $itemAddonTotal;
                        $offerTotal += max(0, $unitAmount - $addonPerUnit) * (int)$promotionItem['quantity'];
                        foreach ($itemModifiers as $modifier) {
                            $modifierName = (string)($modifier['name'] ?? 'Add-on');
                            $addonLabel = (string)$line['product_name'] . ': ' . $modifierName;
                            $addonKey = (int)$promotionItem['item_id'] . ':' . $modifierName;
                            if (!isset($offerAddons[$addonKey])) {
                                $offerAddons[$addonKey] = [
                                    'product_name' => $addonLabel,
                                    'quantity' => 0,
                                    'amount' => 0.0
                                ];
                            }
                            $modifierQuantity = (int)$promotionItem['quantity'];
                            $modifierAmount = max(0, (float)($modifier['price'] ?? 0)) * $modifierQuantity;
                            $offerAddons[$addonKey]['quantity'] += $modifierQuantity;
                            $offerAddons[$addonKey]['amount'] += $modifierAmount;
                        }
                        break;
                    }
                }
                $offerAddons = array_values($offerAddons ?? []);
                $offerAddonTotal = array_sum(array_column($offerAddons, 'amount'));
                if ($promo['promotion_type'] === 'combo' && !empty($groups)) {
                    $offerTotal = max(0, (float)$promo['discount_value']) * (int)$groups;
                }
                $freeItems = [];
                foreach ($promoFreeQuantities as $itemId => $qty) {
                    foreach ($cartLines as $line) {
                        if ((int)$line['item_id'] !== (int)$itemId) continue;
                        $freeItems[] = [
                            'item_id' => (int)$line['item_id'],
                            'product_id' => (int)$line['product_id'],
                            'product_name' => (string)$line['product_name'],
                            'quantity' => (int)$qty
                        ];
                        break;
                    }
                }
                $freeItems = aggregatePromotionFreeItems($freeItems);
                $appliedPromotions[] = [
                    'id'       => $pid,
                    'name'     => (string)$promo['name'],
                    'type'     => $promo['promotion_type'],
                    'set_count' => isset($groups) && in_array($promo['promotion_type'], ['bogo', 'buy_x_get_y', 'combo'], true) ? (int)$groups : 1,
                    'discount' => $promoDiscountAmount,
                    'offer_total' => $offerTotal,
                    'offer_addon_total' => $offerAddonTotal,
                    'offer_addons' => $offerAddons,
                    'items' => $promotionItems,
                    'free_items' => $freeItems
                ];
                $totalPromotionDiscountAmount += $promoDiscountAmount;
                if ($appliedPromotionId === null) $appliedPromotionId = $pid;
            }
        }
    } else {
        // No promotion – handle plain order discount
        $orderDiscount = $discountType === 'percentage' ? ($orderDiscountBase * max(0, $discountVal)) / 100 : max(0, $discountVal);
        $orderDiscount = min($orderDiscountBase, $orderDiscount);
    }

    // Plain order discount (only when no promotions active)
    $orderDiscount = 0.0;
    if (empty($appliedPromotions)) {
        if ($discountVal > 0 || $orderDiscountBase > 0) {
            validateOrderDiscount(
                $discountType,
                $discountVal,
                $orderDiscountBase,
                $minimumEligibleLine > 0 ? $minimumEligibleLine : 0.01
            );
        }
        $orderDiscount = $discountType === 'percentage' ? ($orderDiscountBase * max(0, $discountVal)) / 100 : max(0, $discountVal);
        $orderDiscount = min($orderDiscountBase, $orderDiscount);
    }

    $discountAmt = $productDiscountAmount + $orderDiscount + $totalPromotionDiscountAmount;
    $subtotal = $grossSubtotal;
    $netSubtotal = max(0, $grossSubtotal - $productDiscountAmount - $orderDiscount - $totalPromotionDiscountAmount);
    if (empty($appliedPromotions) && $minimumEligibleLine > 0 && $netSubtotal + 0.009 < $minimumEligibleLine) {
        throw new InvalidArgumentException(
            'Discount is too high. The bill must remain at least ' . number_format($minimumEligibleLine, 2) . '.'
        );
    }

    // Build applied promotion IDs/names strings for storage
    $appliedPromoIds   = implode(',', array_column($appliedPromotions, 'id'));
    $appliedPromoNames = implode(' | ', array_column($appliedPromotions, 'name'));

    $taxRate = max(0, (float)(getSettings('tax_rate') ?? 0));
    $serviceChargeRate = max(0, (float)(getSettings('service_charge') ?? 0));
    $taxAmount = $netSubtotal * $taxRate / 100;
    $serviceCharge = $netSubtotal * $serviceChargeRate / 100;
    $grandTotal = $netSubtotal + $taxAmount + $serviceCharge;
    $changeAmount = max(0, $paidAmount - $grandTotal);

    $db->query(
        "UPDATE orders SET subtotal = :subtotal, discount_amount = :discount_amount,
            promotion_id = :promotion_id,
            promotion_ids = :promotion_ids,
            promotion_names = :promotion_names,
            promotion_breakdown = :promotion_breakdown,
            promotion_discount = :promotion_discount,
            normal_discount = :normal_discount,
            discount_percent = :discount_percent,
            tax_amount = :tax_amount, service_charge = :service_charge,
            grand_total = :grand_total, change_amount = :change_amount
         WHERE id = :order_id",
        [
            ':subtotal'          => $subtotal,
            ':discount_amount'   => $discountAmt,
            ':promotion_id'      => $appliedPromotionId,
            ':promotion_ids'     => $appliedPromoIds ?: null,
            ':promotion_names'   => $appliedPromoNames ?: null,
            ':promotion_breakdown' => $appliedPromotions ? json_encode($appliedPromotions) : null,
            ':promotion_discount'=> $productDiscountAmount + $totalPromotionDiscountAmount,
            ':normal_discount'   => $orderDiscount,
            ':discount_percent'  => $discountType === 'percentage' ? max(0, $discountVal) : 0,
            ':tax_amount'        => $taxAmount,
            ':service_charge'    => $serviceCharge,
            ':grand_total'       => $grandTotal,
            ':change_amount'     => $changeAmount,
            ':order_id'          => $orderId
        ]
    );

    foreach ($itemDiscounts as $itemDiscount) {
        $normalLineDiscount = $eligibleSubtotal > 0 && $itemDiscount['promotion'] == 0
            ? ($orderDiscount * $itemDiscount['subtotal']) / $eligibleSubtotal
            : 0;
        $db->query(
            "UPDATE order_items SET promotion_discount = :promotion_discount, normal_discount = :normal_discount, promotion_free_quantity = :promotion_free_quantity WHERE id = :id",
            [
                ':promotion_discount' => $itemDiscount['promotion'],
                ':normal_discount' => $normalLineDiscount,
                ':promotion_free_quantity' => $allFreeQuantities[$itemDiscount['id']] ?? 0,
                ':id' => $itemDiscount['id']
            ]
        );
    }

    $db->commit();

    jsonResponse([
        'success' => true,
        'message' => 'Order sent to the kitchen. Payment is due when the customer is ready.',
        'order' => [
            'id'             => $orderId,
            'invoice_no'     => $invoiceNo,
            'grand_total'    => $grandTotal,
            'payment_status' => 'unpaid',
            'order_status'   => $orderStatus,
            'created_at'     => date('Y-m-d H:i:s')
        ]
    ]);

} catch (Exception $e) {
    if (isset($db)) $db->rollBack();
    jsonResponse(['success' => false, 'message' => 'Checkout error: ' . $e->getMessage()], 500);
}
