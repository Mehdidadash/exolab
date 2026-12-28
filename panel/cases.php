<?php
// panel/cases.php
require_once __DIR__ . '/auth.php';
require_login();

if (!has_permission('view_all_cases') && !has_permission('view_own_cases') && !has_permission('view_assigned_cases') && !has_permission('view_clinic_cases') && !has_role('designer')) {
    die('دسترسی غیرمجاز');
}

// CSRF token
if (empty($_SESSION['_csrf_token'])) {
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['_csrf_token'];
// Ensure session is saved before AJAX calls read it
session_write_close();

$doctors = getAllDoctors(); // now returns from users table
// وضعیت‌ها به ترتیبِ تعیین‌شده (sort_order) — در همهٔ منوها و فیلترها رعایت می‌شود.
$statuses = getAllCaseStatuses();
$allowedStatusIds = getAllowedStatusIdsForUser();
$user = current_user();
$isDoctor = ($user['role'] === 'doctor');
$isDesigner = ($user['role'] === 'designer');
// خلاصهٔ عملکرد طراح: مجموع واحدها و ساعات عقب‌افتاده از برنامهٔ طراحی
$designerSummary = null;
if (is_designer_user($user)) {
    $dashDesignerIds = designerScopeIds($user);
    if (empty($dashDesignerIds) && !empty($user['id'])) $dashDesignerIds = [(int) $user['id']];
    if (!empty($dashDesignerIds)) {
        $designerSummary = designerDeadlineSummary($dashDesignerIds);
    }
}
// کاربران بیرونی (پزشک/کلینیک/لابراتوار) نباید نام طراح و لابراتوارهای مرتبط با کیس را
// ببینند؛ فیلدهای طراح/لابراتوار/برون‌سپاری در فرمِ کیس برای این نقش‌ها رندر نمی‌شوند
// (مقادیرِ داخلیِ کیس در save_case.php حفظ می‌شوند).
$isExternalViewer = isExternalCaseViewer($user);
// کاربرانی که «ستون چک‌باکسِ انتخاب» را در لیست کیس‌ها می‌بینند تا بتوانند با دکمه‌های
// گروهی (پرینت برچسب، تغییر وضعیت گروهی، خروجی CSV، دانلود...) کار کنند — بسته به دسترسی‌شان.
$canSelectCases = in_array($user['role'] ?? '', ['admin', 'branch_admin', 'staff', 'secretary', 'technician', 'designer', 'outsource_lab', 'partner_lab', 'customer_lab', 'lab'], true)
    || has_permission('batch_print_labels') || has_permission('batch_update_status')
    || has_permission('export_csv') || has_permission('edit_cases')
    || has_permission('upload_files') || has_permission('upload_design_files') || has_permission('delete_files');

// ── تغییر وضعیت گروهی ──
// طراح‌ها هم باید بتوانند وضعیت گروهی را تغییر دهند (درخواست کاربر). اعتبارسنجیِ
// واقعی سمت سرور انجام می‌شود: batch_update_status.php با canUserSetStatus() فقط
// وضعیت‌های مجازِ طراح ([۹، ۱۰، ۲۰، ۲۱]) را می‌پذیرد و دسترسیِ هر کیس را با
// userCanViewCase بررسی می‌کند.
$canBatchUpdateStatus = has_permission('batch_update_status') || is_designer_user($user);
// تغییر وضعیتِ یک کیس با کلیک روی سلول وضعیت — همان مجوزهای batch_update_status.php
$canChangeSingleStatus = $canBatchUpdateStatus
    || has_permission('update_case_status') || has_permission('edit_cases') || is_admin();

// ── دستور کار و خروجی CSV ──────────────────────────────────────────
// پرینت دستور کار: مدیران (admin/branch_admin)، کارمندان شعبه (staff/secretary/technician)
// و طراح‌ها. (نقشِ طراح مجوزِ batch_print_labels/export_csv ندارد، پس صریحاً اضافه شده است.)
$canPrintWorkOrder = is_admin()
    || is_designer_user($user)
    || has_permission('batch_print_labels')
    || has_permission('export_csv')
    || has_permission('edit_cases')
    || in_array($user['role'] ?? '', ['staff', 'secretary', 'technician'], true);

// خروجی CSV: طراح هم بتواند استفاده کند (قبلاً فقط با مجوزِ export_csv فعال می‌شد).
$canExportCsv = has_permission('export_csv') || is_designer_user($user);
// طراحانِ قابل انتخاب برای «محول کردن طراحی»:
//   • مدیر/کارمند/… → همهٔ طراحان
//   • مدیر طراح/طراح → فقط خودش و زیرمجموعه‌اش (نامِ بقیهٔ طراح‌ها نباید دیده شود)
$designers = getAssignableDesigners($user);
// آیا این کاربر اصلاً اجازهٔ تغییرِ طراح دارد؟ (مدیر کل/شعبه/کارمند/منشی/تکنسین/مدیر طراح)
$canChangeDesigner = has_permission('edit_cases') || has_role('admin') || isDesignManagerUser($user);
$defaultDesigner = getDefaultDesigner();
$defaultDesignerId = $defaultDesigner ? (int) $defaultDesigner['id'] : 0;
$prices = getAllPrices();
// انواع اسکن‌بادی فعال — برای فیلدِ «نوع اسکن‌بادی» در خدماتی که requires_scan_body دارند.
$scanBodyTypesForCase = getScanBodyTypes();
// انواع فیکسچر فعال — برای فیلدِ «نوع فیکسچر» در خدماتی که requires_fixture_type دارند.
$fixtureTypesForCase = getFixtureTypes();
// At the very top, after require_once
date_default_timezone_set('Asia/Tehran');

// Default: 5 months ago
$defaultDateFromGregorian = date('Y-m-d', strtotime('-5 months'));
$defaultDateFromJalali = toJalaliDateFormatted($defaultDateFromGregorian);

// Filters
$filterDoctorId = !empty($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : 0;
$filterStatusId = !empty($_GET['status_id']) ? (int) $_GET['status_id'] : 0;
$filterDesignerId = !empty($_GET['designer_id']) ? (int) $_GET['designer_id'] : 0;
$filterServiceId = !empty($_GET['service_id']) ? (int) $_GET['service_id'] : 0;
$filterShade = trim((string) ($_GET['shade'] ?? ''));

// Parse date_from
if (!empty($_GET['date_from'])) {
    $filterDateFrom = parseJalaliToGregorian($_GET['date_from']);
    if ($filterDateFrom === '') {
        $filterDateFrom = $defaultDateFromGregorian;
    }
} else {
    $filterDateFrom = $defaultDateFromGregorian;
}

// Parse date_to
// Set date_to to today if not provided
if (empty($_GET['date_to'])) {
    $filterDateTo = date('Y-m-d');
} else {
    $filterDateTo = parseJalaliToGregorian($_GET['date_to']);
    if ($filterDateTo === '') $filterDateTo = date('Y-m-d');
}

// When creating a SUB-CASE (?add_sub=PARENT_ID) we prefill the new case's form
// from the parent case to save the user's time.
$addSubParent = null;
if (!empty($_GET['add_sub'])) {
    $ps = db()->prepare('SELECT c.*, p.title AS service_title FROM cases c LEFT JOIN site_prices p ON c.service_id = p.id WHERE c.id = ?');
    $ps->execute([(int) $_GET['add_sub']]);
    $addSubParent = $ps->fetch();
    if ($addSubParent) {
        $addSubParent['received_date_jalali'] = toJalaliDateFormatted($addSubParent['received_date'] ?? date('Y-m-d'));
    }
}

panel_layout_start('مدیریت کیس‌ها');

?>
<div style="margin-bottom: 18px; display: flex; gap: 10px; flex-wrap: wrap; justify-content: space-between; align-items: center;">
    <div>
        <a class="btn" href="cases.php">لیست کیس‌ها</a>
        <?php if (has_permission('create_cases')): ?>
            <a id="add-case-btn" class="btn" href="#" style="background: #0F172A; color: #fff;">افزودن کیس جدید</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($designerSummary):
    $dsOverdueCases = (int) ($designerSummary['overdue_cases'] ?? 0);
    $dsOverdueUnits = (int) ($designerSummary['overdue_units'] ?? 0);
    $dsOverdueHours = (int) round((float) ($designerSummary['overdue_hours'] ?? 0));
?>
<div class="form-card" style="margin:0 0 10px; display:flex; gap:10px; flex-wrap:wrap; align-items:center; background:#fff7f7; border:1px solid #fecaca;">
    <strong style="color:#991b1b;">⏱ برنامهٔ طراحی من:</strong>
    <span style="background:#fee2e2; color:#991b1b; border-radius:999px; padding:3px 10px; font-size:.84rem; font-weight:700;">عقب‌مانده: <?= toPersianDigits((string) $dsOverdueCases) ?> کیس</span>
    <span style="background:#fee2e2; color:#991b1b; border-radius:999px; padding:3px 10px; font-size:.84rem; font-weight:700;">مجموع واحدهای عقب‌مانده: <?= toPersianDigits((string) $dsOverdueUnits) ?></span>
    <span style="background:#fee2e2; color:#991b1b; border-radius:999px; padding:3px 10px; font-size:.84rem; font-weight:700;">مجموع ساعات تأخیر: <?= toPersianDigits((string) $dsOverdueHours) ?> ساعت</span>
    <a href="cases.php?overdue=1" class="btn" style="background:#991b1b; color:#fff; padding:4px 10px; font-size:.8rem;">مشاهدهٔ عقب‌مانده‌ها</a>
    <a href="design_delays.php" class="btn" style="background:#6d28d9; color:#fff; padding:4px 10px; font-size:.8rem;">⏱ گزارش تأخیر طراحی</a>
</div>
<?php endif; ?>

<!--
  نوار ابزار جدول کیس‌ها:
  این نوار با JS به داخلِ کانتینر DataTables منتقل می‌شود؛ دقیقاً بعد از کادر جست‌وجو
  و بلافاصله قبل از جدول. پنل‌های SearchPanes هم در #searchpanes-host (بالای دکمه‌ها)
  ظاهر/ناپدید می‌شوند. نتیجه: برای فیلتر/پرینت/دانلود نیازی به بالا و پایین رفتن نیست.
-->
<div id="cases-action-bar" class="form-card" style="margin:0 0 10px;">
    <style>
        #searchpanes-host{ display:none; }
        #searchpanes-host.is-open:not(:empty){ display:block; margin-bottom:10px; padding-bottom:8px; border-bottom:1px solid #e5e7eb; }
        #cases-action-bar .dtsp-panesContainer{ margin-bottom:0; }
    </style>
    <!-- پنل‌های SearchPanes اینجا (بالای ردیف دکمه‌ها) ظاهر و ناپدید می‌شوند -->
    <div id="searchpanes-host"></div>

    <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center; justify-content: space-between;">
        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <button type="button" id="toggle-filters-btn" class="btn" style="background: #0891b2; color: #fff;" onclick="toggleFilters()">🔍 فیلترها</button>
            <?php if (has_permission('batch_print_labels')): ?>
            <button type="button" id="print-labels-btn" class="btn" style="background: #059669; color: #fff;" onclick="printSelectedLabels()">🖨 پرینت برچسب</button>
            <?php endif; ?>
            <?php // ── دستور کار: مثل پرینت برچسب، ولی هر کیس یک برگهٔ کامل A4 ──
            // برای مدیران شعب، کارمندان شعبه و طراح‌ها. ?>
            <?php if ($canPrintWorkOrder): ?>
            <button type="button" id="print-work-orders-btn" class="btn" style="background: #0369a1; color: #fff;" onclick="printSelectedWorkOrders()" title="پرینت دستور کار — هر کیس یک برگهٔ کامل A4 با توضیحات کیس">📋 پرینت دستور کار</button>
            <?php endif; ?>
            <?php if ($canBatchUpdateStatus): ?>
            <button type="button" id="batch-status-btn" class="btn" style="background: #7c3aed; color: #fff;" onclick="openBatchStatusModal()">📋 تغییر وضعیت گروهی</button>
            <?php endif; ?>
            <?php if ($canExportCsv): ?>
            <button type="button" id="export-csv-btn" class="btn" style="background: #0891b2; color: #fff;" onclick="exportSelectedCSV()">📥 خروجی CSV</button>
            <?php endif; ?>
            <?php if ($canChangeDesigner): ?>
            <button type="button" id="change-designer-btn" class="btn" style="background: #d97706; color: #fff;" onclick="openChangeDesignerModal()">🔁 تغییر طراح</button>
            <?php endif; ?>
            <?php if (has_permission('edit_cases') || has_role('admin')): ?>
            <button type="button" id="download-designs-btn" class="btn" style="background: #0F172A; color: #fff;" onclick="downloadDesignFiles()" title="دانلود فایل‌های RAR طراحی که طراح کیس‌ها آپلود کرده است">⬇ دانلود طراحی‌ها</button>
            <?php endif; ?>
            <?php if (has_permission('edit_cases') || has_role('admin') || has_role('designer') || in_array($user['role'] ?? '', ['outsource_lab','partner_lab','customer_lab','lab'])): ?>
            <button type="button" id="download-files-btn" class="btn" style="background: #0F172A; color: #fff;" onclick="downloadCaseFiles()" title="دانلود هم‌زمان فایل‌های خام (اسکن) کیس‌های انتخاب‌شده — فایل‌های طراحی از دکمه‌ی «دانلود طراحی‌ها» دانلود می‌شوند">⬇ دانلود فایل‌های خام</button>
            <?php endif; ?>
            <button type="button" id="toggle-delivered-btn" class="btn" style="background:#64748b; color:#fff;" onclick="toggleDelivered()">🙈 نمایش تحویل‌شده‌ها</button>
            <?php // کیس‌هایی که برچسبشان هنوز چاپ نشده (label_printed_at خالی است) — طراح به این فیلتر نیازی ندارد ?>
            <?php if (!is_designer_user($user)): ?>
            <button type="button" id="toggle-unprinted-btn" class="btn" style="background:#ea580c; color:#fff;" onclick="toggleUnprintedLabels()" title="فقط کیس‌هایی که برچسبشان هنوز چاپ نشده است">🏷 برچسب‌نشده‌ها</button>
            <?php endif; ?>
            <?php // کیس‌هایی که برای آن‌ها «درخواست کست از طراح» ثبت شده است ?>
            <button type="button" id="toggle-cast-btn" class="btn" style="background:#7c3aed; color:#fff;" onclick="toggleCastRequested()" title="فقط کیس‌هایی که از طراح درخواست کست شده است">🦷 درخواست کست</button>
            <?php // کیس‌هایی که «فوری» علامت خورده‌اند (اولویتِ طراحی) ?>
            <button type="button" id="toggle-urgent-btn" class="btn" style="background:#dc2626; color:#fff;" onclick="toggleUrgent()" title="فقط کیس‌های فوری (اولویتِ طراحی)">🔥 فوری‌ها</button>
            <?php // فیلتر «عقب‌مانده‌های طراحی»: مهلت ۴۸/۷۲ ساعته (با احتساب پنجرهٔ ۷-۱۶ و تعطیلات) گذشته و طراحی نهایی نیامده ?>
            <button type="button" id="toggle-overdue-btn" class="btn" style="background:#991b1b; color:#fff;" onclick="toggleOverdue()" title="فقط کیس‌هایی که مهلت طراحی (۴۸ یا ۷۲ ساعته، بدون جمعه و تعطیلات) آن‌ها گذشته و طراحی نهایی هنوز آپلود نشده است">⏰ عقب‌مانده‌های طراحی</button>
            <?php // فیلتر «اسکن شد یا وضعیت غیرعادی» ?>
            <button type="button" id="toggle-scan-abnormal-btn" class="btn" style="background:#0891b2; color:#fff;" onclick="toggleScanAbnormal()" title="فقط کیس‌های با وضعیت «اسکن شد» یا وضعیت غیرعادی">🧪 اسکن‌شد / غیرعادی</button>
            <?php if (!$isDesigner): ?>
            <?php // کیس‌هایی که به هیچ فاکتوری اضافه نشده‌اند (پزشک/کلینیک/طراح/برون‌سپاری/طلب شعبه) ?>
            <button type="button" id="uninvoiced-btn" class="btn" style="background:#0d9488; color:#fff;" onclick="toggleUninvoiced()" title="فقط کیس‌هایی که در هیچ فاکتوری نیامده‌اند">🧾 فاکتورنشده‌ها</button>
            <?php endif; ?>
            <label style="display:flex; align-items:center; gap:6px; font-size:0.85rem; margin:0;">
                نمایش وضعیت:
                <select id="status-display-mode" style="padding:4px 6px; border:1px solid #d1d5db; border-radius:6px;">
                    <option value="full">عدد + آیکون + متن</option>
                    <option value="icon_text">آیکون + متن</option>
                    <option value="icon">فقط آیکون</option>
                    <option value="text">فقط متن</option>
                </select>
            </label>
        </div>
    </div>
    <div id="filters-area" style="display:none;">
        <form id="date-filter-form" style="display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; border-top:1px solid #e5e7eb; padding-top:12px; margin-top:10px;">
            <div class="form-group" style="margin:0; min-width:150px;">
                <label for="date_from">از تاریخ دریافت</label>
                <input type="text" id="date_from" name="date_from" value="<?= htmlspecialchars($filterDateFrom ? toJalaliDateFormatted($filterDateFrom) : '') ?>" placeholder="۱۴۰۳/۰۱/۰۱" style="cursor:pointer;">
            </div>
            <div class="form-group" style="margin:0; min-width:150px;">
                <label for="date_to">تا تاریخ دریافت</label>
                <input type="text" id="date_to" name="date_to" value="<?= htmlspecialchars($filterDateTo ? toJalaliDateFormatted($filterDateTo) : '') ?>" placeholder="۱۴۰۳/۰۱/۰۱" style="cursor:pointer;">
            </div>
            <?php // فیلتر کلینیک: پزشکی که در چند کلینیک کار می‌کند → کارهای هر کلینیک جدا دیده شود ?>
            <div class="form-group" style="margin:0; min-width:180px;">
                <label for="clinic_filter">کلینیک</label>
                <select id="clinic_filter" name="clinic_id">
                    <option value="">همهٔ کلینیک‌ها</option>
                    <option value="0" <?= (string) ($_GET['clinic_id'] ?? '') === '0' ? 'selected' : '' ?>>بدون کلینیک</option>
                    <?php foreach (getAllClinics() as $cl): ?>
                        <option value="<?= (int) $cl['id'] ?>" <?= (int) ($_GET['clinic_id'] ?? 0) === (int) $cl['id'] ? 'selected' : '' ?>><?= htmlspecialchars($cl['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php // فیلتر کست: کیس‌هایی که برایشان «درخواست کست از طراح» ثبت شده (یا نشده) ?>
            <div class="form-group" style="margin:0; min-width:190px;">
                <label for="cast_filter">درخواست کست</label>
                <select id="cast_filter" name="cast_requested">
                    <option value="">همهٔ کیس‌ها</option>
                    <option value="1" <?= (string) ($_GET['cast_requested'] ?? '') === '1' ? 'selected' : '' ?>>فقط دارای درخواست کست</option>
                    <option value="0" <?= (string) ($_GET['cast_requested'] ?? '') === '0' ? 'selected' : '' ?>>فقط بدون درخواست کست</option>
                </select>
            </div>
            <button type="submit" class="btn" style="background:#0F172A; color:#fff;">اعمال بازه تاریخ</button>
            <button type="button" id="clear-date-filter" class="btn" style="background:#E5E7EB; color:#0F172A;">پاک کردن بازه</button>
        </form>
    </div>

    <div style="margin-top:10px;">
        <p style="margin:0 0 4px; font-weight: 700;">تعداد کیس‌ها: <span id="cases-count">—</span>
            <span id="uninvoiced-hint" style="display:none; font-weight:400; font-size:12px; color:#0d9488;">🧾 حالت «فاکتورنشده» فعال است — فیلترهای تاریخ/وضعیت/جستجو هم اعمال می‌شوند.</span>
        </p>
        <p style="margin:0 0 4px; font-weight: 700;">تعداد واحد: <span id="cases-qty-sum">—</span>
            <span style="font-weight:400; font-size:12px; color:#525252;">(مجموع تعداد واحدِ کیس‌های قابل مشاهده در جدول — با هر تغییر فیلتر/جستجو به‌روز می‌شود)</span>
        </p>
        <p style="margin:0 0 2px; font-size: 12px; color: #166534;">🟩 شماره کیس سبز = برچسب این کیس قبلاً چاپ شده است.
            <span id="unprinted-hint" style="display:none; color:#c2410c; font-weight:700;">🏷 حالت «برچسب‌نشده» فعال است — فقط کیس‌هایی که شماره‌شان سبز نیست.</span>
        </p>
        <p style="margin:0; font-size: 12px; color: #525252;">🟦 «خام» و 🟪 «طراحی» در ستون فایل‌ها = فایل(های) خام یا طراحی این کیس قبلاً دانلود شده‌اند.</p>
    </div>
</div>

<style>
    /* ── سلول انتخاب (چک‌باکس) کیس‌ها ──
       کل سلول یک <label> است، پس کلیک/لمس هر جای سلول ⇢ انتخاب می‌شود
       (قبلاً باید دقیقاً روی خودِ مربع کوچک کلیک می‌شد). */
    #cases-table .case-cb-col,
    #cases-table .case-cb-cell{ text-align:center; padding:0 !important; }
    #cases-table .case-cb-col{ width:48px; }
    .case-cb-wrap{ display:flex; align-items:center; justify-content:center; width:100%; min-width:48px; min-height:40px; margin:0; cursor:pointer; user-select:none; -webkit-tap-highlight-color:transparent; }
    .case-cb-wrap input[type="checkbox"]{ width:20px; height:20px; margin:0; cursor:pointer; accent-color:#0F172A; }
    /* ناحیهٔ لمسی بزرگ‌تر روی صفحه‌های لمسی/موبایل */
    @media (max-width:900px), (pointer:coarse){
        .case-cb-wrap{ min-height:48px; min-width:54px; }
        .case-cb-wrap input[type="checkbox"]{ width:25px; height:25px; }
    }
    /* ردیف انتخاب‌شده مشخص‌تر دیده شود */
    #cases-table tbody tr:has(.case-select-cb:checked) td{ background:#eff6ff; }
</style>

<table id="cases-table" class="display" style="width:100%">
    <thead>
    <tr>
        <th class="case-cb-col"><label class="case-cb-wrap" title="انتخاب/لغو انتخاب همهٔ ردیف‌های این صفحه"><input type="checkbox" id="select-all-cases" onchange="toggleAllCases(this.checked)"></label></th>
        <th>Case ID</th>
        <th>پزشک</th>
        <th>کلینیک</th>
        <th>طراح</th>
        <th>بیمار</th>
        <th>خدمت</th>
        <th>مکان</th>
        <th>سایه</th>
        <th>قیمت</th>
        <th>وضعیت</th>
        <th>تاریخ دریافت</th>
        <th>فاکتور</th>
        <th>لابراتوار</th>
        <th>فایل‌ها</th>
        <th>شماره قبض</th>
        <th>عملیات</th>
        <th style="display:none;">وضعیت (متن)</th>
    </tr>
    </thead>
    <tbody></tbody>
</table>

<?php
// ── فرمِ مشترکِ کیس (includes/case_form.php) ─────────────────────────────
// مارک‌آپ/پیش‌فرض‌ها یک منبع دارند و با فرمِ ویرایشِ صفحهٔ مشاهدهٔ کیس مشترک است.
require_once __DIR__ . '/../includes/case_form.php';
$caseFormCtx = caseFormContextForCurrentUser([
    'mode'              => 'create',
    'csrf_token'        => $csrf_token,
    'showFiles'         => true,
    'showSubcaseButton' => true,
]);
?>
<?php /* ⚠️ بلوک قدیمیِ فرم — غیرفعال. منبع رسمی: includes/case_form.php (تکمیل مهاجرت: حذف این بلوک) */ ?>
<?php if (false): ?>
<!-- Modal for add/edit case (old markup) -->
<div id="case-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="max-width:1100px; margin:auto;">
        <h3 id="case-modal-title">افزودن کیس جدید</h3>
        <form id="case-form" method="post">
            <style>
                /* جعبهٔ پیام/خطای ذخیرهٔ کیس — خطاهای سرور باید واضح و کپی‌پذیر دیده شوند */
                #case-form-error{ display:none; margin:0 0 12px; padding:10px 12px; border:1px solid #fca5a5; background:#fef2f2; color:#991b1b; border-radius:8px; font-size:0.9rem; line-height:1.9; }
                #case-form-error ul{ margin:6px 0 0; padding-inline-start:18px; }
                #case-form-error li{ margin:2px 0; }
            </style>
            <div id="case-form-error" role="alert" aria-live="polite"></div>
            <input type="hidden" name="id" id="case-id">
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <input type="hidden" name="parent_id" id="case-parent-id" value="">
            <div class="grid" style="grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:10px;">
                <?php if ($isDoctor): ?>
                <input type="hidden" id="case-type" name="case_type" value="doctor">
                <input type="hidden" id="case-doctor-id" name="doctor_id" value="<?= (int) $user['id'] ?>">
                <div class="form-group">
                    <label>پزشک</label>
                    <input type="text" value="<?= htmlspecialchars($user['full_name'] ?? '') ?>" disabled style="background:#f3f4f6;">
                </div>
                <?php else: ?>
                <div class="form-group">
                    <label for="case-type"><?= field_icon('tags') ?> نوع کیس</label>
                    <select id="case-type" name="case_type" onchange="toggleCaseType(this.value)">
                        <option value="doctor">کیس دکتر</option>
                        <option value="lab_in">کار از لابراتوار همکار</option>
                        <option value="lab_out">برونسپاری به لابراتوار</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="case-doctor-id"><?= field_icon('user-doctor') ?> پزشک</label>
                    <select id="case-doctor-id" name="doctor_id">
                        <option value="">انتخاب...</option>
                        <?php foreach ($doctors as $doctor): ?>
                        <option value="<?= $doctor['id'] ?>"><?= htmlspecialchars($doctor['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <?php if (!$isExternalViewer): ?>
                <div class="form-group" id="lab-group" style="display:none;">
                    <label for="case-lab-id" id="lab-label"><?= field_icon('flask') ?> لابراتوار</label>
                    <select id="case-lab-id" name="lab_id">
                        <option value="">انتخاب لابراتوار...</option>
                        <?php $allLabs = getOutsourceLabOptions(); foreach ($allLabs as $lab): ?>
                        <option value="<?= $lab['id'] ?>" data-role="<?= $lab['role'] ?>"><?= htmlspecialchars($lab['full_name']) ?><?= !empty($lab['branch_name']) ? ' (' . htmlspecialchars($lab['branch_name']) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <?php if (!$isExternalViewer || $isDoctor): ?>
                <div class="form-group" id="designer-group">
                    <label for="case-designer-id"><?= field_icon('compass-drafting') ?> طراح<?= $isExternalViewer ? ' (پیش‌فرض)' : '' ?></label>
                    <select id="case-designer-id" name="designer_id">
                        <?php // برای کاربران بیرونی/پزشک گزینهٔ «بدون طراح» نمایش داده نمی‌شود تا
                        // همیشه «طراح پیش‌فرض» انتخاب باشد. همچنین نامِ واقعیِ طراح نباید دیده
                        // شود؛ پس برچسبِ گزینه فقط «طراح پیش‌فرض» است (نه full_name طراح). ?>
                        <?php if (!$isExternalViewer): ?>
                        <option value="">بدون طراح</option>
                        <?php endif; ?>
                        <?php if ($isExternalViewer): ?>
                            <?php $defDes = getDefaultDesigner(); if ($defDes): ?>
                                <option value="<?= (int) $defDes['id'] ?>" selected>طراح پیش‌فرض</option>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php $caseModalDesigners = $designers; foreach ($caseModalDesigners as $des): ?>
                            <option value="<?= $des['id'] ?>" <?= (int) $des['id'] === $defaultDesignerId ? 'selected' : '' ?>><?= htmlspecialchars($des['full_name']) ?><?= !empty($des['is_default_designer']) ? ' (پیش‌فرض)' : '' ?><?= !empty($des['is_design_manager']) ? ' (مدیر طراح)' : '' ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                    <small id="case-design-note" style="display:none; color:#0369a1; background:#e0f2fe; border-radius:6px; padding:4px 8px; margin-top:6px;"></small>
                </div>
                <?php endif; ?>
                <?php
                // کلینیکِ کیس: پزشک فقط کلینیک‌های خودش را می‌بیند، بقیه همهٔ کلینیک‌ها را.
                // با انتخاب پزشک، کلینیکِ اصلیِ او به‌صورت خودکار پیشنهاد می‌شود (JS).
                $allClinicsForCase = getAllClinics();
                $myClinicIds = [];
                if ($isDoctor) {
                    $myClinicIds = getUserClinicIds((int) $user['id']);
                    $modalClinics = array_values(array_filter($allClinicsForCase, function ($c) use ($myClinicIds) {
                        return in_array((int) $c['id'], $myClinicIds, true);
                    }));
                } else {
                    $modalClinics = $allClinicsForCase;
                }
                $caseClinicDefault = (int) ($myClinicIds[0] ?? 0);
                if ($caseClinicDefault <= 0) {
                    $pst = db()->prepare('SELECT clinic_id FROM users WHERE id = ? LIMIT 1');
                    $pst->execute([(int) ($user['id'] ?? 0)]);
                    $caseClinicDefault = (int) $pst->fetchColumn();
                }
                ?>
                <div class="form-group" id="case-clinic-group">
                    <label for="case-clinic-id"><?= field_icon('hospital') ?> کلینیک</label>
                    <select id="case-clinic-id" name="clinic_id">
                        <option value="">بدون کلینیک</option>
                        <?php foreach ($modalClinics as $cl): ?>
                        <option value="<?= (int) $cl['id'] ?>"<?= (int) $cl['id'] === $caseClinicDefault ? ' selected' : '' ?>><?= htmlspecialchars($cl['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (!$isDoctor && !$isExternalViewer): ?>
                <div class="form-group" id="side-outsource-group" style="grid-column:1/-1; border:1px solid #bbf7d0; border-radius:8px; overflow:hidden; padding:0;">
                    <button type="button" id="side-outsource-toggle" class="btn" style="width:100%; background:#f0fdf4; color:#15803d; border:none; border-radius:0; text-align:right; display:flex; justify-content:space-between; align-items:center; padding:11px 14px; font-weight:700; cursor:pointer;">
                        <span>🔄 برون‌سپاری جانبی (بدهی به لابراتوار)</span>
                        <span class="side-outsource-caret" style="font-size:0.8rem;">▾</span>
                    </button>
                    <div id="side-outsource-body" style="display:none; background:#f0fdf4; padding:12px;">
                        <small style="display:block; color:#525252; margin:0 0 8px;">اگر بخشی از این کیس توسط لابراتوار همکار/برون‌سپاری/مشتری انجام شود (مثلاً ۵ واحد روکش کار خودتان است ولی پرینت کست یک فک را لابراتوار دیگر انجام می‌دهد)، این‌جا مشخص کنید تا در فاکتور مخارج همان لابراتوار لحاظ شود.</small>
                        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:flex-end;">
                            <div style="flex:1; min-width:150px;">
                                <label for="case-outsourced-lab"><?= field_icon('flask') ?> لابراتوار (گیرنده بخشی از کار)</label>
                                <select id="case-outsourced-lab" name="outsourced_lab_id">
                                    <option value="">ندارد</option>
                                    <?php foreach ($allLabs as $lab): ?>
                                    <option value="<?= $lab['id'] ?>"><?= htmlspecialchars($lab['full_name']) ?><?= !empty($lab['branch_name']) ? ' (' . htmlspecialchars($lab['branch_name']) . ')' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div style="flex:1; min-width:150px;">
                                <label for="case-outsourced-service"><?= field_icon('tooth') ?> خدمت برون‌سپاری‌شده</label>
                                <select id="case-outsourced-service" name="outsourced_service_id">
                                    <option value="">انتخاب...</option>
                                    <?php foreach ($prices as $price): ?>
                                    <option value="<?= $price['id'] ?>"><?= htmlspecialchars($price['title']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div style="width:110px;">
                                <label for="case-outsourced-qty"><?= field_icon('hashtag') ?> تعداد برون‌سپاری</label>
                                <input type="number" id="case-outsourced-qty" name="outsourced_qty" min="0" step="1" value="0">
                            </div>
                            <div style="width:130px;">
                                <label for="case-outsourced-rate"><?= field_icon('money') ?> نرخ (تومان)</label>
                                <input type="number" id="case-outsourced-rate" name="outsourced_rate" min="0" step="1" placeholder="خودکار از نرخ‌ها">
                            </div>
                        </div>
                        <small style="display:block; color:#525252; margin-top:6px;">با انتخاب لابراتوار و خدمت، نرخ اختصاصی آن‌ها به‌صورت خودکار وارد می‌شود. اگر نرخی ثبت نشده باشد، می‌توانید به‌صورت دستی وارد کنید.</small>
                    </div>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="case-patient-name"><?= field_icon('user') ?> نام بیمار</label>
                    <input id="case-patient-name" name="patient_name" required>
                </div>
                <?php if (!$isDoctor): ?>
                <div class="form-group">
                    <label for="case-receipt-number"><?= field_icon('receipt') ?> شماره قبض</label>
                    <input type="number" id="case-receipt-number" name="receipt_number" min="0" placeholder="مثلاً 01020">
                </div>
                <?php endif; ?>
                <?php // ── بخش ۲: خدمت و مشخصات فنی ── ?>
                <div class="form-section-title"><?= field_icon('tooth') ?> خدمت و مشخصات فنی</div>
                <div class="form-group">
                    <label for="case-service-id"><?= field_icon('tooth') ?> خدمت</label>
                    <select id="case-service-id" name="service_id">
                        <option value="">انتخاب...</option>
                        <?php $prices = getAllPrices(); foreach ($prices as $price): ?>
                        <option value="<?= $price['id'] ?>"><?= htmlspecialchars($price['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($scanBodyTypesForCase): ?>
                <div class="form-group" id="case-scan-body-group" style="display:none;">
                    <label for="case-scan-body-type"><?= field_icon('cubes') ?> نوع اسکن‌بادی</label>
                    <select id="case-scan-body-type" name="scan_body_type_id">
                        <option value="">انتخاب...</option>
                        <?php foreach ($scanBodyTypesForCase as $bt): ?>
                            <option value="<?= (int) $bt['id'] ?>"><?= htmlspecialchars((string) $bt['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" id="case-connection-group" style="display:none;">
                    <label for="case-connection-type"><?= field_icon('screwdriver') ?> نوع اتصال</label>
                    <select id="case-connection-type" name="connection_type">
                        <option value="">انتخاب...</option>
                        <?php foreach (connectionTypes() as $ck => $ct): ?>
                            <option value="<?= htmlspecialchars($ck) ?>"><?= htmlspecialchars($ct['fa']) ?> (<?= htmlspecialchars($ct['en']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <?php if ($fixtureTypesForCase): ?>
                <div class="form-group" id="case-fixture-group" style="display:none;">
                    <label for="case-fixture-type"><?= field_icon('screwdriver') ?> نوع فیکسچر</label>
                    <select id="case-fixture-type" name="fixture_type_id">
                        <option value="">انتخاب...</option>
                        <?php foreach ($fixtureTypesForCase as $ft): ?>
                            <option value="<?= (int) $ft['id'] ?>"><?= htmlspecialchars((string) $ft['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="case-location-type"><?= field_icon('map-location') ?> مکان</label>
                    <select id="case-location-type" name="location_type">
                        <option value="">انتخاب...</option>
                        <option value="teeth">دندان</option>
                        <option value="upper">فک بالا</option>
                        <option value="lower">فک پایین</option>
                        <option value="both">هر دو</option>
                    </select>
                </div>
                <div class="form-group" style="grid-column:1/-1;">
                    <label>سایه (رنگ استاندارد)</label>
                    <div class="shade-picker" data-target="#case-shade">
                        <input type="hidden" id="case-shade" name="shade" value="">
                        <div class="shade-groups">
                            <?php foreach (caseShadeGroups() as $shGroup => $shRow): ?>
                                <div class="shade-group" aria-label="<?= htmlspecialchars($shGroup) ?>">
                                    <?php foreach ($shRow as $shCode => $shHex): ?>
                                        <button type="button" class="shade-swatch" data-shade="<?= htmlspecialchars($shCode) ?>" style="--sw:<?= $shHex ?>" title="<?= htmlspecialchars($shCode) ?>"><span class="shade-code"><?= htmlspecialchars($shCode) ?></span></button>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="shade-group">
                                <button type="button" class="shade-swatch shade-clear" data-shade="" title="بدون سایه"><span class="shade-code">—</span></button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="form-group" style="grid-column:1/-1;">
                    <label for="case-teeth-picker">دندان</label>
                    <div id="case-teeth-picker" class="case-teeth-picker" aria-label="انتخاب دندان‌ها"></div>
                    <input type="hidden" id="case-teeth" name="teeth" value="">
                </div>
                <div class="form-group">
                    <label for="case-quantity"><?= field_icon('hashtag') ?> تعداد <small id="case-qty-hint" style="color:#64748b; font-weight:400;">(خودکار)</small></label>
                    <input type="number" id="case-quantity" name="quantity" value="1" readonly style="background:#f3f4f6; cursor:not-allowed;">
                </div>
                <?php // ── بخش ۳: قیمت‌گذاری و تاریخ ── ?>
                <div class="form-section-title"><?= field_icon('money') ?> قیمت‌گذاری و تاریخ</div>
                <?php if ($isDoctor): ?>
                <input type="hidden" id="case-unit-price" name="unit_price" step="1">
                <?php else: ?>
                <div class="form-group">
                    <label for="case-unit-price"><?= field_icon('money') ?> فی (تومان)</label>
                    <input type="number" id="case-unit-price" name="unit_price" step="1">
                    <small id="case-price-note" style="display:none; color:#0369a1; background:#e0f2fe; border-radius:6px; padding:4px 8px; margin-top:6px; line-height:1.9;"></small>
                </div>
                <?php if (!$isExternalViewer): ?>
                <div class="form-group" id="case-design-fee-group">
                    <label for="case-design-fee"><?= field_icon('pen-ruler') ?> فی طراحی (تومان)</label>
                    <input type="number" id="case-design-fee" name="design_fee" step="1" min="0" value="0">
                    <small id="case-design-fee-note" style="display:none; color:#b45309; background:#fffbeb; border-radius:6px; padding:4px 8px; margin-top:6px;"></small>
                </div>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($isDoctor): ?>
                <input type="hidden" id="case-received-date" name="received_date" value="<?= htmlspecialchars(toJalaliDateFormatted(date('Y-m-d'))) ?>">
                <?php else: ?>
                <div class="form-group">
                    <label for="case-received-date"><?= field_icon('calendar-days') ?> تاریخ دریافت</label>
                    <input type="text" id="case-received-date" name="received_date" placeholder="۱۴۰۳/۰۱/۰۱" style="cursor:pointer;">
                </div>
                <?php endif; ?>
                <?php // ── درخواست کست از طراح ──
                // کیس‌هایی که برای طراحی به «کست/مدل» نیاز دارند؛ طراح در لیست کیس‌ها
                // نشان «کست» می‌بیند و می‌تواند فقط کیس‌های درخواست‌کست‌دار را فیلتر کند.
                // کاربران بیرونی (پزشک/کلینیک/لابراتوار) این فیلد را نمی‌بینند. ?>
                <?php if (!$isExternalViewer || $isDoctor): ?>
                <div class="form-group" id="case-cast-group" style="grid-column:1/-1; border:1px solid #ddd6fe; border-radius:8px; background:#faf5ff; padding:10px 12px;">
                    <?php // ⚠️ ورودیِ پنهانِ «۰» قبل از چک‌باکس: اگر کاربر تیک را بردارد،
                    // مرورگر هیچ مقداری نمی‌فرستد و سرور «فیلد نبوده» را «تغییر نده» تفسیر
                    // می‌کند. با این ورودی، مقدار همیشه ارسال می‌شود (۰ = لغو درخواست). ?>
                    <input type="hidden" name="case_cast_requested" value="0">
                    <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer; font-weight:700; color:#5b21b6; margin:0;">
                        <input type="checkbox" id="case-cast-requested" name="case_cast_requested" value="1" style="width:auto; margin-top:3px;">
                        <span>
                            🦷 درخواست کست از طراح
                            <small style="display:block; font-weight:400; color:#6b7280; margin-top:2px;">
                                اگر این کیس به کست/مدل نیاز دارد آن را تیک بزنید؛ طراحِ کیس در لیست کیس‌ها نشان «کست» می‌بیند و اعلان دریافت می‌کند.
                            </small>
                        </span>
                    </label>
                </div>
                <?php endif; ?>
                <?php // ── فوری (اولویتِ طراحی) ──
                // کیسِ فوری با نشانِ 🔥 در ستونِ اولِ جدول و در صفحهٔ کیس دیده می‌شود؛
                // طراح از همان نشان متوجه می‌شود این کار باید اول انجام شود.
                // کاربران بیرونی (پزشک/کلینیک/لابراتوار) این فیلد را نمی‌بینند. ?>
                <?php if (!$isExternalViewer || $isDoctor): ?>
                <div class="form-group" id="case-urgent-group" style="grid-column:1/-1; border:1px solid #fecaca; border-radius:8px; background:#fff1f2; padding:10px 12px;">
                    <?php // ورودیِ پنهانِ «۰» قبل از چک‌باکس تا برداشتنِ تیک هم به سرور برسد (۰ = لغو فوریت) ?>
                    <input type="hidden" name="is_urgent" value="0">
                    <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer; font-weight:700; color:#b91c1c; margin:0;">
                        <input type="checkbox" id="case-urgent" name="is_urgent" value="1" style="width:auto; margin-top:3px;">
                        <span>
                            🔥 فوری
                            <small style="display:block; font-weight:400; color:#6b7280; margin-top:2px;">
                                این کیس در اولویتِ طراحی قرار می‌گیرد؛ طراح نشانِ «فوری» را در ستون اولِ لیست کیس‌ها و در صفحهٔ کیس می‌بیند.
                            </small>
                        </span>
                    </label>
                </div>
                <?php endif; ?>
                <?php if ($isDoctor): ?>
                <input type="hidden" id="case-status-id" name="status_id" value="1">
                <?php else: ?>
                <div class="form-group">
                    <label for="case-status-id"><?= field_icon('circle-info') ?> وضعیت</label>
                    <select id="case-status-id" name="status_id">
                        <option value="">انتخاب...</option>
                        <?php foreach ($statuses as $status): ?>
                        <?php if (!empty($allowedStatusIds) && !in_array((int)$status['id'], $allowedStatusIds, true)) continue; ?>
                        <option value="<?= $status['id'] ?>"><?= htmlspecialchars(visibleStatusName($status['name'], $user)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-group" style="grid-column:1/-1; margin-top:4px;">
                    <label for="case-description"><?= field_icon('comment-dots') ?> توضیحات</label>
                    <textarea id="case-description" name="description" rows="3"></textarea>
                </div>
                <?php if ($isDoctor || !$isExternalViewer): ?>
                <?php // ── بخش ۴: فایل‌های کیس ── ?>
                <div class="form-section-title"><?= field_icon('file-arrow-up') ?> فایل‌های کیس</div>
                <div class="form-group" style="grid-column:1/-1;">
                    <label><?= field_icon('file-arrow-up') ?> فایل‌های کیس <small style="color:#64748b; font-weight:400;">(اختیاری)</small></label>
                    <?php if ($isDoctor): ?>
                    <small style="display:block; color:#525252; margin:0 0 8px; line-height:1.8;">
                        فایل‌های اسکن را از این‌جا آپلود کنید (اسکن، عکس، فایل دستگاه).
                        اگر فایل اسکن بفرستید، وضعیت کیس <b>«اسکن شد»</b> ثبت می‌شود؛ در غیر این‌صورت همان «ثبت شد» می‌ماند.
                    </small>
                    <?php else: ?>
                    <small style="display:block; color:#525252; margin:0 0 8px; line-height:1.8;">
                        می‌توانید چند «گروه فایل» بسازید؛ برای هر گروه <b>نوع فایل</b>، <b>توضیحات</b> و <b>بسته‌بندی ZIP</b> را جداگانه تعیین کنید
                        (مثلاً یک گروه «طراحی نهایی» و یک گروه «عکس بیمار»).
                        <br>
                        <b>آپلود پوشه:</b> با دکمهٔ «📁 انتخاب پوشه» می‌توانید یک پوشه را با همهٔ محتویات و زیرپوشه‌هایش انتخاب کنید،
                        یا پوشه را با ماوس داخل کادر رها کنید. ساختار پوشه‌ها در فهرست فایل‌های کیس حفظ می‌شود.
                        اگر می‌خواهید همهٔ فایل‌های پوشه در یک فایل ZIP ذخیره شوند، تیکِ «ذخیره به‌صورت یک فایل ZIP» را خودتان بزنید
                        (به‌صورت پیش‌فرض خاموش است).
                    </small>
                    <?php endif; ?>
                    <div id="cf-groups"></div>
                    <button type="button" id="cf-add-group" class="btn" style="background:#f0fdf4; color:#15803d; border:1px solid #bbf7d0;">＋ افزودن گروه فایل دیگر</button>
                    <div id="cf-formats" style="margin-top:8px; font-size:.8rem; color:#64748b; line-height:1.8;">
                        فرمت‌های مجاز: <b>STL، PLY، XYZ، STP، STEP، OBJ، MTL، 3MF</b> (اسکن/مدل سه‌بعدی) ·
                        <b>matrix4، dentalProject، iftScan، constructionInfo، DCM، DICOM</b> (فایل دستگاهٔ اسکن) ·
                        <b>JPG، JPEG، PNG، GIF، WEBP، BMP</b> (تصویر) ·
                        <b>RAR، ZIP</b> (بایگانی) · <b>PDF</b> · <b>TXT، XML، JSON، HTML</b>
                    </div>
                    <div id="case-files-progress" style="display:none; margin-top:10px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; font-size:.82rem; color:#333; margin-bottom:4px;">
                            <span id="cf-progress-label">در حال آپلود...</span>
                            <span id="case-files-percent"></span>
                        </div>
                        <div style="background:#e5e7eb; border-radius:6px; overflow:hidden; height:16px;">
                            <div id="case-files-bar" style="width:0%; height:100%; background:#06B6D4; transition:width .2s;"></div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <div style="display:flex; gap:10px; margin-top:12px; justify-content:flex-end;">
                <button type="button" id="case-cancel" class="btn" style="background:#E5E7EB; color:#0F172A;">انصراف</button>
                <?php if (!empty($canCreateCases ?? has_permission('create_cases'))): ?>
                <button type="submit" id="case-save-and-sub" class="btn" style="background:#7C3AED; color:#fff; display:none;"
                        title="ذخیرهٔ این کیس، سپس باز شدنِ خودکار فرمِ کیس زیرمجموعه">➕ ذخیره و ایجاد کیس زیرمجموعه</button>
                <?php endif; ?>
                <button type="submit" id="case-save" class="btn" style="background:#06B6D4;">ذخیره</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal for add/edit case (منبع: includes/case_form.php) -->
<div id="case-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="max-width:1100px; margin:auto;">
        <h3 id="case-modal-title">افزودن کیس جدید</h3>
        <?= renderCaseForm($caseFormCtx) ?>
    </div>
</div>

<style>
    /* ── گروه‌های فایل کیس (drag & drop) ── */
    #cf-groups{ margin-bottom:6px; }
    .cf-group{ border:1px solid #dbe3ee; border-radius:10px; margin-bottom:10px; background:#fff; overflow:hidden; }
    .cf-group-head{ display:flex; align-items:center; gap:8px; padding:8px 10px; background:#f1f5f9; border-bottom:1px solid #e2e8f0; flex-wrap:wrap; }
    .cf-group-title{ font-weight:700; font-size:.85rem; color:#0f172a; }
    .cf-type{ flex:1 1 120px; min-width:0; }
    .cf-group-remove{ border:1px solid #fecaca; background:#fef2f2; color:#b91c1c; border-radius:6px; padding:3px 10px; cursor:pointer; font-size:.8rem; }
    .cf-dropzone{ border:2px dashed #cbd5e1; border-radius:8px; margin:10px; padding:18px 14px; text-align:center; cursor:pointer; background:#f8fafc; transition:border-color .15s, background .15s; }
    .cf-dropzone:hover{ border-color:#94a3b8; }
    .cf-dropzone.cf-drag{ border-color:#06B6D4; background:#ecfeff; }
    .cf-dz-hint{ display:flex; align-items:center; justify-content:center; gap:8px; color:#64748b; font-size:.88rem; }
    .cf-dz-files{ margin-top:8px; text-align:right; max-height:150px; overflow:auto; }
    .cf-file{ display:flex; align-items:center; gap:8px; background:#fff; border:1px solid #e2e8f0; border-radius:6px; padding:4px 8px; margin:4px 0; font-size:.8rem; }
    .cf-file-name{ flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; direction:ltr; text-align:left; }
    .cf-file-size{ color:#64748b; white-space:nowrap; }
    .cf-file-remove{ border:none; background:none; color:#dc2626; cursor:pointer; font-size:.9rem; line-height:1; padding:0 2px; }
    .cf-group-foot{ display:flex; gap:8px; align-items:center; padding:0 10px 12px; flex-wrap:wrap; }
    .cf-desc{ flex:1 1 180px; min-width:0; }
    .cf-zip-label{ display:flex; align-items:center; gap:5px; font-size:.82rem; font-weight:600; cursor:pointer; white-space:nowrap; color:#334155; }
    .cf-zip-label input{ width:auto; }
    /* ── آپلود پوشه ── */
    .cf-dz-actions{ display:flex; gap:8px; justify-content:center; flex-wrap:wrap; margin-top:6px; }
    .cf-pick-folder{ border:1px solid #bbf7d0; background:#f0fdf4; color:#15803d; border-radius:6px; padding:5px 12px; cursor:pointer; font-size:.82rem; font-family:inherit; font-weight:600; }
    .cf-pick-folder:hover{ background:#dcfce7; }
    .cf-file-path{ direction:ltr; text-align:left; color:#0e7490; font-size:.72rem; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:46%; flex:0 1 auto; }
    .cf-file-main{ display:flex; flex-direction:column; gap:1px; flex:1; min-width:0; }
    .cf-folder-badge{ background:#cffafe; color:#155e75; border-radius:5px; padding:0 5px; font-size:.72rem; white-space:nowrap; }
</style>

<script>
    /* ── گروه‌های فایل کیس: drag & drop + نوع/توضیح/زیپِ جداگانه برای هر گروه ── */
    (function () {
        'use strict';
        if (window.CaseFiles) return;
        var TYPE_OPTIONS = <?= json_encode(caseFileTypeConfig()['options'], JSON_UNESCAPED_UNICODE) ?>;
        var TYPE_DEFAULT = <?= json_encode(caseFileTypeDefault($user)) ?>;
        var ALLOWED = ['stl', 'ply', 'xyz', 'stp', 'step', 'obj', 'mtl', '3mf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'rar', 'zip', 'pdf',
            'matrix4', 'dentalproject', 'iftscan', 'constructioninfo', 'dcm', 'dicom', 'txt', 'xml', 'json', 'html', 'htm'];
        var ACCEPT = '.' + ALLOWED.join(',.');
        var host = document.getElementById('cf-groups');
        var groups = [];
        function fa(n) { return String(n).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[+d]; }); }
        function fmtSize(bytes) {
            if (!(bytes > 0)) return '۰';
            var u = ['B', 'KB', 'MB', 'GB'];
            var i = Math.min(u.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
            var n = bytes / Math.pow(1024, i);
            return (i === 0 || n >= 10 ? Math.round(n) : n.toFixed(1)) + ' ' + u[i];
        }
        function validExt(name) { return ALLOWED.indexOf((name.split('.').pop() || '').toLowerCase()) !== -1; }
        function renumber() { groups.forEach(function (g, i) { var t = g.querySelector('.cf-group-title'); if (t) t.textContent = 'گروه ' + fa(i + 1); }); }
        var FOLDER_MAX = <?= (int) uploadFolderMaxFiles() ?>;
        /** normalize a relative path the same way the server does (display only) */
        function cleanRel(p) {
            p = String(p || '').replace(/\\/g, '/');
            var out = [];
            p.split('/').forEach(function (seg) {
                seg = seg.replace(/[\u0000-\u001F\u007F]/g, '').replace(/^[.\s]+|[.\s]+$/g, '');
                if (seg && seg !== '.' && seg !== '..') out.push(seg);
            });
            return out.join('/');
        }
        function isFolderFile(f) { return !!f._rel; }

        function addGroup() {
            if (!host) return null;
            var files = [];
            var g = document.createElement('div'); g.className = 'cf-group';

            var head = document.createElement('div'); head.className = 'cf-group-head';
            var title = document.createElement('span'); title.className = 'cf-group-title'; title.textContent = 'گروه ' + fa(groups.length + 1);
            var typeSel = document.createElement('select'); typeSel.className = 'cf-type';
            Object.keys(TYPE_OPTIONS).forEach(function (k) {
                var o = document.createElement('option'); o.value = k; o.textContent = TYPE_OPTIONS[k];
                if (k === TYPE_DEFAULT) o.selected = true;
                typeSel.appendChild(o);
            });
            var del = document.createElement('button'); del.type = 'button'; del.className = 'cf-group-remove'; del.textContent = 'حذف گروه';
            del.addEventListener('click', function () { var i = groups.indexOf(g); if (i !== -1) groups.splice(i, 1); g.remove(); renumber(); });
            head.appendChild(title); head.appendChild(typeSel); head.appendChild(del);

            var dz = document.createElement('div'); dz.className = 'cf-dropzone';
            var fileInput = document.createElement('input'); fileInput.type = 'file'; fileInput.className = 'cf-input'; fileInput.multiple = true; fileInput.accept = ACCEPT; fileInput.hidden = true;
            var dirInput = document.createElement('input'); dirInput.type = 'file'; dirInput.className = 'cf-input-dir'; dirInput.multiple = true;
            // ⚠️ نکتهٔ کلیدی: اگر این input با `hidden` (یعنی display:none) باشد، کروم
            // انتخابگرِ **پوشه** را باز نمی‌کند و بی‌صدا به انتخابگرِ فایل برمی‌گردد.
            // (برای فایل مشکلی ندارد، ولی webkitdirectory به عنصرِ رندرشده نیاز دارد.)
            // به‌جای display:none، عنصر را از دید پنهان می‌کنیم ولی رندرشده نگه می‌داریم.
            dirInput.style.cssText = 'position:absolute; width:1px; height:1px; opacity:0; overflow:hidden; clip:rect(0 0 0 0); clip-path:inset(50%); border:0; padding:0; margin:-1px;';
            // انتخاب پوشه: مرورگر پوشه و همهٔ محتویات بازگشتی را می‌دهد و مسیر هر فایل در webkitRelativePath است.
            // چکِ `'webkitdirectory' in dirInput` غیرقابل‌اعتماد است، پس همیشه ست می‌کنیم.
            try {
                dirInput.webkitdirectory = true;
            } catch (e) { /* مرورگرهای بدون پشتیبانی */ }
            dirInput.setAttribute('webkitdirectory', '');
            dirInput.setAttribute('directory', '');
            dirInput.setAttribute('mozdirectory', '');
            var hint = document.createElement('div'); hint.className = 'cf-dz-hint'; hint.textContent = '📁 فایل‌ها را اینجا رها کنید (پوشه هم قابل رها کردن است)';
            var dzActions = document.createElement('div'); dzActions.className = 'cf-dz-actions';
            var pickBtn = document.createElement('button'); pickBtn.type = 'button'; pickBtn.className = 'cf-pick-files btn'; pickBtn.textContent = '🗂 انتخاب فایل';
            var pickDirBtn = document.createElement('button'); pickDirBtn.type = 'button'; pickDirBtn.className = 'cf-pick-folder'; pickDirBtn.textContent = '📁 انتخاب پوشه';
            dzActions.appendChild(pickBtn); dzActions.appendChild(pickDirBtn);
            var listEl = document.createElement('div'); listEl.className = 'cf-dz-files';
            dz.appendChild(fileInput); dz.appendChild(dirInput); dz.appendChild(hint); dz.appendChild(dzActions); dz.appendChild(listEl);

            function render() {
                listEl.innerHTML = '';
                var folderCount = 0;
                files.forEach(function (f, fi) {
                    var row = document.createElement('div'); row.className = 'cf-file';
                    var main = document.createElement('div'); main.className = 'cf-file-main';
                    var nm = document.createElement('span'); nm.className = 'cf-file-name'; nm.textContent = f.name;
                    main.appendChild(nm);
                    if (isFolderFile(f)) {
                        folderCount++;
                        // مسیر نسبیِ داخل پوشه (مثل «فک بالا/تصاویر/a.png»)
                        var pth = document.createElement('span'); pth.className = 'cf-file-path';
                        pth.textContent = '📂 ' + f._rel;
                        main.appendChild(pth);
                    }
                    var sz = document.createElement('span'); sz.className = 'cf-file-size'; sz.textContent = fmtSize(f.size);
                    var rm = document.createElement('button'); rm.type = 'button'; rm.className = 'cf-file-remove'; rm.title = 'حذف'; rm.textContent = '✕';
                    rm.addEventListener('click', function (e) { e.stopPropagation(); files.splice(fi, 1); refreshFolderMeta(); render(); });
                    row.appendChild(main); row.appendChild(sz); row.appendChild(rm);
                    listEl.appendChild(row);
                });
                hint.style.display = files.length ? 'none' : 'flex';
                dzActions.style.display = files.length ? 'none' : 'flex';
            }
            /** بعد از افزودن/حذف فایل‌های پوشه، نام پوشه و نشانگر را به‌روز کن */
            function refreshFolderMeta() {
                var folderFiles = files.filter(isFolderFile);
                g._folderName = '';
                if (folderFiles.length) {
                    // نام پوشه = بخش اول مسیر فایل اول
                    g._folderName = (folderFiles[0]._rel.split('/')[0]) || '';
                    // ⚠️ «ذخیره به‌صورت یک فایل ZIP» دیگر خودکار فعال نمی‌شود؛
                    // کاربر باید خودش تیک بزند (درخواست کاربر — آپلود پوشه باید به‌صورت
                    // فایل‌های جدا و با حفظ ساختار ذخیره شود).
                }
                var badge = g.querySelector('.cf-folder-meta');
                if (badge) {
                    if (folderFiles.length) {
                        var roots = {};
                        folderFiles.forEach(function (f) { roots[f._rel.split('/')[0]] = 1; });
                        var n = Object.keys(roots).length;
                        badge.textContent = '📁 ' + fa(n) + ' پوشه · ' + fa(folderFiles.length) + ' فایل';
                        badge.style.display = 'inline-block';
                    } else {
                        badge.style.display = 'none';
                    }
                }
            }
            function acceptFiles(fileList) {
                var bad = [], any = 0, addedFolder = 0;
                for (var i = 0; i < fileList.length; i++) {
                    var f = fileList[i];
                    if (!validExt(f.name)) { bad.push(f.name); continue; }
                    // مسیر نسبی (آپلود پوشه‌ای): از webkitRelativePath یا مسیر ساختگیِ درگ‌اند‌دراپ
                    var rel = cleanRel(f.webkitRelativePath || f._rel || '');
                    var dup = files.some(function (x) {
                        return x.name === f.name && x.size === f.size && (x._rel || '') === rel;
                    });
                    if (dup) continue;
                    if (rel) { try { Object.defineProperty(f, '_rel', { value: rel, writable: true, configurable: true }); } catch (e) { f._rel = rel; } addedFolder++; }
                    files.push(f); any++;
                }
                if (bad.length) alert('این فرمت‌ها مجاز نیستند:\n' + bad.join('\n') + '\n\nفرمت‌های مجاز: ' + ALLOWED.join(', '));
                if (files.length > FOLDER_MAX) {
                    alert('⚠️ تعداد فایل‌های انتخاب‌شده (' + files.length + ') از حد مجاز (' + FOLDER_MAX + ') بیشتر است.\nپوشه را به بخش‌های کوچک‌تر تقسیم کنید.');
                }
                if (any) { refreshFolderMeta(); render(); }
                else if (addedFolder === 0 && bad.length === 0) { /* همه تکراری بودند */ }
            }
            /** خواندن بازگشتیِ یک پوشهٔ رهاشده با درگ (DataTransferItem API) */
            function readDroppedEntry(entry, prefix, out, done) {
                if (!entry) { done(); return; }
                if (entry.isFile) {
                    entry.file(function (f) {
                        try { Object.defineProperty(f, '_rel', { value: cleanRel(prefix + entry.name), writable: true, configurable: true }); } catch (e) { f._rel = cleanRel(prefix + entry.name); }
                        out.push(f);
                        done();
                    }, function () { done(); });
                } else if (entry.isDirectory) {
                    var reader = entry.createReader();
                    var all = [];
                    var readBatch = function () {
                        reader.readEntries(function (entries) {
                            if (!entries.length) {
                                // پایان این پوشه → زیرپوشه‌ها/فایل‌ها را ادامه بده
                                var idx = 0;
                                (function next() {
                                    if (idx >= all.length) { done(); return; }
                                    var e2 = all[idx++];
                                    readDroppedEntry(e2, prefix + entry.name + '/', out, next);
                                })();
                                return;
                            }
                            for (var i = 0; i < entries.length; i++) all.push(entries[i]);
                            readBatch();
                        }, function () { done(); });
                    };
                    readBatch();
                } else {
                    done();
                }
            }
            // ⚠️ کلیکِ برنامه‌ای روی input (dirInput.click()/fileInput.click()) خودش یک
            // رویدادِ click تولید می‌کند که به dz می‌رسد؛ اگر هدف، خودِ input باشد نباید
            // دوباره fileInput باز شود (وگرنه «انتخاب پوشه» به انتخابگرِ فایل تبدیل می‌شود).
            function isOwnInput(el) {
                return el === dirInput || el === fileInput || el === pickBtn || el === pickDirBtn;
            }
            dz.addEventListener('click', function (e) {
                if (isOwnInput(e.target)) return;
                if (e.target && e.target.closest && e.target.closest('.cf-pick-folder')) return;
                if (e.target && e.target.closest && e.target.closest('.cf-pick-files')) return;
                if (e.target && e.target.classList && e.target.classList.contains('cf-file-remove')) return;
                fileInput.click();
            });
            pickBtn.addEventListener('click', function (e) { e.stopPropagation(); fileInput.click(); });
            pickDirBtn.addEventListener('click', function (e) { e.stopPropagation(); dirInput.click(); });
            dz.addEventListener('dragover', function (e) { e.preventDefault(); e.stopPropagation(); dz.classList.add('cf-drag'); });
            dz.addEventListener('dragleave', function () { dz.classList.remove('cf-drag'); });
            dz.addEventListener('drop', function (e) {
                e.preventDefault(); e.stopPropagation(); dz.classList.remove('cf-drag');
                var dt = e.dataTransfer;
                if (!dt) return;
                // اگر پوشه رها شده بود، بازگشتی بخوان؛ وگرنه فایل‌های تخت
                var items = dt.items ? Array.prototype.slice.call(dt.items) : [];
                var entries = [];
                items.forEach(function (it) {
                    if (it.kind !== 'file') return;
                    var en = (typeof it.webkitGetAsEntry === 'function') ? it.webkitGetAsEntry() : null;
                    if (en) entries.push(en);
                });
                var hasDir = entries.some(function (en) { return en && en.isDirectory; });
                if (!hasDir) {
                    if (dt.files && dt.files.length) acceptFiles(dt.files);
                    return;
                }
                var collected = [];
                var i = 0;
                (function next() {
                    if (i >= entries.length) { if (collected.length) acceptFiles(collected); return; }
                    var en = entries[i++];
                    readDroppedEntry(en, '', collected, next);
                })();
            });
            fileInput.addEventListener('change', function () { acceptFiles(fileInput.files); fileInput.value = ''; });
            dirInput.addEventListener('change', function () { acceptFiles(dirInput.files); dirInput.value = ''; });

            var foot = document.createElement('div'); foot.className = 'cf-group-foot';
            var desc = document.createElement('input'); desc.type = 'text'; desc.className = 'cf-desc'; desc.placeholder = 'توضیحات (اختیاری) — مثلاً: اسکن فک بالا';
            var folderMeta = document.createElement('span'); folderMeta.className = 'cf-folder-badge cf-folder-meta'; folderMeta.style.display = 'none';
            var zipLbl = document.createElement('label'); zipLbl.className = 'cf-zip-label';
            var zip = document.createElement('input'); zip.type = 'checkbox'; zip.className = 'cf-zip';
            // اگر کاربر خودش ZIP را دستی تغییر داد، پیشنهاد خودکار دیگر آن را عوض نکند
            zip.addEventListener('change', function () { g._zipTouched = true; });
            zipLbl.appendChild(zip); zipLbl.appendChild(document.createTextNode(' ذخیره به‌صورت یک فایل ZIP'));
            foot.appendChild(desc); foot.appendChild(folderMeta); foot.appendChild(zipLbl);

            g.appendChild(head); g.appendChild(dz); g.appendChild(foot);
            host.appendChild(g);
            groups.push(g);
            g._files = files;
            g._zip = zip;
            g._folderName = '';
            g._zipTouched = false;
            renumber();
            return g;
        }

        function countFiles() { return groups.reduce(function (s, g) { return s + g._files.length; }, 0); }
        function reset() { groups.forEach(function (g) { g.remove(); }); groups = []; if (host) addGroup(); }

        function uploadAll(caseId, csrf, onAllDone) {
            var prog = document.getElementById('case-files-progress');
            var bar = document.getElementById('case-files-bar');
            var label = document.getElementById('cf-progress-label');
            var total = countFiles();
            if (total === 0) { if (onAllDone) onAllDone(); return; }
            if (prog) prog.style.display = 'block';
            if (bar) bar.style.width = '0%';
            if (label) label.textContent = 'در حال آپلود...';
            var done = 0;
            var todo = groups.slice();
            function startGroup() {
                var g = null;
                for (var i = 0; i < todo.length; i++) { if (todo[i]._files.length) { g = todo[i]; todo.splice(i, 1); break; } }
                if (!g) {
                    if (bar) bar.style.width = '100%';
                    if (label) label.textContent = 'آپلود کامل شد.';
                    if (onAllDone) onAllDone();
                    return;
                }
                var fd = new FormData();
                fd.set('case_id', caseId);
                fd.append('file_type', g.querySelector('.cf-type').value);
                var d = (g.querySelector('.cf-desc').value || '').trim();
                if (d) fd.set('description', d);
                if (g._zip.checked) fd.set('compress', '1');
                // مسیر نسبیِ هر فایل (آپلود پوشه‌ای) — هم‌ترتیب با case_files[]
                var folderFiles = g._files.filter(isFolderFile);
                var folderName = folderFiles.length ? (folderFiles[0]._rel.split('/')[0] || '') : '';
                if (folderName) fd.set('folder_name', folderName);
                g._files.forEach(function (f) {
                    fd.append('case_files[]', f);
                    fd.append('rel_paths[]', f._rel || '');
                });
                // سقف تعداد فایل پوشه (هم‌خوان با سرور)
                if (folderFiles.length > FOLDER_MAX) {
                    alert('⚠️ تعداد فایل‌های پوشه (' + folderFiles.length + ') از حد مجاز (' + FOLDER_MAX + ') بیشتر است.');
                    done += g._files.length; startGroup(); return;
                }
                // بررسی حجم/تعداد قبل از ارسال (خطای رایج هاست: فایل ناقص = err 3)
                if (window.checkUploadSizes) {
                    var sizeErr = window.checkUploadSizes(g._files);
                    if (sizeErr) { alert('⚠️ ' + sizeErr); done += g._files.length; startGroup(); return; }
                }
                var xhr = new XMLHttpRequest();
                xhr.open('POST', 'upload_case_files.php?case_id=' + encodeURIComponent(caseId), true);
                xhr.setRequestHeader('X-CSRF-Token', csrf);
                xhr.setRequestHeader('X-Case-Id', String(caseId));
                xhr.upload.onprogress = function (ev) {
                    if (ev.lengthComputable && label) {
                        var p = Math.round(ev.loaded / ev.total * 100);
                        label.textContent = 'در حال آپلود گروه... ' + p + '%';
                        if (bar) bar.style.width = Math.round((done + (ev.loaded / ev.total) * g._files.length) / total * 100) + '%';
                    }
                };
                xhr.onload = function () {
                    var ok = true, msgs = [];
                    try {
                        var r = JSON.parse(xhr.responseText);
                        if (r && r.partial) {
                            msgs = (r.error_messages && r.error_messages.length) ? r.error_messages : (r.errors || []);
                            // خطاهای جزئی هم مسدودکننده‌اند تا کاربر بی‌توجه رد نشود
                            if (window.UploadError) {
                                window.UploadError.show({
                                    title: 'برخی فایل‌ها ذخیره نشدند',
                                    message: (r.uploaded || 0) + ' فایل ذخیره شد، اما بقیه ناموفق بودند. لیست خطاها:',
                                    details: msgs
                                });
                            } else {
                                alert('⚠️ ' + (r.uploaded || 0) + ' فایل ذخیره شد اما:\n' + msgs.join('\n'));
                            }
                        } else if (!r.success) {
                            ok = false;
                            msgs = (r.error_messages && r.error_messages.length) ? r.error_messages : (r.errors || ['خطای سرور']);
                        }
                    } catch (e) { ok = false; msgs = ['پاسخ نامعتبر سرور']; }
                    if (!ok) {
                        if (window.UploadError) {
                            window.UploadError.show({
                                title: 'آپلود گروه ناموفق بود',
                                message: 'هیچ فایلی از این گروه ذخیره نشد. لطفاً علت را برطرف کنید و دوباره تلاش کنید.',
                                details: msgs
                            });
                        } else {
                            alert('آپلود گروه ناموفق بود:\n' + msgs.join('\n'));
                        }
                    }
                    done += g._files.length;
                    if (bar) bar.style.width = Math.round(done / total * 100) + '%';
                    if (label) label.textContent = 'در حال آپلود گروه بعدی...';
                    startGroup();
                };
                xhr.onerror = function () {
                    if (window.UploadError) {
                        window.UploadError.show({
                            title: 'ارتباط با سرور قطع شد',
                            message: 'آپلود به پایان نرسید. اتصال اینترنت را بررسی کنید و دوباره تلاش کنید. اگر فایل‌های حجیمی دارید، آن‌ها را دسته‌دسته آپلود کنید.',
                            details: ['فایل‌های این گروه: ' + g._files.length + ' فایل']
                        });
                    } else {
                        alert('خطا در آپلود فایل‌ها.');
                    }
                    done += g._files.length;
                    startGroup();
                };
                xhr.send(fd);
            }
            startGroup();
        }

        window.CaseFiles = { addGroup: addGroup, reset: reset, countFiles: countFiles, uploadAll: uploadAll };
        var addBtn = document.getElementById('cf-add-group');
        if (addBtn) addBtn.addEventListener('click', function () { addGroup(); });
        if (host) addGroup();
    })();
</script>

<!-- Delete confirmation modal -->
<div id="delete-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="max-width:400px; margin:auto; padding:24px;">
        <h3 style="margin-bottom:12px;">تایید حذف</h3>
        <p style="margin-bottom:24px; color:#555;">آیا از حذف این کیس مطمئن هستید؟ این عملیات قابل برگشت نیست.</p>
        <div style="display:flex; gap:10px; justify-content:flex-end;">
            <button id="delete-cancel" class="btn" style="background:#E5E7EB; color:#0F172A;">انصراف</button>
            <button id="delete-confirm" class="btn" style="background:#f87171; color:#fff;">حذف</button>
        </div>
    </div>
</div>

<!-- Batch Status Update Modal -->
<div id="batch-status-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="max-width:420px; margin:auto; padding:24px;">
        <h3 id="batch-status-title" style="margin-bottom:12px;">تغییر وضعیت گروهی کیس‌ها</h3>
        <p id="batch-status-count" style="margin-bottom:16px; color:#555;"></p>
        <div class="form-group">
            <label for="batch-status-select">وضعیت جدید</label>
            <select id="batch-status-select" style="width:100%;">
                <option value="">انتخاب کنید...</option>
                <?php foreach ($statuses as $s): ?>
                    <?php if (!empty($allowedStatusIds) && !in_array((int)$s['id'], $allowedStatusIds, true)) continue; ?>
                    <option value="<?= $s['id'] ?>"><?= htmlspecialchars(visibleStatusName($s['name'], $user)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:16px;">
            <button id="batch-status-cancel" class="btn" style="background:#E5E7EB; color:#0F172A;">انصراف</button>
            <button id="batch-status-confirm" class="btn" style="background:#7c3aed; color:#fff;">تغییر وضعیت</button>
        </div>
    </div>
</div>

<!-- Change Designer Modal -->
<?php // کاربران بیرونی (پزشک/کلینیک/لابراتوار) نام طراحان را در HTML هم نباید ببینند ?>
<?php if (!$isExternalViewer): ?>
<div id="change-designer-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="max-width:420px; margin:auto; padding:24px;">
        <h3 style="margin-bottom:12px;">تغییر طراح کیس‌ها</h3>
        <?php if (isDesignManagerUser($user)): ?>
            <p style="background:#fff7ed; border:1px solid #fed7aa; color:#9a3412; border-radius:8px; padding:8px 10px; font-size:0.85rem; line-height:1.8;">
                شما <b>مدیر طراح</b> هستید؛ فقط می‌توانید طراحیِ کیس‌هایی را که طراحشان خودتان یا یکی از
                طراحانِ زیرمجموعه‌تان است به اعضای تیمِ خودتان بسپارید یا از آن‌ها بگیرید.
            </p>
        <?php endif; ?>
        <p id="change-designer-count" style="margin-bottom:16px; color:#555;"></p>
        <div class="form-group">
            <label for="change-designer-select">طراح جدید</label>
            <select id="change-designer-select" style="width:100%;">
                <option value="">بدون طراح (حذف طراح)</option>
                <?php foreach ($designers as $des): ?>
                    <option value="<?= $des['id'] ?>"><?= htmlspecialchars($des['full_name']) ?><?= !empty($des['is_default_designer']) ? ' (پیش‌فرض)' : '' ?><?= !empty($des['is_design_manager']) ? ' (مدیر طراح)' : '' ?></option>
                <?php endforeach; ?>
            </select>
            <small style="display:block; margin-top:6px; color:#525252;">فی طراحی و جمع کل هر کیس بر اساس نرخ طراح جدید به‌صورت خودکار دوباره محاسبه می‌شود.</small>
        </div>
        <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:16px;">
            <button id="change-designer-cancel" class="btn" style="background:#E5E7EB; color:#0F172A;">انصراف</button>
            <button id="change-designer-confirm" class="btn" style="background:#d97706; color:#fff;">تغییر طراح</button>
        </div>
    </div>
</div>
<?php endif; ?>

<link rel="stylesheet" href="../assets/css/persian-datepicker.min.css">
<link rel="stylesheet" href="../assets/css/case-teeth-picker.css">
<?php // مودالِ مسدودکنندهٔ خطای آپلود — تا وقتی کاربر خطا را تأیید نکند، صفحه باز می‌ماند ?>
<?php require_once __DIR__ . '/../includes/upload_error_modal.php'; ?>
<style>
.case-teeth-cell{white-space:normal; word-break:break-word; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;}
</style>
<script src="../assets/js/case-teeth-picker.js"></script>
<style>
    .modal{ position:fixed; inset:0; display:none; align-items:center; justify-content:center; background:rgba(0,0,0,0.45); z-index:9999; }
    .modal .modal-content{ max-height:90vh; overflow:auto; box-shadow:0 8px 24px rgba(0,0,0,0.2); background:white; border-radius:4px; }
    /* Action dropdown */
    .action-dropdown { position: relative; display: inline-block; }
    .action-toggle { font-size: 1.2rem; line-height: 1; background: transparent; border: 1px solid #ddd; border-radius: 4px; padding: 0 6px; }
    .action-menu { min-width: 40px !important; padding: 4px !important; }
    .action-icon { display: block !important; padding: 4px 6px !important; margin: 2px 0; border-radius: 4px; }
    .action-icon svg { width: 18px; height: 18px; vertical-align: middle; }
    .action-icon:hover { background: #f3f4f6; }
    .action-icon.delete-case:hover { background: #fee2e2; }
    /* Searchable select */
    .ss-wrap { position: relative; }
    .ss-display { width: 100%; min-height: 36px; text-align: right; background: #fff; color: #0F172A; border: 1px solid #d1d5db; border-radius: 6px; padding: 6px 10px; cursor: pointer; display: flex; align-items: center; justify-content: space-between; box-sizing: border-box; }
    .ss-display::after { content: "▼"; font-size: 0.6rem; color: #6b7280; margin-right: 6px; }
    .ss-dd { position: absolute; top: calc(100% + 2px); right: 0; left: 0; background: #fff; border: 1px solid #d1d5db; border-radius: 6px; z-index: 3000; box-shadow: 0 6px 18px rgba(0,0,0,0.12); }
    .ss-search { width: 100%; box-sizing: border-box; border: none; border-bottom: 1px solid #e5e7eb; padding: 8px 10px; outline: none; }
    .ss-list { max-height: 200px; overflow: auto; }
    .ss-option { padding: 7px 10px; cursor: pointer; }
    .ss-option:hover, .ss-option.selected { background: #e0f2fe; }
    .ss-option.empty { color: #9ca3af; text-align: center; }
    /* Hide lab/designer for restricted roles (پزشک فیلد «طراح پیش‌فرض» را می‌بیند) */
    <?php if ($isExternalViewer && !$isDoctor): ?>
    #lab-group, #designer-group, #case-design-fee-group { display: none !important; }
    <?php endif; ?>
    /* DataTable layout – single row on large screens */
    .dt-layout-row {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
    }
    .dt-layout-cell {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .dt-length, .dt-search {
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .dt-search input {
        margin-right: 6px;
    }
    /* حالت‌های نمایش ستون وضعیت: عدد / آیکون / متن */
    .case-status-badge .st-num { font-size:0.78rem; opacity:0.9; }
    html.status-mode-icon .case-status-badge .st-num,
    html.status-mode-icon .case-status-badge .st-text { display:none; }
    html.status-mode-text .case-status-badge .st-num,
    html.status-mode-text .case-status-badge .st-icon { display:none; }
    html.status-mode-icon_text .case-status-badge .st-num { display:none; }
    @media (max-width: 768px) {
        .dt-layout-row {
            flex-direction: column;
            align-items: stretch;
        }
        .dt-layout-cell {
            justify-content: center;
        }
    }
</style>
<script src="../assets/js/persian-date.min.js"></script>
<script src="../assets/js/persian-datepicker.min.js"></script>
<script src="../assets/js/shade-picker.js"></script>

<script>
// Lightweight searchable select for filter dropdowns
(function(){
    function initSearchableSelect(select){
        if (!select || select.dataset.ssInit) return;
        select.dataset.ssInit = '1';
        var wrapper = document.createElement('div');
        wrapper.className = 'ss-wrap';
        select.parentNode.insertBefore(wrapper, select);
        wrapper.appendChild(select);
        select.style.display = 'none';
        var display = document.createElement('button');
        display.type = 'button';
        display.className = 'ss-display';
        wrapper.appendChild(display);
        var dd = document.createElement('div');
        dd.className = 'ss-dd';
        dd.style.display = 'none';
        var search = document.createElement('input');
        search.type = 'text';
        search.className = 'ss-search';
        search.placeholder = 'جستجو...';
        var list = document.createElement('div');
        list.className = 'ss-list';
        dd.appendChild(search);
        dd.appendChild(list);
        wrapper.appendChild(dd);
        function setDisplay(){
            var sel = select.options[select.selectedIndex];
            display.textContent = sel ? sel.text : '';
        }
        function render(filter){
            list.innerHTML = '';
            var shown = 0;
            Array.prototype.forEach.call(select.options, function(opt){
                if (filter && opt.text.indexOf(filter) === -1) return;
                shown++;
                var item = document.createElement('div');
                item.className = 'ss-option' + (opt.selected ? ' selected' : '');
                item.textContent = opt.text;
                item.addEventListener('click', function(){
                    select.value = opt.value;
                    select.selectedIndex = opt.index;
                    setDisplay();
                    dd.style.display = 'none';
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                });
                list.appendChild(item);
            });
            if (shown === 0) {
                var empty = document.createElement('div');
                empty.className = 'ss-option empty';
                empty.textContent = 'موردی یافت نشد';
                list.appendChild(empty);
            }
        }
        setDisplay();
        // Keep the shown value in sync whenever the native select value changes
        select.addEventListener('change', setDisplay);
        display.addEventListener('click', function(e){
            e.stopPropagation();
            var open = dd.style.display === 'block';
            document.querySelectorAll('.ss-dd').forEach(function(x){ x.style.display = 'none'; });
            if (!open) {
                dd.style.display = 'block';
                search.value = '';
                render('');
                search.focus();
            }
        });
        search.addEventListener('input', function(){ render(search.value); });
        document.addEventListener('click', function(e){
            if (!wrapper.contains(e.target)) dd.style.display = 'none';
        });
    }
    document.querySelectorAll('select.searchable-select').forEach(initSearchableSelect);
})();
</script>

<script>
    // آیا خدمتِ انتخابی طراحی لازم دارد؟ (design_required در site_prices)
    // ⚠️ نسخهٔ سراسری، عمداً در همین بلوکِ اول (قبل از اسکریپتِ اصلی) تعریف می‌شود:
    // prefillِ «کیس زیرمجموعه» گاهی قبل از رسیدن به تعریفِ محلی اجرا می‌شود و
    // قبلاً خطای «serviceRequiresDesign is not a function» می‌داد و مودال باز نمی‌شد.
    window.serviceRequiresDesign = function (serviceId) {
        var m = window.__SVC_DESIGN_REQUIRED__ || {};
        if (!serviceId) return true;
        return (m[serviceId] === undefined) ? true : !!m[serviceId];
    };

    // Global: toggle lab field visibility based on case type
    function toggleCaseType(type) {
        var labGroup = document.getElementById('lab-group');
        var labSelect = document.getElementById('case-lab-id');
        var labLabel = document.getElementById('lab-label');
        // فیلد «فی برونسپاری با لابراتوار همکار» (lab_in / lab_out / برون‌سپاری جانبی)
        if (typeof window.__SYNC_LAB_FEE__ === 'function') window.__SYNC_LAB_FEE__();
        if (!labGroup || !labSelect) return;
        if (type === 'doctor') {
            labGroup.style.display = 'none';
            labSelect.value = '';
        } else if (type === 'lab_in') {
            labGroup.style.display = 'block';
            labLabel.textContent = 'لابراتوار همکار (پرداخت‌کننده)';
        } else if (type === 'lab_out') {
            labGroup.style.display = 'block';
            labLabel.textContent = 'لابراتوار برونسپاری (گیرنده کار)';
        }
    }
    (function(){
        var todayJalali = '<?= toJalaliDateFormatted(date('Y-m-d')) ?>';
        var editReceivedJalali = '';   // تاریخ دریافتِ معتبر هنگام ویرایش (از دیتابیس)
        // برای نگه‌داشتن انتخابِ قبلیِ لابراتوار در حالت ویرایش (اگر در لیستِ مقصد نبود)
        window.__LAB_NAMES__ = <?= json_encode(array_column(getAllLabs(), 'full_name', 'id'), JSON_UNESCAPED_UNICODE) ?>;
        // نام خدمات برای نگه‌داشتن گزینهٔ «خدمت برون‌سپاری‌شده» در کیس زیرمجموعه
        window.__PRICE_NAMES__ = <?= json_encode(array_column($prices, 'title', 'id'), JSON_UNESCAPED_UNICODE) ?>;
        // برای نگه‌داشتن پزشک/طراحِ کیس در حالت ویرایش (لیست‌های این فرم بر اساس شعبه و
        // فعال‌بودن فیلتر می‌شوند و ممکن است کاربرِ داخل کیس در آن‌ها نباشد → قبلاً مقدار
        // خالی ارسال می‌شد و ذخیره شکست می‌خورد یا مقادیر کیس از دست می‌رفت)
        // ⚠️ برای کاربران بیرونی (پزشک/کلینیک/لابراتوار) نامِ طراحان هرگز نباید در HTML
        // ریخته شود. سه منبعِ نامِ طراح باید حذف شوند:
        //   ۱) لیستِ $designers (کاربران با is_designer = 1)
        //   ۲) کاربران با role = 'designer' در getAllBillingTargets()
        //   ۳) کاربرانی با نقشِ دیگر (مثلاً outsource_lab) که تیکِ «طراح» دارند
        //      (is_designer = 1) — چون چنین کاربرانی هم به‌عنوان طراح روی کیس‌ها می‌آیند.
        window.__USER_NAMES__ = <?= json_encode(
            array_column($doctors, 'name', 'id')
            + array_column($isExternalViewer
                ? array_values(array_filter(getAllBillingTargets(), function ($t) {
                      return ($t['role'] ?? '') !== 'designer' && empty($t['is_designer']);
                  }))
                : getAllBillingTargets(), 'name', 'id')
            + ($isExternalViewer
                ? []
                : array_column(array_map(function ($d) { return ['id' => $d['id'], 'name' => $d['full_name']]; }, $designers), 'name', 'id')),
            JSON_UNESCAPED_UNICODE
        ) ?>;

        // خدمات بدون طراحی (design_required = 0): مثلاً پست NPG، پرینت کست، الاینر شفاف.
        // برای این خدمات کیس به‌صورت پیش‌فرض «بدون طراح» و با هزینهٔ طراحیِ ۰ ثبت می‌شود.
        window.__SVC_DESIGN_REQUIRED__ = <?= json_encode(
            array_map(function ($p) { return (int) ($p['design_required'] ?? 1); }, array_column($prices, null, 'id')),
            JSON_UNESCAPED_UNICODE
        ) ?>;
        // «طراح پیش‌فرضِ هر خدمت» (site_prices.default_designer_id):
        //   کلیدِ موجود با مقدار 0  → برای این خدمت طراح پیش‌فرض نگذار
        //   کلیدِ موجود با مقدار >0 → همان طراح
        //   کلیدِ غایب               → زنجیرهٔ عادی (پزشک → شعبه → سراسری)
        window.__SVC_DEFAULT_DESIGNER__ = <?= json_encode(getServiceDefaultDesignerMap(), JSON_UNESCAPED_UNICODE) ?>;
        // خدماتی که هنگام ثبت/ویرایش کیس فیلدِ «نوع اسکن‌بادی» لازم دارند
        // (اباتمنت کره‌ای/اروپایی، فیکسچر ایمپلنت و هر خدمتی که در prices.php تیک خورده باشد).
        window.__SVC_REQUIRES_SCAN_BODY__ = <?= json_encode(
            array_map(function ($p) { return (int) (!empty($p['requires_scan_body'])); }, array_column($prices, null, 'id')),
            JSON_UNESCAPED_UNICODE
        ) ?>;
        // خدماتی که هنگام ثبت/ویرایش کیس فیلدِ «نوع اتصال» لازم دارند
        window.__SVC_REQUIRES_CONNECTION__ = <?= json_encode(serviceConnectionTypeMap(), JSON_UNESCAPED_UNICODE) ?>;
        // خدماتی که هنگام ثبت/ویرایش کیس فیلدِ «نوع فیکسچر» لازم دارند
        // (کاستوم اباتمنت کره‌ای/اروپایی و هر خدمتی که در price_form.php تیک خورده باشد).
        // ⚠️ از serviceFixtureTypeMap() استفاده می‌شود (نقطهٔ واحدِ قاعده) تا خدماتِ
        // «کاستوم اباتمنت» حتی بدونِ تیکِ دیتابیس هم این فیلد را نشان دهند.
        window.__SVC_REQUIRES_FIXTURE__ = <?= json_encode(serviceFixtureTypeMap(), JSON_UNESCAPED_UNICODE) ?>;
        // فی طراحی پیش‌فرضِ هر خدمت (site_prices.default_design_fee) — وقتی برای طراحِ
        // انتخابی نرخ اختصاصی نباشد، فی طراحی از این عدد می‌آید. عدم وجود کلید = بدون پیش‌فرض.
        window.__SVC_DEFAULT_DESIGN_FEE__ = <?= json_encode(getServiceDefaultDesignFeeMap(), JSON_UNESCAPED_UNICODE) ?>;
        // خدمتِ مکمل برای «کیس زیرمجموعه»: اگر کیسِ اصلی «پایه اباتمنت/ایمپلنت» باشد →
        // کاستوم اباتمنت، و اگر «کاستوم اباتمنت» باشد → روکش/فریم پایه اباتمنت.
        // (map: service_id → service_idِ پیشنهادی)
        window.__SUBCASE_SUGGEST__ = <?= json_encode(
            (function () use ($prices) {
                $map = [];
                foreach ($prices as $p) {
                    $s = suggestSubCaseService((int) $p['id']);
                    if ($s['service_id']) { $map[(int) $p['id']] = (int) $s['service_id']; }
                }
                return $map;
            })(),
            JSON_UNESCAPED_UNICODE
        ) ?>;
        window.__DEFAULT_DESIGNER_ID__ = <?= (int) $defaultDesignerId ?>;
        // ── طراح پیش‌فرضِ اختصاصی ──
        // با انتخاب پزشک، اگر برای او «طراح پیش‌فرضِ اختصاصی» تعریف شده باشد همان انتخاب
        // می‌شود؛ وگرنه طراح پیش‌فرضِ شعبه و در نهایت طراح پیش‌فرضِ سراسری.
        window.__DOC_DEFAULT_DESIGNER__ = <?= json_encode(getDoctorDefaultDesignerMap(), JSON_UNESCAPED_UNICODE) ?>;
        window.__BRANCH_DEFAULT_DESIGNER__ = <?= json_encode(getBranchDefaultDesignerMap(), JSON_UNESCAPED_UNICODE) ?>;
        window.__MY_BRANCH_ID__ = <?= (int) (currentBranchId() ?? 1) ?>;
        // کلینیک‌ها: نام‌ها (برای نگه‌داشتنِ انتخاب در ویرایش) + کلینیکِ اصلیِ هر پزشک
        window.__CLINIC_NAMES__ = <?= json_encode(array_column(getAllClinics(), 'full_name', 'id'), JSON_UNESCAPED_UNICODE) ?>;
        window.__DOC_CLINICS__ = <?= json_encode(
            (function () {
                $map = [];
                foreach (db()->query("SELECT id, clinic_id FROM users WHERE role = 'doctor' AND clinic_id IS NOT NULL")->fetchAll() as $r) {
                    $cid = (int) $r['clinic_id'];
                    if ($cid > 0) $map[(int) $r['id']] = $cid;
                }
                return $map;
            })(),
            JSON_UNESCAPED_UNICODE
        ) ?>;
        // قواعد قیمت‌گذاری هر خدمت:
        //   qty_manual       = ۱ → کاربر می‌تواند تعداد را دستی تغییر دهد (مثل الاینر)
        //   base_units       = تعداد واحدهایی که قیمت پایه پوشش می‌دهد
        //   extra_unit_price = قیمت هر واحد اضافه (قیمت پله‌ای)
        window.__SVC_PRICING__ = <?= json_encode(
            array_reduce($prices, function ($acc, $p) {
                $acc[(int) $p['id']] = [
                    'qty_manual'       => (int) ($p['qty_manual'] ?? 0),
                    'base_units'       => max(1, (int) ($p['base_units'] ?? 1)),
                    'extra_unit_price' => ($p['extra_unit_price'] !== null && $p['extra_unit_price'] !== '') ? (float) $p['extra_unit_price'] : null,
                    'price'            => (float) $p['price'],
                    // تعداد ثابت = ۱ (مثل «طرح درمان الاینر»: یک فک یا دو فک، مبلغ یکسان)
                    'fixed_qty'        => (int) ($p['fixed_qty'] ?? 0),
                ];
                return $acc;
            }, []),
            JSON_UNESCAPED_UNICODE
        ) ?>;
        // محدودیت‌های آپلود سرور (برای بررسی قبل از ارسال و پیام واضح)
        window.__UPLOAD_LIMITS__ = <?= json_encode(uploadLimits()) ?>;
        window.__FOLDER_MAX_FILES__ = <?= (int) uploadFolderMaxFiles() ?>;
        window.checkUploadSizes = function (files) {
            var L = window.__UPLOAD_LIMITS__ || {};
            var maxFile = Number(L.max_file) || 0;
            var postMax = Number(L.post_max) || 0;
            var maxFiles = Number(L.max_files) || 20;
            var total = 0, tooBig = [];
            for (var i = 0; i < files.length; i++) {
                total += files[i].size;
                if (maxFile > 0 && files[i].size > maxFile) tooBig.push(files[i].name);
            }
            if (files.length > maxFiles) return 'تعداد فایل‌ها (' + files.length + ') از حد مجاز (' + maxFiles + ') بیشتر است.';
            if (tooBig.length) return 'این فایل‌ها از حد مجاز هر فایل بزرگ‌ترند: ' + tooBig.join('، ');
            if (postMax > 0 && total > postMax) return 'مجموع حجم انتخابی از حد مجاز این ارسال بیشتر است؛ فایل‌ها را دسته‌دسته آپلود کنید.';
            return '';
        };
        // نام وضعیت‌ها برای ساختنِ گزینهٔ «وضعیتِ فعلی» در صورت فیلتر بودن لیست
        // (برای کاربرانِ بیرونی وضعیتِ «ارسال به لاب همکار» → «در حال انجام»)
        window.__STATUS_LABELS__ = <?= json_encode(
            array_map(
                fn($nm) => visibleStatusName($nm, $user),
                array_column($statuses, 'name', 'id')
            ),
            JSON_UNESCAPED_UNICODE
        ) ?>;

        // اگر پزشکِ فعلیِ کیس در لیستِ فرم نبود، گزینه‌اش را اضافه کن تا هنگام ویرایش از بین نرود.
        function keepDoctorOption(val){
            if (!val) return;
            var sel = '#case-doctor-id';
            if (jQuery(sel + ' option[value="' + val + '"]').length) return;
            var nm = (window.__USER_NAMES__ && window.__USER_NAMES__[val]) ? window.__USER_NAMES__[val] : ('پزشک #' + val);
            jQuery(sel).append(new Option(nm, val));
        }

        // همان کار برای طراح (ممکن است طراح غیرفعال یا از شعبه‌ای دیگر باشد)
        // ⚠️ کاربران بیرونی (پزشک/کلینیک/لابراتوار) هرگز نامِ طراح را نمی‌بینند؛
        // برای آن‌ها برچسبِ گزینه همیشه «طراح پیش‌فرض» است.
        var __CAN_SEE_DESIGNER__ = <?= canSeeDesignerInfo() ? 'true' : 'false' ?>;
        function keepDesignerOption(val){
            if (!val) return;
            var sel = '#case-designer-id';
            if (jQuery(sel + ' option[value="' + val + '"]').length) return;
            var nm = __CAN_SEE_DESIGNER__
                ? ((window.__USER_NAMES__ && window.__USER_NAMES__[val]) ? window.__USER_NAMES__[val] : ('طراح #' + val))
                : 'طراح پیش‌فرض';
            jQuery(sel).append(new Option(nm, val));
        }

        // وضعیت: اگر وضعیتِ فعلیِ کیس در لیستِ مجازِ کاربر نباشد، گزینه‌اش اضافه می‌شود تا
        // هنگام ذخیره مقدار خالی ارسال نشود (باعث خطای NOT NULL می‌شد).
        function keepStatusOption(val){
            if (!val) return;
            var sel = '#case-status-id';
            if (!jQuery(sel).is('select')) return;
            if (jQuery(sel + ' option[value="' + val + '"]').length) return;
            var nm = (window.__STATUS_LABELS__ && window.__STATUS_LABELS__[val]) ? window.__STATUS_LABELS__[val] : ('وضعیت #' + val);
            jQuery(sel).append(new Option(nm, val));
        }

        // کلینیک: اگر کلینیکِ کیس (یا کیسِ اصلی در حالت زیرمجموعه) در لیستِ فرم نباشد،
        // گزینه‌اش اضافه می‌شود تا هنگام ویرایش/ذخیره از بین نرود.
        function keepClinicOption(val){
            if (!val) return;
            if (jQuery('#case-clinic-id option[value="' + val + '"]').length) return;
            var nm = (window.__CLINIC_NAMES__ && window.__CLINIC_NAMES__[val]) ? window.__CLINIC_NAMES__[val] : ('کلینیک #' + val);
            jQuery('#case-clinic-id').append(new Option(nm, val));
        }

        // لابراتوار: اگر لابراتوارِ کیس اصلی/کیس در لیستِ فیلترشدهٔ فعلی نبود،
        // گزینه‌اش را اضافه کن تا هنگام پیش‌پرکردنِ زیرمجموعه یا ویرایش از بین نرود.
        function keepLabOption(selId, val){
            val = String(val || '');
            if (!val) return;
            if (jQuery(selId + ' option[value="' + val + '"]').length) return;
            var nm = (window.__LAB_NAMES__ && window.__LAB_NAMES__[val]) ? window.__LAB_NAMES__[val] : ('لابراتوار #' + val);
            jQuery(selId).append(new Option(nm, val));
        }

        // خدمتِ برون‌سپاری‌شده/سایر انتخاب‌های خدمتی را در صورت نبود در لیست نگه دار
        function keepPriceOption(selId, val){
            val = String(val || '');
            if (!val) return;
            if (jQuery(selId + ' option[value="' + val + '"]').length) return;
            var nm = (window.__PRICE_NAMES__ && window.__PRICE_NAMES__[val]) ? window.__PRICE_NAMES__[val] : ('خدمت #' + val);
            jQuery(selId).append(new Option(nm, val));
        }

        // ─── وضعیتِ بارگذاریِ قیمت (فی خدمت + فی طراحی) ───
        // چرا: قبلاً اگر پاسخِ get_price دیر می‌رسید یا خطا می‌داد، کاربر بلافاصله
        // «ذخیره» را می‌زد و کیس با فی ۰ ثبت می‌شد. حالا وضعیتِ هر درخواست نگه داشته
        // می‌شود و تا وقتی فی نیامده، فرم submit نمی‌شود (و خودش دوباره تلاش می‌کند).
        var PRICE_STATE = {
            unitPending: 0, unitLoaded: false, unitFailed: false, unitTouched: false,
            designPending: 0, designLoaded: false, designFailed: false, designTouched: false
        };
        window.__CASE_PRICE_STATE__ = PRICE_STATE;

        function priceStateReset() {
            PRICE_STATE.unitPending = 0; PRICE_STATE.unitLoaded = false; PRICE_STATE.unitFailed = false; PRICE_STATE.unitTouched = false;
            PRICE_STATE.designPending = 0; PRICE_STATE.designLoaded = false; PRICE_STATE.designFailed = false; PRICE_STATE.designTouched = false;
        }
        function priceStateBusy() { return (PRICE_STATE.unitPending + PRICE_STATE.designPending) > 0; }

        /**
         * بارگذاریِ «فی خدمت» — سازگاری با کدِ قبلی.
         * حالا از loadCasePricing استفاده می‌کند (یک درخواستِ POST برای هر دو قیمت).
         */
        function refreshUnitPrice(opts) {
            return loadCasePricing(jQuery.extend({ design: false }, opts || {}));
        }

        /**
         * بارگذاریِ یک‌بارهٔ «فی خدمت + فی طراحی» با **یک درخواست POST**
         * (قبلاً دو درخواستِ جدا به get_price.php می‌رفت که در روزهای کندیِ سرور
         *  بدون خروجی برمی‌گشتند و فیلدهای فی خالی می‌ماندند).
         *
         * opts: { serviceId, doctorId, labId, designerId, caseType, price, design }
         *   price:false  → فقط فی طراحی خوانده/اعمال می‌شود
         *   design:false → فقط فی خدمت
         */
        function loadCasePricing(opts) {
            opts = opts || {};
            var withPrice  = (opts.price  !== false);
            var withDesign = (opts.design !== false);

            var serviceId  = String(opts.serviceId  !== undefined ? (opts.serviceId  || '') : (jQuery('#case-service-id').val() || ''));
            var caseType   = String(opts.caseType   !== undefined ? (opts.caseType   || 'doctor') : (jQuery('#case-type').val() || 'doctor'));
            var labId      = String(opts.labId      !== undefined ? (opts.labId      || '') : (jQuery('#case-lab-id').val() || ''));
            var doctorId   = String(opts.doctorId   !== undefined ? (opts.doctorId   || '') : (jQuery('#case-doctor-id').val() || ''));
            var designerId = String(opts.designerId !== undefined ? (opts.designerId || '') : (jQuery('#case-designer-id').val() || ''));

            // «کار از لابراتوار همکار» → نرخِ بین‌لابراتواری.
            // ⚠️ برای «برون‌سپاری» (lab_out) هرگز از نرخِ لابراتوار استفاده نکن.
            if (caseType === 'lab_in' && labId) {
                doctorId = '';
            } else {
                labId = '';
            }

            // خدمتی انتخاب نشده → هیچ فی‌ای معنا ندارد
            if (!serviceId) {
                if (withPrice)  { PRICE_STATE.unitPending = 0;   PRICE_STATE.unitLoaded = true;   PRICE_STATE.unitFailed = false; }
                if (withDesign) { PRICE_STATE.designPending = 0; PRICE_STATE.designLoaded = true; PRICE_STATE.designFailed = false; }
                return null;
            }

            // ── بخشِ طراحی: دو حالت که به درخواست نیاز ندارند ──
            // ⚠️ از نسخهٔ سراسری استفاده می‌کنیم (نه تابعِ محلی): در بعضی ترتیب‌های
            // بارگذاری، تابعِ محلی هنوز تعریف نشده و کل پیش‌پرکردنِ فرم می‌شکست.
            var needsDesignSvc = (typeof window.serviceRequiresDesign === 'function')
                ? window.serviceRequiresDesign(serviceId)
                : true;
            if (withDesign) {
                if (!needsDesignSvc) {
                    // خدمتِ بدون طراحی (پست NPG، پرینت کست، الاینر ...) → فی ۰
                    currentDesignUnitFee = null;
                    jQuery('#case-design-fee').val('0');
                    setDesignFeeNote('');
                    PRICE_STATE.designLoaded = true;
                    PRICE_STATE.designFailed = false;
                } else if (!designerId) {
                    // طراح انتخاب نشده → «فی طراحی پیش‌فرضِ خدمت»
                    var def0 = serviceDefaultDesignFee(serviceId);
                    currentDesignUnitFee = def0;
                    applyDesignFee();
                    setDesignFeeNote(def0 === null ? '' : 'از «فی طراحی پیش‌فرضِ خدمت» استفاده شد (طراحی انتخاب نشده است).');
                    PRICE_STATE.designLoaded = true;
                    PRICE_STATE.designFailed = false;
                }
            }
            var needDesignReq = withDesign && needsDesignSvc && !!designerId;
            var needUnitReq   = withPrice;

            if (!needUnitReq && !needDesignReq) return null;   // نیازی به درخواست نیست

            if (needUnitReq)   { PRICE_STATE.unitPending++;   PRICE_STATE.unitFailed = false; }
            if (needDesignReq) { PRICE_STATE.designPending++; PRICE_STATE.designFailed = false; }

            return jQuery.ajax({
                url: 'get_price.php',
                method: 'POST',
                data: {
                    combined: 1,
                    service_id: serviceId,
                    doctor_id: doctorId,
                    lab_id: labId,
                    designer_id: designerId,
                    case_type: caseType
                },
                dataType: 'json',
                cache: false,
                timeout: 20000
            }).done(function (resp) {
                if (needUnitReq) {
                    var v = (resp && resp.price !== null && resp.price !== undefined) ? resp.price : '';
                    jQuery('#case-unit-price').val(v);
                    PRICE_STATE.unitLoaded = true;
                    PRICE_STATE.unitFailed = false;
                    if (typeof applyServicePricingNote === 'function') applyServicePricingNote();
                    // کیس lab_in: «فی برونسپاری» همان فی خدمتِ خوانده‌شده از دیتابیس است
                    if (String(jQuery('#case-type').val() || '') === 'lab_in' && typeof syncLabFeeField === 'function') {
                        syncLabFeeField({ noFetch: true });
                    }
                }
                if (needDesignReq) {
                    var fee = (resp && resp.design_fee !== null && resp.design_fee !== undefined) ? parseFloat(resp.design_fee) : null;
                    // فالبک: در نبودِ نرخِ اختصاصی، پیش‌فرضِ خدمت
                    if (fee === null || isNaN(fee)) fee = serviceDefaultDesignFee(serviceId);
                    currentDesignUnitFee = fee;
                    setDesignFeeNote(fee === null
                        ? '⚠️ برای این طراح و خدمت نرخی ثبت نشده است؛ فی طراحی ۰ می‌ماند. مبلغ درست را دستی وارد کنید، یا «فی طراحی پیش‌فرض» این خدمت را در قیمت‌ها تعیین کنید.'
                        : '');
                    PRICE_STATE.designLoaded = true;
                    PRICE_STATE.designFailed = false;
                    applyDesignFee();
                }
            }).fail(function () {
                // شبکه/تایم‌اوت/پاسخِ نامعتبر → اجازهٔ ذخیره نده
                if (needUnitReq)   { PRICE_STATE.unitLoaded = false;   PRICE_STATE.unitFailed = true; }
                if (needDesignReq) { PRICE_STATE.designLoaded = false; PRICE_STATE.designFailed = true; }
            }).always(function () {
                if (needUnitReq)   PRICE_STATE.unitPending   = Math.max(0, PRICE_STATE.unitPending - 1);
                if (needDesignReq) PRICE_STATE.designPending = Math.max(0, PRICE_STATE.designPending - 1);
            });
        }

        /** تلاشِ دوباره برای هر دو قیمت (وقتی ارسال به‌خاطرِ قیمتِ نالود‌شده مسدود می‌شود) */
        function retryCasePricing() {
            loadCasePricing();
        }

        /**
         * گاردِ ارسال: فقط وقتی جلوی ذخیره را می‌گیرد که قیمت **از سرور خوانده نشده** باشد
         * (در حال آمدن / خطای شبکه / هرگز نیامده). اگر قیمت یا فی طراحی عمداً صفر باشد،
         * یا کاربر خودش مقدار را وارد/ویرایش کند، مانعی نیست.
         * خروجی: { ok: true } یا { ok:false, msg, details }
         */
        function casePriceGuard() {
            var serviceId = String(jQuery('#case-service-id').val() || '');
            if (!serviceId) return { ok: true };

            // ── فی خدمت (اگر کاربر دستی وارد کرده، مسئولیتش را پذیرفته) ──
            if (!PRICE_STATE.unitTouched) {
                if (PRICE_STATE.unitPending > 0) {
                    return {
                        ok: false,
                        msg: 'فی خدمت هنوز از سرور نرسیده است — ذخیره انجام نشد.',
                        details: ['در حال خواندنِ فی خدمت هستیم. چند لحظه صبر کنید و دوباره «ذخیره» را بزنید.']
                    };
                }
                if (PRICE_STATE.unitFailed || !PRICE_STATE.unitLoaded) {
                    retryCasePricing();
                    return {
                        ok: false,
                        msg: 'فی خدمت خوانده نشد — ذخیره انجام نشد.',
                        details: [
                            'اتصال اینترنت/سرور را بررسی کنید.',
                            'قیمت به‌صورت خودکار دوباره خوانده شد؛ چند لحظه بعد دوباره «ذخیره» را بزنید.',
                            'اگر می‌خواهید همین حالا فیِ ۰ یا فیِ دستی ثبت شود، خودتان عدد را در فیلد «فی» وارد کنید.'
                        ]
                    };
                }
            }

            // ── فی طراحی (فقط اگر درخواستی در جریان/خطا داشته باشیم) ──
            if (!PRICE_STATE.designTouched) {
                if (PRICE_STATE.designPending > 0) {
                    return {
                        ok: false,
                        msg: 'فی طراحی هنوز از سرور نرسیده است — ذخیره نشد.',
                        details: ['چند لحظه صبر کنید و دوباره «ذخیره» را بزنید.']
                    };
                }
                if (PRICE_STATE.designFailed) {
                    retryCasePricing();
                    return {
                        ok: false,
                        msg: 'فی طراحی خوانده نشد — ذخیره انجام نشد.',
                        details: [
                            'قیمت به‌صورت خودکار دوباره خوانده شد؛ چند لحظه بعد دوباره «ذخیره» را بزنید.',
                            'یا مبلغ «فی طراحی» را دستی وارد کنید.'
                        ]
                    };
                }
            }

            return { ok: true };
        }

        function getDatepickerPlugin() {
            if (window.jQuery && window.jQuery.fn && typeof window.jQuery.fn.persianDatepicker === 'function') {
                return window.jQuery.fn.persianDatepicker;
            }
            if (window.jQuery && window.jQuery.fn && typeof window.jQuery.fn.pDatepicker === 'function') {
                return window.jQuery.fn.pDatepicker;
            }
            return null;
        }

        // تبدیل ارقام فارسی به انگلیسی — پلاگین تاریخ، ارقام فارسی را در مقدار اولیه نمی‌پذیرد
        // و در آن صورت تقویم را روی «امروز» باز می‌کند و مقدار ورودی را هم امروز می‌کند.
        function faToEnDigits(s) {
            return String(s).replace(/[۰-۹]/g, function (d) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)); });
        }

        function initJalaliPicker(selector) {
            var plugin = getDatepickerPlugin();
            if (!plugin) return false;
            jQuery(selector).each(function(){
                var $el = jQuery(this);
                var currentVal = $el.val();
                // موقتاً مقدار را با ارقام انگلیسی بده تا پلاگین آن را پارس کند
                // (تقویم روی همان تاریخِ ورودی باز شود، نه امروز).
                if (currentVal) $el.val(faToEnDigits(currentVal));
                var opts = {
                    format: 'YYYY/MM/DD',
                    calendarType: 'persian',
                    initialValue: currentVal ? true : false,
                    initialValueType: 'jalali',
                    persianDigit: true,
                    autoClose: true
                };
                try { $el.persianDatepicker(opts); }
                catch (e) { try { $el.pDatepicker(opts); } catch (e2) {} }
                // مقدار اصلی (با ارقام فارسی) را برای نمایش برگردان
                if (currentVal) $el.val(currentVal);
            });
            return true;
        }

        function initCaseReceivedDate() {
            var $input = jQuery('#case-received-date');
            if (!$input.length) return;

            var currentVal = $input.val();
            console.log('initCaseReceivedDate: currentVal =', currentVal);

            // Destroy any existing instance
            try { $input.persianDatepicker('destroy'); } catch(e) {}
            try { $input.pDatepicker('destroy'); } catch(e) {}

            var plugin = getDatepickerPlugin();
            if (!plugin) {
                console.warn('Datepicker plugin not found');
                return;
            }

            // پلاگین ارقام فارسی را در مقدار اولیه نمی‌پذیرد؛ موقتاً انگلیسی کن
            if (currentVal) $input.val(faToEnDigits(currentVal));

            try {
                // Initialize with initialValue: true (which is default) to use the input's value
                $input.persianDatepicker({
                    format: 'YYYY/MM/DD',
                    calendarType: 'persian',
                    initialValue: true,          // use input's current value
                    initialValueType: 'jalali',
                    persianDigit: true,
                    autoClose: true
                });

                // No need for setDate – the plugin will read the input's value

                // Ensure the input value is still the one we want (in case plugin changed it)
                if (currentVal) {
                    $input.val(currentVal);
                }

                // Show on click/focus
                $input.off('click focus').on('click focus', function(){
                    try { jQuery(this).persianDatepicker('show'); } catch(e) {}
                });

            } catch(e) {
                console.error('Error initializing persianDatepicker', e);
                // Fallback to pDatepicker (if used)
                try {
                    $input.pDatepicker({
                        format: 'YYYY/MM/DD',
                        calendarType: 'persian',
                        initialValue: true,
                        initialValueType: 'jalali',
                        persianDigit: true,
                        autoClose: true
                    });
                    if (currentVal) $input.val(currentVal);
                    $input.off('click focus').on('click focus', function(){
                        try { jQuery(this).pDatepicker('show'); } catch(e) {}
                    });
                } catch(e2) {
                    console.error('Fallback datepicker also failed', e2);
                }
            }

            console.log('initCaseReceivedDate: final input value =', $input.val());
        }

        // Jalali date-range filter for the cases list (از تاریخ / تا تاریخ)
        initJalaliPicker('#date_from');
        initJalaliPicker('#date_to');

        // فیلتر «فاکتورنشده» — وضعیت اولیه از آدرس (?uninvoiced=1) خوانده می‌شود تا با
        // رفرش/بوکمارک حفظ شود. (قبل از ساخت جدول مقدار می‌گیرد تا اولین درخواست هم فیلتر شود)
        var uninvoicedOnly = <?= !empty($_GET['uninvoiced']) ? 1 : 0 ?>;
        // فیلتر «برچسب‌نشده‌ها» — همان الگو: وضعیت اولیه از آدرس (?unprinted_labels=1)
        var unprintedOnly = <?= !empty($_GET['unprinted_labels']) ? 1 : 0 ?>;
        // فیلتر «درخواست کست» — وضعیت اولیه از آدرس (?cast_requested=1 / ?cast_requested=0)
        var castFilterVal = '<?= htmlspecialchars((string) ($_GET['cast_requested'] ?? ''), ENT_QUOTES) ?>';
        var castRequestedOnly = (castFilterVal === '1') ? 1 : 0;
        // فیلتر «فوری» — وضعیت اولیه از آدرس (?urgent=1)
        var urgentOnly = <?= !empty($_GET['urgent']) ? 1 : 0 ?>;
        // فیلتر «عقب‌مانده‌های طراحی» — (?overdue=1)
        var overdueOnly = <?= !empty($_GET['overdue']) ? 1 : 0 ?>;
        // فیلتر «اسکن شد یا وضعیت غیرعادی» — (?scan_abnormal=1)
        var scanAbnormalOnly = <?= !empty($_GET['scan_abnormal']) ? 1 : 0 ?>;
        // نمایش/مخفی‌بودن کیس‌های «تحویل شد» — پیش‌فرض مخفی، ولی هنگام جست‌وجو نمایش داده می‌شوند.
        var showDeliveredOn = (localStorage.getItem('cases_show_delivered') === '1');

        // فیلتر سفارشی: کیس‌های تحویل‌شده را پیش‌فرض مخفی کن، مگر دکمهٔ نمایش روشن باشد
        // یا کاربر در حال جست‌وجو باشد (خواسته: با سرچ، کیس‌های تحویل‌شده هم بیایند).
        if (window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.ext && jQuery.fn.dataTable.ext.search && !window.__casesDeliveredFilterAdded) {
            window.__casesDeliveredFilterAdded = true;
            jQuery.fn.dataTable.ext.search.push(function(settings, searchData, dataIndex, rowData){
                if (!settings || !settings.nTable || settings.nTable.id !== 'cases-table') return true;
                if (showDeliveredOn) return true;
                try {
                    if (settings.oPreviousSearch && String(settings.oPreviousSearch.sSearch || '').trim() !== '') return true;
                    var pcols = settings.aoPreSearchCols || [];
                    for (var i = 0; i < pcols.length; i++) {
                        if (pcols[i] && String(pcols[i].sSearch || '').trim() !== '') return true;
                    }
                } catch (e) {}
                var stId = (rowData && rowData[35] !== undefined && rowData[35] !== null) ? String(rowData[35]) : '';
                return stId !== '4';
            });
        }

        if (window.jQuery && typeof jQuery.fn.DataTable === 'function') {
            var table = jQuery('#cases-table').DataTable({
                processing: true,
                serverSide: false,
                ajax: {
                    url: 'cases_data.php?mode=all',
                    dataSrc: 'data',
                    data: function(d) {
                        // Server-side jalali date-range filter (converted in cases_data.php)
                        d.date_from = jQuery('#date_from').val() || '';
                        d.date_to = jQuery('#date_to').val() || '';
                        // فیلتر کلینیک ('' = همه، '0' = بدون کلینیک، عدد = شناسهٔ کلینیک)
                        d.clinic_id = jQuery('#clinic_filter').val() || '';
                        // همیشه همهٔ کیس‌ها (از جمله تحویل‌شده‌ها) دریافت شوند تا جست‌وجو و
                        // فیلترِ سمت کلاینت روی آن‌ها هم کار کند.
                        d.show_delivered = 1;
                        // فقط کیس‌های «فاکتورنشده» (دکمهٔ نوار ابزار)
                        d.uninvoiced = uninvoicedOnly ? 1 : 0;
                        // فقط کیس‌هایی که برچسبشان چاپ نشده (دکمهٔ نوار ابزار)
                        d.unprinted_labels = unprintedOnly ? 1 : 0;
                        // فقط کیس‌هایی که از طراح درخواست کست شده است (یا فقط بدون آن)
                        d.cast_requested = castFilterVal;
                        d.urgent = urgentOnly ? 1 : 0;
                        d.overdue = overdueOnly ? 1 : 0;
                        d.scan_abnormal = scanAbnormalOnly ? 1 : 0;
                    }
                },
                order: [[11, 'desc']], // received_date column
                responsive: true,
                pageLength: 500,
                lengthMenu: [25, 50, 100, 250, 500, 1000, -1],
                // Place the SearchPanes feature into the table layout (DataTables 2.x)
                layout: {
                    top1: 'searchPanes'
                },
                searchPanes: {
                    layout: 'columns-2',
                    // INTEGER column positions -> creates panes ONLY for these columns.
                    // If empty, SearchPanes would create a pane for EVERY column.
                    columns: [2, 3, 4, 6, 8, 13, 17]  /* doctor, clinic, designer, service, shade, lab, status(text) */
                },
                columnDefs: [
                    // location/teeth (col 7): اجازه بده متن طولانی (شماره دندان‌ها) در ۲ ردیف بشکند؛
                    // محدودیت ۲ ردیف روی یک <div> داخلی اعمال می‌شود (نه روی خودِ td — چیدمان جدول را خراب می‌کند)
                    { targets: [7], width: '140px', createdCell: function(td, cellData){
                        td.style.whiteSpace = 'normal';
                        td.style.wordBreak = 'break-word';
                        td.title = String(cellData || '');
                    } },
                    // clean header for the plain-status pane (its <th> says "وضعیت (متن)")
                    { targets: [17], searchPanes: { header: 'وضعیت' } },
                    // ستون وضعیت (۱۰): متن طولانی در حداکثر دو ردیف؛ متن کامل در hover (title)
                    // کلیک روی سلول ⇢ همان مودالِ «تغییر وضعیت» برای همین یک کیس باز می‌شود.
                    { targets: [10], width: '150px', createdCell: function(td, cellData, rowData){
                        td.style.whiteSpace = 'normal';
                        td.style.wordBreak = 'break-word';
                        var stText = String(rowData[15] || '');
                        td.title = stText;
                        td.dataset.caseId = String(rowData[0]);
                        td.classList.add('js-case-status');
                        <?php if ($canChangeSingleStatus): ?>
                        td.style.cursor = 'pointer';
                        td.title = stText ? (stText + ' — کلیک: تغییر وضعیت') : 'کلیک: تغییر وضعیت';
                        <?php endif; ?>
                    } },
                    // ستون انتخاب (۰): کل سلول label است ⇢ انتخاب با یک کلیک/لمس هر جای سلول
                    { targets: [0], className: 'case-cb-cell', orderable: false, responsivePriority: 1 },
                    // ستون سایه (۸): رنگ زمینهٔ سلول = رنگ استاندارد سایه
                    { targets: [8], createdCell: function(td){
                        var el = td.querySelector('[data-shade-color]');
                        var c = el ? (el.getAttribute('data-shade-color') || '') : '';
                        if (c) { td.style.backgroundColor = c; td.style.color = '#1f2937'; td.style.fontWeight = '700'; td.style.boxShadow = 'inset 0 0 0 1px rgba(15,23,42,0.08)'; }
                    } }
                ],
                columns: [
                    { data: 0, orderable: false, searchable: false, render: function(data){ return '<label class="case-cb-wrap" title="انتخاب این کیس"><input type="checkbox" class="case-select-cb" value="' + data + '"></label>'; }, visible: <?= $canSelectCases ? 'true' : 'false' ?> },
                    { data: 0, render: function(data, type, row){
                        var num = data;
                        if (type === 'display' && row[14]) {
                            num = '<span style="background:#dcfce7; color:#166534; border-radius:6px; padding:2px 8px; font-weight:bold;" title="برچسب چاپ شده">' + data + '</span>';
                        }
                        if (type === 'display' && row[23]) {
                            // 🔥 فوری — اولِ ستونِ اول تا طراح بلافاصله ببیند
                            num = '<span style="background:#fee2e2; color:#b91c1c; border:1px solid #fecaca; border-radius:6px; padding:1px 6px; font-size:0.72rem; font-weight:bold; margin-left:2px;" title="کیس فوری — در اولویت طراحی">🔥 فوری</span> ' + num;
                        }
                        if (type === 'display' && row[22]) {
                            num += ' <span style="background:#ede9fe; color:#5b21b6; border:1px solid #ddd6fe; border-radius:6px; padding:1px 6px; font-size:0.72rem; font-weight:bold;" title="برای این کیس درخواست کست از طراح ثبت شده است">🦷 کست</span>';
                        }
                        if (type === 'display' && row[32]) {
                            var dlTxt = row[31] ? ('مهلت: ' + row[31]) : '';
                            num = '<span style="background:#fee2e2; color:#991b1b; border:1px solid #fecaca; border-radius:6px; padding:1px 6px; font-size:0.72rem; font-weight:bold; margin-left:2px;" title="مهلت طراحی گذشته و طراحی نهایی هنوز آپلود نشده — ' + dlTxt + '">⏰ عقب‌مانده</span> ' + num;
                        } else if (type === 'display' && row[33] === 'done_late') {
                            num += ' <span style="background:#ffedd5; color:#9a3412; border:1px solid #fed7aa; border-radius:6px; padding:1px 6px; font-size:0.72rem; font-weight:bold;" title="طراحی نهایی بعد از مهلت تعیین‌شده آپلود شده">⏱ با تأخیر</span>';
                        } else if (type === 'display' && row[33] === 'stopped') {
                            num += ' <span style="background:#e2e8f0; color:#334155; border:1px solid #cbd5e1; border-radius:6px; padding:1px 6px; font-size:0.72rem; font-weight:bold;" title="تایمر طراحی این کیس متوقف شده است">⏹ متوقف</span>';
                        }
                        if (type === 'display' && row[19]) {
                            num += ' <span style="background:#fee2e2; color:#b91c1c; border-radius:6px; padding:1px 6px; font-size:0.72rem; font-weight:bold;" title="کامنت یا فایل جدید از آخرین بازدید شما">💬 جدید</span>';
                        }
                        return num;
                    } },
                    { data: 1 },
                    { data: 24 }, /* clinic – نام کلینیک صاحبِ کیس */
                    { data: 12, visible: <?= $isDesigner ? 'false' : 'true' ?> }, /* designer – نام طراحِ واقعی فقط برای کاربران داخلی؛ برای نقش‌های بیرونی «طراح پیش‌فرض» */
                    { data: 2 },
                    { data: 3, render: function(data, type, row){
                        // نام اختصاری خدمت (اگر در صفحهٔ قیمت‌ها تعریف شده باشد) با نام کامل در tooltip
                        if (type !== 'display') return data;
                        var short = row[20] ? String(row[20]).trim() : '';
                        var full = data ? String(data) : '—';
                        if (!short) return full;
                        return '<span title="' + full.replace(/"/g, '&quot;') + '" style="border-bottom:1px dotted #94a3b8; cursor:help;">' + short + '</span>';
                    } },
                    { data: 4, render: function(data, type){ if (type !== 'display') return data; return '<div class="case-teeth-cell" title="' + (data ? String(data).replace(/"/g, '&quot;') : '') + '">' + (data || '') + '</div>'; } },
                    { data: 5 },
                    { data: 6, visible: <?= $isDesigner ? 'false' : 'true' ?> }, /* price – hidden for designers */
                    { data: 7 },
                    { data: 8 },
                    { data: 9, visible: <?= $isDesigner ? 'false' : 'true' ?> }, /* invoice – hidden for designers */
                    { data: 10, orderable: false, searchable: true, visible: <?= is_admin() ? 'true' : 'false' ?> },
                    { data: 13, orderable: false, searchable: false, render: function(data, type, row){
                        var html = String(data || 0);
                        var chips = [];
                        if (row[17]) chips.push('<span style="background:#e0f2fe; color:#0369a1; border-radius:6px; padding:1px 6px; font-size:0.72rem;" title="فایل خام این کیس قبلاً دانلود شده است">خام ✓</span>');
                        if (row[18]) chips.push('<span style="background:#f3e8ff; color:#6b21a8; border-radius:6px; padding:1px 6px; font-size:0.72rem;" title="فایل طراحی این کیس قبلاً دانلود شده است">طراحی ✓</span>');
                        if (chips.length) html += '<div style="margin-top:3px; line-height:1.5;">' + chips.join(' ') + '</div>';
                        return html;
                    } }, /* files count + download status */
                    { data: 16 }, /* receipt number */
                    { data: 11, orderable: false, searchable: false }, /* actions */
                    { data: 15, visible: false, searchable: true }, /* plain status text for SearchPanes */
                    { data: 21, visible: false, searchable: false }, /* quantity – فقط برای جمعِ «تعداد واحد» */
                    { data: 22, visible: false, searchable: false },  /* cast_requested – فقط برچسبِ «کست» */
                    { data: 23, visible: false, searchable: false }   /* is_urgent – فقط برچسبِ «فوری» */
                ],
                order: [[11, 'desc']], // received_date column always at index 11
                language: {
                    search: "جستجو:",
                    lengthMenu: "نمایش _MENU_ در هر صفحه",
                    info: "نمایش _START_ تا _END_ از _TOTAL_ مورد",
                    infoEmpty: "هیچ موردی یافت نشد",
                    infoFiltered: "(فیلتر شده از _MAX_ مورد)",
                    loadingRecords: "در حال بارگذاری...",
                    zeroRecords: "موردی یافت نشد",
                    emptyTable: "داده‌ای موجود نیست",
                    paginate: {
                        first: "اول",
                        previous: "قبلی",
                        next: "بعدی",
                        last: "آخر"
                    },
                    aria: {
                        sortAscending: ": مرتب‌سازی صعودی",
                        sortDescending: ": مرتب‌سازی نزولی"
                    }
                }
            });

            table.on('draw', function(){
                var info = table.page.info();
                jQuery('#cases-count').text(info.recordsDisplay);
                // مجموع تعداد واحدِ ردیف‌های قابل مشاهده (پس از اعمال فیلترها/جستجو).
                // ستون 21 = تعداد واحد (از cases_data.php)؛ به‌صورت متنی ذخیره می‌شود تا
                // DataTables آن را به ریاضی/مرتب‌سازی به‌عنوان عدد تفسیر نکند.
                var qtySum = 0;
                table.rows({ search: 'applied' }).every(function(){
                    var v = parseInt(String(this.data()[21] ?? '0'), 10);
                    if (!isNaN(v)) qtySum += v;
                });
                jQuery('#cases-qty-sum').text(qtySum.toLocaleString('en-US').replace(/\d/g, function(c){ return '۰۱۲۳۴۵۶۷۸۹'[c]; }));
                placeCasesToolbar();
            });

            // ── جای نوار ابزار و پنل‌های فیلتر ──
            // DataTables کادر جست‌وجو/تعداد را داخلِ کانتینر خودش و بالای جدول می‌سازد، ولی
            // نوار دکمه‌ها را باید خودمان داخل همان کانتینر و بلافاصله قبل از جدول بگذاریم
            // تا ترتیب از بالا به پایین این باشد:
            //    جست‌وجو  →  پنل‌های SearchPanes  →  ردیف دکمه‌ها  →  جدول
            // نتیجه: برای پرینت/دانلود/تغییر فیلتر لازم نیست کلی بالا و پایین برویم.
            function placeCasesToolbar(){
                var container = table.table().container();
                var bar = document.getElementById('cases-action-bar');
                if (container && bar && bar.parentNode !== container) {
                    // از خود جدول بالا می‌رویم تا به فرزندِ مستقیمِ کانتینر برسیم
                    var anchor = table.table().node();
                    while (anchor && anchor.parentNode && anchor.parentNode !== container) {
                        anchor = anchor.parentNode;
                    }
                    if (anchor && anchor.parentNode === container) {
                        container.insertBefore(bar, anchor);
                    }
                }
                // کانتینر پنل‌های SearchPanes را داخل هاستِ خودمان (بالای دکمه‌ها) می‌بریم
                var host = document.getElementById('searchpanes-host');
                var panes = container ? container.querySelector('.dtsp-panesContainer') : null;
                if (host && panes && panes.parentNode !== host) {
                    host.appendChild(panes);
                }
            }
            placeCasesToolbar();
            // اگر SearchPanes کمی دیرتر ساخته شد، در init هم دوباره تلاش می‌کنیم
            table.on('init', placeCasesToolbar);

            // نمایش/مخفی کردن ناحیهٔ فیلترها (تاریخ + پنل‌های SearchPanes) — وضعیت در حافظهٔ مرورگر می‌ماند
            function applyFiltersVisibility(open, btn){
                var area = document.getElementById('filters-area');
                var host = document.getElementById('searchpanes-host');
                if (area) area.style.display = open ? 'block' : 'none';
                if (host) host.classList.toggle('is-open', !!open);
                if (btn) btn.textContent = open ? '🙈 مخفی کردن فیلترها' : '🔍 فیلترها';
            }
            // Toggle the filters (date range + SearchPanes) visibility
            window.toggleFilters = function(){
                var area = document.getElementById('filters-area');
                var btn = document.getElementById('toggle-filters-btn');
                if (!area) return;
                var open = !(area.style.display === 'none' || area.style.display === '');
                applyFiltersVisibility(!open, btn);
                try { localStorage.setItem('cases_filters_open', open ? '0' : '1'); } catch(e){}
                // Ask SearchPanes to re-layout the panes after being shown/hidden
                try { if (table && table.searchPanes) table.searchPanes.resize(); } catch(e){}
            };
            // وضعیت باز/بستهٔ فیلترها را از دفعهٔ قبل یادمان بماند
            try {
                if (localStorage.getItem('cases_filters_open') === '1') {
                    applyFiltersVisibility(true, document.getElementById('toggle-filters-btn'));
                }
            } catch(e){}

            // نمایش/مخفی کردن کیس‌های «تحویل شد» (پیش‌فرض مخفی؛ با جست‌وجو خودکار نمایش داده می‌شوند)
            window.updateDeliveredBtn = function(){
                var b = document.getElementById('toggle-delivered-btn');
                if (!b) return;
                b.textContent = showDeliveredOn ? '🙉 مخفی کردن تحویل‌شده‌ها' : '🙈 نمایش تحویل‌شده‌ها';
            };
            window.toggleDelivered = function(){
                showDeliveredOn = !showDeliveredOn;
                try { localStorage.setItem('cases_show_delivered', showDeliveredOn ? '1' : '0'); } catch(e){}
                window.updateDeliveredBtn();
                // فیلتر سمت کلاینت است؛ نیازی به دریافت دوبارهٔ داده نیست.
                try { table.draw(false); } catch(e){}
            };
            if (typeof window.updateDeliveredBtn === 'function') window.updateDeliveredBtn();

            // ── فیلتر «فاکتورنشده» ──
            // کیسی که در هیچ فاکتوری نیامده: نه فاکتور پزشک/کلینیک (invoice_id)، نه فاکتور
            // طراح، نه فاکتور برون‌سپاری، نه فاکتور طلب از شعبه.
            window.updateUninvoicedBtn = function(){
                var b = document.getElementById('uninvoiced-btn');
                var hint = document.getElementById('uninvoiced-hint');
                if (hint) { hint.style.display = uninvoicedOnly ? 'inline' : 'none'; }
                if (!b) return;
                if (uninvoicedOnly) {
                    b.textContent = '🧾 فقط فاکتورنشده‌ها ✓';
                    b.style.background = '#b91c1c';
                    b.title = 'کلیک کنید تا همهٔ کیس‌ها نمایش داده شوند';
                } else {
                    b.textContent = '🧾 فاکتورنشده‌ها';
                    b.style.background = '#0d9488';
                    b.title = 'فقط کیس‌هایی که در هیچ فاکتوری نیامده‌اند';
                }
            };
            window.toggleUninvoiced = function(){
                uninvoicedOnly = uninvoicedOnly ? 0 : 1;
                window.updateUninvoicedBtn();
                // وضعیت در آدرس بماند تا با رفرش/اشتراک‌گذاری حفظ شود
                try {
                    var url = new URL(window.location.href);
                    if (uninvoicedOnly) { url.searchParams.set('uninvoiced', '1'); } else { url.searchParams.delete('uninvoiced'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            };
            window.updateUninvoicedBtn();
            // اگر با ?uninvoiced=1 باز شده باشد، عنوان جدول/دکمه از همان ابتدا درست باشد
            if (uninvoicedOnly) { try { table.ajax.reload(null, false); } catch(e){} }

            // ── فیلتر «برچسب‌نشده‌ها» ──
            // کیس‌هایی که برچسبشان هنوز چاپ نشده (label_printed_at خالی) — مکملِ
            // نشانگرِ سبزِ شمارهٔ کیس، برای پیدا کردن سریعِ کیس‌هایی که باید چاپ شوند.
            window.updateUnprintedBtn = function(){
                var b = document.getElementById('toggle-unprinted-btn');
                var hint = document.getElementById('unprinted-hint');
                if (hint) { hint.style.display = unprintedOnly ? 'inline' : 'none'; }
                if (!b) return;
                if (unprintedOnly) {
                    b.textContent = '🏷 فقط برچسب‌نشده‌ها ✓';
                    b.style.background = '#b91c1c';
                    b.title = 'کلیک کنید تا همهٔ کیس‌ها نمایش داده شوند';
                } else {
                    b.textContent = '🏷 برچسب‌نشده‌ها';
                    b.style.background = '#ea580c';
                    b.title = 'فقط کیس‌هایی که برچسبشان هنوز چاپ نشده است';
                }
            };
            window.toggleUnprintedLabels = function(){
                unprintedOnly = unprintedOnly ? 0 : 1;
                window.updateUnprintedBtn();
                // وضعیت در آدرس بماند تا با رفرش/اشتراک‌گذاری حفظ شود
                try {
                    var url = new URL(window.location.href);
                    if (unprintedOnly) { url.searchParams.set('unprinted_labels', '1'); } else { url.searchParams.delete('unprinted_labels'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            };
            window.updateUnprintedBtn();
            if (unprintedOnly) { try { table.ajax.reload(null, false); } catch(e){} }

            // ── فیلتر «درخواست کست» ──
            // کیس‌هایی که برایشان «درخواست کست از طراح» ثبت شده است؛ طراح با این فیلتر
            // فقط کارهایی را می‌بیند که باید کست/مدل آن‌ها را تحویل دهد.
            window.updateCastBtn = function(){
                var b = document.getElementById('toggle-cast-btn');
                if (!b) return;
                if (castRequestedOnly) {
                    b.textContent = '🦷 فقط درخواست‌کست‌ها ✓';
                    b.style.background = '#b91c1c';
                    b.title = 'کلیک کنید تا همهٔ کیس‌ها نمایش داده شوند';
                } else {
                    b.textContent = '🦷 درخواست کست';
                    b.style.background = '#7c3aed';
                    b.title = 'فقط کیس‌هایی که از طراح درخواست کست شده است';
                }
            };
            window.toggleCastRequested = function(){
                // دکمهٔ نوار ابزار فقط حالت «دارای درخواست کست» را روشن/خاموش می‌کند
                castFilterVal = (castFilterVal === '1') ? '' : '1';
                castRequestedOnly = (castFilterVal === '1') ? 1 : 0;
                var sel = document.getElementById('cast_filter');
                if (sel) sel.value = castFilterVal;
                window.updateCastBtn();
                try {
                    var url = new URL(window.location.href);
                    if (castFilterVal !== '') { url.searchParams.set('cast_requested', castFilterVal); } else { url.searchParams.delete('cast_requested'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            };
            window.updateCastBtn();
            if (castFilterVal !== '') { try { table.ajax.reload(null, false); } catch(e){} }

            // فیلتر کشویی «درخواست کست» در پنل فیلترها (هر سه حالت: همه/دارد/ندارد)
            jQuery('#cast_filter').on('change', function(){
                castFilterVal = String(jQuery(this).val() || '');
                castRequestedOnly = (castFilterVal === '1') ? 1 : 0;
                window.updateCastBtn();
                try {
                    var url = new URL(window.location.href);
                    if (castFilterVal !== '') { url.searchParams.set('cast_requested', castFilterVal); } else { url.searchParams.delete('cast_requested'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            });

            // ── فیلتر «فوری‌ها» ──
            // کیس‌هایی که «فوری» علامت خورده‌اند؛ طراح با این فیلتر فقط کارهای
            // اولویت‌دار را می‌بیند و می‌تواند اولویتِ طراحی را بر همان اساس بچیند.
            window.updateUrgentBtn = function(){
                var b = document.getElementById('toggle-urgent-btn');
                if (!b) return;
                if (urgentOnly) {
                    b.textContent = '🔥 فقط فوری‌ها ✓';
                    b.style.background = '#0F172A';
                    b.title = 'کلیک کنید تا همهٔ کیس‌ها نمایش داده شوند';
                } else {
                    b.textContent = '🔥 فوری‌ها';
                    b.style.background = '#dc2626';
                    b.title = 'فقط کیس‌های فوری (اولویتِ طراحی)';
                }
            };
            window.toggleUrgent = function(){
                urgentOnly = urgentOnly ? 0 : 1;
                window.updateUrgentBtn();
                try {
                    var url = new URL(window.location.href);
                    if (urgentOnly) { url.searchParams.set('urgent', '1'); } else { url.searchParams.delete('urgent'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            };
            window.updateUrgentBtn();
            if (urgentOnly) { try { table.ajax.reload(null, false); } catch(e){} }

            // ── فیلتر «عقب‌مانده‌های طراحی» ──
            // کیس‌هایی که مهلت طراحی‌شان (۴۸ ساعت برای ≤۱۰ واحد، ۷۲ ساعت برای >۱۰ واحد،
            // با احتساب پنجرهٔ ۷ تا ۱۶ و حذف جمعه/تعطیلات) گذشته و طراحی نهایی نیامده است.
            window.updateOverdueBtn = function(){
                var b = document.getElementById('toggle-overdue-btn');
                if (!b) return;
                if (overdueOnly) {
                    b.textContent = '⏰ فقط عقب‌مانده‌ها ✓';
                    b.style.background = '#0F172A';
                    b.title = 'کلیک کنید تا همهٔ کیس‌ها نمایش داده شوند';
                } else {
                    b.textContent = '⏰ عقب‌مانده‌های طراحی';
                    b.style.background = '#991b1b';
                    b.title = 'فقط کیس‌هایی که مهلت طراحی آن‌ها گذشته و طراحی نهایی هنوز آپلود نشده است';
                }
            };
            window.toggleOverdue = function(){
                overdueOnly = overdueOnly ? 0 : 1;
                window.updateOverdueBtn();
                try {
                    var url = new URL(window.location.href);
                    if (overdueOnly) { url.searchParams.set('overdue', '1'); } else { url.searchParams.delete('overdue'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            };
            window.updateOverdueBtn();
            if (overdueOnly) { try { table.ajax.reload(null, false); } catch(e){} }

            // ── فیلتر «اسکن شد / غیرعادی» ──
            // کیس‌های با وضعیت «اسکن شد» یا هر وضعیت غیرعادی (is_abnormal یا sort_order > 30)
            window.updateScanAbnormalBtn = function(){
                var b = document.getElementById('toggle-scan-abnormal-btn');
                if (!b) return;
                if (scanAbnormalOnly) {
                    b.textContent = '🧪 اسکن‌شد/غیرعادی ✓';
                    b.style.background = '#0F172A';
                    b.title = 'کلیک کنید تا همهٔ کیس‌ها نمایش داده شوند';
                } else {
                    b.textContent = '🧪 اسکن‌شد / غیرعادی';
                    b.style.background = '#0891b2';
                    b.title = 'فقط کیس‌های با وضعیت «اسکن شد» یا وضعیت غیرعادی';
                }
            };
            window.toggleScanAbnormal = function(){
                scanAbnormalOnly = scanAbnormalOnly ? 0 : 1;
                window.updateScanAbnormalBtn();
                try {
                    var url = new URL(window.location.href);
                    if (scanAbnormalOnly) { url.searchParams.set('scan_abnormal', '1'); } else { url.searchParams.delete('scan_abnormal'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            };
            window.updateScanAbnormalBtn();
            if (scanAbnormalOnly) { try { table.ajax.reload(null, false); } catch(e){} }

            // فیلتر کلینیک: با تغییرِ انتخاب، جدول فوراً دوباره بارگذاری شود
            // (قبلاً فقط در دادهٔ درخواست خوانده می‌شد و بدون زدن «اعمال بازه تاریخ» هیچ اتفاقی نمی‌افتاد)
            jQuery('#clinic_filter').on('change', function(){
                try {
                    var url = new URL(window.location.href);
                    var v = jQuery(this).val() || '';
                    if (v !== '') { url.searchParams.set('clinic_id', v); } else { url.searchParams.delete('clinic_id'); }
                    window.history.replaceState({}, '', url.toString());
                } catch(e){}
                try { table.ajax.reload(); } catch(e){}
            });

            // Date-range filter (reload with the jalali range → server converts to gregorian)
            jQuery('#date-filter-form').on('submit', function(e){
                e.preventDefault();
                table.ajax.reload();
            });
            jQuery('#clear-date-filter').on('click', function(){
                jQuery('#date_from').val('');
                jQuery('#date_to').val('');
                try { jQuery('#date_from').persianDatepicker('destroy'); } catch(e){}
                try { jQuery('#date_to').persianDatepicker('destroy'); } catch(e){}
                initJalaliPicker('#date_from');
                initJalaliPicker('#date_to');
                table.ajax.reload();
            });

            // ── قیمت‌گذاری خدمت: تعداد دستی + قیمت پله‌ای ──
            // قواعد هر خدمت از قالب می‌آید: window.__SVC_PRICING__ = { id: {qty_manual, base_units, extra_unit_price, price} }
            function servicePricing(serviceId){
                var m = window.__SVC_PRICING__ || {};
                return m[serviceId] || { qty_manual: 0, base_units: 1, extra_unit_price: null, price: 0, fixed_qty: 0 };
            }
            function faNum(n){ return String(n).replace(/\d/g, function(c){ return '۰۱۲۳۴۵۶۷۸۹'[c]; }); }
            function tomanLabel(n){ return faNum(Number(n || 0).toLocaleString('en-US')); }
            function isManualQty(){
                var sid = jQuery('#case-service-id').val();
                return sid ? !!servicePricing(sid).qty_manual : false;
            }
            // خدماتی که قیمتشان مستقل از تعداد است (مثل «طرح درمان الاینر شفاف»)
            function isFixedQty(){
                var sid = jQuery('#case-service-id').val();
                return sid ? !!servicePricing(sid).fixed_qty : false;
            }
            // حالت تعداد: خدمت‌هایی مثل الاینر تعداد دستی دارند، بقیه خودکار از دندان‌ها/فک
            function applyQtyMode(){
                var manual = isManualQty();
                var fixed  = isFixedQty();
                var qty = jQuery('#case-quantity');
                var hint = document.getElementById('case-qty-hint');
                if (fixed) {
                    qty.prop('readonly', true).css({ background: '#f3f4f6', cursor: 'not-allowed' });
                    if (hint) { hint.textContent = '(تعداد ثابت ۱ — یک فک یا دو فک، مبلغ یکسان)'; hint.style.color = '#7c3aed'; hint.style.fontWeight = '600'; }
                } else if (manual) {
                    qty.prop('readonly', false).css({ background: '#fff', cursor: 'auto' });
                    if (hint) { hint.textContent = '(این خدمت تعداد دستی دارد — مثل ۱۰ یا ۲۰ الاینر)'; hint.style.color = '#0369a1'; hint.style.fontWeight = '600'; }
                } else {
                    qty.prop('readonly', true).css({ background: '#f3f4f6', cursor: 'not-allowed' });
                    if (hint) { hint.textContent = '(خودکار)'; hint.style.color = '#64748b'; hint.style.fontWeight = '400'; }
                }
                return manual;
            }
            // تعداد خودکار از روی انتخاب دندان‌ها/فک
            function autoQuantityValue(){
                var loc = jQuery('#case-location-type').val();
                if (loc === 'both') return 2;
                if (loc === 'upper' || loc === 'lower') return 1;
                var v = (window.CaseTeethPicker ? CaseTeethPicker.getValue() : '') || jQuery('#case-teeth').val() || '';
                var n = countTeethFromValue(v);
                return n > 0 ? n : 1;
            }
            // یادداشت «مبلغ خدمت» زیر فیلد فی: قیمت پایه + تعداد واحد اضافه × نرخ هر واحد اضافه
            function applyServicePricingNote(){
                var note = document.getElementById('case-price-note');
                if (!note) return;
                var sid = jQuery('#case-service-id').val();
                var unit = parseFloat(jQuery('#case-unit-price').val() || '0') || 0;
                var qty  = parseInt(jQuery('#case-quantity').val() || '1', 10) || 1;
                if (!sid || unit <= 0) { note.style.display = 'none'; note.textContent = ''; return; }
                var p = servicePricing(sid);
                var extra = (p.extra_unit_price === null || p.extra_unit_price === undefined) ? unit : Number(p.extra_unit_price);
                var baseUnits = p.base_units || 1;
                var extraUnits = Math.max(0, qty - baseUnits);
                var total = unit + (extraUnits * extra);
                if (extraUnits <= 0 && !p.qty_manual) { note.style.display = 'none'; note.textContent = ''; return; }
                note.innerHTML = 'مبلغ خدمت: ' + tomanLabel(unit) + ' (تا ' + faNum(baseUnits) + ' واحد)'
                    + (extraUnits > 0 ? ' + ' + faNum(extraUnits) + ' × ' + tomanLabel(extra) : '')
                    + ' = <b>' + tomanLabel(total) + '</b> تومان';
                note.style.display = 'block';
            }

            // ── Teeth ↔ location ↔ quantity auto logic ──
            function countTeethFromValue(v){
                if (!v) return 0;
                var n = 0;
                String(v).split(',').forEach(function(g){ g.split('_').forEach(function(t){ if (String(t).trim()) n++; }); });
                return n;
            }
            function updateTeethForLocation(){
                var loc = jQuery('#case-location-type').val();
                var picker = document.getElementById('case-teeth-picker');
                if (!picker) return;
                if (loc === 'upper' || loc === 'lower' || loc === 'both') {
                    // A whole jaw → no individual teeth selectable
                    picker.classList.add('is-disabled');
                    if (window.CaseTeethPicker) { CaseTeethPicker.reset(); }
                    else { jQuery('#case-teeth').val(''); }
                } else {
                    picker.classList.remove('is-disabled');
                }
            }
            function updateCaseQuantity(){
                var qty = jQuery('#case-quantity');
                if (!qty.length) return;
                // خدمتِ «تعداد ثابت» (طرح درمان الاینر): همیشه ۱ — فک بالا/پایین/هر دو تفاوتی ندارد
                if (isFixedQty()) {
                    qty.val(1);
                    applyDesignFee();
                    applyServicePricingNote();
                    return;
                }
                var manual = isManualQty();
                var autoVal = autoQuantityValue();
                // در حالت «تعداد دستی» (مثل الاینر) مقدار واردشدهٔ کاربر دست‌نخورده می‌ماند
                if (!manual || !parseInt(qty.val(), 10)) {
                    qty.val(autoVal);
                }
                // با تغییر تعداد (دندان/فک)، هزینه طراحی هم دوباره محاسبه شود.
                // مقدار دادن برنامه‌ای به #case-quantity رویداد change را آتش نمی‌زند،
                // پس بدون این فراخوانی، هزینه‌ی طراحیِ محاسبه‌شده برای تعدادِ قبلی باقی می‌ماند
                // (باگِ وابسته به ترتیب انتخاب خدمت/طراح/دندان).
                applyDesignFee();
                applyServicePricingNote();
            }
            jQuery(document).on('change', '#case-location-type', function(){
                updateTeethForLocation();
                updateCaseQuantity();
            });
            jQuery(document).on('click', '#case-teeth-picker .case-tooth-button, #case-teeth-picker .case-bridge-key, #case-teeth-picker .case-teeth-picker__clear', function(){
                setTimeout(updateCaseQuantity, 10);
            });

            jQuery('#add-case-btn').on('click', function(e){
                e.preventDefault();
                resetCaseFormToNew();
                openCaseModal('افزودن کیس جدید', true);
            });

            // Auto-open modal with parent_id from URL parameter ?add_sub=XXX
            var urlParams = new URLSearchParams(window.location.search);
            var addSub = urlParams.get('add_sub');
            if (addSub) {
                resetCaseFormToNew();
                jQuery('#case-parent-id').val(addSub);
                // Prefill from the parent case to save time
                var parentCase = <?= json_encode($addSubParent ?? null, JSON_UNESCAPED_UNICODE) ?>;
                if (parentCase) {
                    // ⚠️ پرچمِ «پیش‌پرشدنِ کیس زیرمجموعه» قبل از باز کردنِ مودال ست شود،
                    // وگرنه openCaseModal کلینیکِ ارث‌رسیده را با کلینیکِ پیش‌فرضِ پزشک
                    // بازنویسی می‌کند (باگِ گزارش‌شده: کلینیکِ کیسِ اصلی از دست می‌رفت).
                    window.__SUBCASE_PREFILL__ = true;

                    jQuery('#case-type').val(parentCase.case_type || 'doctor');
                    toggleCaseType(jQuery('#case-type').val());
                    // ── لابراتوار همکار/برون‌سپاری و برون‌سپاری جانبی از کیس اصلی ارث می‌رسد ──
                    var parentCaseType = String(parentCase.case_type || 'doctor');
                    if (parentCaseType === 'lab_in' || parentCaseType === 'lab_out') {
                        keepLabOption('#case-lab-id', parentCase.lab_id);
                        jQuery('#case-lab-id').val(parentCase.lab_id || '');
                    }
                    keepLabOption('#case-outsourced-lab', parentCase.outsourced_lab_id);
                    jQuery('#case-outsourced-lab').val(parentCase.outsourced_lab_id || '');
                    keepPriceOption('#case-outsourced-service', parentCase.outsourced_service_id);
                    jQuery('#case-outsourced-service').val(parentCase.outsourced_service_id || '');
                    jQuery('#case-outsourced-qty').val(parentCase.outsourced_qty || 0);
                    if (parentCase.outsourced_rate != null && parentCase.outsourced_rate !== '') {
                        jQuery('#case-outsourced-rate').val(parentCase.outsourced_rate);
                    }
                    // اگر کیس اصلی برون‌سپاری جانبی دارد، پنل آن در فرم زیرمجموعه باز شود
                    if ((parentCase.outsourced_lab_id || parentCase.outsourced_service_id) && !window.__SUBCASE_SIDE_OPENED__) {
                        var soBodySub = document.getElementById('side-outsource-body');
                        if (soBodySub && soBodySub.style.display === 'none') {
                            var soToggleSub = document.getElementById('side-outsource-toggle');
                            if (soToggleSub) soToggleSub.click();
                        }
                        window.__SUBCASE_SIDE_OPENED__ = true;
                    }
                    keepDoctorOption(parentCase.doctor_id);
                    jQuery('#case-doctor-id').val(parentCase.doctor_id || '');
                    // کلینیکِ کیسِ اصلی (اول گزینه را اضافه کن، بعد مقدار بده)
                    keepClinicOption(parentCase.clinic_id);
                    jQuery('#case-clinic-id').val(parentCase.clinic_id || '');
                    jQuery('#case-patient-name').val(parentCase.patient_name || '');
                    jQuery('#case-location-type').val(parentCase.location_type || '');
                    // سایه هم ارث می‌رسد (کیسِ زیرمجموعه معمولاً همان بیمار/رنگ است)
                    jQuery('#case-shade').val(parentCase.shade || '');
                    if (window.ShadePickerSync) window.ShadePickerSync();

                    // ─── خدمتِ کیسِ زیرمجموعه (هوشمند) ───
                    // اگر کیسِ اصلی «پایه اباتمنت/کاستوم اباتمنت» باشد، خدمتِ مکمل
                    // خودکار انتخاب می‌شود؛ وگرنه همان خدمتِ کیسِ اصلی کپی می‌شود.
                    var suggestMap = window.__SUBCASE_SUGGEST__ || {};
                    var parentSvc = String(parentCase.service_id || '');
                    var suggestedSvc = suggestMap[parentSvc] || parentSvc;
                    jQuery('#case-service-id').val(suggestedSvc || '');
                    // برای خدمتی که نیازمند اسکن‌بادی/اتصال/فیکسچر است، فیلدها را نشان بده.
                    // (قبل از خواندنِ قیمت‌ها: تا «نوع اتصال» پیش‌فرضِ چسب‌شونده ست شود.)
                    if (typeof toggleCaseScanBodyField === 'function') toggleCaseScanBodyField();
                    // پیش‌فرضِ طراح برای خدمت (اگر طراح خالی ماند) — پیش از خواندنِ فی طراحی
                    syncDesignerWithService('init');
                    // ⚠️ .val() رویدادِ change را آتش نمی‌زند. چون در این لحظه مودال هنوز
                    // بسته است، بعضی هندلرهای change به عناصرِ موجود در فرم وابسته‌اند؛
                    // بنابراین فی خدمت و فی طراحی مستقیماً از get_price خوانده می‌شوند تا
                    // فرمِ کیسِ زیرمجموعه با فیلدهای خالی باز نشود.
                    if (suggestedSvc) {
                        // یک تیک صبر می‌کنیم تا اجرای کل اسکریپت تمام شود و همهٔ توابعِ
                        // قیمت (فی خدمت/فی طراحی) قطعاً تعریف شده باشند. بدون این کار،
                        // اگر تعریفِ یکی از آن‌ها بعد از این نقطه باشد، خطای
                        // «... is not a function» رخ می‌دهد و مودال اصلاً باز نمی‌شود.
                        setTimeout(function () {
                            loadSubCasePricingFromDb(String(suggestedSvc),
                                String(parentCase.doctor_id || ''),
                                String(parentCase.lab_id || ''),
                                String(parentCase.case_type || 'doctor'));
                        }, 0);
                    }

                    // وضعیت هم معادل کیسِ اصلی انتخاب می‌شود (اول گزینه را اضافه کن، بعد مقدار بده)
                    // نکته: اگر وضعیتِ کیسِ اصلی برای این کاربر مجاز نباشد، keepStatusOption
                    // گزینه‌اش را اضافه نمی‌کند و انتخاب خالی می‌ماند (تا مجوزها نقض نشوند).
                    // برای پزشک، #case-status-id یک input مخفی است و .val() روی آن هم کار می‌کند.
                    keepStatusOption(parentCase.status_id);
                    jQuery('#case-status-id').val(parentCase.status_id || '');
                    if (window.CaseTeethPicker) { CaseTeethPicker.setValue(parentCase.teeth || ''); }
                    else { jQuery('#case-teeth').val(parentCase.teeth || ''); }
                    jQuery('#case-received-date').val(parentCase.received_date_jalali || todayJalali);
                    updateTeethForLocation();
                    updateCaseQuantity();
                    // «درخواست کست» کیسِ زیرمجموعه هم از کیسِ اصلی ارث می‌رسد
                    var castSub = document.getElementById('case-cast-requested');
                    if (castSub) castSub.checked = !!Number(parentCase.case_cast_requested || 0);
                    var hasParentOutRate = parentCase.outsourced_rate != null && parentCase.outsourced_rate !== '';
                    if (typeof syncLabFeeField === 'function') syncLabFeeField({ noFetch: hasParentOutRate });
                    <?php if (!$isDoctor): ?>
                    setTimeout(function(){ initCaseReceivedDate(); }, 100);
                    <?php endif; ?>
                }
                openCaseModal('افزودن کیس زیرمجموعه برای کیس #' + addSub, true);
                window.__SUBCASE_PREFILL__ = false;
            }

            jQuery(document).on('click', '.edit-case', function(e){
                e.preventDefault();
                var id = jQuery(this).data('id');
                jQuery.getJSON('get_case.php', { id: id }, function(resp){
                    if (resp.success) {
                        populateCaseForm(resp.case);
                        openCaseModal('ویرایش کیس #' + id);
                    } else {
                        alert('خطا در دریافت اطلاعات کیس');
                    }
                }).fail(function(){ alert('خطا در دریافت اطلاعات'); });
            });

            var deleteId = null;
            jQuery(document).on('click', '.delete-case', function(e){
                e.preventDefault();
                deleteId = jQuery(this).data('id');
                jQuery('#delete-modal').css({display: 'flex'});
            });
            jQuery('#delete-confirm').on('click', function(){
                if (!deleteId) return;
                jQuery('#delete-modal').css({display: 'none'});
                jQuery.ajax({
                    url: 'delete_case.php',
                    type: 'POST',
                    data: { id: deleteId, _csrf_token: '<?= htmlspecialchars($csrf_token) ?>' },
                    beforeSend: function(xhr) {
                        xhr.setRequestHeader('X-CSRF-Token', '<?= htmlspecialchars($csrf_token) ?>');
                    },
                    success: function(resp){
                        try { var j = (typeof resp === 'string') ? JSON.parse(resp) : resp; } catch(e){ j = { success: false }; }
                        if (j.success) { table.ajax.reload(null, false); }
                        else { alert('حذف انجام نشد'); }
                    },
                    error: function(){ alert('خطا در حذف'); }
                });
            });
            jQuery('#delete-cancel').on('click', function(){
                jQuery('#delete-modal').css({display: 'none'});
                deleteId = null;
            });

            // ─── نمایش واضح خطاهای ذخیرهٔ کیس (به‌جای «خطا در سرور» یا فقط دیدن در تب Network) ───
            function caseEscHtml(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
            function showCaseFormMsg(kind, text, details){
                var box = document.getElementById('case-form-error');
                if (!box) { alert(text || 'خطا'); return; }
                var isOk = (kind === 'ok');
                var html = '<strong>' + (isOk ? '⚠️' : '❌') + ' ' + caseEscHtml(text || (isOk ? 'هشدار' : 'ذخیره انجام نشد.')) + '</strong>';
                if (details && details.length) {
                    html += '<ul>';
                    details.forEach(function(d){ html += '<li>' + caseEscHtml(d) + '</li>'; });
                    html += '</ul>';
                }
                box.innerHTML = html;
                box.style.background = isOk ? '#fffbeb' : '#fef2f2';
                box.style.borderColor = isOk ? '#fcd34d' : '#fca5a5';
                box.style.color = isOk ? '#92400e' : '#991b1b';
                box.style.display = 'block';
                try { box.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch(e){}
            }
            function clearCaseFormMsg(){
                var box = document.getElementById('case-form-error');
                if (box) { box.style.display = 'none'; box.innerHTML = ''; }
            }
            /** کدهای خطای آپلود را به متن فارسی تبدیل می‌کند */
            function caseUploadErrText(code){
                var s = String(code || '');
                var m = s.match(/^upload_error_\d+_(\d+)$/);
                if (m) {
                    var map = {
                        1: 'حجم فایل از حد مجاز سرور بیشتر است (upload_max_filesize)',
                        2: 'حجم فایل از حد مجاز فرم بیشتر است',
                        3: 'آپلود فایل ناقص ماند — دوباره تلاش کنید',
                        4: 'فایلی انتخاب نشده بود',
                        6: 'پوشهٔ موقت روی سرور موجود نیست',
                        7: 'نوشتن فایل روی سرور ممکن نشد (دسترسی پوشهٔ uploads)',
                        8: 'آپلود به دلیل تنظیمات سرور متوقف شد'
                    };
                    return map[parseInt(m[1], 10)] || ('خطای آپلود شماره ' + m[1]);
                }
                var e = s.match(/^ext_not_allowed_(.+)$/);
                if (e) return 'پسوند «.' + e[1] + '» مجاز نیست.';
                if (s === 'db_insert_error') return 'ثبت فایل در دیتابیس انجام نشد.';
                if (s.indexOf('move_failed') === 0) return 'ذخیرهٔ فایل روی سرور انجام نشد (دسترسی پوشهٔ uploads).';
                if (s === 'cannot_create_dir') return 'ساخت پوشهٔ فایل‌های کیس ممکن نشد.';
                return s;
            }
            /** خطاهای سرور را از پاسخ (حتی پاسخ با کد خطا) بیرون می‌کشد */
            function caseErrDetails(j){
                if (!j) return [];
                if (Array.isArray(j.errors) && j.errors.length) return j.errors.map(String);
                if (Array.isArray(j.upload_errors) && j.upload_errors.length) return j.upload_errors.map(caseUploadErrText);
                return [];
            }

            // ── توکنِ یکتای ارسالِ کیس (idempotency) ──
            // الگوی «تصادفی + زمان» تا در جلسه‌های هم‌زمان هم یکتا باشد.
            function genCaseSubmitToken(){
                var rnd = '';
                try {
                    if (window.crypto && window.crypto.getRandomValues) {
                        var a = new Uint8Array(16);
                        window.crypto.getRandomValues(a);
                        for (var i = 0; i < a.length; i++) { rnd += ('0' + a[i].toString(16)).slice(-2); }
                    }
                } catch (err) {}
                if (!rnd) {
                    rnd = Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
                }
                return 'c' + Date.now().toString(36) + '-' + rnd;
            }

            function openCaseModal(title, isAdd){
                clearCaseFormMsg();
                jQuery('#case-modal-title').text(title || 'افزودن کیس جدید');
                jQuery('#case-modal').css({display: 'flex'});
                if (isAdd) {
                    // ── توکنِ یکتای ارسال ──
                    // برای هر بار «باز کردنِ فرمِ کیس جدید» یک توکن تازه ساخته می‌شود.
                    // اگر اینترنت وسط ذخیره قطع شود و کاربر دوباره تلاش کند، همان توکن
                    // دوباره فرستاده می‌شود تا سرور کیسِ تکراری نسازد.
                    window.__CASE_SUBMIT_TOKEN__ = genCaseSubmitToken();
                    // طراح همیشه «طراح پیش‌فرض» است + گروه‌های فایل خالی
                    var did = Number('<?= (int) $defaultDesignerId ?>') || 0;
                    // اگر پزشک از قبل انتخاب شده باشد، طراح پیش‌فرضِ اختصاصیِ او مقدم است
                    var preDoc = String(jQuery('#case-doctor-id').val() || '');
                    var preDocMap = window.__DOC_DEFAULT_DESIGNER__ || {};
                    if (preDoc && preDocMap[preDoc]) did = Number(preDocMap[preDoc]) || did;
                    if (did) jQuery('#case-designer-id').val(did);
                    // کلینیک پیش‌فرضِ فرمِ جدید: اگر پزشکی انتخاب شده باشد، کلینیکِ اصلی‌اش.
                    // ⚠️ در حالت «کیس زیرمجموعه» نباید اجرا شود، وگرنه کلینیکی که از
                    // کیسِ اصلی ارث رسیده با کلینیکِ پیش‌فرضِ پزشک بازنویسی می‌شود.
                    if (!window.__SUBCASE_PREFILL__) {
                        syncCaseClinicFromDoctor();
                    }
                    // هنگام افزودن کیس، سایه‌ی انتخاب‌شده از قبل نباید باقی بماند
                    jQuery('#case-shade').val('');
                    if (window.ShadePickerSync) window.ShadePickerSync();
                    var pwEl = document.getElementById('case-files-progress');
                    if (pwEl) pwEl.style.display = 'none';
                    if (window.CaseFiles) window.CaseFiles.reset();
                    if (window.CaseLibAttach) window.CaseLibAttach.reset();
                }
                if (!jQuery('#case-received-date').val()) {
                    jQuery('#case-received-date').val(todayJalali);
                }
                // هنگام ویرایش، همیشه «تاریخ دریافتِ» دیتابیس اعمال شود (به امروز نرود)
                if (!isAdd && editReceivedJalali) {
                    jQuery('#case-received-date').val(editReceivedJalali);
                }
                updateTeethForLocation();
                updateCaseQuantity();
                <?php if (!$isDoctor): ?>
                setTimeout(function(){ initCaseReceivedDate(); }, 100);
                <?php endif; ?>
            }
            // ─── ریستِ کاملِ فرمِ «کیس جدید» ───
            // reset() فقط مقادیر را برمی‌گرداند؛ فیلدهای شرطی (نوع اسکن‌بادی/اتصال/فیکسچر،
            // لابراتوار، برون‌سپاری جانبی و ...) و وضعیتِ سایه/دندان/فایل‌ها/قیمت‌ها پاک
            // نمی‌شدند و بعد از ذخیرهٔ کیسِ زیرمجموعه در فرمِ بعدی باقی می‌ماندند.
            function resetCaseFormToNew(){
                var formEl = jQuery('#case-form')[0];
                if (formEl) formEl.reset();
                clearCaseFormMsg();
                priceStateReset();
                jQuery('#case-id').val('');
                jQuery('#case-parent-id').val('');
                if (window.CaseTeethPicker) { CaseTeethPicker.reset(); }
                else { jQuery('#case-teeth').val(''); }
                jQuery('#case-shade').val('');
                if (window.ShadePickerSync) window.ShadePickerSync();
                // نوع کیس → پیش‌فرض «کیس دکتر» و مخفی‌شدن فیلدهای وابسته (لابراتوار/برون‌سپاری)
                var typeSel = document.getElementById('case-type');
                if (typeSel) typeSel.value = 'doctor';
                if (typeof toggleCaseType === 'function') toggleCaseType('doctor');
                // نوع اسکن‌بادی / اتصال / فیکسچر + دکمهٔ «ذخیره و ایجاد کیس زیرمجموعه»
                if (typeof toggleCaseScanBodyField === 'function') toggleCaseScanBodyField();
                // یادداشت‌های راهنما
                var dn = document.getElementById('case-design-note'); if (dn) { dn.textContent = ''; dn.style.display = 'none'; }
                var pn = document.getElementById('case-price-note'); if (pn) { pn.textContent = ''; pn.style.display = 'none'; }
                var fn = document.getElementById('case-design-fee-note'); if (fn) { fn.textContent = ''; fn.style.display = 'none'; }
                // برون‌سپاری جانبی (پنل جمع‌شده) → بسته شود
                var soBody = document.getElementById('side-outsource-body');
                if (soBody) soBody.style.display = 'none';
                var soCaret = document.querySelector('.side-outsource-caret');
                if (soCaret) soCaret.textContent = '▾';
                // فایل‌ها + پیشرفت آپلود
                if (window.CaseFiles) window.CaseFiles.reset();
                if (window.CaseLibAttach) window.CaseLibAttach.reset();
                var progWrap = document.getElementById('case-files-progress');
                if (progWrap) progWrap.style.display = 'none';
                // دکمهٔ ذخیره
                jQuery('#case-save').prop('disabled', false).text('ذخیره');
                // توکن ارسال
                window.__CASE_SUBMIT_TOKEN__ = null;
                editReceivedJalali = '';
            }

            function closeCaseModal(){
                jQuery('#case-modal').css({display: 'none'});
                // ریستِ کامل (مقادیر + فیلدهای شرطی + سایه/دندان/فایل‌ها/قیمت‌ها)
                resetCaseFormToNew();
                // دکمهٔ «ذخیره و ایجاد کیس زیرمجموعه» با ریستِ فرم پنهان شود
                var subBtn = document.getElementById('case-save-and-sub');
                if (subBtn) subBtn.style.display = 'none';
                window.__SUBCASE_NEXT__ = false;
                setTimeout(function(){ jQuery('#case-received-date').val(''); }, 100);
            }
            jQuery('#case-cancel').on('click', function(){ closeCaseModal(); });
            // دکمهٔ «ذخیره و ایجاد کیس زیرمجموعه»: پرچمِ fallback برای مرورگرهای قدیمی که
            // submitter را در رویداد submit نمی‌دهند.
            jQuery('#case-save-and-sub').on('click', function(){ window.__SUBCASE_NEXT__ = true; });

            // ─── «فی برونسپاری با لابراتوار همکار» (lab_in / lab_out / برونسپاری جانبی) ───
            function labFeeEls(){
                return {
                    group: document.getElementById('case-lab-fee-group'),
                    label: document.getElementById('case-lab-fee-label'),
                    note:  document.getElementById('case-lab-fee-note'),
                    input: document.getElementById('case-outsourced-rate'),
                    type:  String((document.getElementById('case-type') || {}).value || 'doctor'),
                    lab:   String((document.getElementById('case-lab-id') || {}).value || ''),
                    svc:   String((document.getElementById('case-service-id') || {}).value || ''),
                    sideLab: String((document.getElementById('case-outsourced-lab') || {}).value || ''),
                    sideSvc: String((document.getElementById('case-outsourced-service') || {}).value || '')
                };
            }
            // نمایش/مخفی‌کردن و هم‌گام‌سازی فیلد فی برونسپاری
            function syncLabFeeField(opts){
                opts = opts || {};
                var e = labFeeEls();
                if (!e.group || !e.input) return;
                var isLabType = (e.type === 'lab_in' || e.type === 'lab_out');
                var hasSide = !!e.sideLab;
                if (!isLabType && !hasSide) { e.group.style.display = 'none'; return; }
                e.group.style.display = 'block';
                if (isLabType && e.type === 'lab_in') {
                    if (e.label) e.label.textContent = 'فی لابراتوار همکار (تومان)';
                    if (e.note) e.note.textContent = 'ما از لابراتوار همکار می‌گیریم.';
                    if (opts.fromFee) return;
                    var up = String(jQuery('#case-unit-price').val() || '');
                    if (up !== '') e.input.value = up;
                } else if (isLabType && e.type === 'lab_out') {
                    if (e.label) e.label.textContent = 'فی برونسپاری به لابراتوار (تومان)';
                    if (e.note) e.note.textContent = 'ما به لابراتوار همکار می‌پردازیم.';
                    if (!opts.noFetch) fetchLabOutsourceRate();
                } else {
                    if (e.label) e.label.textContent = 'نرخ برونسپاری جانبی (تومان)';
                    if (e.note) e.note.textContent = 'ما به لابراتوار جانبی می‌پردازیم.';
                    if (!opts.noFetch && e.sideLab && e.sideSvc) fetchOutsourceRate();
                }
            }
            window.__SYNC_LAB_FEE__ = function(){ syncLabFeeField(); };
            // نرخ برونسپاری کیس lab_out: از جدول نرخ‌ها (get_outsource_rate) خوانده می‌شود
            function fetchLabOutsourceRate(){
                var e = labFeeEls();
                if (!e.input || e.type !== 'lab_out' || !e.lab || !e.svc) return;
                var csrf = '<?= htmlspecialchars($csrf_token) ?>';
                jQuery.ajax({
                    url: 'get_outsource_rate.php',
                    type: 'GET',
                    data: { lab_id: e.lab, service_id: e.svc },
                    headers: { 'X-CSRF-Token': csrf },
                    dataType: 'json',
                    success: function(resp){
                        if (resp && resp.rate != null) {
                            e.input.value = Math.round(Number(resp.rate));
                            e.input.setAttribute('placeholder', 'نرخ اختصاصی');
                        }
                    }
                });
            }
            // نرخ برونسپاری جانبی: از جدول نرخ‌ها خوانده می‌شود
            function fetchOutsourceRate(){
                var lab = jQuery('#case-outsourced-lab').val();
                var svc = jQuery('#case-outsourced-service').val();
                var rateInput = jQuery('#case-outsourced-rate');
                var type = String(jQuery('#case-type').val() || 'doctor');
                // در کیس‌های lab_in/lab_out، نرخِ همین فیلد معنای دیگری دارد؛ فقط برون‌سپاری جانبی/کیس دکتر
                if (!lab || !svc || type === 'lab_in' || type === 'lab_out') return;
                var csrf = '<?= htmlspecialchars($csrf_token) ?>';
                jQuery.ajax({
                    url: 'get_outsource_rate.php',
                    type: 'GET',
                    data: { lab_id: lab, service_id: svc },
                    headers: { 'X-CSRF-Token': csrf },
                    dataType: 'json',
                    success: function(resp){
                        if (resp && resp.rate != null) {
                            rateInput.val(resp.rate);
                            rateInput.attr('placeholder', 'نرخ اختصاصی');
                        } else if (rateInput.val() === '' || rateInput.val() == null) {
                            // No dedicated rate and nothing saved on this case yet → default to 0 (manually editable).
                            rateInput.val(0);
                        }
                    }
                });
            }
            jQuery(document).on('change', '#case-outsourced-lab, #case-outsourced-service', function(){
                syncLabFeeField();
                fetchOutsourceRate();
            });
            jQuery(document).on('change', '#case-lab-id, #case-service-id', function(){
                var type = String(jQuery('#case-type').val() || 'doctor');
                if (type === 'lab_in') syncLabFeeField({ noFetch: true });
                else if (type === 'lab_out') syncLabFeeField();
            });
            // هم‌گام‌سازی دوطرفهٔ «فی برونسپاری» و «فی خدمت» برای کیس lab_in
            jQuery(document).on('input change', '#case-outsourced-rate', function(){
                var type = String(jQuery('#case-type').val() || 'doctor');
                if (type === 'lab_in') {
                    jQuery('#case-unit-price').val(this.value);
                    PRICE_STATE.unitTouched = true;
                    if (typeof applyServicePricingNote === 'function') applyServicePricingNote();
                }
            });
            jQuery(document).on('input change', '#case-unit-price', function(){
                var type = String(jQuery('#case-type').val() || 'doctor');
                if (type === 'lab_in') {
                    var f = document.getElementById('case-outsourced-rate');
                    if (f) f.value = this.value;
                }
            });

            // Toggle the collapsible side-outsourcing section (robust open/close)
            (function(){
                var soOpen = false;
                var soBtn = document.getElementById('side-outsource-toggle');
                var soBody = document.getElementById('side-outsource-body');
                var soCaret = document.querySelector('.side-outsource-caret');
                if (soBtn && soBody) soBtn.addEventListener('click', function(e){
                    e.preventDefault();
                    e.stopPropagation();
                    soOpen = !soOpen;
                    soBody.style.display = soOpen ? 'block' : 'none';
                    if (soCaret) soCaret.textContent = soOpen ? '▴' : '▾';
                });
            })();


            // (آپلود فایل کیس به «گروه‌های فایل» با drag&drop و نوع/توضیح/زیپِ جداگانه منتقل شد — window.CaseFiles)

            jQuery(document).on('keydown', function(e){
                if (e.key === 'Escape' || e.key === 'Esc') {
                    if (jQuery('#case-modal').is(':visible')) {
                        e.preventDefault();
                        closeCaseModal();
                    }
                }
            });

            // (action-menu toggle handled by icons.php action_menu_script)

            function populateCaseForm(data){
                jQuery('#case-id').val(data.id || '');
                jQuery('#case-parent-id').val(data.parent_id || '');
                jQuery('#case-type').val(data.case_type || 'doctor');
                toggleCaseType(jQuery('#case-type').val());
                keepDoctorOption(data.doctor_id);
                jQuery('#case-doctor-id').val(data.doctor_id || '');
                jQuery('#case-patient-name').val(data.patient_name || '');
                jQuery('#case-receipt-number').val(data.receipt_number || '');
                jQuery('#case-service-id').val(data.service_id || '');
                // فیلد «نوع اسکن‌بادی» / «نوع اتصال» / «نوع فیکسچر»: اول نمایش، سپس مقدارِ ذخیره‌شده.
                // ⚠️ toggle پیش‌فرضِ «چسب‌شونده» را روی نوع اتصال می‌گذارد؛ پس مقدارِ ذخیره‌شده
                // (حتی خالی) باید *بعد* از آن اعمال شود تا انتخابِ کاربر حفظ شود.
                toggleCaseScanBodyField();
                var sbSel = document.getElementById('case-scan-body-type');
                if (sbSel) sbSel.value = data.scan_body_type_id || '';
                var connSel = document.getElementById('case-connection-type');
                if (connSel) connSel.value = data.connection_type || '';
                var fixSel = document.getElementById('case-fixture-type');
                if (fixSel) fixSel.value = data.fixture_type_id || '';
                jQuery('#case-location-type').val(data.location_type || '');
                if (window.CaseTeethPicker) { CaseTeethPicker.setValue(data.teeth || ''); }
                else { jQuery('#case-teeth').val(data.teeth || ''); }
                updateTeethForLocation();
                updateCaseQuantity();
                jQuery('#case-shade').val(data.shade || '');
                if (window.ShadePickerSync) window.ShadePickerSync();
                jQuery('#case-quantity').val(data.quantity || 1);
                jQuery('#case-unit-price').val(data.unit_price || '');
                // پس از پرکردن فرمِ ویرایش، حالت تعداد و یادداشت مبلغ به‌روز شود
                applyQtyMode();
                applyServicePricingNote();
                jQuery('#case-design-fee').val(data.design_fee || 0);
                // راهنمای «طراحی لازم نیست» / «نرخ نامشخص» را برای حالت فعلی به‌روز کن
                syncDesignerWithService('init');
                jQuery('#case-received-date').val(data.received_date || ''); // sets correct date
                editReceivedJalali = data.received_date || '';
                // ⚠️ مثل پزشک/لابراتوار: اول گزینه را اضافه کن، بعد مقدار بده
                keepStatusOption(data.status_id);
                jQuery('#case-status-id').val(data.status_id || '');
                var keepLabId = String(data.lab_id || '');
                var keepOutLabId = String(data.outsourced_lab_id || '');
                // ⚠️ اول گزینه‌ی لابراتوار اضافه می‌شود و بعد مقدار داده می‌شود؛ در غیر این صورت
                // اگر لابراتوارِ کیس در لیستِ فیلترشدهٔ شعبه نباشد، .val() به انتخابِ خالی برمی‌گردد
                // و با ذخیره، lab_id (و در نتیجه source_branch_id) کیس پاک می‌شود و کیس از لیست
                // شعبهٔ شریک ناپدید می‌شود.
                keepLabOption('#case-lab-id', keepLabId);
                keepLabOption('#case-outsourced-lab', keepOutLabId);
                jQuery('#case-lab-id').val(keepLabId);
                jQuery('#case-outsourced-lab').val(keepOutLabId);
                keepDesignerOption(data.designer_id);
                jQuery('#case-designer-id').val(data.designer_id || '');
                // اگر خدمت طراحی لازم ندارد، طراحِ ذخیره‌شده هم «بدون طراح» نمایش داده شود
                syncDesignerWithService('init');
                // کلینیکِ کیس: اول گزینه را اضافه کن (اگر در لیستِ فیلترشده نبود)، بعد مقدار بده
                keepClinicOption(data.clinic_id);
                jQuery('#case-clinic-id').val(data.clinic_id || '');
                // اگر لابراتوارِ انتخاب‌شده در لیستِ مقصد نیست (مثلاً لابراتوارِ خودِ شعبه در کیس‌های
                // قدیمی)، گزینه‌اش را اضافه کن تا هنگام ویرایش انتخاب از بین نرود.
                function keepLabOption(selId, val) {
                    if (!val) return;
                    if (jQuery(selId + ' option[value="' + val + '"]').length) return;
                    var nm = (window.__LAB_NAMES__ && window.__LAB_NAMES__[val]) ? window.__LAB_NAMES__[val] : ('لابراتوار #' + val);
                    jQuery(selId).append(new Option(nm, val));
                }
                jQuery('#case-outsourced-service').val(data.outsourced_service_id || '');
                jQuery('#case-outsourced-qty').val(data.outsourced_qty || 0);
                // Keep the saved per-case rate (do NOT overwrite with lookup on edit; user can re-pick to re-fetch)
                jQuery('#case-outsourced-rate').val(data.outsourced_rate != null && data.outsourced_rate !== '' ? data.outsourced_rate : '');
                jQuery('#case-description').val(data.description || '');
                // درخواست کست از طراح
                var castEl = document.getElementById('case-cast-requested');
                if (castEl) castEl.checked = !!Number(data.case_cast_requested || 0);
                // فوری (اولویتِ طراحی)
                var urgentEl = document.getElementById('case-urgent');
                if (urgentEl) urgentEl.checked = !!Number(data.is_urgent || 0);
                // مقادیرِ فی از دیتابیس آمده‌اند → "بارگذاریِ قیمت" لازم نیست و گاردِ ارسال
                // نباید جلوی ذخیرهٔ کیس را بگیرد.
                PRICE_STATE.unitPending = 0; PRICE_STATE.unitLoaded = true; PRICE_STATE.unitFailed = false;
                PRICE_STATE.designPending = 0; PRICE_STATE.designLoaded = true; PRICE_STATE.designFailed = false;
                // فیلد «فی برونسپاری» هم‌گام با مقدار ذخیره‌شده (یا نرخ دیتابیس) پر شود
                var savedLabFee = String(jQuery('#case-outsourced-rate').val() || '');
                if (typeof syncLabFeeField === 'function') syncLabFeeField({ noFetch: savedLabFee !== '' });
            }

            jQuery('#case-form').on('submit', function(e){
                e.preventDefault();
                var formEl = jQuery(this)[0];
                var csrf = '<?= htmlspecialchars($csrf_token) ?>';

                // ── گاردِ قیمت ──
                // اگر فی خدمت / فی طراحی هنوز از سرور خوانده نشده (یا خواندنش خطا داده)،
                // فرم ارسال نمی‌شود؛ پیامِ واضح داده می‌شود و قیمت دوباره خوانده می‌شود.
                // (قبلاً در این فاصله کیس با فی ۰ ذخیره می‌شد.)
                var priceGuard = casePriceGuard();
                if (!priceGuard.ok) {
                    showCaseFormMsg('error', priceGuard.msg, priceGuard.details || []);
                    return;
                }

                // اگر دکمهٔ «ذخیره و ایجاد کیس زیرمجموعه» زده شده، بعد از ذخیرهٔ موفق
                // فرم دوباره با ?add_sub=<id> باز می‌شود تا کاربر زیرمجموعه را پر کند.
                // (submitter روی مرورگرهای جدید پشتیبانی می‌شود؛ fallback: پرچمِ کلیک)
                var submitter = (e.originalEvent && e.originalEvent.submitter) ? e.originalEvent.submitter : null;
                var wantsSubCase = !!(submitter && submitter.id === 'case-save-and-sub') || !!window.__SUBCASE_NEXT__;
                window.__SUBCASE_NEXT__ = false;

                // Build URL-encoded data (text fields only – no files)
                var params = new URLSearchParams(new FormData(formEl));
                params.set('_csrf_token', csrf);
                // آیا این «ایجاد کیس جدید» است؟ (ویرایش توکن نمی‌خواهد)
                var isNewCase = !params.get('id');
                if (isNewCase) {
                    // توکنِ یکتای ارسال: همان توکن در تلاشِ دوباره بعد از قطعی اینترنت
                    // دوباره فرستاده می‌شود تا سرور کیسِ تکراری نسازد.
                    if (!window.__CASE_SUBMIT_TOKEN__) {
                        window.__CASE_SUBMIT_TOKEN__ = genCaseSubmitToken();
                    }
                    params.set('submit_token', window.__CASE_SUBMIT_TOKEN__);
                }
                // اگر فایل اسکن پیوست شده، وضعیتِ کیس جدید «اسکن شد» ثبت شود (پزشک و غیرپزشک)
                try {
                    if (window.CaseFiles && window.CaseFiles.countFiles() > 0) {
                        params.set('has_files', '1');
                    }
                } catch(e) {}
                if (!jQuery('#case-received-date').val()) {
                    params.set('received_date', todayJalali);
                }

                jQuery.ajax({
                    url: 'save_case.php',
                    type: 'POST',
                    data: params.toString(),
                    headers: {
                        'X-CSRF-Token': csrf
                    },
                    beforeSend: function() {
                        clearCaseFormMsg();
                        jQuery('#case-save').prop('disabled', true).text('در حال ذخیره...');
                    },
                    success: function(resp){
                        try { var j = (typeof resp === 'string') ? JSON.parse(resp) : resp; } catch(e){ j = { success: false }; }
                        if (j.success) {
                            // توکن مصرف شد → تا باز شدنِ فرمِ بعدی دیگر استفاده نشود
                            window.__CASE_SUBMIT_TOKEN__ = null;
                            if (j.duplicate) {
                                // ارسالِ قطع‌شدهٔ قبلی در واقع موفق بوده؛ کیس ساخته شده است.
                                showCaseFormMsg('ok', j.message || 'این کیس قبلاً ثبت شده بود؛ همان کیس بازگردانده شد.');
                            }
                            var finish = function () {
                                // «ذخیره و ایجاد کیس زیرمجموعه»: بلافاصله فرمِ زیرمجموعه باز شود
                                if (wantsSubCase && j.id) {
                                    window.location.href = 'cases.php?add_sub=' + encodeURIComponent(j.id);
                                    return;
                                }
                                closeCaseModal();
                                table.ajax.reload(null, false);
                            };
                            if (Array.isArray(j.upload_errors) && j.upload_errors.length) {
                                // کیس ذخیره شده ولی بعضی فایل‌ها آپلود نشدند → مودال باز می‌ماند تا کاربر ببیند
                                jQuery('#case-save').prop('disabled', false).text('ذخیره');
                                showCaseFormMsg('ok', j.message || 'کیس ذخیره شد اما برخی فایل‌ها آپلود نشدند.', j.upload_errors.map(caseUploadErrText));
                                table.ajax.reload(null, false);
                            } else if (window.CaseFiles && window.CaseFiles.countFiles() > 0) {
                                // آپلود گروه‌های فایل (هر گروه با نوع/توضیح/زیپ خودش)؛ مودال باز می‌ماند تا پایان
                                window.CaseFiles.uploadAll(j.id, csrf, finish);
                            } else {
                                finish();
                            }
                        } else {
                            jQuery('#case-save').prop('disabled', false).text('ذخیره');
                            showCaseFormMsg('error', j.message || 'ذخیره انجام نشد.', caseErrDetails(j));
                        }
                    },
                    error: function(xhr){
                        jQuery('#case-save').prop('disabled', false).text('ذخیره');
                        // پاسخ‌های 400/403/500 هم پیام فارسی و قابل‌فهم دارند؛ همان را نشان بده
                        var j = null;
                        try { j = JSON.parse(xhr && xhr.responseText ? xhr.responseText : ''); } catch(e){ j = null; }
                        if (j && (j.message || j.error)) {
                            showCaseFormMsg('error', j.message || ('کد خطا: ' + j.error), caseErrDetails(j));
                        } else if (xhr && xhr.status === 0) {
                            // ── قطعِ اینترنت/سرور وسط ذخیره ──
                            // ممکن است سرور کیس را ساخته باشد ولی پاسخ برنگشته باشد.
                            // توکن حفظ می‌شود تا با فشردن دوبارهٔ «ذخیره»، کیسِ تکراری
                            // ساخته نشود (سرور همان کیس را برمی‌گرداند).
                            showCaseFormMsg('error',
                                'ارتباط با سرور قطع شد. اگر اینترنت وصل شد، دوباره روی «ذخیره» بزنید — اگر کیس قبلاً ثبت شده باشد، همان بازگردانده می‌شود و کیس تکراری ساخته نمی‌شود.');
                        } else {
                            showCaseFormMsg('error', 'خطای سرور (کد ' + ((xhr && xhr.status) || '?') + '). اگر تکرار شد، همین پیام را برای پشتیبانی بفرستید.');
                        }
                    }
                });
            });
            // Auto-update unit price when doctor, lab, service, or case type changes in the modal.
            // «فی خدمت + فی طراحی» با یک درخواست خوانده می‌شوند (تغییرِ خدمت و پزشک
            //  هندلرِ مخصوصِ خودشان را دارند — با ترتیبِ درستِ انتخابِ طراح).
            // نمایش/مخفی‌کردن فیلد لابراتوار با تغییر نوع کیس (onchange قدیمی از مارک‌آپ
            // مشترک حذف شد تا در صفحهٔ مشاهده هم خطا ندهد).
            jQuery('#case-type').on('change', function() {
                if (typeof toggleCaseType === 'function') toggleCaseType(this.value);
            });
            jQuery('#case-lab-id, #case-type').on('change', function() {
                loadCasePricing();
            });
            // اگر کاربر خودش فی/فی طراحی را وارد کند، دیگر «قیمتِ نالود‌شده» مانعِ ذخیره نمی‌شود
            jQuery(document).on('input change', '#case-unit-price', function() {
                PRICE_STATE.unitTouched = true;
            });
            jQuery(document).on('input change', '#case-design-fee', function() {
                PRICE_STATE.designTouched = true;
            });

            var currentDesignUnitFee = null;

            // آیا خدمتِ انتخابی طراحی لازم دارد؟ (design_required در site_prices)
            function serviceRequiresDesign(serviceId) {
                var m = window.__SVC_DESIGN_REQUIRED__ || {};
                if (!serviceId) return true;
                return (m[serviceId] === undefined) ? true : !!m[serviceId];
            }

            function setDesignFeeNote(text) {
                var el = document.getElementById('case-design-fee-note');
                if (!el) return;
                el.textContent = text || '';
                el.style.display = text ? 'block' : 'none';
            }

            // قاعدهٔ «طراح پیش‌فرضِ خدمت» (از price_form.php):
            //   null = تنظیم نشده، 0 = برای این خدمت طراح پیش‌فرض نگذار، >0 = همان طراح
            function serviceDefaultDesignerRule(serviceId) {
                var m = window.__SVC_DEFAULT_DESIGNER__ || {};
                if (!serviceId) return null;
                return (m[serviceId] === undefined) ? null : Number(m[serviceId]);
            }
            // مطمئن می‌شویم گزینهٔ «بدون طراح» در لیست هست (برای نقش‌های بیرونی ممکن است رندر نشود)
            function ensureEmptyDesignerOption() {
                var dsel = document.getElementById('case-designer-id');
                if (dsel && !dsel.querySelector('option[value=""]')) {
                    dsel.insertBefore(new Option('بدون طراح', ''), dsel.firstChild);
                }
                return dsel;
            }

            // پیش‌فرضِ طراح بر اساس خدمت:
            //  ۱) خدمتِ بدون طراحی (پست NPG، پرینت کست، الاینر) → «بدون طراح»
            //  ۲) اگر برای خودِ خدمت طراح پیش‌فرض تعیین شده باشد (price_form) → همان/هیچ‌کس
            //  ۳) وگرنه اگر طراح خالی باشد، پیش‌فرضِ سراسری انتخاب می‌شود
            // تغییر مقادیر فقط وقتی رخ می‌دهد که خدمت عوض شده باشد، تا انتخابِ دستیِ
            // کاربر (موارد استثنا) و کیس‌های قدیمیِ بدون طراح دست‌نخورده بمانند.
            function syncDesignerWithService(mode) {
                var serviceId = jQuery('#case-service-id').val();
                var note = document.getElementById('case-design-note');
                var userChangedService = (mode === 'service');
                var needsDesign = (typeof window.serviceRequiresDesign === 'function')
                    ? window.serviceRequiresDesign(serviceId)
                    : true;
                if (!needsDesign) {
                    // خدمت بدون نیاز به طراحی → طراح همیشه «بدون طراح» شود
                    ensureEmptyDesignerOption();
                    jQuery('#case-designer-id').val('');
                    if (note) {
                        note.textContent = 'برای این خدمت طراحی لازم نیست؛ کیس به‌صورت پیش‌فرض بدون طراح و با هزینهٔ طراحیِ ۰ ثبت می‌شود.';
                        note.style.display = 'block';
                    }
                    return;
                }

                var rule = serviceDefaultDesignerRule(serviceId);
                if (rule === 0) {
                    // این خدمت «بدون طراحِ پیش‌فرض» تعریف شده است
                    if (userChangedService) {
                        ensureEmptyDesignerOption();
                        jQuery('#case-designer-id').val('');
                    }
                    if (note) {
                        note.textContent = 'برای این خدمت طراح پیش‌فرض تعیین نشده است؛ در صورت نیاز طراح را دستی انتخاب کنید.';
                        note.style.display = 'block';
                    }
                    return;
                }

                if (note) { note.textContent = ''; note.style.display = 'none'; }
                if (rule && rule > 0) {
                    var cur = String(jQuery('#case-designer-id').val() || '');
                    if (userChangedService || !cur) {
                        keepDesignerOption(rule);
                        jQuery('#case-designer-id').val(String(rule));
                    }
                    return;
                }
                // رفتار قبلی: اگر طراح خالی است، پیش‌فرضِ سراسری
                if (!jQuery('#case-designer-id').val()) {
                    var did = Number(window.__DEFAULT_DESIGNER_ID__ || 0);
                    if (did) jQuery('#case-designer-id').val(did);
                }
            }

            // فی طراحی پیش‌فرضِ خدمت (اگر طراح نرخ اختصاصی نداشت)
            function serviceDefaultDesignFee(serviceId) {
                var m = window.__SVC_DEFAULT_DESIGN_FEE__ || {};
                if (!serviceId) return null;
                return (m[serviceId] === undefined) ? null : parseFloat(m[serviceId]);
            }

            // Load per-unit design fee for the selected designer + service.
            // سازگاری: حالا فقط فی طراحی را از همان درخواستِ ترکیبیِ POST می‌خواند
            // (منطقش داخل loadCasePricing است: خدمتِ بدون طراحی → ۰، طراح خالی → پیش‌فرضِ خدمت).
            function reloadDesignFee() {
                return loadCasePricing({ price: false });
            }

            // design fee (تومان) = فی هر واحد طراحی (نرخ طراح × ۱) — نه جمع کل.
            // ستون design_fee از این پس نرخ هر واحد را نگه می‌دارد؛ جمع کل هرجا لازم
            // شد با design_fee × تعداد محاسبه می‌شود.
            function applyDesignFee() {
                if (currentDesignUnitFee === null) return;
                jQuery('#case-design-fee').val(Math.round(currentDesignUnitFee));
            }

            // تغییر خدمت → پیش‌فرضِ طراح را اعمال کن، سپس فی خدمت + فی طراحی را
            // با یک درخواست بگیر (بعد از انتخابِ طراح، تا نرخِ همان طراح خوانده شود)
            jQuery('#case-service-id').on('change', function() {
                syncDesignerWithService('service');
                loadCasePricing();
                // حالت تعداد (دستی/خودکار) با خدمتِ جدید عوض می‌شود؛ مقدار به حالت خودکار برمی‌گردد
                applyQtyMode();
                jQuery('#case-quantity').val(autoQuantityValue());
                applyDesignFee();
                applyServicePricingNote();
                toggleCaseScanBodyField();
            });

            // ─── فیلد «نوع اسکن‌بادی»: فقط برای خدماتی که requires_scan_body = ۱ دارند ───
            // (اباتمنت کره‌ای/اروپایی، فیکسچر ایمپلنت و هر خدمتی که در prices.php تیک خورده باشد.)
            function serviceRequiresScanBodyFor(v) {
                if (!v) return false;
                var m = window.__SVC_REQUIRES_SCAN_BODY__ || {};
                return m[v] === undefined ? false : !!m[v];
            }
            // «نوع فیکسچر» فقط برای خدماتی که در __SVC_REQUIRES_FIXTURE__ مقدار ۱ دارند
            // (کاستوم اباتمنت کره‌ای/اروپایی — خودکار — و هر خدمتی که در صفحهٔ قیمت‌ها تیک خورده).
            function serviceRequiresFixtureFor(v) {
                if (!v) return false;
                var m = window.__SVC_REQUIRES_FIXTURE__ || {};
                return m[v] === undefined ? false : !!m[v];
            }
            // انتخاب پیش‌فرضِ خدمتِ زیرمجموعه → فی خدمت و فی طراحی از دیتابیس خوانده شوند.
            // ⚠️ .val() رویدادِ change را آتش نمی‌زند؛ و روی عنصرِ hidden/غیرموجود هم jQuery
            // هندلرها را اجرا نمی‌کند. پس درخواست‌ها مستقیم فرستاده می‌شوند (مستقل از DOM).
            // (تعریف‌های تابع بالاتر در بلوکِ add_sub هم استفاده می‌شوند — hoisting کار می‌کند.)
            function loadSubCasePricingFromDb(serviceId, doctorId, labId, caseType) {
                if (!serviceId) return;
                // فی خدمت + فی طراحی، هر دو با **یک** درخواستِ POST.
                // (قبلاً دو درخواستِ جدا می‌رفت و در روزهای کندی سرور خالی برمی‌گشتند.)
                // فراخوانیِ مستقیم (نه trigger('change')) چون در فرمِ محدودِ پزشک،
                // فیلدِ طراح ممکن است hidden باشد.
                loadCasePricing({ serviceId: serviceId, doctorId: doctorId, labId: labId, caseType: caseType });
            }
            var DEFAULT_CONNECTION_TYPE = 'cement-retained';   // «چسب‌شونده»
            function serviceRequiresConnectionFor(v) {
                if (!v) return false;
                var m = window.__SVC_REQUIRES_CONNECTION__ || {};
                return m[v] === undefined ? false : !!m[v];
            }
            function toggleCaseScanBodyField() {
                var wrap = document.getElementById('case-scan-body-group');
                var connWrap = document.getElementById('case-connection-group');
                var fixWrap = document.getElementById('case-fixture-group');
                var sid = String(jQuery('#case-service-id').val() || '');
                var on  = serviceRequiresScanBodyFor(sid);
                var onConn = serviceRequiresConnectionFor(sid);
                var onFix = serviceRequiresFixtureFor(sid);
                // هر فیلد فقط با پرچمِ مربوط به خودش نمایش داده می‌شود.
                if (wrap) wrap.style.display = on ? 'block' : 'none';
                if (connWrap) connWrap.style.display = onConn ? 'block' : 'none';
                if (fixWrap) fixWrap.style.display = onFix ? 'block' : 'none';
                if (!on) {
                    var sel = document.getElementById('case-scan-body-type');
                    if (sel) sel.value = '';
                }
                if (!onConn) {
                    var connSel = document.getElementById('case-connection-type');
                    if (connSel) connSel.value = '';
                } else {
                    // پیش‌فرضِ نوع اتصال: «چسب‌شونده» — فقط اگر کاربر هنوز چیزی انتخاب نکرده
                    // (تا هنگام ویرایش یا انتخابِ دستی، مقدارِ قبلی بازنویسی نشود)
                    var cs = document.getElementById('case-connection-type');
                    if (cs && !cs.value) cs.value = DEFAULT_CONNECTION_TYPE;
                }
                if (!onFix) {
                    var ftSel = document.getElementById('case-fixture-type');
                    if (ftSel) ftSel.value = '';
                }
                toggleCaseSaveAndSubButton(sid);
            }

            // ─── دکمهٔ «ذخیره و ایجاد کیس زیرمجموعه» ───
            // فقط وقتی نمایش داده می‌شود که خدمتِ انتخابی یکی از خدماتِ «پایه اباتمنت/ایمپلنت»
            // یا «کاستوم اباتمنت» باشد (یعنی خدمتِ مکمل برای زیرمجموعه وجود دارد) و کاربر
            // مجوز ساخت کیس داشته باشد. در حالتِ ویرایش نمایش داده نمی‌شود.
            var CAN_CREATE_SUBCASE = <?= has_permission('create_cases') ? 'true' : 'false' ?>;
            function serviceSupportsSubCase(v) {
                if (!v) return false;
                var m = window.__SUBCASE_SUGGEST__ || {};
                return m[v] !== undefined;
            }
            function toggleCaseSaveAndSubButton(serviceVal) {
                var btn = document.getElementById('case-save-and-sub');
                if (!btn || !CAN_CREATE_SUBCASE) return;
                var isEditing = !!String(jQuery('#case-id').val() || '');
                var sid = (serviceVal !== undefined) ? String(serviceVal || '') : String(jQuery('#case-service-id').val() || '');
                btn.style.display = (!isEditing && serviceSupportsSubCase(sid)) ? 'inline-block' : 'none';
            }
            // در بارگذاری اولیه هم وضعیت را درست کن (مثلاً بعد از انتخاب پدر/ویرایش)
            toggleCaseScanBodyField();
            jQuery('#case-designer-id').on('change', function() {
                reloadDesignFee();
            });
            // با انتخاب پزشک، کلینیکِ اصلیِ همان پزشک پیشنهاد می‌شود
            // (پزشکی که در دو کلینیک کار می‌کند: اینجا می‌توان کلینیکِ دیگر را انتخاب کرد)
            jQuery('#case-doctor-id').on('change', function(){
                syncCaseClinicFromDoctor();
                applyDoctorDefaultDesigner();
                // یک درخواست برای هر دو قیمت (طراح پیش‌فرض هم همین‌جا اعمال شده است)
                loadCasePricing();
            });

            // ── طراح پیش‌فرضِ اختصاصیِ پزشک ──
            // اگر برای پزشکِ انتخابی «طراح پیش‌فرضِ اختصاصی» تعریف شده باشد، همان انتخاب
            // می‌شود (و هزینهٔ طراحی دوباره خوانده می‌شود). اگر پزشک پیش‌فرض نداشت، فقط
            // وقتی طراح خالی است از پیش‌فرضِ شعبه/سراسری پر می‌شود — انتخاب دستیِ کاربر
            // پاک نمی‌شود.
            function applyDoctorDefaultDesigner() {
                if (!jQuery('#case-doctor-id').is('select')) return;
                // ⚠️ خدمتی که طراحی لازم ندارد (پست NPG، پرینت کست، الاینر ...) باید «بدون طراح»
                // بماند؛ تغییرِ پزشک نباید طراحِ پیش‌فرض را روی آن بگذارد. (باگِ گزارش‌شده)
                var svcNow = String(jQuery('#case-service-id').val() || '');
                if (svcNow && !serviceRequiresDesign(svcNow)) return;
                var docId = String(jQuery('#case-doctor-id').val() || '');
                var sel = document.getElementById('case-designer-id');
                if (!sel) return;
                var docMap = window.__DOC_DEFAULT_DESIGNER__ || {};
                var brMap  = window.__BRANCH_DEFAULT_DESIGNER__ || {};
                // اولویت: پزشک → شعبه → سراسری
                var did = docMap[docId] || brMap[window.__MY_BRANCH_ID__] || window.__DEFAULT_DESIGNER_ID__ || 0;
                did = Number(did) || 0;
                if (!did) return;

                var isDocSpecific = !!docMap[docId];
                var current = String(sel.value || '');
                // مقدارِ اختصاصیِ پزشک همیشه اعمال می‌شود؛ مقدارِ شعبه/سراسری فقط وقتی
                // که طراح هنوز خالی است (تا انتخابِ دستیِ کاربر بازنویسی نشود).
                if (!isDocSpecific && current) return;

                if (current !== String(did)) {
                    keepDesignerOption(did);
                    sel.value = String(did);
                    // ⚠️ اینجا درخواستِ قیمت فرستاده نمی‌شود؛ هندلرِ change پزشک
                    // بعد از این تابع یک درخواستِ ترکیبی می‌فرستد (بدون درخواستِ تکراری).
                    applyServicePricingNote();
                }
            }

            // کلینیکِ پیشنهادی بر اساس پزشکِ انتخاب‌شده = کلینیکِ اصلیِ پزشک
            function syncCaseClinicFromDoctor() {
                var sel = document.getElementById('case-clinic-id');
                if (!sel) return;
                var docId = String(jQuery('#case-doctor-id').val() || '');
                var cid = (window.__DOC_CLINICS__ && window.__DOC_CLINICS__[docId]) ? String(window.__DOC_CLINICS__[docId]) : '';
                if (cid && !jQuery('#case-clinic-id option[value="' + cid + '"]').length) {
                    var nm = (window.__CLINIC_NAMES__ && window.__CLINIC_NAMES__[cid]) ? window.__CLINIC_NAMES__[cid] : ('کلینیک #' + cid);
                    jQuery('#case-clinic-id').append(new Option(nm, cid));
                }
                sel.value = cid;
            }
            jQuery('#case-quantity').on('input change', function() {
                applyDesignFee();
                applyServicePricingNote();
            });

            // ─── Print labels for selected cases ───
            window.printSelectedLabels = function() {
                var checked = document.querySelectorAll('.case-select-cb:checked');
                var ids = [];
                checked.forEach(function(cb) { ids.push(cb.value); });
                if (ids.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                var form = document.createElement('form');
                form.method = 'post';
                form.action = 'print_labels.php';
                form.target = '_blank';
                ids.forEach(function(id) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'case_ids[]';
                    inp.value = id;
                    form.appendChild(inp);
                });
                document.body.appendChild(form);
                form.submit();
                document.body.removeChild(form);
            };

            // ─── پرینت دستور کار برای کیس‌های انتخاب‌شده ───
            // دقیقاً مثل printSelectedLabels، ولی به print_work_orders.php می‌رود
            // (هر کیس یک برگهٔ کامل A4 با توضیحات کیس).
            window.printSelectedWorkOrders = function() {
                var checked = document.querySelectorAll('.case-select-cb:checked');
                var ids = [];
                checked.forEach(function(cb) { ids.push(cb.value); });
                if (ids.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                var form = document.createElement('form');
                form.method = 'post';
                form.action = 'print_work_orders.php';
                form.target = '_blank';
                ids.forEach(function(id) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'case_ids[]';
                    inp.value = id;
                    form.appendChild(inp);
                });
                document.body.appendChild(form);
                form.submit();
                document.body.removeChild(form);
            };

            // ─── دانلود فایل‌های طراحی‌شده‌ی کیس‌های انتخاب‌شده (ZIP) ───
            window.downloadDesignFiles = function() {
                var checked = document.querySelectorAll('.case-select-cb:checked');
                var ids = [];
                checked.forEach(function(cb) { ids.push(cb.value); });
                if (ids.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                var form = document.createElement('form');
                form.method = 'post';
                // ⚠️ پارامترِ یکتای «_dl» در URL: دانلود‌منیجرها (IDM) بر اساس آدرسِ
                // کاملِ درخواست تشخیص می‌دهند «این لینک قبلاً دانلود شده»؛ چون آدرسِ
                // download_design_files.php همیشه ثابت بود، هشدار Duplicate download link
                // می‌دادند. با افزودنِ یک مقدارِ تصادفی، هر دانلود یک لینکِ تازه است.
                form.action = 'download_design_files.php?_dl=' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
                form.target = '_blank';
                ids.forEach(function(id) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'case_ids[]';
                    inp.value = id;
                    form.appendChild(inp);
                });
                document.body.appendChild(form);
                form.submit();
                document.body.removeChild(form);
            };
            // ─── دانلود همه‌ی فایل‌های کیس‌های انتخاب‌شده (ZIP) ───
            window.downloadCaseFiles = function() {
                var checked = document.querySelectorAll('.case-select-cb:checked');
                var ids = [];
                checked.forEach(function(cb) { ids.push(cb.value); });
                if (ids.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                var form = document.createElement('form');
                form.method = 'post';
                // پارامترِ یکتا برای جلوگیری از هشدار «Duplicate download link» در IDM
                form.action = 'download_case_files.php?_dl=' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
                form.target = '_blank';
                ids.forEach(function(id) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'case_ids[]';
                    inp.value = id;
                    form.appendChild(inp);
                });
                document.body.appendChild(form);
                form.submit();
                document.body.removeChild(form);
            };
            window.toggleAllCases = function(checked) {
                document.querySelectorAll('.case-select-cb').forEach(function(cb) {
                    cb.checked = checked;
                });
            };

            // ─── CSV export ───
            window.exportSelectedCSV = function() {
                var checked = document.querySelectorAll('.case-select-cb:checked');
                var ids = [];
                checked.forEach(function(cb) { ids.push(cb.value); });
                if (ids.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                var form = document.createElement('form');
                form.method = 'post';
                form.action = 'export_cases_csv.php';
                ids.forEach(function(id) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'case_ids[]';
                    inp.value = id;
                    form.appendChild(inp);
                });
                // Add CSRF header via hidden input
                var csrfInp = document.createElement('input');
                csrfInp.type = 'hidden';
                csrfInp.name = '_csrf_token';
                csrfInp.value = '<?= htmlspecialchars($csrf_token) ?>';
                form.appendChild(csrfInp);
                document.body.appendChild(form);
                form.submit();
                document.body.removeChild(form);
            };

            // ─── Batch status update ───
            // آرگومانِ اختیاری: آرایهٔ شناسهٔ کیس‌ها. اگر داده شود (کلیک روی سلول وضعیتِ یک
            // ردیف)، فقط همان کیس‌ها هدف‌اند؛ وگرنه کیس‌های تیک‌خورده.
            window.openBatchStatusModal = function(caseIds) {
                var ids = null;
                if (Object.prototype.toString.call(caseIds) === '[object Array]') {
                    ids = caseIds.map(function(v){ return String(v); }).filter(function(v){ return v !== ''; });
                }
                if (!ids) {
                    var checked = document.querySelectorAll('.case-select-cb:checked');
                    if (checked.length === 0) {
                        alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                        return;
                    }
                    ids = [];
                    checked.forEach(function(cb) { ids.push(cb.value); });
                }
                if (ids.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                window.__BATCH_STATUS_IDS__ = ids.slice();
                var titleEl = document.getElementById('batch-status-title');
                if (titleEl) {
                    titleEl.textContent = (ids.length === 1) ? 'تغییر وضعیت کیس' : 'تغییر وضعیت گروهی کیس‌ها';
                }
                var countEl = document.getElementById('batch-status-count');
                if (countEl) {
                    countEl.textContent = (ids.length === 1)
                        ? ('تغییر وضعیت کیس #' + ids[0])
                        : (ids.length + ' کیس انتخاب شده است.');
                }
                var sel = document.getElementById('batch-status-select');
                if (sel) { sel.value = ''; }
                document.getElementById('batch-status-modal').style.display = 'flex';
            };
            jQuery('#batch-status-cancel').on('click', function(){
                window.__BATCH_STATUS_IDS__ = null;
                jQuery('#batch-status-modal').css({display: 'none'});
            });
            <?php if ($canChangeSingleStatus): ?>
            // کلیک روی سلولِ وضعیتِ یک ردیف ⇢ همان مودال، فقط برای همان کیس
            jQuery('#cases-table').on('click', 'td.js-case-status', function(){
                var cid = this.getAttribute('data-case-id');
                if (!cid) { return; }
                window.openBatchStatusModal([cid]);
            });
            <?php endif; ?>
            jQuery('#batch-status-confirm').on('click', function(){
                var statusId = jQuery('#batch-status-select').val();
                if (!statusId) { alert('لطفاً یک وضعیت انتخاب کنید.'); return; }
                var ids = window.__BATCH_STATUS_IDS__;
                if (!ids || !ids.length) {
                    var checked = document.querySelectorAll('.case-select-cb:checked');
                    if (checked.length === 0) { alert('هیچ کیسی انتخاب نشده.'); return; }
                    ids = [];
                    checked.forEach(function(cb) { ids.push(cb.value); });
                }
                window.__BATCH_STATUS_IDS__ = null;
                jQuery('#batch-status-modal').css({display: 'none'});
                jQuery.ajax({
                    url: 'batch_update_status.php',
                    type: 'POST',
                    data: { case_ids: ids, status_id: statusId, _csrf_token: '<?= htmlspecialchars($csrf_token) ?>' },
                    headers: { 'X-CSRF-Token': '<?= htmlspecialchars($csrf_token) ?>' },
                    success: function(resp){
                        try { var j = (typeof resp === 'string') ? JSON.parse(resp) : resp; } catch(e){ j = { success: false }; }
                        if (j.success) {
                            table.ajax.reload(null, false);
                            alert(j.updated + ' کیس با موفقیت بروزرسانی شد.');
                        } else {
                            alert('خطا: ' + (j.errors && j.errors.length ? j.errors.join('، ') : (j.message || j.error || 'نامشخص')));
                        }
                    },
                    error: function(xhr){
                        var j = null;
                        try { j = JSON.parse(xhr && xhr.responseText ? xhr.responseText : ''); } catch(e){ j = null; }
                        alert((j && (j.message || j.error)) ? ('خطا: ' + (j.message || j.error)) : ('خطای سرور (کد ' + ((xhr && xhr.status) || '?') + ')'));
                    }
                });
            });

            // ─── Change designer ───
            window.openChangeDesignerModal = function() {
                var checked = document.querySelectorAll('.case-select-cb:checked');
                if (checked.length === 0) {
                    alert('لطفاً حداقل یک کیس را انتخاب کنید.');
                    return;
                }
                document.getElementById('change-designer-count').textContent = checked.length + ' کیس انتخاب شده است.';
                document.getElementById('change-designer-modal').style.display = 'flex';
            };
            jQuery('#change-designer-cancel').on('click', function(){
                jQuery('#change-designer-modal').css({display: 'none'});
            });
            jQuery('#change-designer-confirm').on('click', function(){
                var designerId = jQuery('#change-designer-select').val();
                var checked = document.querySelectorAll('.case-select-cb:checked');
                if (checked.length === 0) { alert('هیچ کیسی انتخاب نشده.'); return; }
                var ids = [];
                checked.forEach(function(cb) { ids.push(cb.value); });
                jQuery('#change-designer-modal').css({display: 'none'});
                jQuery.ajax({
                    url: 'batch_update_designer.php',
                    type: 'POST',
                    data: { case_ids: ids, designer_id: designerId, _csrf_token: '<?= htmlspecialchars($csrf_token) ?>' },
                    headers: { 'X-CSRF-Token': '<?= htmlspecialchars($csrf_token) ?>' },
                    success: function(resp){
                        try { var j = (typeof resp === 'string') ? JSON.parse(resp) : resp; } catch(e){ j = { success: false }; }
                        if (j.success) {
                            table.ajax.reload(null, false);
                            var msg = j.updated + ' کیس بروزرسانی شد.';
                            if (j.errors && j.errors.length) msg += '\n' + j.errors.join('\n');
                            alert(msg);
                        } else {
                            alert('خطا: ' + (j.errors && j.errors.length ? j.errors.join('، ') : (j.message || j.error || 'نامشخص')));
                        }
                    },
                    error: function(xhr){
                        var j = null;
                        try { j = JSON.parse(xhr && xhr.responseText ? xhr.responseText : ''); } catch(e){ j = null; }
                        alert((j && (j.message || j.error)) ? ('خطا: ' + (j.message || j.error)) : ('خطای سرور (کد ' + ((xhr && xhr.status) || '?') + ')'));
                    }
                });
            });
        }

    })();
</script>

<script>
// حالت نمایش ستون «وضعیت»: عدد + آیکون + متن / آیکون + متن / فقط آیکون / فقط متن
(function(){
    var modeSel = document.getElementById('status-display-mode');
    function applyStatusMode(mode){
        document.documentElement.classList.remove('status-mode-icon', 'status-mode-text', 'status-mode-icon_text');
        if (mode && mode !== 'full') document.documentElement.classList.add('status-mode-' + mode);
        if (modeSel) modeSel.value = mode || 'full';
    }
    var saved = localStorage.getItem('status_display_mode') || 'full';
    applyStatusMode(saved);
    if (modeSel) {
        modeSel.addEventListener('change', function(){
            localStorage.setItem('status_display_mode', modeSel.value);
            applyStatusMode(modeSel.value);
        });
    }
})();
</script>

<?php panel_layout_end(); ?>