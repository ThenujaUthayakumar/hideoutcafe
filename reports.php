<?php
/**
 * Aura Cafe POS - Reports & Financial Analytics (with CSV Export)
 */
require_once __DIR__ . '/config/functions.php';
requireRole([ROLE_ADMIN, ROLE_MANAGER]);

$title = 'Reports & Analytics';
$settings = getSettings();
$currency = $settings['currency_symbol'] ?? '$';
ensureOrderRefundSchema();
ensureOrderPaymentAllocationSchema();

$defaultStartDateTime = date('Y-m-d\T00:00');
$defaultEndDateTime = date('Y-m-d\TH:i');
$startDateTimeInput = $_GET['start_datetime'] ?? $defaultStartDateTime;
$endDateTimeInput = $_GET['end_datetime'] ?? $defaultEndDateTime;
$parseDateTimeInput = static function ($value) {
    if (!is_string($value)) {
        return null;
    }

    $dateTime = DateTime::createFromFormat('Y-m-d\TH:i', $value);
    $errors = DateTime::getLastErrors();
    if (
        $dateTime === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $dateTime->format('Y-m-d\TH:i') !== $value
    ) {
        return null;
    }

    return $dateTime;
};
$startDateTime = $parseDateTimeInput($startDateTimeInput);
$endDateTime = $parseDateTimeInput($endDateTimeInput);
$dateFilterError = null;
if (!$startDateTime || !$endDateTime || $startDateTime > $endDateTime) {
    $dateFilterError = 'Choose a valid start and end date/time, with the start no later than the end.';
    $startDateTime = $parseDateTimeInput($defaultStartDateTime);
    $endDateTime = $parseDateTimeInput($defaultEndDateTime);
    $startDateTimeInput = $defaultStartDateTime;
    $endDateTimeInput = $defaultEndDateTime;
}
$endDateTimeExclusive = clone $endDateTime;
$endDateTimeExclusive->modify('+1 minute');
$startDate = $startDateTime->format('Y-m-d');
$endDate = $endDateTime->format('Y-m-d');
$startDateTimeSql = $startDateTime->format('Y-m-d H:i:s');
$endDateTimeSql = $endDateTimeExclusive->format('Y-m-d H:i:s');
$showAllProducts = ($_GET['show_all_products'] ?? '') === '1';
$hasReportFilters = $startDateTimeInput !== $defaultStartDateTime
    || $endDateTimeInput !== $defaultEndDateTime
    || $showAllProducts;
$export = $_GET['export'] ?? '';

