<?php
// panel/download_user_upload.php
// Serve a user's own uploaded file for download.
require_once __DIR__ . '/auth.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
$user = current_user();

$stmt = db()->prepare('SELECT * FROM user_uploads WHERE id = ?');
$stmt->execute([$id]);
$up = $stmt->fetch();

// Owners / admins (اصلی و شعب) / طراحان، و هرکسی که به کیسِ متصلِ فایل دسترسی دارد.
if (!$up || !userCanViewUserUpload($up)) {
    http_response_code(403);
    die('دسترسی غیرمجاز');
}

// حریم خصوصیِ طراحان: فایلِ کتابخانه‌ای که «طراحِ دیگر» آپلود کرده دانلود نمی‌شود
// (مگر هم‌تیمی/مدیر باشد یا دسترسیِ صریح مدیر شعبه/ادمین داشته باشد).
if (!canSeeDesignerFile('user_upload', (int) $up['id'], (int) ($up['user_id'] ?? 0), $user)) {
    http_response_code(403);
    die('دسترسی غیرمجاز — این فایل متعلق به طراح دیگری است');
}

// قفلِ نشست را آزاد کن (ارسالِ فایل ممکن است طولانی باشد)
panel_close_session_early();

$path = resolve_upload_path('user/' . $up['filename']);
if (!file_exists($path)) {
    http_response_code(404);
    die('فایل یافت نشد');
}

header('Content-Type: application/octet-stream');
// نامِ دانلود: نامِ اصلیِ فایل (بدونِ پیشوندِ خودکارِ قدیمی)
$uplCaseId = !empty($up['case_id']) ? (int) $up['case_id'] : null;
if ($uplCaseId === null) {
    // اگر به یک کیس الصاق شده باشد، همان کیس را برای حذفِ پیشوند در نظر بگیر
    try {
        $lc = db()->prepare('SELECT DISTINCT case_id FROM user_upload_case_links WHERE upload_id = ? AND case_id IS NOT NULL LIMIT 2');
        $lc->execute([(int) $up['id']]);
        $cids = $lc->fetchAll(PDO::FETCH_COLUMN);
        if (count($cids) === 1) {
            $uplCaseId = (int) $cids[0];
        }
    } catch (\Throwable $e) {
        $uplCaseId = null;
    }
}
$dlName = caseFileDownloadName(
    $up['original_name'] ?? null,
    $uplCaseId,
    $up['rel_path'] ?? null,
    caseFileIsDesign($up['file_type'] ?? null, $up['original_name'] ?? null)
);
if ($dlName === '') {
    $dlName = (string) ($up['original_name'] ?? $up['filename']);
}
$safeName = str_replace(["\r", "\n", '"'], '', $dlName);
header('Content-Disposition: attachment; filename="' . $safeName . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=0');
header('Pragma: public');
readfile($path);
exit;
