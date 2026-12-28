<?php
// panel/serve_user_upload.php
// Inline serve of a library file (user_uploads) so it can be previewed on a case page
// (images open in the browser; models/archives are streamed to the 3D/zip viewers).
require_once __DIR__ . '/auth.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit;
}

$stmt = db()->prepare('SELECT * FROM user_uploads WHERE id = ?');
$stmt->execute([$id]);
$up = $stmt->fetch();

if (!$up || !userCanViewUserUpload($up)) {
    http_response_code(403);
    die('دسترسی غیرمجاز');
}

// حریم خصوصیِ طراحان: فایلِ کتابخانه‌ای که «طراحِ دیگر» آپلود کرده دیده نمی‌شود
// (مگر هم‌تیمی/مدیر باشد یا دسترسیِ صریح مدیر شعبه/ادمین داشته باشد).
if (!canSeeDesignerFile('user_upload', (int) $up['id'], (int) ($up['user_id'] ?? 0))) {
    http_response_code(403);
    die('دسترسی غیرمجاز — این فایل متعلق به طراح دیگری است');
}

// قفلِ نشست را آزاد کن (ارسالِ فایل/مدل ممکن است طولانی باشد)
panel_close_session_early();

$path = resolve_upload_path('user/' . $up['filename']);
if (!file_exists($path)) {
    http_response_code(404);
    die('فایل یافت نشد');
}

$ext = strtolower(pathinfo($up['original_name'], PATHINFO_EXTENSION));
$types = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
    'stl' => 'model/stl', 'ply' => 'application/octet-stream', 'obj' => 'model/obj',
    'stp' => 'application/step', 'step' => 'application/step',
    '3mf' => 'application/vnd.ms-package.3dmanufacturing-3dmodel+xml',
    'zip' => 'application/zip', 'rar' => 'application/x-rar-compressed',
    'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml',
    'json' => 'application/json; charset=utf-8',
    'dcm' => 'application/dicom', 'dicom' => 'application/dicom',
    'pdf' => 'application/pdf',
];
$mime = $types[$ext] ?? ($up['mime'] ?: 'application/octet-stream');
$isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
// PDF، متن، و مدل‌های سه‌بعدی به‌صورت inline باز می‌شوند تا بدون دانلود کل آرشیو
// قابل مشاهده باشند (فایل‌های داخل ZIP استخراج‌شده هم از همین مسیر باز می‌شوند).
$isInline = $isImage || in_array($ext, ['pdf', 'txt', 'xml', 'json', 'stl', 'ply', 'obj', '3mf', 'stp', 'step', 'dcm', 'dicom'], true);

// ⚠️ امنیت: فایل HTML هرگز با Content-Type: text/html سرو نمی‌شود؛
// در غیر این صورت اسکریپت داخل آن در دامنهٔ سایت اجرا می‌شد (XSS).
// به‌صورت متن ساده و به‌شکل attachment نمایش داده می‌شود.
$isHtml = in_array($ext, ['html', 'htm', 'xhtml'], true);
if ($isHtml) {
    $mime     = 'text/plain; charset=utf-8';
    $isInline = false;
}

header('Content-Type: ' . $mime);
$safeName = str_replace(["\r", "\n", '"'], '', $up['original_name']);
if ($isHtml) {
    header('Content-Security-Policy: sandbox; default-src \'none\'');
    header('X-Content-Type-Options: nosniff');
}
header('Content-Disposition: ' . ($isInline ? 'inline' : 'attachment') . '; filename="' . $safeName . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=3600');
header('Pragma: public');
readfile($path);
exit;
