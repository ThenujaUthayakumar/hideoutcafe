<?php
require_once __DIR__ . '/config/functions.php';
requireAuth();

if (!hasRole(ROLE_ADMIN)) {
    setFlash('error', 'Only Admin can edit accounting payment details.');
    header('Location: ' . BASE_URL . '/orders.php');
    exit;
}

ensureOrderPaymentAllocationSchema();
ensureOrderPaymentEditLogSchema();

$orderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$currentUser = currentUser();
$settings = getSettings();
$currency = $settings['currency_symbol'] ?? 'Rs.';
$returnFilters = [];
foreach (['start_date', 'end_date', 'q'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key])) {
        $returnFilters[$key] = $_GET[$key];
    }
}
$queryPage = $_GET['page'] ?? null;
if ((is_string($queryPage) || is_int($queryPage)) && ctype_digit((string)$queryPage) && (int)$queryPage > 1) {
    $returnFilters['page'] = (int)$queryPage;
}
foreach ([
    'type' => ['dine_in', 'takeaway', 'delivery'],
    'payment' => ['cash', 'card', 'upi', 'qr', 'split'],
    'status' => ['paid', 'unpaid', 'refunded', 'partially_refunded']
] as $key => $allowedValues) {
    $values = $_GET[$key] ?? [];
    if (!is_array($values)) {
        $values = $values === 'all' ? [] : [$values];
    }
    $values = array_values(array_unique(array_filter($values, static function ($value) use ($allowedValues) {
        return is_string($value) && in_array($value, $allowedValues, true);
    })));
    if ($values) {
        $returnFilters[$key] = $values;
    }
}
$userIds = [];
foreach ((array)($_GET['user_id'] ?? []) as $userId) {
    if ((is_string($userId) || is_int($userId)) && ctype_digit((string)$userId) && (int)$userId > 0) {
        $userIds[] = (int)$userId;
    }
}
if ($userIds) {
    $returnFilters['user_id'] = array_values(array_unique($userIds));
}
$returnQuery = http_build_query($returnFilters);
$ordersUrl = BASE_URL . '/orders.php' . ($returnQuery !== '' ? '?' . $returnQuery : '');
$invoiceUrl = BASE_URL . '/order_view.php?id=' . $orderId . ($returnQuery !== '' ? '&' . $returnQuery : '');
$order = db()->fetchOne(
    "SELECT o.*, u.name AS cashier_name
     FROM orders o
     LEFT JOIN users u ON o.user_id = u.id
     WHERE o.id = :id",
    [':id' => $orderId]
);
if (!$order) {
    http_response_code(404);
    exit('Order not found.');
}

$resolvePaymentAllocation = static function (array $paymentOrder): array {
    $hasSavedAllocation = $paymentOrder['cash_payment_amount'] !== null
        || $paymentOrder['card_payment_amount'] !== null
        || $paymentOrder['bank_transfer_payment_amount'] !== null
        || $paymentOrder['qr_payment_amount'] !== null;
    if ($hasSavedAllocation) {
        return [
            'cash' => (float)($paymentOrder['cash_payment_amount'] ?? 0),
            'card' => (float)($paymentOrder['card_payment_amount'] ?? 0),
            'bank_transfer' => (float)($paymentOrder['bank_transfer_payment_amount'] ?? 0),
            'qr' => (float)($paymentOrder['qr_payment_amount'] ?? 0)
        ];
    }

    $grandTotal = (float)$paymentOrder['grand_total'];
    return [
        'cash' => $paymentOrder['payment_method'] === 'cash' ? $grandTotal : 0,
        'card' => $paymentOrder['payment_method'] === 'card' ? $grandTotal : 0,
        'bank_transfer' => $paymentOrder['payment_method'] === 'upi' ? $grandTotal : 0,
        'qr' => $paymentOrder['payment_method'] === 'qr' ? $grandTotal : 0
    ];
};
$resolveAccountingPaymentType = static function (array $allocation): string {
    $usedMethods = array_keys(array_filter($allocation, static function ($amount) {
        return (float)$amount > 0;
    }));
    return count($usedMethods) === 1 ? $usedMethods[0] : (count($usedMethods) > 1 ? 'split' : 'unallocated');
};
$formatAccountingPaymentType = static function (string $method): string {
    if ($method === 'bank_transfer') return 'Bank Transfer';
    if ($method === 'qr') return 'QR Payment';
    if ($method === 'unallocated') return 'Unallocated';
    return ucfirst($method);
};
$formatPaymentAllocation = static function (array $allocation) use ($currency): string {
    return 'Cash ' . $currency . ' ' . number_format((float)$allocation['cash'], 2)
        . ' / Card ' . $currency . ' ' . number_format((float)$allocation['card'], 2)
        . ' / Bank Transfer ' . $currency . ' ' . number_format((float)$allocation['bank_transfer'], 2)
        . ' / QR Payment ' . $currency . ' ' . number_format((float)$allocation['qr'], 2);
};

