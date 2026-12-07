<?php
/**
 * The Hide Out Cafe - Thermal Receipt Template (80mm / 58mm POS Slip)
 */
if (!isset($settings)) {
    $settings = getSettings();
}
$currency = $settings['currency_symbol'] ?? 'Rs.';
$discountAmount = max(0, (float)($order['discount_amount'] ?? $billPresentation['normal_discount']));
$formatReceiptAmount = static function ($amount): string {
    return rtrim(rtrim(number_format((float)$amount, 2, '.', ''), '0'), '.');
};
$promotionFreeItems = aggregatePromotionFreeItems(array_values(array_filter($order['items'], static function ($item) {
    return (int)($item['promotion_free_quantity'] ?? 0) > 0;
})));
$getPromotionItemAddonTotal = static function (array $promotionItem) use ($order): float {
    if ((float)($promotionItem['addon_total'] ?? 0) > 0) return (float)$promotionItem['addon_total'];
    foreach ($order['items'] as $orderItem) {
        if ((int)($orderItem['id'] ?? 0) !== (int)($promotionItem['item_id'] ?? 0)) continue;
        $modifiers = !empty($orderItem['modifiers_json']) ? json_decode((string)$orderItem['modifiers_json'], true) : [];
        $perItem = array_sum(array_map(static function ($modifier) {
            return max(0, (float)($modifier['price'] ?? 0));
        }, is_array($modifiers) ? $modifiers : []));
        return $perItem * max(0, (int)($promotionItem['quantity'] ?? 0));
    }
    return 0.0;
};

