<?php
/**
 * The Hide Out Cafe - Thermal Receipt Template (80mm / 58mm POS Slip)
 */
if (!isset($settings)) {
    $settings = getSettings();
}
$currency = $settings['currency_symbol'] ?? 'Rs.';
$discountAmount = (float)$billPresentation['normal_discount'];
$formatReceiptAmount = static function ($amount): string {
    return rtrim(rtrim(number_format((float)$amount, 2, '.', ''), '0'), '.');
};
$promotionFreeItems = array_values(array_filter($order['items'], static function ($item) {
    return (int)($item['promotion_free_quantity'] ?? 0) > 0;
}));

// Build per-promotion breakdown for receipt
$receiptPromotions = [];
if (!empty($order['promotion_names'])) {
    $promoNames = explode(' | ', (string)$order['promotion_names']);
    $promoIds   = !empty($order['promotion_ids']) ? explode(',', (string)$order['promotion_ids']) : [];
    // If multiple promotions recorded, show each; otherwise show combined
    $totalPromoDiscount = max(0, (float)($order['promotion_discount'] ?? 0));
    if (count($promoNames) > 1) {
        // We'll show total promotion discount split equally (names are shown separately)
        $perPromo = $totalPromoDiscount / count($promoNames);
        foreach ($promoNames as $pName) {
            $receiptPromotions[] = ['name' => trim($pName), 'discount' => $perPromo, 'free_items' => []];
        }
    } else {
        $receiptPromotions[] = ['name' => trim($promoNames[0]), 'discount' => $totalPromoDiscount, 'free_items' => []];
    }
    // Attach free items to first promotion that has them
    if (!empty($promotionFreeItems) && !empty($receiptPromotions)) {
        $receiptPromotions[0]['free_items'] = $promotionFreeItems;
    }
} elseif (!empty($order['promotion_id'])) {
    // Legacy single promotion
    $totalPromoDiscount = max(0, (float)($order['promotion_discount'] ?? 0));
    if ($totalPromoDiscount > 0) {
        $promoName = $billPresentation['promotion_name'] ?? 'Promotion';
        $receiptPromotions[] = ['name' => $promoName, 'discount' => $totalPromoDiscount, 'free_items' => $promotionFreeItems];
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
            <span class="font-normal"><?= date('d-M-y H:i', strtotime($order['created_at'])) ?></span>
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
            ?>
            <?php if ($paidQuantity > 0): ?>
            <tr>
                <td class="py-1 align-top">
                    <div class="leading-tight"><?= e($item['product_name']) ?></div>
                    <?php if (!empty($item['variant_name']) || !empty($mods)): ?>
                        <div class="text-[11px] text-stone-600"><?= $priceBreakdown ?></div>
                    <?php endif; ?>
                    <?php
                    if (!empty($item['notes'])) {
                        echo '<div class="text-[11px] italic text-stone-500">Note: ' . e($item['notes']) . '</div>';
                    }
                    ?>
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
        <div class="font-bold uppercase tracking-wide mb-1">— Promotions Applied —</div>
        <?php foreach ($receiptPromotions as $rp): ?>
        <div class="mt-1">
            <div class="flex justify-between gap-2 font-semibold">
                <span><?= e($rp['name']) ?></span>
                <span class="font-bold">-<?= number_format((float)$rp['discount'], 2) ?></span>
            </div>
            <?php foreach ($rp['free_items'] as $freeItem): ?>
            <div class="flex justify-between gap-2 pl-2 text-stone-600">
                <span>🎁 <?= e($freeItem['product_name']) ?> × <?= (int)$freeItem['promotion_free_quantity'] ?> <span class="font-bold">(FREE)</span></span>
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
            <span> <?= number_format((float)$billPresentation['subtotal'], 2) ?></span>
        </div>
        <?php if (!empty($receiptPromotions)): ?>
        <?php foreach ($receiptPromotions as $rp): ?>
        <div class="flex justify-between font-normal text-xs">
            <span><?= e($rp['name']) ?>:</span>
            <span>-<?= number_format((float)$rp['discount'], 2) ?></span>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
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
