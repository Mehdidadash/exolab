<?php
// panel\save_case.php

require_once __DIR__ . '/auth.php';
require_login();

// Accepts POST for create/update; returns JSON
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method']);
    exit;
}

// Permission check: creating requires create_cases, editing requires edit_cases
$editingCase = !empty($_POST['id']);
if ($editingCase) {
    if (!has_role('admin') && !has_permission('edit_cases')) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'شما مجوز ویرایش کیس را ندارید.']);
        exit;
    }
} else {
    if (!has_role('admin') && !has_permission('create_cases')) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'شما مجوز ایجاد کیس را ندارید.']);
        exit;
    }
}

$sessionToken = $_SESSION['_csrf_token'] ?? '';
// Accept token from POST field OR X-CSRF-Token header (hosting security filters may strip POST field)
$token = $_POST['_csrf_token'] ?? '';
if (empty($token)) {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
}

if (empty($sessionToken) || !hash_equals($sessionToken, $token)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'csrf_invalid',
        'message' => 'CSRF token نامعتبر. لطفاً صفحه را رفرش کنید و دوباره تلاش کنید.'
    ]);
    exit;
}

$data = $_POST;
$received_date = parseJalaliToGregorian($data['received_date'] ?? '');

// ─── توکنِ یکتای ارسال (جلوگیری از کیسِ تکراری هنگام قطع/وصل اینترنت) ───
// مرورگر هنگام باز کردن فرمِ «کیس جدید» یک توکنِ تصادفی می‌سازد و همراهِ درخواست
// می‌فرستد. اگر پاسخ به کاربر نرسد و او دوباره «ذخیره» را بزند، همان توکن دوباره
// می‌آید؛ این‌جا تشخیص می‌دهیم که کیس قبلاً ساخته شده و همان را برمی‌گردانیم
// (به‌جای ساختن کیسِ دومِ ناقص).
$submitToken = trim((string) ($data['submit_token'] ?? ''));
if ($submitToken !== '' && !preg_match('/^[A-Za-z0-9\-]{8,64}$/', $submitToken)) {
    $submitToken = '';   // فرمت نامعتبر → نادیده بگیر (مسیرهای برنامه‌ای دست‌نخورده بمانند)
}

$id = !empty($data['id']) ? (int)$data['id'] : null;
$doctor_id = !empty($data['doctor_id']) ? (int)$data['doctor_id'] : null;
$patient_name = trim($data['patient_name'] ?? '');
$receipt_number = !empty($data['receipt_number']) ? trim($data['receipt_number']) : null;
$service_id = !empty($data['service_id']) ? (int)$data['service_id'] : null;
$location_type = trim($data['location_type'] ?? '');
// Normalize teeth: convert Persian digits + Persian comma/separators to the
// ASCII format the teeth picker uses (e.g. "26،42_43_44_45" → "26,42_43_44_45").
$teeth = normalizePersianDigits(trim($data['teeth'] ?? ''));
$teeth = str_replace(['،', ';'], ',', $teeth);
$shade = trim($data['shade'] ?? '');
// نوع اسکن‌بادی + نوع اتصال: فقط برای خدماتی که requires_scan_body دارند معنی دارند،
// ولی اعتبارسنجی نهایی بعد از معلوم شدن service_id انجام می‌شود (پایین‌تر).
// ⚠️ فقط یک متغیر برای نوع اسکن‌بادی نگه داشته می‌شود ($scan_body_type_id) تا
// اعتبارسنجی و ذخیره‌سازی روی همان یکی انجام شود. (قبلاً دو متغیرِ موازی وجود داشت
// که باعث می‌شد مقدارِ اعتبارسنجی‌نشده در دیتابیس ذخیره شود.)
$connectionType = trim((string) ($data['connection_type'] ?? ''));
$connectionType = isValidConnectionType($connectionType) ? $connectionType : null;
// نوع اسکن‌بادی کیس (فقط برای خدماتی که requires_scan_body دارند — اباتمنت/فیکسچر ایمپلنت)
$scan_body_type_id = !empty($data['scan_body_type_id']) ? (int) $data['scan_body_type_id'] : null;
// نوع فیکسچر کیس (فقط برای خدماتی که requires_fixture_type دارند — کاستوم اباتمنت)
$fixture_type_id = !empty($data['fixture_type_id']) ? (int) $data['fixture_type_id'] : null;
$quantity = !empty($data['quantity']) ? (int)$data['quantity'] : 1;
if ($quantity < 1) $quantity = 1;
if ($quantity > 999) $quantity = 999;   // جلوگیری از اشتباه تایپی
// ─── خدماتِ «تعداد ثابت» (site_prices.fixed_qty) ───
// «طرح درمان الاینر شفاف» یک فک یا دو فک، مبلغِ یکسان دارد؛ پس تعداد همیشه ۱ ذخیره می‌شود
// (حتی اگر مرورگر مقدارِ ۲ برای «هر دو فک» بفرستد).
if (!empty($service_id)) {
    try {
        $fxSt = db()->prepare('SELECT fixed_qty FROM site_prices WHERE id = ? LIMIT 1');
        $fxSt->execute([(int) $service_id]);
        if ((int) $fxSt->fetchColumn() === 1) {
            $quantity = 1;
        }
    } catch (Throwable $e) {}
}
$unit_price = !empty($data['unit_price']) ? (float)$data['unit_price'] : 0;
// هزینهٔ طراحی به‌صورت «فی» (نرخ هر واحد) ذخیره می‌شود، نه جمع کل.
// جمع کل طراحی هرجا لازم شد با `design_fee * quantity` محاسبه می‌شود.
$design_fee = !empty($data['design_fee']) ? (float)$data['design_fee'] : 0;
// مبلغ کار فقط (هزینهٔ طراحی جدا محاسبه/فاکتور می‌شود).
// اگر خدمت «قیمت پله‌ای» داشته باشد (قیمت پایه + قیمت هر واحد اضافه)، همان محاسبه می‌شود؛
// در غیر این صورت رفتار قبلی (تعداد × فی) حفظ می‌شود.
$total_price = serviceTotalPrice($unit_price, $quantity, $service_id);
$received_date = parseJalaliToGregorian($data['received_date'] ?? '');
if ($received_date === '') {
    $received_date = parseDateInput($data['received_date'] ?? '');
    if ($received_date === '') {
        if ($id) {
            // ویرایش بدون ارسال تاریخ: مقدار ثبت‌شده در دیتابیس حفظ شود (نه «امروز»)
            $ex = db()->prepare('SELECT received_date FROM cases WHERE id = ?');
            $ex->execute([$id]);
            $received_date = (string) ($ex->fetchColumn() ?: '');
            if ($received_date === '') {
                $received_date = date('Y-m-d');
            }
        } else {
            $received_date = date('Y-m-d');
        }
    }
}
$status_id = !empty($data['status_id']) ? (int)$data['status_id'] : null;
$lab_id = !empty($data['lab_id']) ? (int)$data['lab_id'] : null;
$case_type = $data['case_type'] ?? 'doctor';
if (!in_array($case_type, ['doctor', 'lab_in', 'lab_out'])) $case_type = 'doctor';
$description = trim($data['description'] ?? '');
$parent_id = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
$designer_id = !empty($data['designer_id']) ? (int)$data['designer_id'] : null;
// کلینیکِ صاحبِ کار (اختیاری): یکی از کلینیک‌های پزشک یا هر کلینیکی برای مدیران.
// خالی باشد → «کلینیک اصلیِ» پزشک به‌عکس پیش‌فرض انتخاب می‌شود.
$clinic_id = !empty($data['clinic_id']) ? (int) $data['clinic_id'] : null;
// ── درخواست کست از طراح ──
// فیلد چک‌باکس در فرمِ کیس؛ اگر ارسال شود مقدارش ۱/۰ است. برای کاربران بیرونی
// این فیلد رندر نمی‌شود و مقدارِ قبلیِ کیس دست‌نخورده می‌ماند (پایین‌تر).
$castRequestedSent = array_key_exists('case_cast_requested', $data);
$castRequested = $castRequestedSent ? (!empty($data['case_cast_requested']) ? 1 : 0) : null;
// ── «فوری» (اولویتِ طراحی) ──
// همان الگوی کست: اگر فیلد ارسال شود ۱/۰، وگرنه مقدارِ قبلیِ کیس حفظ می‌شود
// (کاربران بیرونی این فیلد را نمی‌بینند).
$urgentSent = array_key_exists('is_urgent', $data);
$isUrgent = $urgentSent ? (!empty($data['is_urgent']) ? 1 : 0) : null;
// اگر فیلدِ «طراح» اصلاً ارسال نشده باشد (فرمِ محدودِ پزشک یا فراخوانی برنامه‌ای)،
// «طراح پیش‌فرض» انتخاب می‌شود تا کیس همیشه طراح داشته باشد.
// اگر فرم فیلد را فرستاده و کاربر عمداً «بدون طراح» را انتخاب کرده، همان خالی می‌ماند.
if (!$designer_id && !$editingCase && !array_key_exists('designer_id', $data)) {
    $defaultDesigner = getDefaultDesignerFor($doctor_id, null, $service_id ?: null);
    if ($defaultDesigner) {
        $designer_id = (int) $defaultDesigner['id'];
    }
}
// Side outsourcing: part of this case's work is performed by another lab (we owe them)
$outsourced_lab_id = !empty($data['outsourced_lab_id']) ? (int)$data['outsourced_lab_id'] : null;
$outsourced_service_id = !empty($data['outsourced_service_id']) ? (int)$data['outsourced_service_id'] : null;
$outsourced_qty = !empty($data['outsourced_qty']) ? (int)$data['outsourced_qty'] : 0;
if ($outsourced_qty < 0) $outsourced_qty = 0;
// Per-case side outsourcing rate. NULL means "use the outsource_rates table at billing time".
$outsourced_rate = (isset($data['outsourced_rate']) && $data['outsourced_rate'] !== '')
    ? (float) $data['outsourced_rate']
    : null;
