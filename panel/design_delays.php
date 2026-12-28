<?php
// panel/design_delays.php
// صفحهٔ تأخیر طراحی: مجموع تعداد کیس‌ها، تعداد واحدها و زمان تأخیر طراحی.
require_once __DIR__ . '/auth.php';
require_login();

$user = current_user();
$role = (string) ($user['role'] ?? '');
$canView = is_admin()
    || is_designer_user($user)
    || has_permission('view_all_cases')
    || has_permission('edit_cases')
    || in_array($role, ['staff', 'secretary', 'technician'], true);
if (!$canView) {
    panel_layout_start('تأخیر طراحی');
    echo '<div class="form-card"><p>این صفحه مخصوص طراحان و مدیران است.</p>'
       . '<p><a class="btn" href="dashboard.php">بازگشت به داشبورد</a></p></div>';
    panel_layout_end();
    exit;
}

$designerIds = null;
$branchId = null;
if (is_designer_user($user) && !in_array($role, ['admin', 'branch_admin', 'staff', 'secretary', 'technician'], true)) {
    $designerIds = designerScopeIds($user);
    if (empty($designerIds)) $designerIds = [(int) ($user['id'] ?? 0)];
} elseif (!is_root_admin()) {
    $branchId = currentBranchId();
}

$report = designDelayReport($designerIds, $branchId);
$rows = $report['rows'] ?? [];
$totals = $report['totals'] ?? ['cases' => 0, 'units' => 0, 'delay_seconds' => 0, 'overdue_cases' => 0, 'completed_late_cases' => 0];

$msgRaw = trim((string) ($_GET['msg'] ?? ''));
$errRaw = trim((string) ($_GET['error'] ?? ''));
$msgMap = [
    'delay_waived'   => 'تأخیر طراحی این کیس صفر شد.',
    'delay_restored' => 'تأخیر طراحی این کیس برگشت داده شد.',
];
$errMap = [
    'delay_waive_failed' => 'ثبت تغییر تأخیر انجام نشد.',
];
$msg = $msgMap[$msgRaw] ?? '';
$err = $errMap[$errRaw] ?? '';

