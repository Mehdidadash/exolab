<?php
// panel/branch_receivables.php
// Receivable invoices to partner branches (فاکتور طلب از شعبه همکار):
// amounts that other branches owe US for work they outsourced to us.
require_once __DIR__ . '/auth.php';
require_admin();

// فیلتر اختیاری روی یک شعبهٔ همکار: ?partner=ID
$partnerFilter = isset($_GET['partner']) ? (int) $_GET['partner'] : 0;
$partnerFilter = $partnerFilter > 0 ? $partnerFilter : null;

// خلاصهٔ وضعیت مالی هر شعبهٔ همکار (فاکتورها/دریافتی‌ها/کارِ فاکتورنشده)
$partnerSummary = getBranchReceivablePartnerSummary();
$summaryTotals = [
    'invoice_count'        => 0,
    'invoiced_total'       => 0.0,
    'paid_total'           => 0.0,
    'remaining'            => 0.0,
    'overpaid'             => 0.0,
    'uninvoiced_count'     => 0,
    'uninvoiced_total'     => 0.0,
    'payable_invoice_count'=> 0,
    'payable_total'        => 0.0,
    'payable_paid'         => 0.0,
    'payable_remaining'    => 0.0,
    'net'                  => 0.0,
];
foreach ($partnerSummary as $ps) {
    foreach ($summaryTotals as $k => $v) {
        $summaryTotals[$k] += $ps[$k];
    }
}

$invoices = getAllBranchReceivables($partnerFilter);

// کارت «کارِ آمادهٔ فاکتور» با فیلتر شعبه هم‌خوان می‌شود
$uninvoicedTotalForCards = $summaryTotals['uninvoiced_total'];
$uninvoicedCountForCards = $summaryTotals['uninvoiced_count'];
if ($partnerFilter !== null) {
    $uninvoicedTotalForCards = isset($partnerSummary[$partnerFilter]) ? $partnerSummary[$partnerFilter]['uninvoiced_total'] : 0.0;
    $uninvoicedCountForCards = isset($partnerSummary[$partnerFilter]) ? $partnerSummary[$partnerFilter]['uninvoiced_count'] : 0;
}
$partnerFilterName = $partnerFilter !== null && isset($partnerSummary[$partnerFilter])
    ? (string) $partnerSummary[$partnerFilter]['partner_branch_name']
    : '';

$totalReceivables = array_sum(array_map(function ($inv) { return (float) $inv['total_amount']; }, $invoices));
$totalPaid = 0;
$totalDue = 0;
foreach ($invoices as $inv) {
    $paid = getBranchReceivablePaid((int) $inv['id']);
    $totalPaid += $paid;
    $totalDue += (float) $inv['total_amount'] - $paid;
}

panel_layout_start('فاکتورهای طلب از شعبه‌ها');
?>
<div style="margin-bottom:18px; display:flex; gap:10px; flex-wrap:wrap;">
    <a class="btn" href="generate_branch_receivable.php" style="background:#059669; color:#fff;">صدور فاکتور طلب</a>
    <a class="btn" href="case_expenses.php" style="background:#E5E7EB; color:#0F172A;">کیس‌های مخارج</a>
    <a class="btn" href="financial_overview.php" style="background:#0F172A; color:#fff;">بررسی درآمد و هزینه</a>
    <a class="btn" href="expense_payments.php" style="background:#E5E7EB; color:#0F172A;">پرداخت‌های هزینه</a>
</div>

<?php if ($partnerFilter !== null): ?>
<div style="margin-bottom:14px; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:10px; padding:8px 14px; font-size:0.85rem; color:#065f46; display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap;">
    <span>فیلتر فعلی: فاکتورهای شعبهٔ <strong><?= htmlspecialchars($partnerFilterName !== '' ? $partnerFilterName : ('#' . $partnerFilter)) ?></strong></span>
    <a href="branch_receivables.php" style="color:#047857; text-decoration:none;">حذف فیلتر</a>
</div>
<?php endif; ?>