if ($outsourced_rate !== null && $outsourced_rate < 0) $outsourced_rate = 0;
// If no lab or service selected, treat as no side outsourcing
if (!$outsourced_lab_id || !$outsourced_service_id || $outsourced_qty <= 0) {
    $outsourced_lab_id = null;
    $outsourced_service_id = null;
    $outsourced_qty = 0;
    // نرخِ برون‌سپاری برای کیس‌های lab_in/lab_out مستقل از برون‌سپاری جانبی نگه داشته می‌شود
    // (فیلد «فی برونسپاری با لابراتوار همکار» در فرم).
    if (!in_array($case_type, ['lab_in', 'lab_out'], true)) {
        $outsourced_rate = null;
    }
}

// Doctors create only their own 'doctor' type cases via the restricted form
$currentUser = current_user();
if (!$editingCase && $currentUser['role'] === 'doctor') {
    $case_type = 'doctor';
    $doctor_id = (int) $currentUser['id'];
    $lab_id = null;
    // فرمِ محدودِ پزشک فیلد «طراح» ندارد؛ پس همان «طراح پیش‌فرض» بالاتر (auto-assign)
    // بر کیس می‌ماند. حذفش می‌کردیم → کیسِ پزشک هیچ‌وقت طراح و هزینهٔ طراحی نمی‌گرفت
    // (ناسازگار با کیس‌های doctor‌ی که کارکنان ثبت می‌کنند).
    $received_date = date('Y-m-d');
    $statusSt = db()->query("SELECT id FROM case_statuses WHERE name = 'ثبت شد' ORDER BY id LIMIT 1")->fetchColumn();
    $status_id = $statusSt ? (int) $statusSt : 1;
    // اگر پزشک هنگام ایجاد کیس، فایل اسکن هم بفرستد → وضعیت «اسکن شد» ثبت می‌شود.
    // (فرم ابتدا کیس را ذخیره می‌کند و بعد فایل‌ها را آپلود می‌کند؛ پس فقط یک پرچم از
    //  سمت مرورگر می‌رسد که «فایل دارم».)
    if (!empty($data['has_files']) && $data['has_files'] !== '0') {
        $scanSt = db()->query("SELECT id FROM case_statuses WHERE name = 'اسکن شد' ORDER BY id LIMIT 1")->fetchColumn();
        if ($scanSt) { $status_id = (int) $scanSt; }
    }
    // Force the unit price to the doctor's applicable price for the service
    if ($service_id) {
        $forcedPrice = getApplicablePrice($doctor_id, $service_id);
        if ($forcedPrice !== null) {
            $unit_price = $forcedPrice;
            $total_price = serviceTotalPrice($unit_price, $quantity, $service_id);
        }
    }
    // هزینهٔ طراحی هم مثل فرمِ کارکنان محاسبه شود — فرمِ پزشک
    // فیلد هزینهٔ طراحی ندارد، پس سرور آن را از «نقشهٔ قیمت‌گذاری» می‌خواند.
    // (design_fee = فی هر واحد، نه جمع کل)
    if ($designer_id && !array_key_exists('design_fee', $data)) {
        $unitDesignFee = getApplicableDesignFee((int) $designer_id, $service_id > 0 ? (int) $service_id : null);
        if ($unitDesignFee !== null) {
            $design_fee = round((float) $unitDesignFee, 2);
        }
    }
}