// CSV Export Handler
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=cafe_sales_report_' . $startDate . '_to_' . $endDate . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Invoice No', 'Date & Time', 'Order Type', 'Table', 'Cashier', 'Customer', 'Invoice Payment Method', 'Cash Allocation', 'Card Allocation', 'Bank Transfer Allocation', 'QR Payment Allocation', 'Subtotal', 'Discount', 'Refund Amount', 'Net Amount', 'Service Charge', 'Grand Total', 'Status', 'Refund Remark']);

    $exportOrders = db()->fetchAll(
        "SELECT o.*, t.name as table_name, u.name as cashier_name, c.name as customer_name 
         FROM orders o 
         LEFT JOIN tables t ON o.table_id = t.id 
         LEFT JOIN users u ON o.user_id = u.id 
         LEFT JOIN customers c ON o.customer_id = c.id 
         WHERE o.created_at >= :s AND o.created_at < :e
         ORDER BY o.id ASC",
        [':s' => $startDateTimeSql, ':e' => $endDateTimeSql]
    );

    foreach ($exportOrders as $row) {
        $hasPaymentAllocation = $row['cash_payment_amount'] !== null
            || $row['card_payment_amount'] !== null
            || $row['bank_transfer_payment_amount'] !== null
            || $row['qr_payment_amount'] !== null;
        $isPaidOrder = in_array($row['payment_status'], ['paid', 'partially_refunded', 'refunded'], true);
        $cashAllocation = $hasPaymentAllocation
            ? (float)($row['cash_payment_amount'] ?? 0)
            : ($isPaidOrder && $row['payment_method'] === 'cash' ? (float)$row['grand_total'] : 0);
        $cardAllocation = $hasPaymentAllocation
            ? (float)($row['card_payment_amount'] ?? 0)
            : ($isPaidOrder && $row['payment_method'] === 'card' ? (float)$row['grand_total'] : 0);
        $bankTransferAllocation = $hasPaymentAllocation
            ? (float)($row['bank_transfer_payment_amount'] ?? 0)
            : ($isPaidOrder && $row['payment_method'] === 'upi' ? (float)$row['grand_total'] : 0);
        $qrAllocation = $hasPaymentAllocation
            ? (float)($row['qr_payment_amount'] ?? 0)
            : ($isPaidOrder && $row['payment_method'] === 'qr' ? (float)$row['grand_total'] : 0);
        fputcsv($output, [
            $row['invoice_no'],
            $row['created_at'],
            $row['order_type'],
            $row['table_name'] ?? 'N/A',
            $row['cashier_name'],
            $row['customer_name'] ?? 'Walk-in',
            strtoupper(getPaymentMethodLabel($row['payment_method'])),
            number_format($cashAllocation, 2, '.', ''),
            number_format($cardAllocation, 2, '.', ''),
            number_format($bankTransferAllocation, 2, '.', ''),
            number_format($qrAllocation, 2, '.', ''),
            $row['subtotal'],
            $row['discount_amount'],
            $row['refund_amount'],
            max(0, (float)$row['grand_total'] - (float)$row['refund_amount']),
            $row['service_charge'],
            $row['grand_total'],
            strtoupper($row['order_status']),
            $row['refund_reason'] ?? ''
        ]);
    }
    fclose($output);
    exit;
}

// Financial KPI Summary for selected range
$kpi = db()->fetchOne(
    "SELECT 
        COUNT(id) as total_orders,
        COALESCE(SUM(subtotal), 0) as total_subtotal,
        COALESCE(SUM(discount_amount), 0) as total_discount,
        COALESCE(SUM(refund_amount), 0) as total_refund,
        COALESCE(SUM(service_charge), 0) as total_service,
        COALESCE(SUM(grand_total - refund_amount), 0) as net_amount
     FROM orders 
     WHERE created_at >= :s AND created_at < :e AND payment_status IN ('paid','partially_refunded') AND order_status != 'cancelled'",
    [':s' => $startDateTimeSql, ':e' => $endDateTimeSql]
);

// Total Expenses in date range
$expenseSummary = db()->fetchOne(
    "SELECT COALESCE(SUM(amount), 0) as total FROM expenses WHERE expense_date BETWEEN :expense_start AND :expense_end",
    [':expense_start' => $startDate, ':expense_end' => $endDate]
);
$openingFloatSummary = db()->fetchOne(
    "SELECT COALESCE(SUM(opening_cash), 0) as total
     FROM cash_registers
     WHERE opening_time >= :s
       AND opening_time < :e",
    [':s' => $startDateTimeSql, ':e' => $endDateTimeSql]
);
$netProfit = ($kpi['net_amount'] ?? 0) - ($expenseSummary['total'] ?? 0);