// Build per-promotion breakdown for receipt
$receiptPromotions = [];
if (!empty($order['promotion_breakdown'])) {
    $savedBreakdown = json_decode((string)$order['promotion_breakdown'], true);
    if (is_array($savedBreakdown)) {
        foreach ($savedBreakdown as $savedPromotion) {
            $receiptPromotions[] = [
                'name' => (string)($savedPromotion['name'] ?? 'Promotion'),
                'type' => (string)($savedPromotion['type'] ?? ''),
                'set_count' => max(1, (int)($savedPromotion['set_count'] ?? 1)),
                'discount' => max(0, (float)($savedPromotion['discount'] ?? 0)),
                'offer_total' => max(0, (float)($savedPromotion['offer_total'] ?? 0)),
                'offer_addons' => is_array($savedPromotion['offer_addons'] ?? null) ? $savedPromotion['offer_addons'] : [],
                'items' => is_array($savedPromotion['items'] ?? null) ? $savedPromotion['items'] : [],
                'free_items' => is_array($savedPromotion['free_items'] ?? null)
                    ? $savedPromotion['free_items']
                    : []
            ];
        }
    }
}
if (empty($receiptPromotions) && !empty($order['promotion_names'])) {
    $promoNames = explode(' | ', (string)$order['promotion_names']);
    $promoIds   = !empty($order['promotion_ids']) ? explode(',', (string)$order['promotion_ids']) : [];
    // If multiple promotions recorded, show each; otherwise show combined
    $totalPromoDiscount = max(0, (float)($order['promotion_discount'] ?? 0));
    if (count($promoNames) > 1) {
        // We'll show total promotion discount split equally (names are shown separately)
        $perPromo = $totalPromoDiscount / count($promoNames);
        foreach ($promoNames as $pName) {
            $receiptPromotions[] = ['name' => trim($pName), 'type' => '', 'discount' => $perPromo, 'free_items' => []];
        }
    } else {
        $receiptPromotions[] = ['name' => trim($promoNames[0]), 'type' => '', 'discount' => $totalPromoDiscount, 'free_items' => []];
    }
    // Attach free items to first promotion that has them
    if (!empty($promotionFreeItems) && !empty($receiptPromotions)) {
        $receiptPromotions[0]['free_items'] = $promotionFreeItems;
    }
} elseif (empty($receiptPromotions) && !empty($order['promotion_id'])) {
    // Legacy single promotion
    $totalPromoDiscount = max(0, (float)($order['promotion_discount'] ?? 0));
    if ($totalPromoDiscount > 0) {
        $promoName = $billPresentation['promotion_name'] ?? 'Promotion';
        $receiptPromotions[] = ['name' => $promoName, 'discount' => $totalPromoDiscount, 'free_items' => $promotionFreeItems];
    }
}
if (!empty($promotionFreeItems) && !empty($receiptPromotions)
    && empty(array_filter($receiptPromotions, static function ($promotion) {
        return !empty($promotion['free_items']);
    }))) {
    $freePromotionIndex = 0;
    foreach ($receiptPromotions as $index => $receiptPromotion) {
        if (in_array($receiptPromotion['type'] ?? '', ['bogo', 'buy_x_get_y'], true)) {
            $freePromotionIndex = $index;
            break;
        }
    }
    $receiptPromotions[$freePromotionIndex]['free_items'] = $promotionFreeItems;
}
$promotionPaidQuantities = [];
foreach ($receiptPromotions as $receiptPromotion) {
    foreach (($receiptPromotion['items'] ?? []) as $promotionItem) {
        $itemId = (int)($promotionItem['item_id'] ?? 0);
        if ($itemId > 0) {
            $promotionPaidQuantities[$itemId] = ($promotionPaidQuantities[$itemId] ?? 0) + max(0, (int)($promotionItem['quantity'] ?? 0));
        }
    }
}
?>
<div class="receipt-container" id="thermal-receipt-area">
    <!-- Header / Brand -->
    <div class="receipt-header pb-1">
        <div class="receipt-brand"><?= e($settings['cafe_name'] ?? 'THE HIDE OUT CAFE') ?></div>
        <div class="receipt-contact">
            <?= e($settings['cafe_address'] ?? '') ?>
            <?php if (!empty($settings['cafe_address']) && !empty($settings['cafe_phone'])): ?> · <?php endif; ?><br>
            <?php if (!empty($settings['cafe_phone'])): ?>Tel: <?= e($settings['cafe_phone']) ?><?php endif; ?>
        </div>
    </div>

    <div class="receipt-divider"></div>

    <!-- Invoice Meta -->
    <div class="receipt-meta space-y-0.5">
        <div class="receipt-meta-row">
            <span class="receipt-meta-label">Invoice:</span>
            <span class="receipt-meta-value"><?= e($order['invoice_no']) ?></span>
        </div>
        <div class="receipt-meta-row">
            <span class="receipt-meta-label">Cashier:</span>
            <span class="receipt-meta-value"><?= e($order['cashier_name'] ?? 'Staff') ?></span>
        </div>
        <div class="receipt-meta-inline">
            <span class="font-normal"><?= date('d-M-Y H:i', strtotime($order['created_at'])) ?></span>
            <span class="uppercase font-normal"><?= e(str_replace('_', ' ', $order['order_type'])) ?></span>
            <?php if (!empty($order['table_name'])): ?>
                <span class="font-normal"><?= e($order['table_name']) ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="receipt-divider"></div>

    <!-- Items Table -->
    <table class="w-full text-sm text-left my-1">
        <thead>
            <tr class="border-b border-stone-800 pb-1">
                <th class="py-0.5 font-normal">DESCRIPTION</th>
                <th class="py-0.5 text-center font-normal">QTY</th>
                <th class="py-0.5 text-right font-normal">TOTAL</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($billPresentation['combo']): ?>
            <tr>
                <td class="py-1 align-top">
                    <div class="leading-tight"><?= e($billPresentation['combo']['name']) ?></div>
                    <div class="text-[11px] text-stone-600">
                        <?php foreach ($billPresentation['combo']['contents'] as $name => $quantity): ?>
                            <div><?= e($name) ?> × <?= (int)$quantity ?></div>
                        <?php endforeach; ?>
                    </div>
                </td>
                <td class="py-1 text-center align-top"><?= (int)$billPresentation['combo']['quantity'] ?></td>
                <td class="py-1 text-right align-top"><?= number_format((float)$billPresentation['combo']['total'], 2) ?></td>
            </tr>
            <?php endif; ?>
            <?php foreach ($billPresentation['items'] as $presentationItem): ?>
            <?php
            $item = $presentationItem['item'];
            $mods = !empty($item['modifiers_json']) ? json_decode($item['modifiers_json'], true) : [];
            $priceBreakdown = !empty($item['variant_name'])
                ? e($item['variant_name']) . ' · ' . $formatReceiptAmount($item['unit_price'])
                : $formatReceiptAmount($item['unit_price']);
            foreach (is_array($mods) ? $mods : [] as $modifier) {
                $priceBreakdown .= ' + ' . e($modifier['name']) . ' ' . $formatReceiptAmount($modifier['price']);
            }
            $paidQuantity = (int)$presentationItem['quantity'];
            $paidSubtotal = (float)$presentationItem['subtotal'];
            $offerQuantity = min($paidQuantity, (int)($promotionPaidQuantities[(int)$item['id']] ?? 0));
            $paidQuantity = max(0, $paidQuantity - $offerQuantity);
            $paidSubtotal = (int)$presentationItem['quantity'] > 0
                ? $paidSubtotal * $paidQuantity / (int)$presentationItem['quantity']
                : 0;
            ?>
            <?php if ($paidQuantity > 0): ?>
            <tr>
                <td class="py-1 align-top">
                    <div class="leading-tight"><?= e($item['product_name']) ?></div>
                    <?php if (!empty($item['variant_name']) || !empty($mods)): ?>
                        <div class="text-[11px] text-stone-600"><?= $priceBreakdown ?></div>
                    <?php endif; ?>
                </td>
                <td class="py-1 text-center align-top"><?= $paidQuantity ?></td>
                <td class="py-1 text-right align-top"><?= number_format($paidSubtotal, 2) ?></td>
            </tr>
            <?php endif; ?>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php if (!empty($receiptPromotions)): ?>
    <!-- Promotions Section — each promotion listed separately -->
    <div class="border-t border-dashed border-stone-500 pt-1 pb-1 text-xs">
        <div class="grid grid-cols-[1fr_2.5em_5em] gap-1 font-bold uppercase tracking-wide">
            <!-- <span>Promotion</span><span class="text-center">QTY</span><span class="text-right">Amount</span> -->
        </div>
        <?php foreach ($receiptPromotions as $rp): ?>
        <div class="mt-1">
            <div class="grid grid-cols-[1fr_2.5em_5em] gap-1 font-semibold">
                <span><?= e($rp['name']) ?></span>
                <span class="text-center"><?= (int)($rp['set_count'] ?? 1) ?></span>
                <span class="text-right"><?= number_format((float)($rp['offer_total'] ?? 0), 2) ?></span>
            </div>
            <?php foreach (($rp['items'] ?? []) as $promotionItem): ?>
            <div class="flex justify-between pl-2 text-stone-600">
                <span><?= e($promotionItem['product_name'] ?? 'Item') ?> × <?= (int)($promotionItem['quantity'] ?? 0) ?></span>
                <?php $promotionItemAddonTotal = $getPromotionItemAddonTotal($promotionItem); ?>
                <span><?= $promotionItemAddonTotal > 0 ? number_format($promotionItemAddonTotal, 2) : '' ?></span>
            </div>
            <?php endforeach; ?>
            <?php foreach (aggregatePromotionFreeItems($rp['free_items']) as $freeItem): ?>
            <div class="flex justify-between gap-2 pl-2 text-stone-600">
                <span><?= e($freeItem['product_name']) ?> × <?= (int)($freeItem['quantity'] ?? $freeItem['promotion_free_quantity'] ?? 0) ?></span>
                <span>0.00</span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="receipt-divider-double"></div>

    <!-- Totals Summary -->
    <div class="text-sm space-y-1">
        <div class="flex justify-between font-normal">
            <span>Subtotal:</span>
            <span> <?= number_format((float)($order['subtotal'] ?? 0), 2) ?></span>
        </div>
        <?php if ($discountAmount > 0): ?>
        <div class="flex justify-between font-normal">
            <span>Discount:</span>
            <span>-<?= number_format($discountAmount, 2) ?></span>
        </div>
        <?php endif; ?>
        <div class="flex justify-between text-sm font-black pt-0.5">
            <span>Total:</span>
            <span><?= number_format($order['grand_total'], 2) ?></span>
        </div>
        <div class="receipt-divider"></div>
        <?php if ($order['paid_amount'] > 0): ?>
        <div class="flex justify-between font-normal">
            <span><?= e(getPaymentMethodLabel($order['payment_method'])) ?></span>
            <span><?= number_format($order['paid_amount'], 2) ?></span>
        </div>
        <?php endif; ?>
        <div class="flex justify-between text-sm font-normal pt-0.5">
            <span>Balance:</span>
            <span><?= number_format($order['change_amount'], 2) ?></span>
        </div>
        <?php if ((float)($order['refund_amount'] ?? 0) > 0): ?>
        <div class="flex justify-between text-xs font-bold text-rose-700 pt-0.5">
            <span><?= e($order['payment_status'] === 'refunded' ? 'Refunded:' : 'Partially Refunded:') ?></span>
            <span>-<?= number_format($order['refund_amount'], 2) ?></span>
        </div>
        <?php endif; ?>

        <div class="receipt-divider"></div>
    </div>

    <!-- Footer Note -->
    <div class="text-center pt-2 space-y-2">
        <div class="text-xs text-stone-700 font-medium leading-tight">
            <?= nl2br(e($settings['receipt_footer'] ?? 'Thank you for your visit!')) ?>
        </div>
        <?php if (!empty($order['is_customer_birthday'])): ?>
        <div class="text-xs text-amber-700 font-bold leading-tight">
            🎭The Professor says: <?= e($order['customer_name'] ?? ''); ?>, have an unforgettable Happy Birthday!🎂
        </div>
        <?php endif; ?>
    </div>
</div>