$paymentError = null;
$editAction = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($editAction, ['update_payment_allocation', 'update_accounting_payment_type'], true)) {
    $db = db();
    $isPaymentTypeEdit = $editAction === 'update_accounting_payment_type';
    try {
        if (!verify_csrf()) {
            throw new Exception('Invalid security token. Refresh the page and try again.');
        }

        $selectedAccountingPaymentType = $_POST['accounting_payment_type'] ?? '';
        $allocationCents = [];
        if ($isPaymentTypeEdit) {
            if (!is_string($selectedAccountingPaymentType) || !in_array($selectedAccountingPaymentType, ['cash', 'card', 'bank_transfer', 'qr'], true)) {
                throw new Exception('Select a valid accounting payment type.');
            }
        } else {
            $allocationInputs = [
                'cash' => $_POST['cash_payment_amount'] ?? '',
                'card' => $_POST['card_payment_amount'] ?? '',
                'bank_transfer' => $_POST['bank_transfer_payment_amount'] ?? '',
                'qr' => $_POST['qr_payment_amount'] ?? ''
            ];
            foreach ($allocationInputs as $method => $input) {
                if (!is_string($input) || !preg_match('/^\d+(?:\.\d{1,2})?$/D', trim($input))) {
                    throw new Exception('Enter valid Cash, Card, Bank Transfer, and QR Payment amounts.');
                }
                $allocationCents[$method] = (int)round((float)$input * 100);
            }
        }

        $remarkInput = $_POST['remark'] ?? '';
        if (!is_string($remarkInput)) {
            throw new Exception('Enter a valid remark.');
        }
        $remark = sanitize($remarkInput);
        if (strlen($remark) > 500) {
            throw new Exception('Remark must be 500 characters or fewer.');
        }

        $db->beginTransaction();
        $lockedOrder = $db->fetchOne(
            "SELECT payment_status, order_status, grand_total, payment_method,
                    cash_payment_amount, card_payment_amount, bank_transfer_payment_amount, qr_payment_amount
             FROM orders WHERE id = :id FOR UPDATE",
            [':id' => $orderId]
        );
        if (
            !$lockedOrder
            || !in_array($lockedOrder['payment_status'], ['paid', 'partially_refunded'], true)
            || $lockedOrder['order_status'] === 'cancelled'
        ) {
            throw new Exception('Only a paid bill can have its internal payment allocation edited.');
        }

        $billTotalCents = (int)round((float)$lockedOrder['grand_total'] * 100);
        if ($isPaymentTypeEdit) {
            $allocationCents = ['cash' => 0, 'card' => 0, 'bank_transfer' => 0, 'qr' => 0];
            $allocationCents[$selectedAccountingPaymentType] = $billTotalCents;
        } elseif (array_sum($allocationCents) !== $billTotalCents) {
            throw new Exception('Cash, Card, Bank Transfer, and QR Payment amounts must add up to the bill total of ' . number_format((float)$lockedOrder['grand_total'], 2) . '.');
        }

        $oldAllocation = $resolvePaymentAllocation($lockedOrder);
        $newAllocation = [
            'cash' => $allocationCents['cash'] / 100,
            'card' => $allocationCents['card'] / 100,
            'bank_transfer' => $allocationCents['bank_transfer'] / 100,
            'qr' => $allocationCents['qr'] / 100
        ];
        $oldAccountingPaymentType = $resolveAccountingPaymentType($oldAllocation);
        $newAccountingPaymentType = $resolveAccountingPaymentType($newAllocation);
        if ($remark === '') {
            if ($isPaymentTypeEdit) {
                $selectedTypeLabel = $formatAccountingPaymentType($selectedAccountingPaymentType);
                $remark = 'Accounting payment type changed to ' . $selectedTypeLabel . '.';
            } else {
                $remark = 'Accounting payment allocation updated.';
            }
        }

        $db->query(
            "UPDATE orders
             SET cash_payment_amount = :cash_payment_amount,
                 card_payment_amount = :card_payment_amount,
             bank_transfer_payment_amount = :bank_transfer_payment_amount,
             qr_payment_amount = :qr_payment_amount
             WHERE id = :id",
            [
                ':cash_payment_amount' => number_format($newAllocation['cash'], 2, '.', ''),
                ':card_payment_amount' => number_format($newAllocation['card'], 2, '.', ''),
                ':bank_transfer_payment_amount' => number_format($newAllocation['bank_transfer'], 2, '.', ''),
                ':qr_payment_amount' => number_format($newAllocation['qr'], 2, '.', ''),
                ':id' => $orderId
            ]
        );
        $db->query(
            "INSERT INTO order_payment_edit_logs (
                order_id, action_type,
                old_accounting_payment_type, new_accounting_payment_type,
                old_cash_amount, new_cash_amount,
                old_card_amount, new_card_amount,
                old_bank_transfer_amount, new_bank_transfer_amount,
                old_qr_amount, new_qr_amount,
                remark, changed_by_user_id, changed_by_name
             ) VALUES (
                :order_id, :action_type,
                :old_type, :new_type,
                :old_cash, :new_cash,
                :old_card, :new_card,
                :old_bank_transfer, :new_bank_transfer,
                :old_qr, :new_qr,
                :remark, :user_id, :user_name
             )",
            [
                ':order_id' => $orderId,
                ':action_type' => $isPaymentTypeEdit ? 'payment_type' : 'allocation',
                ':old_type' => $oldAccountingPaymentType,
                ':new_type' => $newAccountingPaymentType,
                ':old_cash' => number_format($oldAllocation['cash'], 2, '.', ''),
                ':new_cash' => number_format($newAllocation['cash'], 2, '.', ''),
                ':old_card' => number_format($oldAllocation['card'], 2, '.', ''),
                ':new_card' => number_format($newAllocation['card'], 2, '.', ''),
                ':old_bank_transfer' => number_format($oldAllocation['bank_transfer'], 2, '.', ''),
                ':new_bank_transfer' => number_format($newAllocation['bank_transfer'], 2, '.', ''),
                ':old_qr' => number_format($oldAllocation['qr'], 2, '.', ''),
                ':new_qr' => number_format($newAllocation['qr'], 2, '.', ''),
                ':remark' => $remark,
                ':user_id' => (int)$currentUser['id'],
                ':user_name' => $currentUser['name']
            ]
        );
        $db->commit();
        setFlash('success', $isPaymentTypeEdit
            ? 'Accounting payment type updated. The customer bill is unchanged.'
            : 'Internal payment allocation saved. The customer bill is unchanged.');
        header('Location: ' . BASE_URL . '/order_payment_edit.php?id=' . $orderId . ($returnQuery !== '' ? '&' . $returnQuery : ''));
        exit;
    } catch (Exception $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        $paymentError = $e->getMessage();
    }
}