// Payment breakdown follows accounting allocations without changing the invoice payment method.
$allocationRows = [];
$allocationParams = [];
$paymentMethods = [
    'cash' => ['cash_payment_amount', 'cash'],
    'card' => ['card_payment_amount', 'card'],
    'upi' => ['bank_transfer_payment_amount', 'upi'],
    'qr' => ['qr_payment_amount', 'qr']
];
foreach ($paymentMethods as $method => [$amountColumn, $legacyMethod]) {
    $startParam = ':' . $method . '_start';
    $endParam = ':' . $method . '_end';
    $allocationRows[] = "
        SELECT '$method' AS payment_method,
               CASE
                   WHEN cash_payment_amount IS NOT NULL OR card_payment_amount IS NOT NULL OR bank_transfer_payment_amount IS NOT NULL OR qr_payment_amount IS NOT NULL
                       THEN COALESCE($amountColumn, 0) * GREATEST(grand_total - COALESCE(refund_amount, 0), 0) / NULLIF(grand_total, 0)
                   WHEN payment_method = '$legacyMethod' THEN GREATEST(grand_total - COALESCE(refund_amount, 0), 0)
                   ELSE 0
               END AS amount
        FROM orders
        WHERE created_at >= $startParam AND created_at < $endParam
          AND payment_status IN ('paid', 'partially_refunded')
          AND order_status != 'cancelled'";
    $allocationParams[$startParam] = $startDateTimeSql;
    $allocationParams[$endParam] = $endDateTimeSql;
}
$allocationRows[] = "
    SELECT 'split' AS payment_method,
           GREATEST(grand_total - COALESCE(refund_amount, 0), 0) AS amount
    FROM orders
    WHERE created_at >= :split_start AND created_at < :split_end
      AND payment_status IN ('paid', 'partially_refunded')
      AND order_status != 'cancelled'
      AND payment_method = 'split'
      AND cash_payment_amount IS NULL
      AND card_payment_amount IS NULL
      AND bank_transfer_payment_amount IS NULL
      AND qr_payment_amount IS NULL";
$allocationParams[':split_start'] = $startDateTimeSql;
$allocationParams[':split_end'] = $endDateTimeSql;
$paymentBreakdown = db()->fetchAll(
    "SELECT payment_method, COUNT(*) AS count, SUM(amount) AS total
     FROM (" . implode(' UNION ALL ', $allocationRows) . ") payment_allocations
     WHERE amount > 0
     GROUP BY payment_method",
    $allocationParams
);

// Top Selling Items in Range
$productSales = db()->fetchAll(
    "SELECT oi.product_name, SUM(oi.quantity) as total_qty, SUM(oi.subtotal) as total_sales 
     FROM order_items oi 
     JOIN orders o ON oi.order_id = o.id 
     WHERE o.created_at >= :s AND o.created_at < :e AND o.payment_status IN ('paid','partially_refunded') AND o.order_status != 'cancelled'
     GROUP BY oi.product_name 
     ORDER BY total_sales DESC",
    [':s' => $startDateTimeSql, ':e' => $endDateTimeSql]
);

