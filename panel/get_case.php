<?php
// panel/get_case.php
require_once __DIR__ . '/auth.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
$doctorId = !empty($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : null;
$uninvoicedOnly = !empty($_GET['uninvoiced']);
$id = !empty($_GET['id']) ? (int) $_GET['id'] : null;

// Mode 1: Get list of uninvoiced cases for a doctor (used by invoice_form.js)
if ($doctorId && $uninvoicedOnly) {
    if (!has_permission('view_all_cases') && $user['role'] !== 'doctor') {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }
    // همهٔ کیس‌های فاکتورنشدهٔ این پزشک (بدون محدودیتِ وضعیت) + نام وضعیت تا کاربر
    // خودش ببیند و تصمیم بگیرد کدام کیس به فاکتور اضافه شود.
    $stmt = db()->prepare(
        "SELECT c.*, p.title AS service_title, cs.name AS status_name
         FROM cases c
         LEFT JOIN site_prices p ON c.service_id = p.id
         LEFT JOIN case_statuses cs ON cs.id = c.status_id
         WHERE c.doctor_id = ?
           AND c.invoice_id IS NULL
           AND c.archived_at IS NULL
           AND COALESCE(c.case_type, 'doctor') IN ('doctor', 'lab_out')
         ORDER BY c.received_date ASC, c.id ASC"
    );
    $stmt->execute([$doctorId]);
    $cases = $stmt->fetchAll();
    echo json_encode($cases, JSON_UNESCAPED_UNICODE);
    exit;
}

// Mode 2: Get single case by ID (existing behavior)
if (!$id) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'missing_id']);
    exit;
}

$stmt = db()->prepare('SELECT * FROM cases c WHERE c.id = ?');
$stmt->execute([$id]);
$case = $stmt->fetch();
if (!$case) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'not_found']);
    exit;
}

// دسترسی: تابع واحدِ userCanViewCase() — رابطهٔ کاربر با کیس (پزشک/طراح/لابراتوار/کلینیک/شعبه/مجوز)
if (!userCanViewCase($id, $user, $case)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

// کاربران بیرونی (پزشک/کلینیک/لابراتوار) نباید شناسهٔ طراح و لابراتوارهای مرتبط با کیس را
// ببینند (اطلاعات داخلی است). فرم‌های ویرایش فقط برای کاربران داخلی رندر می‌شوند.
if (isExternalCaseViewer($user)) {
    foreach (['designer_id', 'lab_id', 'outsourced_lab_id', 'outsourced_service_id', 'outsourced_qty', 'outsourced_rate'] as $k) {
        unset($case[$k]);
    }
    // وضعیتِ «ارسال به لاب همکار» هم داخلی است → «در حال انجام» نمایش داده می‌شود.
    if (isset($case['status_name'])) {
        $case['status_name'] = visibleStatusName((string) $case['status_name'], $user);
    }
}

$case['received_date'] = toJalaliDateFormatted($case['received_date']);
echo json_encode(['success' => true, 'case' => $case], JSON_UNESCAPED_UNICODE);