$paymentEditLogs = db()->fetchAll(
    "SELECT * FROM order_payment_edit_logs WHERE order_id = :order_id ORDER BY changed_at DESC, id DESC LIMIT 50",
    [':order_id' => $orderId]
);
$paymentAllocation = $resolvePaymentAllocation($order);
$accountingPaymentType = $resolveAccountingPaymentType($paymentAllocation);
$canEditPayment = in_array($order['payment_status'], ['paid', 'partially_refunded'], true)
    && $order['order_status'] !== 'cancelled';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accounting Payment Edit - <?= APP_NAME ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
</head>
<body class="min-h-screen bg-stone-950 p-4 text-stone-100 sm:p-8">
    <main class="mx-auto max-w-3xl">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <a href="<?= e($ordersUrl) ?>" class="rounded-xl bg-stone-800 px-4 py-2 text-xs font-bold text-stone-200 transition hover:bg-stone-700">&larr; Back to Orders</a>
            <a href="<?= e($invoiceUrl) ?>" class="rounded-xl bg-stone-800 px-4 py-2 text-xs font-bold text-stone-200 transition hover:bg-stone-700"><i class="fa-solid fa-file-invoice mr-1"></i> View Invoice</a>
        </div>

        <header class="mb-5 rounded-2xl border border-stone-800 bg-stone-900 p-5">
            <p class="text-[11px] font-bold uppercase tracking-widest text-stone-500">Separate accounting action</p>
            <div class="mt-1 flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-black text-white">Edit Payment Accounting</h1>
                <button id="open-payment-history" type="button" aria-label="View payment history" title="View payment history" class="inline-flex items-center gap-2 rounded-xl border border-stone-700 bg-stone-800 px-3 py-2 text-xs font-bold text-stone-200 transition hover:border-red-700 hover:bg-stone-700">
                    <i class="fa-solid fa-eye text-red-400"></i>
                    <span>Payment History</span>
                    <span class="rounded-full bg-stone-700 px-2 py-0.5 text-[10px]"><?= count($paymentEditLogs) ?></span>
                </button>
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                <div><p class="text-stone-500">Invoice</p><p class="mt-1 font-bold text-white"><?= e($order['invoice_no']) ?></p></div>
                <div><p class="text-stone-500">Bill Total</p><p class="mt-1 font-bold text-white"><?= e($currency) ?> <?= number_format((float)$order['grand_total'], 2) ?></p></div>
                <div><p class="text-stone-500">Printed Payment Type</p><p class="mt-1 font-bold text-white"><?= e(getPaymentMethodLabel($order['payment_method'])) ?></p></div>
                <div><p class="text-stone-500">Status</p><p class="mt-1 font-bold uppercase text-white"><?= e($order['payment_status']) ?></p></div>
            </div>
            <p class="mt-4 break-words text-[11px] text-stone-400">Current accounting allocation: <?= e($formatPaymentAllocation($paymentAllocation)) ?></p>
        </header>

        <?php if ($successMessage = getFlash('success')): ?>
        <p class="mb-4 rounded-xl border border-emerald-800 bg-emerald-950/60 p-3 text-xs font-semibold text-emerald-300"><?= e($successMessage) ?></p>
        <?php endif; ?>
        <?php if ($paymentError): ?>
        <p class="mb-4 rounded-xl border border-rose-800 bg-rose-950/60 p-3 text-xs font-semibold text-rose-300"><?= e($paymentError) ?></p>
        <?php endif; ?>

        <?php if ($canEditPayment): ?>
        <section class="mb-4 rounded-2xl border border-amber-800/70 bg-stone-900 p-5 shadow-xl">
            <h2 class="text-sm font-black text-amber-300">Edit Split Allocation</h2>
            <p class="mt-1 text-[11px] text-stone-400">Enter the amount assigned to each method. The amounts must equal the bill total.</p>
            <form method="POST" action="<?= e(BASE_URL . '/order_payment_edit.php?id=' . $orderId . ($returnQuery !== '' ? '&' . $returnQuery : '')) ?>" class="mt-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_payment_allocation">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="cash-payment-allocation" class="mb-1 block text-[11px] font-bold text-stone-300">Cash</label>
                        <input id="cash-payment-allocation" name="cash_payment_amount" type="number" min="0" step="0.01" required value="<?= e(number_format($paymentAllocation['cash'], 2, '.', '')) ?>" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm font-bold text-white">
                    </div>
                    <div>
                        <label for="card-payment-allocation" class="mb-1 block text-[11px] font-bold text-stone-300">Card</label>
                        <input id="card-payment-allocation" name="card_payment_amount" type="number" min="0" step="0.01" required value="<?= e(number_format($paymentAllocation['card'], 2, '.', '')) ?>" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm font-bold text-white">
                    </div>
                    <div>
                        <label for="bank-payment-allocation" class="mb-1 block text-[11px] font-bold text-stone-300">Bank Transfer</label>
                        <input id="bank-payment-allocation" name="bank_transfer_payment_amount" type="number" min="0" step="0.01" required value="<?= e(number_format($paymentAllocation['bank_transfer'], 2, '.', '')) ?>" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm font-bold text-white">
                    </div>
                    <div>
                        <label for="qr-payment-allocation" class="mb-1 block text-[11px] font-bold text-stone-300">QR Payment</label>
                        <input id="qr-payment-allocation" name="qr_payment_amount" type="number" min="0" step="0.01" required value="<?= e(number_format($paymentAllocation['qr'], 2, '.', '')) ?>" class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm font-bold text-white">
                    </div>
                </div>
                <div class="mt-3">
                    <label for="allocation-remark" class="mb-1 block text-[11px] font-bold text-stone-300">Remark (optional)</label>
                    <textarea id="allocation-remark" name="remark" rows="2" maxlength="500" placeholder="Default: Accounting payment allocation updated." class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2 text-xs text-white"></textarea>
                </div>
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-[11px] text-stone-400">Allocation total must be <?= e($currency) ?> <?= number_format((float)$order['grand_total'], 2) ?>.</p>
                    <button type="submit" class="rounded-xl bg-amber-700 px-4 py-2.5 text-xs font-black text-white transition hover:bg-amber-600">Save Allocation</button>
                </div>
            </form>
        </section>

        <section class="mb-5 rounded-2xl border border-sky-800/70 bg-stone-900 p-5 shadow-xl">
            <h2 class="text-sm font-black text-sky-300">Change Accounting Payment Type</h2>
            <p class="mt-1 text-[11px] text-stone-400">Sets the whole bill to one accounting method; the printed bill payment type remains unchanged.</p>
            <form method="POST" action="<?= e(BASE_URL . '/order_payment_edit.php?id=' . $orderId . ($returnQuery !== '' ? '&' . $returnQuery : '')) ?>" class="mt-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_accounting_payment_type">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_auto]">
                    <div>
                        <label for="accounting-payment-type" class="mb-1 block text-[11px] font-bold text-stone-300">Accounting Payment Type</label>
                        <select id="accounting-payment-type" name="accounting_payment_type" required class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2.5 text-sm font-bold text-white">
                            <?php if (!in_array($accountingPaymentType, ['cash', 'card', 'bank_transfer', 'qr'], true)): ?>
                            <option value="" selected disabled>Choose one payment type</option>
                            <?php endif; ?>
                            <option value="cash" <?= $accountingPaymentType === 'cash' ? 'selected' : '' ?>>Cash</option>
                            <option value="card" <?= $accountingPaymentType === 'card' ? 'selected' : '' ?>>Card</option>
                            <option value="bank_transfer" <?= $accountingPaymentType === 'bank_transfer' ? 'selected' : '' ?>>Bank Transfer</option>
                            <option value="qr" <?= $accountingPaymentType === 'qr' ? 'selected' : '' ?>>QR Payment</option>
                        </select>
                    </div>
                    <button type="submit" class="self-end rounded-xl bg-sky-700 px-4 py-2.5 text-xs font-black text-white transition hover:bg-sky-600">Save Payment Type</button>
                </div>
                <div class="mt-3">
                    <label for="payment-type-remark" class="mb-1 block text-[11px] font-bold text-stone-300">Remark (optional)</label>
                    <textarea id="payment-type-remark" name="remark" rows="2" maxlength="500" placeholder="Default: Accounting payment type changed to the selected method." class="w-full rounded-xl border border-stone-700 bg-stone-800 px-3 py-2 text-xs text-white"></textarea>
                </div>
            </form>
        </section>
        <?php else: ?>
        <p class="mb-5 rounded-xl border border-stone-700 bg-stone-900 p-4 text-xs text-stone-400">This order is not eligible for accounting payment edits.</p>
        <?php endif; ?>

        <dialog id="payment-history-dialog" aria-labelledby="payment-history-title" class="max-h-[85vh] w-[calc(100%-2rem)] max-w-3xl overflow-y-auto rounded-xl border-0 bg-white p-0 text-stone-800 shadow-2xl backdrop:bg-black/70">
            <div class="sticky top-0 flex items-center justify-center bg-red-800 px-5 py-3 text-white">
                <h2 id="payment-history-title" class="text-center text-base font-black">Payment History &amp; Logs</h2>
                <form method="dialog" class="absolute right-3 top-2">
                    <button type="submit" aria-label="Close payment history" class="rounded-lg p-1 text-2xl leading-none text-white transition hover:bg-red-700">&times;</button>
                </form>
            </div>
            <div class="space-y-3 p-4 sm:p-5">
            <?php if (!$paymentEditLogs): ?>
            <p class="rounded-xl border border-stone-200 bg-stone-50 p-4 text-sm text-stone-500">No payment edits have been recorded for this order.</p>
            <?php else: ?>
                <?php foreach ($paymentEditLogs as $paymentEditLog): ?>
                <?php
                $oldLogAllocation = [
                    'cash' => $paymentEditLog['old_cash_amount'],
                    'card' => $paymentEditLog['old_card_amount'],
                    'bank_transfer' => $paymentEditLog['old_bank_transfer_amount'],
                    'qr' => $paymentEditLog['old_qr_amount']
                ];
                $newLogAllocation = [
                    'cash' => $paymentEditLog['new_cash_amount'],
                    'card' => $paymentEditLog['new_card_amount'],
                    'bank_transfer' => $paymentEditLog['new_bank_transfer_amount'],
                    'qr' => $paymentEditLog['new_qr_amount']
                ];
                $paymentEditTypeLabel = $paymentEditLog['action_type'] === 'payment_type'
                    ? 'Payment Type'
                    : 'Allocation';
                ?>
                <article class="rounded-xl border border-stone-200 bg-stone-50 p-3 shadow-sm sm:p-4">
                    <p class="mb-1 text-[11px] font-bold text-stone-500">Remark:</p>
                    <p class="rounded-lg border border-stone-200 bg-white p-3 text-sm text-stone-700"><?= e($paymentEditLog['remark'] !== '' ? $paymentEditLog['remark'] : 'No remark provided') ?></p>
                    <div class="mt-3 grid grid-cols-1 gap-3 text-xs sm:grid-cols-3">
                        <div class="flex items-center gap-2">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-red-800 text-white"><i class="fa-solid fa-user"></i></span>
                            <div><p class="text-stone-500">User</p><p class="font-bold text-stone-800"><?= e($paymentEditLog['changed_by_name']) ?></p></div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-lime-500 text-white"><i class="fa-regular fa-calendar"></i></span>
                            <div><p class="text-stone-500">Date</p><p class="font-bold text-stone-800"><?= date('Y-m-d H:i:s', strtotime($paymentEditLog['changed_at'])) ?></p></div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-500 text-white"><i class="fa-solid fa-shapes"></i></span>
                            <div><p class="text-stone-500">Type</p><p class="font-bold text-stone-800"><?= e($paymentEditTypeLabel) ?>: <?= e($formatAccountingPaymentType($paymentEditLog['old_accounting_payment_type'])) ?> &rarr; <?= e($formatAccountingPaymentType($paymentEditLog['new_accounting_payment_type'])) ?></p></div>
                        </div>
                    </div>
                    <details class="mt-3 border-t border-stone-200 pt-2">
                        <summary class="cursor-pointer text-[11px] font-bold text-stone-500">View allocation amounts</summary>
                        <p class="mt-2 break-words text-[11px] text-stone-600">Before: <?= e($formatPaymentAllocation($oldLogAllocation)) ?></p>
                        <p class="mt-1 break-words text-[11px] text-stone-700">After: <?= e($formatPaymentAllocation($newLogAllocation)) ?></p>
                    </details>
                </article>
                <?php endforeach; ?>
            <?php endif; ?>
            </div>
        </dialog>
    </main>
    <script>
        const paymentHistoryDialog = document.getElementById('payment-history-dialog');
        document.getElementById('open-payment-history').addEventListener('click', () => paymentHistoryDialog.showModal());
    </script>
</body>
</html>