// ─── اطلاعات کیسِ فعلی (برای ویرایش) ───
// در ویرایش، بعضی مقادیر ممکن است در فرمِ ویرایش‌کننده قابل انتخاب نباشند (لیست پزشک،
// لابراتوار و طراح بر اساس شعبه/فعال‌بودن فیلتر می‌شوند). برای اینکه داده‌ی کیس
// ناخواسته پاک نشود، مقدار فعلیِ کیس را این‌جا داریم.
$existingCaseRow = null;
if ($id) {
    $exRow = db()->prepare('SELECT doctor_id, service_id, status_id, lab_id, case_type, branch_id, source_branch_id, clinic_id,
                                   designer_id, outsourced_lab_id, outsourced_service_id, outsourced_qty, outsourced_rate,
                                   scan_body_type_id, connection_type, fixture_type_id, case_cast_requested, is_urgent,
                                   is_urgent_at, is_urgent_by
                            FROM cases WHERE id = ?');
    $exRow->execute([$id]);
    $existingCaseRow = $exRow->fetch() ?: null;
}

// اگر فرم، لابراتوارِ کیس را همراه نداشت (گزینه در لیستِ فیلترشده نبود) ولی نوع کیس
// هنوز لابراتواری است، لابراتوارِ قبلی حفظ می‌شود. (پاک شدن lab_id باعث می‌شد کیس از
// لیست شعبهٔ شریک ناپدید شود — گزارش‌شده روی هاست.)
if ($existingCaseRow
    && empty($lab_id)
    && !empty($existingCaseRow['lab_id'])
    && in_array($case_type, ['lab_in', 'lab_out'], true)
    && (string) ($existingCaseRow['case_type'] ?? '') === (string) $case_type) {
    $lab_id = (int) $existingCaseRow['lab_id'];
}

// ─── حفظِ اطلاعاتِ داخلیِ کیس وقتی فرم آن‌ها را همراه ندارد ───
// کاربران بیرونی (پزشک/کلینیک/لابراتوار) شناسهٔ طراح و لابراتوارهای مرتبط را در
// فرم نمی‌بینند (get_case.php آن‌ها را حذف می‌کند). اگر این محافظ نباشد، ویرایشِ کیس
// توسط پزشک باعث NULL شدنِ طراح/برون‌سپاری جانبی و ناپدید شدن کیس از گزارش‌ها می‌شود.
if ($existingCaseRow) {
    $preserve = [
        'designer_id'           => 'designer_id',
        'outsourced_lab_id'     => 'outsourced_lab_id',
        'outsourced_service_id' => 'outsourced_service_id',
        'outsourced_qty'        => 'outsourced_qty',
        'outsourced_rate'       => 'outsourced_rate',
    ];
    foreach ($preserve as $field => $var) {
        if (array_key_exists($field, $data)) {
            continue;   // فیلد در فرم بوده → همان مقدارِ فرم معتبر است (خالی = پاک کردنِ آگاهانه)
        }
        $old = $existingCaseRow[$field] ?? null;
        if ($var === 'designer_id') {
            if ($old !== null && $old !== '') { $designer_id = (int) $old; }
        } elseif ($var === 'outsourced_qty') {
            $outsourced_qty = $old !== null && $old !== '' ? (int) $old : 0;
        } elseif ($var === 'outsourced_rate') {
            $outsourced_rate = ($old !== null && $old !== '') ? (float) $old : null;
        } elseif ($old !== null && $old !== '') {
            ${$var} = (int) $old;
        }
    }
    // اگر کیس برون‌سپاری جانبی دارد ولی فرم آن را نفرستاده، هر سه مقدار باید هم‌زمان بمانند
    if (!array_key_exists('outsourced_lab_id', $data)
        && $outsourced_lab_id && (!$outsourced_service_id || $outsourced_qty <= 0)) {
        $outsourced_service_id = !empty($existingCaseRow['outsourced_service_id']) ? (int) $existingCaseRow['outsourced_service_id'] : null;
        $outsourced_qty = !empty($existingCaseRow['outsourced_qty']) ? (int) $existingCaseRow['outsourced_qty'] : 0;
        if (!$outsourced_service_id || $outsourced_qty <= 0) {
            $outsourced_lab_id = null;
            $outsourced_service_id = null;
            $outsourced_qty = 0;
            $outsourced_rate = null;
        }
    }
    // درخواست کست: اگر فرم فیلد را نداشت (پزشک/کلینیک و فرم‌های برنامه‌ای)، مقدار قبلی حفظ شود
    if (!$castRequestedSent) {
        $castRequested = !empty($existingCaseRow['case_cast_requested']) ? 1 : 0;
    }
    // «فوری»: همان قاعده — اگر فیلد نبود، مقدارِ قبلیِ کیس دست‌نخورده بماند
    if (!$urgentSent) {
        $isUrgent = !empty($existingCaseRow['is_urgent']) ? 1 : 0;
    }
}
if ($castRequested === null) {
    $castRequested = 0;
}
if ($isUrgent === null) {
    $isUrgent = 0;
}

// ─── Branch assignment ───
// branch_id = the branch that OWNS the case (whose books it is in).
// source_branch_id = the partner branch that sent us the work (lab_in) or
//                    that we're outsourcing to (lab_out / side outsourcing).
// در ویرایش، مالکِ کیس همان شعبه‌ای است که کیس به آن تعلق دارد (نه شعبهٔ ویرایش‌کننده).
// بدون این، ویرایشِ کیسِ بین‌شعبه‌ای (مثلاً مدیر شعبهٔ مرکزی روی کیسِ قزوین) باعث
// NULL شدنِ source_branch_id می‌شد و کیس از لیستِ شعبهٔ شریک ناپدید می‌گشت
// (باگِ گزارش‌شده روی هاست، بدون هیچ خطا).
$caseOwnerBranch = $existingCaseRow ? (int) ($existingCaseRow['branch_id'] ?? 0) : 0;
$editorBranch = currentBranchId() ?? 1;   // root admin defaults to main branch (1)
$branch_id = $caseOwnerBranch > 0 ? $caseOwnerBranch : $editorBranch;
$source_branch_id = null;

if ($lab_id) {
    // The lab user's branch = the partner branch involved
    $labBranch = db()->prepare('SELECT branch_id FROM users WHERE id = ?');
    $labBranch->execute([(int) $lab_id]);
    $lb = $labBranch->fetchColumn();
    if ($lb && (int) $lb !== (int) $branch_id) {
        if ($case_type === 'lab_in') {
            // We received work FROM this lab's branch → they are the source
            $source_branch_id = (int) $lb;
        } elseif ($case_type === 'lab_out') {
            // We outsourced work TO this lab's branch → they are the source (shared case)
            $source_branch_id = (int) $lb;
        }
    }
} elseif (!empty($data['outsourced_lab_id']) && $outsourced_qty > 0) {
    $labBranch = db()->prepare('SELECT branch_id FROM users WHERE id = ?');
    $labBranch->execute([(int) $data['outsourced_lab_id']]);
    $lb = $labBranch->fetchColumn();
    if ($lb && (int) $lb !== (int) $branch_id) {
        $source_branch_id = (int) $lb;
    }
}

// A branch-scoped user cannot CREATE a case owned by another branch.
if (!$id && is_branch_scoped() && $branch_id !== currentBranchId()) {
    $branch_id = currentBranchId();
}

// ویرایشگرِ کیسِ بین‌شعبه‌ای مالکِ کیس نیست؛ اگر با محاسبهٔ بالا هم پیوندِ شعبهٔ همکار
// به‌دست نیامد، مقدار ثبت‌شدهٔ قبلی حفظ می‌شود تا کیس از لیستِ شعبهٔ شریک حذف نشود.
$isCrossBranchEdit = (bool) ($id && $caseOwnerBranch > 0 && $caseOwnerBranch !== $editorBranch);
if ($isCrossBranchEdit && $source_branch_id === null && ($existingCaseRow['source_branch_id'] ?? null) !== null) {
    $source_branch_id = (int) $existingCaseRow['source_branch_id'];
}

// «شعبهٔ همکار» هرگز نباید با «شعبهٔ مالک» یکی باشد (یعنی شعبه با خودش طرف حساب شود).
// چنین مقداری بی‌معنی است و نشانهٔ داده‌ی خراب/اشتباه است → NULL ذخیره می‌شود.
if ($source_branch_id !== null && (int) $source_branch_id === (int) $branch_id) {
    $source_branch_id = null;
}

// ─── تثبیتِ نرخِ برون‌سپاریِ کامل (lab_out) در همان لحظهٔ ثبت ───
// ستون `cases.outsourced_rate` باید «نرخِ همین کیس» را نگه دارد؛ وگرنه گزارش‌های مخارج
// نرخ را همان لحظه از جدول نرخ‌ها می‌خوانند و با تغییرِ نرخ‌ها، مخارجِ کیس‌های قدیمی هم
// عوض می‌شود (باگِ گزارش‌شده: کیس ۱۱۸۰ با تاریخ ۱۴۰۵/۰۶/۰۹).
// اگر کاربر خودش نرخی وارد کرده باشد (فرم) همان حفظ می‌شود؛ فقط حالتِ خالی پر می‌شود.
if ($case_type === 'lab_out' && $lab_id && $service_id && $outsourced_rate === null) {
    $frozenRate = getOutsourceRate((int) $lab_id, (int) $service_id, $branch_id > 0 ? (int) $branch_id : null);
    if ($frozenRate !== null && $frozenRate > 0) {
        $outsourced_rate = round((float) $frozenRate, 2);
    }
}

// ─── «فی برونسپاری» برای کیسِ lab_in (کار از لابراتوار همکار) ───
// نرخ توافقی بین ما و لابراتوار همکار همان فیِ کیس (unit_price) است؛ اگر کاربر در
// فیلد «فی برونسپاری» عددی وارد کرده باشد با فی خدمت هم‌گام می‌شود تا فاکتور و بدهی
// لابراتوار همان عدد را ببینند. اگر خالی باشد، نرخ لابراتوار از جدول نرخ‌ها خوانده می‌شود.
if ($case_type === 'lab_in' && $lab_id) {
    if ($outsourced_rate !== null && $outsourced_rate > 0) {
        if (abs((float) $unit_price - (float) $outsourced_rate) > 0.01) {
            $unit_price = (float) $outsourced_rate;
            $total_price = serviceTotalPrice($unit_price, $quantity, $service_id);
        }
    } elseif ($outsourced_rate === null && $service_id) {
        $frozenRate = getLabApplicablePrice((int) $lab_id, (int) $service_id);
        if ($frozenRate !== null && $frozenRate > 0) {
            $outsourced_rate = round((float) $frozenRate, 2);
        }
    }
}

// ─── برون‌سپاری / دریافت کار از لابراتوارها ───
// قاعدهٔ قبلی («یک شعبه نمی‌تواند به لابراتوارِ خودِ شعبه کار بدهد یا بگیرد») حذف شد:
// یک شعبه مجاز است هم از لابراتوارهای زیرمجموعهٔ خودش کار بگیرد و هم به آن‌ها کار بدهد،
// و همین‌طور می‌تواند به لابراتوارهای زیرمجموعهٔ شعبِ دیگر کار بدهد.
// تنها نرمال‌سازیِ لازم این است که «شعبهٔ همکار» با «شعبهٔ مالکِ کیس» یکی نشود
// (همان بلوک بالا: در آن حالت source_branch_id تهی می‌شود).

// ─── اعتبارسنجی کلیدهای خارجی (پزشک / خدمت) ───
// ممکن است فرمِ ویرایش، پزشکِ کیس را در لیستِ خود نداشته باشد (لیست پزشکان بر اساس
// شعبه و دسترسی فیلتر می‌شود و کیس‌های بین‌شعبه‌ای هم وجود دارند). در این حالت مقدار
// خالی ارسال می‌شود و چون ستون NOT NULL است، MySQL مقدارِ ضمنی صفر را می‌گذارد و
// ذخیره‌سازی با خطای نامفهومِ کلید خارجی شکست می‌خورد (1452 fk_cases_doctor).
// راه‌حل: مقدار خالی/نامعتبر → حفظ مقدار قبلیِ همان کیس (در ویرایش).
$idExistsIn = function (string $table, $value): bool {
    if (empty($value)) return false;
    $st = db()->prepare('SELECT 1 FROM ' . $table . ' WHERE id = ? LIMIT 1');
    $st->execute([(int) $value]);
    return (bool) $st->fetchColumn();
};

if (!$idExistsIn('users', $doctor_id)) {
    $doctor_id = ($existingCaseRow && !empty($existingCaseRow['doctor_id'])) ? (int) $existingCaseRow['doctor_id'] : null;
}
if (!$idExistsIn('site_prices', $service_id)) {
    $service_id = ($existingCaseRow && !empty($existingCaseRow['service_id'])) ? (int) $existingCaseRow['service_id'] : null;
}

// وضعیت (status_id) هم کلید خارجی و NOT NULL است. اگر فرم مقدار خالی/نامعتبر بفرستد
// — مثلاً وقتی وضعیت فعلیِ کیس در لیستِ مجازِ کاربر نباشد و select به گزینهٔ اول برگردد —
// مقدار قبلی حفظ می‌شود؛ وگرنه خطای «Column 'status_id' cannot be null» می‌داد.
if (!$idExistsIn('case_statuses', $status_id)) {
    $status_id = ($existingCaseRow && !empty($existingCaseRow['status_id'])) ? (int) $existingCaseRow['status_id'] : null;
}
if ($status_id === null) {
    // پیش‌فرض: اولین وضعیت (معمولاً «ثبت شد»)
    $stDefault = db()->query('SELECT id FROM case_statuses ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
    $status_id = $stDefault ? (int) $stDefault : 1;
}

// ─── خدمات بدون طراحی (design_required = 0) ───
// برای این خدمات (مثل پست NPG، پرینت کست، الاینر شفاف) طراحی معنا ندارد؛ پس هزینهٔ
// طراحی همیشه صفر ذخیره می‌شود تا عددِ بی‌معنی روی کیس ثبت نشود.
$serviceRequiresDesign = true;
if ($service_id) {
    $svcReq = db()->prepare('SELECT design_required FROM site_prices WHERE id = ? LIMIT 1');
    $svcReq->execute([$service_id]);
    $reqVal = $svcReq->fetchColumn();
    if ($reqVal !== false && $reqVal !== null) {
        $serviceRequiresDesign = ((int) $reqVal === 1);
    }
}
if (!$serviceRequiresDesign) {
    $design_fee = 0;
    // خدماتی مثل پست NPG / پرینت کست / الاینر شفاف طراحی ندارند؛ در «ایجاد» کیس،
    // طراح هم ثبت نمی‌شود (کیس بطور پیش‌فرض «بدون طراح» می‌ماند). در ویرایش، انتخابِ
    // کاربر دست‌نخورده می‌ماند تا مقدارِ قدیمی ناخواسته پاک نشود.
    if (!$editingCase) {
        $designer_id = null;
    }
}

// ─── نوع اسکن‌بادی و نوع اتصال ───
// «نوع اتصال» پرچمِ مستقلِ خودش را دارد (requires_connection_type). اگر خدمت آن را
// نیاز نداشته باشد، مقدار پاک می‌شود. اعتبارسنجی «نوع اسکن‌بادی» جداگانه پایین‌تر است.
if (!serviceRequiresConnectionType($service_id)) {
    $connectionType = null;
}

// ─── نوع اسکن‌بادی کیس (service requires_scan_body) ───
// فیلد فقط برای خدماتی نمایش داده می‌شود که در prices.php تیک «نیازمند انتخاب نوع اسکن‌بادی»
// دارند (اباتمنت کره‌ای/اروپایی، فیکسچر ایمپلنت). برای بقیهٔ خدمات مقدار پاک می‌شود تا
// دادهٔ بی‌ربط روی کیس نماند، و نوعِ نامعتبر هم رد می‌شود.
if ($scan_body_type_id !== null) {
    if (!serviceRequiresScanBody($service_id) || !getScanBodyType($scan_body_type_id)) {
        $scan_body_type_id = null;
    }
}
if ($scan_body_type_id === null && $service_id && serviceRequiresScanBody($service_id) && $existingCaseRow) {
    // در ویرایش، اگر کاربر مقداری نفرستاده بود، نوعِ ذخیره‌شده حفظ شود
    $prevBody = !empty($existingCaseRow['scan_body_type_id']) ? (int) $existingCaseRow['scan_body_type_id'] : null;
    if ($prevBody && getScanBodyType($prevBody)) {
        $scan_body_type_id = $prevBody;
    }
}

// ─── نوع فیکسچر کیس (service requires_fixture_type) ───
// مثل نوع اسکن‌بادی: فقط برای کاستوم اباتمنت (کره‌ای/اروپایی) معنی دارد.
// پیش‌فرض هیچ چیزی انتخاب نمی‌شود؛ مقدار نامعتبر یا مربوط به خدمتِ بی‌ربط پاک می‌شود.
if ($fixture_type_id !== null) {
    if (!serviceRequiresFixtureType($service_id) || !getFixtureType($fixture_type_id)) {
        $fixture_type_id = null;
    }
}
if ($fixture_type_id === null && $service_id && serviceRequiresFixtureType($service_id) && $existingCaseRow) {
    $prevFixture = !empty($existingCaseRow['fixture_type_id']) ? (int) $existingCaseRow['fixture_type_id'] : null;
    if ($prevFixture && getFixtureType($prevFixture)) {
        $fixture_type_id = $prevFixture;
    }
}

// ─── کلینیکِ کیس (اعتبارسنجی و مقدار پیش‌فرض) ───
// جای دقیق: بعد از نهایی‌شدنِ $doctor_id و ساختِ $existingCaseRow تا در پزشکِ
// محدودشده هم کلینیک درست محاسبه شود.
$clinicValid = false;
$clinicSent = array_key_exists('clinic_id', $data);   // فیلد در فرم بوده؟ (برای تفکیک «خالی=پاک» از «نبوده»)
$clinicFromForm = $clinicSent ? $clinic_id : null;
if ($clinic_id) {
    $cchk = db()->prepare("SELECT id FROM users WHERE id = ? AND role = 'clinic' AND active = 1 LIMIT 1");
    $cchk->execute([$clinic_id]);
    $clinicValid = (bool) $cchk->fetchColumn();
}
if (!$clinic_id || !$clinicValid) {
    $clinic_id = null;
}
if ($clinic_id && (($currentUser['role'] ?? '') === 'doctor')) {
    // پزشک فقط به یکی از کلینیک‌های خودش؛ اگر کلینیک دیگری بفرستد، به کلینیکِ اصلیِ
    // خودش برمی‌گردد (وقتی ندارد → بدون کلینیک).
    if (!in_array($clinic_id, getUserClinicIds((int) $currentUser['id']), true)) {
        $ownClinics = getUserClinicIds((int) $currentUser['id']);
        $clinic_id = !empty($ownClinics) ? (int) $ownClinics[0] : null;
    }
}
if (!$clinic_id && $doctor_id && !$clinicSent) {
    // فیلد در فرم نبود (فراخوانی برنامه‌ای): مقدار قبلیِ کیس، وگرنه کلینیکِ اصلی پزشک
    $clinic_id = $existingCaseRow ? (!empty($existingCaseRow['clinic_id']) ? (int) $existingCaseRow['clinic_id'] : null) : null;
    if (!$clinic_id) {
        $pst = db()->prepare('SELECT clinic_id FROM users WHERE id = ? LIMIT 1');
        $pst->execute([(int) $doctor_id]);
        $primary = (int) $pst->fetchColumn();
        if ($primary > 0) $clinic_id = $primary;
    }
}

if (empty($patient_name)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'validation',
        'message' => 'نام بیمار الزامی است'
    ]);
    exit;
}

