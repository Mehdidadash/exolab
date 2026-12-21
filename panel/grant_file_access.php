<?php
/**
 * panel/grant_file_access.php
 *
 * دادن/گرفتنِ دسترسیِ صریح به «یک فایل» برای «یک کاربر» (معمولاً طراح).
 *
 * چرا لازم است: فایل‌هایی که یک طراح آپلود کرده، برای طراحانِ دیگر پنهان است
 * (مگر هم‌تیمی/مدیر باشند). اگر مدیر شعبه یا مدیر کل بخواهد فایلِ یک طراح را به
 * طراحِ دیگری نشان دهد، از اینجا دسترسیِ صریح ثبت می‌کند.
 *
 * ورودی POST: file_kind (case_file|user_upload) · file_id · user_id · action (grant|revoke)
 */
require_once __DIR__ . '/auth.php';
require_login();
require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

// فقط مدیر کل و مدیران شعبه
if (!is_admin()) {
    http_response_code(403);
    die('دسترسی غیرمجاز — فقط مدیر شعبه یا مدیر سیستم می‌تواند دسترسی فایل بدهد.');
}

$kind   = (string) ($_POST['file_kind'] ?? '');
$fileId = (int) ($_POST['file_id'] ?? 0);
$userId = (int) ($_POST['user_id'] ?? 0);
$action = (string) ($_POST['action'] ?? 'grant');

if (!in_array($kind, ['case_file', 'user_upload'], true) || $fileId <= 0 || $userId <= 0) {
    header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'dashboard.php'));
    exit;
}

// فایل باید وجود داشته باشد
$exists = false;
try {
    $tbl = $kind === 'case_file' ? 'case_files' : 'user_uploads';
    $st = db()->prepare("SELECT 1 FROM {$tbl} WHERE id = ? LIMIT 1");
    $st->execute([$fileId]);
    $exists = (bool) $st->fetchColumn();
} catch (Throwable $e) {
    $exists = false;
}
if (!$exists) {
    header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'dashboard.php'));
    exit;
}

// کاربرِ هدف باید طراح باشد (دسترسی به فایل‌های طراحان موضوعیت دارد)
$isDesigner = userIsDesignerById($userId);
if (!$isDesigner) {
    header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'dashboard.php'));
    exit;
}

if ($action === 'revoke') {
    revokeFileAccess($kind, $fileId, $userId);
    audit_log_save('file_access', $fileId, 'گرفتن دسترسی فایل از کاربر #' . $userId);
} else {
    grantFileAccess($kind, $fileId, $userId, (int) current_user()['id']);
    audit_log_save('file_access', $fileId, 'دادن دسترسی فایل به کاربر #' . $userId);
}

header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'dashboard.php'));
exit;