panel_layout_start('تأخیر طراحی');
?>
<style>
    .dd-grid{ display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:12px; margin-bottom:16px; }
    .dd-card{ background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; text-align:center; }
    .dd-card .lbl{ font-size:.82rem; color:#64748b; }
    .dd-card .val{ font-size:1.5rem; font-weight:800; margin-top:4px; }
    .dd-tbl{ width:100%; border-collapse:collapse; font-size:.86rem; background:#fff; }
    .dd-tbl th{ background:#f8fafc; color:#334155; padding:7px 8px; border:1px solid #e2e8f0; white-space:nowrap; }
    .dd-tbl td{ padding:6px 8px; border:1px solid #e9eef5; vertical-align:middle; }
</style>

<div style="margin-bottom:16px; display:flex; gap:10px; flex-wrap:wrap; justify-content:space-between; align-items:center;">
    <div>
        <h3 style="margin:0;">⏱ تأخیر طراحی</h3>
        <p style="margin:4px 0 0; color:#64748b; font-size:.86rem;">
            <?= $designerIds !== null ? 'کیس‌های عقب‌افتاده یا تحویل‌شده با تأخیر در محدودهٔ طراحی شما' : 'کیس‌های عقب‌افتاده یا تحویل‌شده با تأخیر' ?>
            — کیس‌های با تایمر متوقف‌شده حساب نمی‌شوند.
        </p>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <a class="btn" href="cases.php?overdue=1" style="background:#991b1b; color:#fff;">⏰ عقب‌مانده‌های لیست کیس‌ها</a>
        <a class="btn" href="cases.php" style="background:#E5E7EB; color:#0F172A;">بازگشت به کیس‌ها</a>
    </div>
</div>

<?php if ($msg !== ''): ?><div style="margin:0 0 12px; padding:10px 12px; border-radius:8px; background:#f0fdf4; border:1px solid #86efac; color:#166534; font-weight:700;">✅ <?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div style="margin:0 0 12px; padding:10px 12px; border-radius:8px; background:#fef2f2; border:1px solid #fca5a5; color:#991b1b; font-weight:700;">⚠️ <?= htmlspecialchars($err) ?></div><?php endif; ?>

<div class="dd-grid">
    <div class="dd-card" style="border-top:3px solid #dc2626;">
        <div class="lbl">تعداد کیس‌های دارای تأخیر</div>
        <div class="val" style="color:#b91c1c;"><?= toPersianDigits((string) (int) $totals['cases']) ?></div>
    </div>
    <div class="dd-card" style="border-top:3px solid #f59e0b;">
        <div class="lbl">مجموع تعداد واحدها</div>
        <div class="val" style="color:#b45309;"><?= toPersianDigits((string) (int) $totals['units']) ?></div>
    </div>
    <div class="dd-card" style="border-top:3px solid #7c3aed;">
        <div class="lbl">مجموع زمان تأخیر</div>
        <div class="val" style="color:#5b21b6; font-size:1.2rem;"><?= htmlspecialchars(formatDurationFa((int) $totals['delay_seconds'])) ?></div>
    </div>
    <div class="dd-card" style="border-top:3px solid #0891b2;">
        <div class="lbl">تحویل با تأخیر / هنوز عقب‌مانده</div>
        <div class="val" style="color:#0e7490; font-size:1.05rem;">
            <?= toPersianDigits((string) (int) ($totals['completed_late_cases'] ?? 0)) ?> /
            <?= toPersianDigits((string) (int) ($totals['overdue_cases'] ?? 0)) ?>
        </div>
    </div>
</div>

<div class="form-card" style="overflow-x:auto;">
    <?php if (empty($rows)): ?>
        <p class="empty" style="margin:4px 0;">در حال حاضر هیچ کیس دارای تأخیر طراحی فعالی وجود ندارد.</p>
    <?php else: ?>
    <table class="dd-tbl">
        <thead>
        <tr>
            <th>کیس</th>
            <th>بیمار</th>
            <?php if (!isExternalCaseViewer($user)): ?><th>طراح</th><?php endif; ?>
            <th>تعداد واحد</th>
            <th>وضعیت تأخیر</th>
            <th>مهلت طراحی</th>
            <th>زمان تحویل / محاسبه</th>
            <th>میزان تأخیر</th>
            <?php if (is_admin()): ?><th>عملیات</th><?php endif; ?>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
            $isLateDone = ($r['kind'] ?? '') === 'completed_late';
            $delayTxt = formatDurationFa((int) ($r['delay_seconds'] ?? 0));
        ?>
            <tr>
                <td style="text-align:center; font-weight:700;">
                    <a href="view_case.php?id=<?= (int) $r['id'] ?>#design-timing">#<?= (int) $r['id'] ?></a>
                </td>
                <td><?= htmlspecialchars((string) ($r['patient_name'] ?? '')) ?></td>
                <?php if (!isExternalCaseViewer($user)): ?>
                    <td><?= htmlspecialchars((string) ($r['designer_name'] ?? '') ?: '—') ?></td>
                <?php endif; ?>
                <td style="text-align:center; font-weight:700;"><?= toPersianDigits((string) (int) ($r['quantity'] ?? 0)) ?></td>
                <td style="text-align:center; white-space:nowrap;">
                    <?php if ($isLateDone): ?>
                        <span style="background:#ffedd5; color:#9a3412; border:1px solid #fed7aa; border-radius:999px; padding:2px 9px; font-size:.78rem; font-weight:700;">⏱ تحویل با تأخیر</span>
                    <?php else: ?>
                        <span style="background:#fee2e2; color:#991b1b; border:1px solid #fecaca; border-radius:999px; padding:2px 9px; font-size:.78rem; font-weight:700;">⏰ هنوز عقب‌مانده</span>
                    <?php endif; ?>
                </td>
                <td style="text-align:center; white-space:nowrap;"><?= htmlspecialchars(toJalaliDateTimeFormatted((string) ($r['deadline'] ?? ''))) ?></td>
                <td style="text-align:center; white-space:nowrap;">
                    <?= $isLateDone
                        ? htmlspecialchars(toJalaliDateTimeFormatted((string) ($r['design_at'] ?? '')))
                        : 'تا الان' ?>
                </td>
                <td style="text-align:center; color:#b91c1c; font-weight:700; white-space:nowrap;"><?= htmlspecialchars($delayTxt) ?></td>
                <?php if (is_admin()): ?>
                <td style="text-align:center;">
                    <form method="post" action="save_design_delay_waiver.php" style="display:flex; gap:4px; align-items:center; justify-content:center; flex-wrap:wrap; margin:0;"
                          onsubmit="return confirm('تأخیر طراحی این کیس صفر شود؟');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="case_id" value="<?= (int) $r['id'] ?>">
                        <input type="hidden" name="waive" value="1">
                        <input type="hidden" name="return_to" value="report">
                        <input type="text" name="note" maxlength="250" placeholder="توضیح (اختیاری)" style="width:120px; padding:3px 6px; font-size:.76rem; border:1px solid #cbd5e1; border-radius:6px;">
                        <button class="btn" style="background:#0F172A; color:#fff; padding:3px 9px; font-size:.76rem;">صفر کردن تأخیر</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
<?php
panel_layout_end();