if ($doctor_id === null) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'validation',
        'message' => 'انتخاب پزشک الزامی است.'
    ]);
    exit;
}

if ($service_id === null) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'validation',
        'message' => 'انتخاب خدمت الزامی است.'
    ]);
    exit;
}

/**
 * Upload case files to the server
 * @param array       $relPaths   مسیرهای نسبیِ آپلود پوشه‌ای، هم‌ترتیب با $files['name']
 * @param string|null $fileType   نوع فایل گروه (برای نام‌گذاری خودکار)
 * @param string|null $folderName نام پوشهٔ ریشه (برای نام‌گذاری فایل‌های خامِ پوشه‌ای)
 * @return array List of errors (empty if all OK)
 */
function handleCaseFileUploads(int $caseId, array $files, array $relPaths = [], ?string $fileType = null, ?string $folderName = null): array
{
    $errors = [];
    if (empty($files) || empty($files['name'])) return $errors;

    // نام‌گذاری خودکار فایل‌ها:
    //   • طراحی نهایی         → {شماره کیس}_{سایه}_{نام بیمار}_{شماره قبض}_نام اصلی
    //   • خامِ داخل پوشه        → {نام پوشه}_{شماره کیس}_{نام پوشه}_نام اصلی
    // ⚠️ از تابع مشترک می‌آید تا با صفحهٔ مشاهدهٔ کیس **دقیقاً یکسان** بماند.
    $namingPrefix = caseFilePrefixForUpload($caseId, $fileType, $folderName, $folderName !== null && $folderName !== '');

    $uploadDir = ensure_uploads_dir('cases/' . $caseId) . '/';

    // Try to create directory
    if (!is_dir($uploadDir)) {
        $mkdirResult = @mkdir($uploadDir, 0755, true);
        if (!$mkdirResult && !is_dir($uploadDir)) {
            $errors[] = "cannot_create_dir";
            error_log("save_case: failed to create $uploadDir");
            return $errors;
        }
    }

    // Allowed extensions: 3D files + common image formats
    $allowed = ['stl', 'ply', 'xyz', 'stp', 'step', 'obj', 'mtl', '3mf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'rar', 'zip', 'pdf', 'html', 'htm', 'json',
        'matrix4', 'dentalproject', 'iftscan', 'constructioninfo', 'dcm', 'dicom', 'txt', 'xml'];

    foreach ($files['error'] as $idx => $err) {
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            $errors[] = "upload_error_{$idx}_{$err}";
            error_log("save_case: upload error idx=$idx err=$err");
            continue;
        }
        $tmp = $files['tmp_name'][$idx];
        $orig = $files['name'][$idx];
        $size = (int) $files['size'][$idx];
        $mime = $files['type'][$idx] ?? '';
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        // مسیر نسبیِ همین فایل (آپلود پوشه‌ای) — فقط برای نمایش/گروه‌بندی در درخت
        $relPath = sanitizeRelPath($relPaths[$idx] ?? null);

        if (!in_array($ext, $allowed)) {
            $errors[] = "ext_not_allowed_{$ext}";
            error_log("save_case: extension $ext not allowed for $orig");
            continue;
        }

        // ── فایل ZIP: استخراج خودکار داخل پوشه‌ای هم‌نام و حذف خودِ ZIP ──
        if ($ext === 'zip') {
            $curUp = function_exists('current_user') ? current_user() : null;
            $zipRes = storeCaseZipAsFolder(
                $caseId,
                $tmp,
                $orig,
                $uploadDir,
                $fileType,
                null,
                (int) ($curUp['id'] ?? 0),
                $relPath
            );
            if (!empty($zipRes['extracted'])) {
                foreach (($zipRes['errors'] ?? []) as $ze) {
                    if ($ze !== 'zip_open_failed' && $ze !== 'zip_unsupported') $errors[] = $ze;
                }
                continue;
            }
        }

        // Dedup display name: if a file with the same name already exists for this case, append _YYYYMMDD
        // نام‌گذاری خودکار (تابع مشترک با بقیهٔ مسیرهای آپلود)
        $displayName = caseFileDisplayName($caseId, $orig, $fileType, isFolderUploadFile($relPath), $folderName, $relPath);

        // پوشهٔ فیزیکی واقعی برای فایل‌های داخل پوشه
        $physicalDir = caseFilePhysicalDir($relPath);
        if ($physicalDir !== '') {
            ensure_uploads_dir('cases/' . $caseId . '/' . $physicalDir);
        }
        $safe = bin2hex(random_bytes(8)) . '.' . $ext;
        $storedName = storeNameInFolder($relPath, $safe);
        $dest = $uploadDir . str_replace('/', DIRECTORY_SEPARATOR, $storedName);

        if (move_uploaded_file($tmp, $dest)) {
            @chmod($dest, 0644);
            try {
                $ins = db()->prepare(
                    'INSERT INTO case_files (case_id, filename, original_name, rel_path, mime, size, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())'
                );
                $ins->execute([$caseId, $storedName, $displayName, $relPath, $mime, $size]);
            } catch (\Throwable $e) {
                @unlink($dest);
                $errors[] = "db_insert_error";
                error_log("save_case: DB insert failed for $orig: " . $e->getMessage());
            }
        } else {
            $errors[] = "move_failed_{$idx}";
            error_log("save_case: move_uploaded_file failed for $orig to $dest");
        }
    }

    return $errors;
}

