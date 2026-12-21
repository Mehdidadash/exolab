<?php
// panel/download_case_file.php
// Serve a case file for download with permission checks

require_once __DIR__ . '/auth.php';
require_login();

$fileId = !empty($_GET['id']) ? (int) $_GET['id'] : 0;
if (!$fileId) {
    http_response_code(400);
    die('درخواست نامعتبر');
}

$user = current_user();

// قفلِ نشست را آزاد کن (ارسالِ فایل ممکن است طولانی باشد)
panel_close_session_early();

// Fetch file record
$stmt = db()->prepare('SELECT cf.*, c.doctor_id, c.lab_id, c.outsourced_lab_id, c.designer_id FROM case_files cf JOIN cases c ON cf.case_id = c.id WHERE cf.id = ?');
$stmt->execute([$fileId]);
$file = $stmt->fetch();

if (!$file) {
    http_response_code(404);
    die('فایل یافت نشد');
}

// Permission check: doctor and clinic roles cannot download
if ($user['role'] === 'doctor' || $user['role'] === 'clinic') {
    http_response_code(403);
    die('شما مجاز به دانلود فایل نیستید');
}

// Check specific permissions for other roles
$isAdmin = has_permission('view_all_cases');
$isLabRole = in_array($user['role'] ?? '', ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true);
$isDesignerRole = is_designer_user($user);  // نقشِ designer یا کاربری که تیکِ «طراح» دارد
$uid = (int) $user['id'];

$allowed = true;
if (!$isAdmin) {
    if ($isLabRole || $isDesignerRole) {
        // نقش‌های رابطه‌محور: دسترسی فقط با «رابطه» — لابراتوارِ کیس/برون‌سپاری یا طراحِ کیس
        // (یک کاربر می‌تواند هم‌زمان هر دو باشد؛ کافی است یکی برقرار باشد)
        $relatedAsLab = ((int) $file['lab_id'] === $uid)
            || ((int) ($file['outsourced_lab_id'] ?? 0) === $uid);
        $relatedAsDesigner = ((int) $file['designer_id'] === $uid);
        $allowed = $relatedAsLab || $relatedAsDesigner;
    } elseif (!has_permission('view_case_files')) {
        $allowed = false;
    }
}
// «فایل مرتبط»: اگر فایل به کیسی که کاربر می‌بیند وصل شده باشد، دانلود مجاز است
if (!$allowed && caseFileAccessibleViaLinks($fileId, $user)) {
    $allowed = true;
}
// حریم خصوصیِ طراحان: فایلِ آپلودشده توسط «طراحِ دیگر» دانلود نمی‌شود
// (مگر هم‌تیمی/مدیر باشد یا دسترسیِ صریح مدیر شعبه/ادمین داشته باشد).
if ($allowed && !canSeeDesignerFile('case_file', (int) $file['id'], (int) ($file['uploader_id'] ?? 0), $user)) {
    $allowed = false;
}
if (!$allowed) {
    http_response_code(403);
    die('دسترسی غیرمجاز');
}

$caseId = $file['case_id'];
$filename = $file['filename'];
// نامِ دانلود: فایل خام → نامِ اصلی (بدونِ پیشوند) | طراحی نهایی → با پیشوندِ نام‌گذاری
$isDesignFile = caseFileIsDesign($file['file_type'] ?? null, $file['original_name'] ?? null);
$originalName = caseFileDownloadName($file['original_name'] ?? null, (int) $caseId, $file['rel_path'] ?? null, $isDesignFile);
if ($originalName === '') {
    $originalName = (string) ($file['original_name'] ?? $filename);
}
$filePath = resolve_upload_path('cases/' . $caseId . '/' . $filename);

if (!file_exists($filePath)) {
    http_response_code(404);
    die('فایل در سرور یافت نشد');
}

// ثبت لاگ دانلود فایل (چه کسی / چه زمانی / کدام فایل / چه نوعی)
$dlType = 'raw';
if (($file['file_type'] ?? '') === 'final_design') {
    $dlType = 'design';
} elseif (in_array($file['file_type'] ?? null, [null, ''], true) && strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) === 'rar') {
    $dlType = 'design';
}
log_case_activity($caseId, 'file_download', json_encode(['file_id' => $fileId, 'file' => $originalName, 'type' => $dlType], JSON_UNESCAPED_UNICODE));

// Serve the file for download
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $originalName . '"');
header('Content-Length: ' . filesize($filePath));
header('Cache-Control: private, max-age=0');
header('Pragma: public');

readfile($filePath);
exit;