<div style="display:flex; gap:14px; flex-wrap:wrap; margin-bottom:18px;">
    <div style="flex:1; min-width:200px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:12px; padding:14px 18px;">
        <div style="font-size:0.85rem; color:#166534;">جمع فاکتورهای طلب</div>
        <div style="font-size:1.3rem; font-weight:bold; color:#15803d; margin-top:4px;"><?= formatAmountToman($totalReceivables) ?> <small style="font-size:0.75rem;">تومان</small></div>
    </div>
    <div style="flex:1; min-width:200px; background:#fff7ed; border:1px solid #fed7aa; border-radius:12px; padding:14px 18px;">
        <div style="font-size:0.85rem; color:#9a3412;">دریافت‌نشده (باقی‌مانده)</div>
        <div style="font-size:1.3rem; font-weight:bold; color:#c2410c; margin-top:4px;"><?= formatAmountToman($totalDue) ?> <small style="font-size:0.75rem;">تومان</small></div>
    </div>
    <div style="flex:1; min-width:200px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:12px; padding:14px 18px;">
        <div style="font-size:0.85rem; color:#1e40af;">کارِ آمادهٔ فاکتور (فاکتورنشده)</div>
        <div style="font-size:1.3rem; font-weight:bold; color:#1d4ed8; margin-top:4px;"><?= formatAmountToman($uninvoicedTotalForCards) ?> <small style="font-size:0.75rem;">تومان</small></div>
        <div style="font-size:0.72rem; color:#3b82f6; margin-top:2px;"><?= toPersianDigits((string) $uninvoicedCountForCards) ?> کیس بین‌شعبه‌ای</div>
    </div>
</div>

