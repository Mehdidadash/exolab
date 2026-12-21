<?php
// panel/download_upload_folder.php
// دانلود «گروه پوشه» به‌صورت یک فایل ZIP — چون مرورگر/سیستم نمی‌تواند پوشه را دانلود کند.
//
// پارامترها (GET):
//   folder = نام پوشهٔ ریشه (همان بخش اولِ rel_path)
//   case   = (اختیاری) شناسهٔ کیس — فایل‌های آن کیس را محدود می‌کند
//   all    = (اختیاری) 1 → فایل‌های همهٔ کاربران (فقط برای کتابخانهٔ مشترک)
//
// دسترسی: هر فایلی که کاربر اجازهٔ دیدنش را ندارد، از ZIP حذف می‌شود
// (userCanViewUserUpload) — پس هیچ نشتی رخ نمی‌دهد.
require_once __DIR__ . '/auth.php';
require_login();

$user     = current_user();
$folder   = sanitizeRelPath((string) ($_GET['folder'] ?? ''));

// قفلِ نشست را آزاد کن (ساختِ ZIP ممکن است طولانی باشد)
panel_close_session_early();
$caseId   = !empty($_GET['case']) ? (int) $_GET['case'] : 0;
$scopeAll = !empty($_GET['all']) && (is_admin() || $user['role'] === 'designer');

if ($folder === null) {
    http_response_code(400);
    die('پوشه مشخص نشده است.');
}
$root = relPathRoot($folder)['root'] ?? null;
if ($root === null) {
    http_response_code(400);
    die('نام پوشه نامعتبر است.');
}

// ─── فایل‌های این پوشه (و زیرپوشه‌هایش) ───
$sql = 'SELECT u.*
        FROM user_uploads u
        WHERE (u.rel_path = ? OR u.rel_path LIKE ?)';
$params = [$root, $root . '/%'];

if ($caseId > 0) {
    // فقط فایل‌هایی که به این کیس وصل‌اند (پیوند چندبه‌چند + case_id قدیمی)
    $sql .= ' AND (u.case_id = ? OR u.id IN (SELECT upload_id FROM user_upload_case_links WHERE case_id = ?))';
    $params[] = $caseId;
    $params[] = $caseId;
} elseif (!$scopeAll) {
    // «فایل‌های من» → فقط آپلودهای خود کاربر
    $sql .= ' AND u.user_id = ?';
    $params[] = (int) $user['id'];
}

$sql .= ' ORDER BY u.rel_path ASC, u.id ASC';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

if (empty($rows)) {
    http_response_code(404);
    die('فایلی در این پوشه یافت نشد.');
}

// ─── اگر کیس مشخص نشده باشد ولی همهٔ فایل‌های این پوشه به «یک» کیس الصاق شده‌اند،
//     همان کیس را برای نام‌گذاریِ ZIP/پوشه در نظر می‌گیریم (خواستهٔ کاربر ۲۰۲۶-۱۱-۲۹).
if ($caseId <= 0) {
    $linked = [];
    foreach ($rows as $up) {
        if (!empty($up['case_id'])) {
            $linked[(int) $up['case_id']] = true;
        }
    }
    $uids = array_map(fn($u) => (int) $u['id'], $rows);
    if (!empty($uids)) {
        try {
            $ph  = implode(',', array_fill(0, count($uids), '?'));
            $lst = db()->prepare("SELECT DISTINCT case_id FROM user_upload_case_links WHERE upload_id IN ($ph) AND case_id IS NOT NULL");
            $lst->execute($uids);
            foreach ($lst->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                if ((int) $cid > 0) $linked[(int) $cid] = true;
            }
        } catch (\Throwable $e) {
            // جدول پیوند در دسترس نیست — همان case_id قدیمی کافی است
        }
    }
    if (count($linked) === 1) {
        $caseId = (int) array_key_first($linked);   // فقط برای نام‌گذاری
    }
}