try {
    // ─── بررسی تکرارِ ارسال (idempotency) ───
    // اگر همین توکن قبلاً برای ساخت کیس استفاده شده باشد، همان کیس برگردانده می‌شود
    // و هیچ INSERT دومی انجام نمی‌شود.
    if (!$id && $submitToken !== '') {
        $dup = db()->prepare('SELECT id FROM cases WHERE submit_token = ? LIMIT 1');
        $dup->execute([$submitToken]);
        $dupCaseId = (int) $dup->fetchColumn();
        if ($dupCaseId > 0) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success'   => true,
                'id'        => $dupCaseId,
                'duplicate' => true,
                'message'   => 'این کیس قبلاً ثبت شده بود (بازیابیِ ارسالِ قطع‌شده)؛ همان کیس بازگردانده شد.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    // ── زمان/کاربرِ علامت‌زدنِ «فوری» ──
    // اولِ بار که کیس فوری می‌شود ثبت می‌نود؛ در ذخیره‌های بعدی (تا وقتی فوری است)
    // مقدارِ قبلی حفظ می‌شود و با برداشتنِ علامت پاک می‌شود.
    $urgentAt = null;
    $urgentBy = null;
    if ($isUrgent) {
        $urgentAt = ($existingCaseRow['is_urgent_at'] ?? null) ?: date('Y-m-d H:i:s');
        $urgentBy = ($existingCaseRow['is_urgent_by'] ?? null) ?: ((int) ($currentUser['id'] ?? 0) ?: null);
    }

    if ($id) {
        $sql = 'UPDATE cases SET doctor_id = ?, clinic_id = ?, patient_name = ?, receipt_number = ?, service_id = ?, location_type = ?, teeth = ?, shade = ?, scan_body_type_id = ?, connection_type = ?, fixture_type_id = ?, quantity = ?, unit_price = ?, total_price = ?, design_fee = ?, design_fee_is_unit = 1, received_date = ?, status_id = ?, lab_id = ?, case_type = ?, designer_id = ?, outsourced_lab_id = ?, outsourced_service_id = ?, outsourced_qty = ?, outsourced_rate = ?, description = ?, parent_id = ?, source_branch_id = ?, case_cast_requested = ?, is_urgent = ?, is_urgent_at = ?, is_urgent_by = ?, updated_at = NOW() WHERE id = ?';
        // ⚠️ از $scan_body_type_id استفاده می‌شود (نه $scanBodyTypeId) — همان متغیری که
        // در بلوکِ اعتبارسنجی «نوع اسکن‌بادی/اتصال» پاک‌سازی و بازگردانی شده است.
        $params = [$doctor_id, $clinic_id, $patient_name, $receipt_number, $service_id, $location_type, $teeth, $shade, $scan_body_type_id, $connectionType, $fixture_type_id, $quantity, $unit_price, $total_price, $design_fee, $received_date, $status_id, $lab_id, $case_type, $designer_id, $outsourced_lab_id, $outsourced_service_id, $outsourced_qty, $outsourced_rate, $description, $parent_id, $source_branch_id, $castRequested, $isUrgent, $urgentAt, $urgentBy, $id];
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $caseId = $id;
    } else {
        // ⚠️ تعدادِ ? باید دقیقاً برابرِ تعدادِ مقادیرِ $params باشد (۳۳ تا):
        //    ۱۶ ? برای ستون‌های ۱..۱۶ · سپس ۱ (design_fee_is_unit) · سپس ۱۷ ? برای
        //    received_date … submit_token · سپس NOW(), NOW().
        //    باگِ ۱۴۰۵/۰۸/۱۸: هنگام افزودنِ ستون‌های is_urgent یک ? جا افتاد و
        //    همهٔ ساخت‌های کیس با «SQLSTATE[HY093]» شکست می‌خورد.
        $sql = 'INSERT INTO cases (parent_id, doctor_id, clinic_id, patient_name, receipt_number, service_id, location_type, teeth, shade, scan_body_type_id, connection_type, fixture_type_id, quantity, unit_price, total_price, design_fee, design_fee_is_unit, received_date, status_id, lab_id, case_type, designer_id, outsourced_lab_id, outsourced_service_id, outsourced_qty, outsourced_rate, description, branch_id, source_branch_id, case_cast_requested, is_urgent, is_urgent_at, is_urgent_by, submit_token, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())';
        $params = [$parent_id, $doctor_id, $clinic_id, $patient_name, $receipt_number, $service_id, $location_type, $teeth, $shade, $scan_body_type_id, $connectionType, $fixture_type_id, $quantity, $unit_price, $total_price, $design_fee, $received_date, $status_id, $lab_id, $case_type, $designer_id, $outsourced_lab_id, $outsourced_service_id, $outsourced_qty, $outsourced_rate, $description, $branch_id, $source_branch_id, $castRequested, $isUrgent, $urgentAt, $urgentBy, ($submitToken !== '' ? $submitToken : null)];
        $stmt = db()->prepare($sql);
        try {
            $stmt->execute($params);
        } catch (\PDOException $dupEx) {
            // مسابقهٔ هم‌زمانی: دو درخواست با یک توکن؛ دومی به UNIQUE می‌خورد →
            // کیسِ ساخته‌شدهٔ اولی برگردانده می‌شود (نه خطا و نه کیسِ تکراری).
            if ($submitToken !== ''
                && ($dupEx->getCode() === '23000' || (int) $dupEx->errorInfo[1] === 1062)) {
                $dup = db()->prepare('SELECT id FROM cases WHERE submit_token = ? LIMIT 1');
                $dup->execute([$submitToken]);
                $dupCaseId = (int) $dup->fetchColumn();
                if ($dupCaseId > 0) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'success'   => true,
                        'id'        => $dupCaseId,
                        'duplicate' => true,
                        'message'   => 'این کیس قبلاً ثبت شده بود؛ همان کیس بازگردانده شد.',
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }
            throw $dupEx;
        }
        $caseId = (int) db()->lastInsertId();
    }

    log_case_activity($caseId, $id ? 'update' : 'create', $id ? 'ویرایش کیس' : 'ایجاد کیس');

    // ── الصاق فایل/پوشه‌های آپلودشدهٔ سایت که در فرمِ کیس انتخاب شده‌اند ──
    $attachedUploads = 0;
    if (function_exists('attachLibraryUploadsToCaseFromRequest')) {
        $attachedUploads = attachLibraryUploadsToCaseFromRequest(
            $caseId,
            is_array($currentUser) ? $currentUser : [],
            $_POST['attach_uploads'] ?? [],
            $_POST['attach_folders'] ?? []
        );
        if ($attachedUploads > 0) {
            log_case_activity($caseId, 'file_link', 'الصاق ' . $attachedUploads . ' فایل از فایل‌های آپلودشدهٔ سایت');
        }
    }

    // ── درخواست کست: ثبتِ رویداد + اعلان به طراحِ همان کیس ──
    // (فقط وقتی مقدار واقعاً تغییر کرده باشد تا لاگ/اعلان تکراری ساخته نشود.)
    if ($id) {
        $prevCast = !empty($existingCaseRow['case_cast_requested']) ? 1 : 0;
        if ($prevCast !== $castRequested) {
            log_case_activity($caseId, 'cast_request', $castRequested ? 'درخواست کست از طراح فعال شد' : 'درخواست کست لغو شد');
        }
    } elseif ($castRequested) {
        log_case_activity($caseId, 'cast_request', 'درخواست کست از طراح فعال شد');
    }
    if ($castRequested && $designer_id && (!isset($prevCast) || $prevCast !== $castRequested)) {
        $castTitle = $patient_name ?: 'کیس #' . $caseId;
        createNotification(
            (int) $designer_id,
            "درخواست کست: {$castTitle}",
            'برای این کیس درخواست کست ثبت شده است (کست/مدل آماده و ارسال شود).',
            $caseId,
            'cast_request'
        );
    }

    // ── «فوری»: ثبتِ رویداد (فقط وقتی مقدار واقعاً تغییر کرده باشد) ──
    if ($id) {
        $prevUrgent = !empty($existingCaseRow['is_urgent']) ? 1 : 0;
        if ($prevUrgent !== $isUrgent) {
            log_case_activity($caseId, 'urgency', $isUrgent ? 'کیس «فوری» شد (اولویتِ طراحی)' : 'علامتِ «فوری» برداشته شد');
        }
    } elseif ($isUrgent) {
        log_case_activity($caseId, 'urgency', 'کیس «فوری» ثبت شد (اولویتِ طراحی)');
    }

    // Handle file uploads
    $uploadErrors = [];
    if (!empty($_FILES['case_files'])) {
        // مسیرهای نسبیِ آپلود پوشه‌ای (webkitRelativePath)، هم‌ترتیب با فایل‌ها
        $relPathsRaw = $_POST['rel_paths'] ?? [];
        if (!is_array($relPathsRaw)) $relPathsRaw = [$relPathsRaw];
        // نوع فایلِ گروه: اگر فرم چندگروهی است، فایل‌های هر گروه جدا ارسال می‌شوند
        $uploadFileType = trim((string) ($_POST['file_type'] ?? ''));
        // نام پوشهٔ ریشه (آپلود پوشه‌ای) — برای نام‌گذاری «نام پوشه_شماره کیس_نام پوشه_فایل»
        $uploadFolderName = sanitizeRelPath((string) ($_POST['folder_name'] ?? ''));
        if ($uploadFolderName !== null) {
            $uploadFolderName = relPathRoot($uploadFolderName)['root'] ?? null;
        }
        $uploadErrors = handleCaseFileUploads($caseId, $_FILES['case_files'], $relPathsRaw, $uploadFileType !== '' ? $uploadFileType : null, $uploadFolderName);
        if (empty($uploadErrors)) log_case_activity($caseId, 'file_upload', 'آپلود فایل هنگام ذخیره کیس');
    }

    // Notifications for lab & designer assignment
    if ($lab_id) {
        $caseTitle = $patient_name ?: 'کیس #' . $caseId;
        createNotification($lab_id, "کیس جدید: {$caseTitle}", "یک کیس جدید برای شما به عنوان لابراتوار ثبت شده است.", $caseId, 'assignment');
    }
    if ($designer_id) {
        $caseTitle = $patient_name ?: 'کیس #' . $caseId;
        createNotification($designer_id, "کیس جدید: {$caseTitle}", "یک کیس جدید برای شما به عنوان طراح ثبت شده است.", $caseId, 'assignment');
    }

    header('Content-Type: application/json; charset=utf-8');
    $response = ['success' => true, 'id' => $caseId];
    if (!empty($attachedUploads)) {
        $response['attached'] = $attachedUploads;
    }
    if (!$id && $submitToken !== '') {
        $response['submit_token'] = $submitToken;   // مصرف‌شده — کلاینت دیگر نباید دوباره بفرستد
    }
    if (!empty($uploadErrors)) {
        $response['upload_errors'] = $uploadErrors;
        $response['message'] = 'کیس ذخیره شد اما برخی فایل‌ها آپلود نشدند.';
    }
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    // موقع/خطِ دقیقِ خطا هم لاگ می‌شود (برای خطاهای PDO مثل HY093 که پیامشان
    // کوئریِ مقصر را نشان نمی‌دهد).
    error_log("save_case EXCEPTION at " . $e->getFile() . ':' . $e->getLine() . ' — ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
    exit;
}