<div class="form-card" style="margin-bottom:16px; padding:14px 18px;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:10px;">
        <h3 style="margin:0; font-size:1rem; color:#0F172A;">خلاصهٔ وضعیت مالی به تفکیک شعبهٔ همکار</h3>
        <?php if ($partnerFilter !== null): ?>
            <a href="branch_receivables.php" class="btn" style="background:#E5E7EB; color:#0F172A; padding:4px 12px; font-size:0.8rem; text-decoration:none;">نمایش همهٔ شعبه‌ها</a>
        <?php endif; ?>
    </div>

    <?php if (empty($partnerSummary)): ?>
        <p style="color:#525252; margin:0; font-size:0.9rem;">هنوز رابطهٔ مالی (فاکتور طلب، دریافتی یا کار بین‌شعبه‌ای) با هیچ شعبهٔ همکاری ثبت نشده است.</p>
    <?php else: ?>
    <div class="table-scroll">
        <table style="width:100%; border-collapse:collapse; font-size:0.85rem;">
            <thead>
            <tr style="background:#F8FAFC; color:#334155;">
                <th style="padding:8px 10px; text-align:right;">شعبهٔ همکار</th>
                <th style="padding:8px 10px; text-align:right;">فاکتورهای ما</th>
                <th style="padding:8px 10px; text-align:right;">جمع فاکتور طلبِ ما</th>
                <th style="padding:8px 10px; text-align:right;">دریافتی ما از این شعبه</th>
                <th style="padding:8px 10px; text-align:right;">مانده طلبِ ما</th>
                <th style="padding:8px 10px; text-align:right;">کارِ فاکتورنشده</th>
                <th style="padding:8px 10px; text-align:right;">فاکتور صادرهٔ آن‌ها به ما</th>
                <th style="padding:8px 10px; text-align:right;">پرداختی ما به آن‌ها</th>
                <th style="padding:8px 10px; text-align:right;">بدهیِ ما به آن‌ها</th>
                <th style="padding:8px 10px; text-align:right;">خالص</th>
                <th style="padding:8px 10px; text-align:right;">آخرین فاکتور</th>
                <th style="padding:8px 10px; text-align:right;">وضعیت</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($partnerSummary as $ps): ?>
                <?php $isActive = $partnerFilter !== null && $partnerFilter === (int) $ps['partner_branch_id']; ?>
                <tr style="border-top:1px solid #eef2f7;<?= $isActive ? ' background:#f0fdf4;' : '' ?>">
                    <td style="padding:8px 10px; font-weight:bold;">
                        <a href="branch_receivables.php?partner=<?= (int) $ps['partner_branch_id'] ?>" style="color:#0F172A; text-decoration:none;">
                            <?= htmlspecialchars((string) $ps['partner_branch_name']) ?>
                        </a>
                    </td>
                    <td style="padding:8px 10px; color:#525252;">
                        <?= toPersianDigits((string) $ps['invoice_count']) ?>
                        <?php if ($ps['overpaid'] > 0.5): ?>
                            <div style="font-size:0.7rem; color:#1d4ed8;">بیش‌پرداخت: <?= formatAmountToman($ps['overpaid']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="padding:8px 10px;"><?= formatAmountToman($ps['invoiced_total']) ?></td>
                    <td style="padding:8px 10px; color:#0e7490; font-weight:bold;"><?= formatAmountToman($ps['paid_total']) ?></td>
                    <td style="padding:8px 10px; <?= $ps['remaining'] > 0.5 ? 'color:#b45309; font-weight:bold;' : 'color:#525252;' ?>"><?= formatAmountToman($ps['remaining']) ?></td>
                    <td style="padding:8px 10px; color:#1e40af;">
                        <?= $ps['uninvoiced_count'] > 0 ? formatAmountToman($ps['uninvoiced_total']) . ' <small style="color:#64748b;">(' . toPersianDigits((string) $ps['uninvoiced_count']) . ' کیس)</small>' : '—' ?>
                    </td>
                    <td style="padding:8px 10px; color:#525252;">
                        <?= $ps['payable_invoice_count'] > 0 ? toPersianDigits((string) $ps['payable_invoice_count']) . ' <small style="color:#64748b;">(' . formatAmountToman($ps['payable_total']) . ')</small>' : '—' ?>
                    </td>
                    <td style="padding:8px 10px; color:#9d174d;"><?= $ps['payable_paid'] > 0.5 ? formatAmountToman($ps['payable_paid']) : '—' ?></td>
                    <td style="padding:8px 10px; <?= $ps['payable_remaining'] > 0.5 ? 'color:#9d174d; font-weight:bold;' : 'color:#525252;' ?>"><?= $ps['payable_remaining'] > 0.5 ? formatAmountToman($ps['payable_remaining']) : '—' ?></td>
                    <td style="padding:8px 10px; font-weight:bold; <?= $ps['net'] > 0.5 ? 'color:#166534;' : ($ps['net'] < -0.5 ? 'color:#9d174d;' : 'color:#525252;') ?>">
                        <?= formatAmountToman($ps['net']) ?>
                    </td>
                    <td style="padding:8px 10px; color:#525252;"><?= !empty($ps['last_invoice_date']) ? toJalaliDateFormatted($ps['last_invoice_date']) : '—' ?></td>
                    <td style="padding:8px 10px;">
                        <?php if ($ps['net'] > 0.5): ?>
                            <span class="badge" style="background:#fef3c7; color:#92400e;">طلب‌کار ما</span>
                        <?php elseif ($ps['net'] < -0.5): ?>
                            <span class="badge" style="background:#ede9fe; color:#5b21b6;">ما بدهکاریم</span>
                        <?php else: ?>
                            <span class="badge" style="background:#dcfce7; color:#166534;">تسویه</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr style="background:#F8FAFC; border-top:2px solid #e2e8f0; font-weight:bold;">
                <td style="padding:8px 10px;">جمع کل</td>
                <td style="padding:8px 10px;"><?= toPersianDigits((string) $summaryTotals['invoice_count']) ?></td>
                <td style="padding:8px 10px;"><?= formatAmountToman($summaryTotals['invoiced_total']) ?></td>
                <td style="padding:8px 10px; color:#0e7490;"><?= formatAmountToman($summaryTotals['paid_total']) ?></td>
                <td style="padding:8px 10px; color:#b45309;"><?= formatAmountToman($summaryTotals['remaining']) ?></td>
                <td style="padding:8px 10px; color:#1e40af;"><?= $summaryTotals['uninvoiced_total'] > 0 ? formatAmountToman($summaryTotals['uninvoiced_total']) : '—' ?></td>
                <td style="padding:8px 10px; color:#525252;"><?= $summaryTotals['payable_invoice_count'] > 0 ? toPersianDigits((string) $summaryTotals['payable_invoice_count']) . ' <small style="color:#64748b;">(' . formatAmountToman($summaryTotals['payable_total']) . ')</small>' : '—' ?></td>
                <td style="padding:8px 10px; color:#9d174d;"><?= $summaryTotals['payable_paid'] > 0.5 ? formatAmountToman($summaryTotals['payable_paid']) : '—' ?></td>
                <td style="padding:8px 10px; color:#9d174d;"><?= $summaryTotals['payable_remaining'] > 0.5 ? formatAmountToman($summaryTotals['payable_remaining']) : '—' ?></td>
                <td style="padding:8px 10px; color:#166534;"><?= formatAmountToman($summaryTotals['net']) ?></td>
                <td style="padding:8px 10px;">—</td>
                <td style="padding:8px 10px;">—</td>
            </tr>
            </tfoot>
        </table>
    </div>
    <p style="color:#64748b; margin:10px 0 0; font-size:0.78rem; line-height:1.8;">
        «جمع فاکتور طلبِ ما» = فاکتورهایی که ما برای این شعبه صادر کرده‌ایم، «دریافتی ما» = پول‌هایی که از این شعبه گرفته‌ایم،
        «مانده طلبِ ما» = فاکتورها منهای دریافتی، و «کارِ فاکتورنشده» = کارهایی که این شعبه به ما سپرده و هنوز در فاکتور طلبی نیامده‌اند
        (از دکمهٔ «صدور فاکتور طلب» قابل صورتحساب شدن است).
        ستون‌های «فاکتور صادرهٔ آن‌ها به ما» و «بدهیِ ما به آن‌ها» جهتِ مقابل است: فاکتورهایی که شعبهٔ همکار برای ما صادر کرده
        (کارِ ما از آن‌ها) و پولی که ما به آن‌ها پرداخت کرده‌ایم. «خالص» = (مانده طلب + کارِ فاکتورنشده) − بدهیِ ما به آن‌ها.
    </p>
    <?php endif; ?>
</div>

<?php if (empty($invoices)): ?>
    <p class="empty">هیچ فاکتور طلبی از شعبه‌ها صادر نشده است. از دکمه «صدور فاکتور طلب» می‌توانید فاکتور صادر کنید.</p>
<?php else: ?>
<h3 style="margin:0 0 10px; font-size:1rem; color:#0F172A;">فهرست فاکتورهای طلب<?= $partnerFilter !== null && $partnerFilterName !== '' ? ' — ' . htmlspecialchars($partnerFilterName) : '' ?></h3>
<table class="datatable display" data-order="3">
    <thead>
    <tr>
        <th>شماره</th>
        <th>شعبه همکار</th>
        <th>بازه</th>
        <th>تاریخ</th>
        <th>مبلغ</th>
        <th>پرداخت</th>
        <th>وضعیت</th>
        <th>عملیات</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($invoices as $inv): ?>
        <?php
        $paid = getBranchReceivablePaid((int) $inv['id']);
        $st = $inv['payment_status'] ?? 'unpaid';
        $payRows = getBranchReceivablePayments((int) $inv['id']);
        // بیش‌پرداخت کاملاً طبیعی است: شعبه ممکن است بیشتر از مبلغ فاکتور پرداخت کند
        $overpaid = max(0.0, $paid - (float) $inv['total_amount']);
        ?>
        <tr>
            <td style="font-weight:bold;"><?= htmlspecialchars($inv['invoice_number']) ?></td>
            <td><?= htmlspecialchars($inv['partner_branch_name'] ?? '—') ?></td>
            <td><?= htmlspecialchars($inv['period_label'] ?? '—') ?></td>
            <td><?= $inv['invoice_date'] ? toJalaliDateFormatted($inv['invoice_date']) : '—' ?></td>
            <td style="font-weight:bold; color:#15803d;"><?= formatAmountToman($inv['total_amount']) ?></td>
            <td style="min-width:190px;">
                <div style="font-weight:bold; color:#0e7490;"><?= formatAmountToman($paid) ?> <small style="color:#525252; font-weight:normal;">از <?= formatAmountToman($inv['total_amount']) ?></small></div>
                <?php if (!empty($payRows)): ?>
                    <ul style="margin:6px 0 0; padding-inline-start:14px; font-size:0.72rem; color:#475569; line-height:1.9;">
                        <?php foreach ($payRows as $pr): ?>
                            <li>
                                <span style="color:#075985; font-weight:bold;"><?= formatAmountToman($pr['amount']) ?></span>
                                <?= $pr['payment_date'] ? ' — ' . toJalaliDateFormatted($pr['payment_date']) : '' ?>
                                <?= !empty($pr['payment_method']) ? ' — ' . htmlspecialchars($pr['payment_method']) : '' ?>
                                <?= !empty($pr['transaction_number']) ? ' — تراکنش: ' . htmlspecialchars($pr['transaction_number']) : '' ?>
                                <?= !empty($pr['account_owner_name']) ? ' — ' . htmlspecialchars($pr['account_owner_name']) : '' ?>
                                <?= !empty($pr['notes']) ? ' — ' . htmlspecialchars($pr['notes']) : '' ?>
                                <a href="payment_form.php?id=<?= (int) $pr['id'] ?>" style="font-size:0.7rem; color:#0369a1;">ویرایش</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($st === 'paid'): ?>
                    <span class="badge" style="background:#dcfce7; color:#166534;">تسویه شده</span>
                    <?php if ($overpaid > 0.5): ?>
                        <span class="badge" style="background:#fef3c7; color:#92400e;" title="مبلغ اضافه به‌صورت طلب از این شعبه در «خالص بدهی هر شعبه» لحاظ می‌شود">بیش‌پرداخت <?= formatAmountToman($overpaid) ?></span>
                    <?php endif; ?>
                <?php elseif ($st === 'partial'): ?>
                    <span class="badge" style="background:#fef3c7; color:#92400e;">جزئی</span>
                <?php else: ?>
                    <span class="badge" style="background:#fee2e2; color:#991b1b;">دریافت نشده</span>
                <?php endif; ?>
            </td>
            <td class="actions" style="white-space:nowrap;">
                <a class="btn" href="payment_form.php?party_type=branch&party_id=<?= (int) ($inv['partner_branch_id'] ?? 0) ?>&receivable_id=<?= (int) $inv['id'] ?>" title="ثبت دریافت در بخش دریافتی‌ها" style="background:#06B6D4; color:#fff; padding:4px 10px; text-decoration:none;">💳 ثبت دریافت</a>
                <a class="btn" href="branch_receivable_form.php?id=<?= (int) $inv['id'] ?>" title="ویرایش" style="background:#eef2ff; color:#3730a3; padding:4px 10px; text-decoration:none;">✏️</a>
                <a class="btn" href="branch_receivable_pdf.php?id=<?= (int) $inv['id'] ?>" target="_blank" style="background:#E5E7EB; color:#0F172A; padding:4px 10px; text-decoration:none;">PDF</a>
                <?= action_dropdown(null, null, 'delete_branch_receivable.php', (int) $inv['id']) ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<div class="form-card" style="margin-top:16px; padding:14px 18px;">
    <p style="color:#525252; margin:0; font-size:0.9rem;">
        ثبتِ دریافت از شعبهٔ همکار از همین‌جا به بخشِ
        <a href="payments.php?type=branch">دریافتی‌ها</a> منتقل شده است: دکمهٔ «💳 ثبت دریافت» شما را به فرمِ یکپارچهٔ
        <a href="payment_form.php?party_type=branch">ثبت دریافت</a> می‌برد و رکورد با نوعِ «شعبه همکار» در همان فهرست ثبت می‌شود.
    </p>
</div>
<?php panel_layout_end(); ?>