// ─── فیلتر دسترسی + ساخت لیست فایل‌های ZIP ───
// نامِ پوشهٔ ریشه داخلِ ZIP: اگر به کیس الصاق شده باشد طبق قاعدهٔ نام‌گذاری
// ({شماره کیس}_{بیمار}_{سایه}_{دندان}_{پوشه}) تغییر می‌کند؛ وگرنه همان نامِ پوشه.
// ⚠️ نامِ فایل‌های داخلِ پوشه دست‌نخورده می‌ماند (بافت/رنگِ مدل‌ها به نامِ نسبی وابسته است).
$zipBaseName = ($caseId > 0) ? caseDownloadBaseName($caseId, $root) : '';
if ($zipBaseName === '') {
    $zipBaseName = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '-', $root);
    $zipBaseName = trim((string) $zipBaseName, " _-.") ?: 'folder';
}

$zipFiles = [];
foreach ($rows as $up) {
    if (!userCanViewUserUpload($up, $user)) {
        continue;
    }
    // حریم خصوصیِ طراحان: فایلِ کتابخانه‌ای که «طراحِ دیگر» آپلود کرده داخلِ ZIP نمی‌آید
    if (!canSeeDesignerFile('user_upload', (int) $up['id'], (int) ($up['user_id'] ?? 0), $user)) {
        continue;
    }
    $path = resolve_upload_path('user/' . $up['filename']);
    if (!is_file($path)) {
        continue;
    }
    // ساختار پوشه حفظ می‌شود: <ریشه>/<زیرپوشه‌ها>/<نام اصلی فایل>
    // ⚠️ rel_path نامِ خودِ فایل را هم دارد → dirname آن همان زیرپوشه‌ها است
    $rel  = sanitizeRelPath($up['rel_path'] ?? null) ?? $root;
    $inner = ($rel !== $root && str_starts_with($rel, $root . '/')) ? substr($rel, strlen($root) + 1) : '';
    $inner = trim(str_replace('\\', '/', (string) $inner), '/');
    $sub   = ($inner !== '') ? trim((string) dirname($inner), '/') : '';
    if ($sub === '.' || $sub === '') {
        $sub = '';
    }
    $orig = caseFileDownloadName(
        $up['original_name'] ?? null,
        $caseId > 0 ? $caseId : null,
        $rel,
        caseFileIsDesign($up['file_type'] ?? null, $up['original_name'] ?? null)
    );
    if ($orig === '') {
        $orig = basename((string) $up['filename']);
    }
    $zipFiles[] = ['path' => $path, 'name' => $zipBaseName . '/' . ($sub !== '' ? $sub . '/' : '') . $orig];
}

if (empty($zipFiles)) {
    http_response_code(404);
    die('فایل قابل‌دانلودی در این پوشه نیست.');
}

// ─── ساخت ZIP در storage (بیرون از وب) ───
$storageDir = __DIR__ . '/../storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0775, true);
}
$safeRoot = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '-', $root);
$safeRoot = trim((string) $safeRoot, " _-.") ?: 'folder';
$zipFsName = 'upfolder_' . $safeRoot . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.zip';
$zipPath   = $storageDir . '/' . $zipFsName;

$zipErrors = [];
if (!buildZipFromFiles($zipFiles, $zipPath, $zipErrors)) {
    http_response_code(500);
    die('خطا در ساخت فایل ZIP (' . htmlspecialchars(implode(', ', $zipErrors)) . ')');
}

// ─── ارسال به کاربر ───
// نامِ فایل ZIP: اگر متصل به کیس است → طبق قاعدهٔ نام‌گذاری؛ وگرنه نامِ پوشه.
$downloadName = ($caseId > 0 ? caseDownloadBaseName($caseId, $root) : '');
if ($downloadName === '') {
    $downloadName = $safeRoot;
}
$downloadName = str_replace(["\r", "\n", '"'], '', $downloadName) . '.zip';
while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Length: ' . filesize($zipPath));
header('Cache-Control: private, max-age=0');
header('Pragma: public');
readfile($zipPath);
@unlink($zipPath);   // پاک‌سازی فایل موقت
exit;