// Cashier Performance in Range
$cashierSales = db()->fetchAll(
    "SELECT 
        u.id,
        u.name AS cashier_name,
        COUNT(o.id) AS order_count,
        SUM(o.grand_total - o.refund_amount) AS total_collected
     FROM orders o
     JOIN users u ON o.user_id = u.id
     WHERE o.created_at >= :s AND o.created_at < :e
       AND o.payment_status IN ('paid','partially_refunded')
       AND o.order_status != 'cancelled'
     GROUP BY u.id, u.name
     ORDER BY total_collected DESC",
    [':s' => $startDateTimeSql, ':e' => $endDateTimeSql]
);
$productRowsToShow = $showAllProducts ? $productSales : array_slice($productSales, 0, 10);
$productToggleUrl = 'reports.php?' . http_build_query([
    'start_datetime' => $startDateTimeInput,
    'end_datetime' => $endDateTimeInput,
    'show_all_products' => $showAllProducts ? '0' : '1',
]);
$exportUrl = 'reports.php?' . http_build_query([
    'start_datetime' => $startDateTimeInput,
    'end_datetime' => $endDateTimeInput,
    'export' => 'csv',
]);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8 bg-[#fbf9f6]">
    <div class="max-w-7xl mx-auto space-y-6">

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-black tracking-tight text-stone-900">Financial Reports & Analytics</h2>
                <p class="text-xs text-stone-500">Analyze sales volume, cashier performance, and net margins</p>
            </div>
            <a href="<?= e($exportUrl) ?>" class="inline-flex items-center gap-2 px-4 py-2.5 bg-emerald-700 hover:bg-emerald-600 text-white font-bold rounded-2xl text-xs shadow-md transition">
                <i class="fa-solid fa-file-csv text-base"></i> Export to CSV / Excel
            </a>
        </div>

        <!-- Date Range Filter -->
        <div class="card-cafe p-4">
            <form method="GET" action="reports.php" class="flex flex-col sm:flex-row items-center gap-3 text-xs">
                <div class="flex items-center gap-2">
                    <label for="report-start-datetime" class="font-bold text-stone-700">From:</label>
                    <input id="report-start-datetime" type="datetime-local" name="start_datetime" value="<?= e($startDateTimeInput) ?>" required class="px-3 py-2 bg-stone-50 border border-stone-200 rounded-xl font-semibold">
                </div>
                <div class="flex items-center gap-2">
                    <label for="report-end-datetime" class="font-bold text-stone-700">To:</label>
                    <input id="report-end-datetime" type="datetime-local" name="end_datetime" value="<?= e($endDateTimeInput) ?>" required class="px-3 py-2 bg-stone-50 border border-stone-200 rounded-xl font-semibold">
                </div>
                <button type="submit" class="px-5 py-2 bg-stone-800 text-white font-bold rounded-xl shadow-xs">Generate Report</button>
                <?php if ($hasReportFilters): ?>
                    <a href="reports.php" class="px-5 py-2 bg-stone-200 text-stone-700 font-bold rounded-xl transition hover:bg-stone-300">Clear</a>
                <?php endif; ?>
            </form>
            <p class="mt-2 text-[11px] text-stone-500">Sales, payments, shifts, and products use the selected times. Expenses are stored by date, so the full selected calendar dates are included.</p>
            <?php if ($dateFilterError): ?>
                <p class="mt-3 text-xs font-semibold text-rose-700"><?= e($dateFilterError) ?></p>
            <?php endif; ?>
        </div>

        <!-- KPI Cards -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
            <div class="card-cafe p-5">
                <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Opening Float</span>
                <h3 class="text-2xl font-black text-sky-800 mt-1"><?= $currency ?><?= number_format($openingFloatSummary['total'] ?? 0, 2) ?></h3>
                <span class="text-xs text-stone-500 mt-2 block">Shifts opened in selected range</span>
            </div>

            <div class="card-cafe p-5">
                <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Net Amount</span>
                <h3 class="text-2xl font-black text-amber-900 mt-1"><?= $currency ?><?= number_format($kpi['net_amount'], 2) ?></h3>
                <span class="text-xs text-stone-500 mt-2 block">After discounts and refunds</span>
            </div>

            <div class="card-cafe p-5">
                <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Total Orders</span>
                <h3 class="text-2xl font-black text-stone-900 mt-1"><?= (int)$kpi['total_orders'] ?></h3>
                <span class="text-xs text-stone-500 mt-2 block">Paid orders in selected range</span>
            </div>

            <div class="card-cafe p-5">
                <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Discounts Given</span>
                <h3 class="text-2xl font-black text-rose-600 mt-1">-<?= $currency ?><?= number_format($kpi['total_discount'], 2) ?></h3>
                <span class="text-xs text-stone-500 mt-2 block">Subtotal: <?= $currency ?><?= number_format($kpi['total_subtotal'], 2) ?></span>
            </div>

            <div class="card-cafe p-5">
                <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Refund Amount</span>
                <h3 class="text-2xl font-black text-orange-600 mt-1">-<?= $currency ?><?= number_format($kpi['total_refund'], 2) ?></h3>
                <span class="text-xs text-stone-500 mt-2 block">Partial and full refunds</span>
            </div>

            <div class="card-cafe p-5">
                <span class="text-xs font-bold uppercase tracking-wider text-stone-400">Net Estimated Profit</span>
                <h3 class="text-2xl font-black <?= $netProfit >= 0 ? 'text-emerald-700' : 'text-rose-600' ?> mt-1"><?= $currency ?><?= number_format($netProfit, 2) ?></h3>
                <span class="text-xs text-stone-500 mt-2 block">After <?= $currency ?><?= number_format($expenseSummary['total'], 2) ?> Expenses</span>
            </div>
        </div>

        <!-- Breakdown Grid -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

            <!-- Top Products in Range -->
            <div class="card-cafe p-6">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-extrabold text-stone-900 text-base"><?= $showAllProducts ? 'All Products Sold' : 'Top 10 Selling Products' ?></h3>
                    <?php if (count($productSales) > 10): ?>
                        <a href="<?= e($productToggleUrl) ?>" class="rounded-lg border border-stone-300 px-3 py-1.5 text-xs font-bold text-stone-700 transition hover:bg-stone-100">
                            <?= $showAllProducts ? 'Show Top 10' : 'View All ' . count($productSales) . ' Products' ?>
                        </a>
                    <?php endif; ?>
                </div>
                <div class="max-h-96 overflow-auto">
                    <table class="w-full text-xs text-left">
                        <thead class="sticky top-0 z-10 bg-stone-100 text-stone-600 font-bold uppercase text-[10px]">
                            <tr>
                                <th class="p-2.5 rounded-l-lg">Product</th>
                                <th class="p-2.5 text-center">Qty Sold</th>
                                <th class="p-2.5 text-right rounded-r-lg">Total Sales</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            <?php foreach ($productRowsToShow as $ps): ?>
                            <tr>
                                <td class="p-2.5 font-bold text-stone-900"><?= e($ps['product_name']) ?></td>
                                <td class="p-2.5 text-center font-bold text-stone-700"><?= (int)$ps['total_qty'] ?></td>
                                <td class="p-2.5 text-right font-black text-amber-900"><?= $currency ?><?= number_format($ps['total_sales'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Payment Methods & Staff Summary -->
            <div class="space-y-6">
                <!-- Payment breakdown -->
                <div class="card-cafe p-6">
                    <h3 class="font-extrabold text-stone-900 text-base mb-4">Payment Allocation by Method</h3>
                    <div class="space-y-2.5">
                        <?php foreach ($paymentBreakdown as $pb): ?>
                        <div class="flex items-center justify-between p-3 bg-stone-50 rounded-xl">
                            <span class="font-bold text-xs uppercase text-stone-800"><?= e($pb['payment_method'] === 'split' ? 'Unallocated Split' : getPaymentMethodLabel($pb['payment_method'])) ?> (<?= (int)$pb['count'] ?> orders)</span>
                            <span class="font-black text-amber-900 text-sm"><?= $currency ?><?= number_format($pb['total'], 2) ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$paymentBreakdown): ?>
                        <p class="text-xs text-stone-500">No paid orders in this date range.</p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Cashier Performance -->
                <div class="card-cafe p-6">
                    <h3 class="font-extrabold text-stone-900 text-base mb-4">Cashier Performance</h3>
                    <div class="space-y-2">
                        <?php foreach ($cashierSales as $cs): ?>
                        <div class="flex items-center justify-between p-2.5 border-b border-stone-100 last:border-0">
                            <div>
                                <span class="font-bold text-xs text-stone-900"><?= e($cs['cashier_name']) ?></span>
                                <span class="block text-[10px] text-stone-400"><?= (int)$cs['order_count'] ?> sales completed</span>
                            </div>
                            <span class="font-black text-xs text-stone-900"><?= $currency ?><?= number_format($cs['total_collected'], 2) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

        </div>

    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
