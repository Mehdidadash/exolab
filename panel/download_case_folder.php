<?php
// panel/download_case_folder.php
// دانلود «پوشهٔ آپلودشدهٔ» یک کیس به‌صورت ZIP — چون پوشه را نمی‌توان مستقیم دانلود کرد.
//
// پارامترها (GET):
//   case   = شناسهٔ کیس (اجباری)
//   folder = نام پوشهٔ ریشه (همان بخش اولِ rel_path) — بدون آن، همهٔ پوشه‌های کیس
//
// دسترسی: کاربر باید کیس را ببیند (userCanViewCaseId). علاوه بر آن، هر فایلی که
// از راه «اتصال به کیس‌های دیگر» قابل دسترسی باشد هم فیلتر می‌شود.
require_once __DIR__ . '/auth.php';
require_login();

$user   = current_user();
$caseId = !empty($_GET['case']) ? (int) $_GET['case'] : 0;
$folder = sanitizeRelPath((string) ($_GET['folder'] ?? ''));

// قفلِ نشست را آزاد کن (ساختِ ZIP ممکن است طولانی باشد)
panel_close_session_early();

if ($caseId <= 0) {
    http_response_code(400);
    die('کیس مشخص نشده است.');
}
if ($folder === null) {
    http_response_code(400);
    die('پوشه مشخص نشده است.');
}
$root = relPathRoot($folder)['root'] ?? null;
if ($root === null) {
    http_response_code(400);
    die('نام پوشه نامعتبر است.');
}

// ─── کنترل دسترسی به کیس ───
if (!userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    die('دسترسی غیرمجاز');
}

// ─── فایل‌های همین پوشه (و زیرپوشه‌هایش) از همین کیس ───
$st = db()->prepare(
    'SELECT cf.* FROM case_files cf
     WHERE cf.case_id = ? AND (cf.rel_path = ? OR cf.rel_path LIKE ?)
     ORDER BY cf.rel_path ASC, cf.id ASC'
);
$st->execute([$caseId, $root, $root . '/%']);
$rows = $st->fetchAll();

if (empty($rows)) {
    http_response_code(404);
    die('فایلی در این پوشه یافت نشد.');
}

// ─── نامِ پوشهٔ ریشه داخلِ ZIP (طبق قاعدهٔ نام‌گذاری) ───
// فقط **نامِ پوشه** تغییر می‌کند؛ نامِ فایل‌های داخلِ پوشه دست‌نخورده می‌ماند چون
// نرم‌افزارهایی مثل exocad رنگ/بافت را با نامِ نسبیِ فایل‌های همراه (jpg/bmt) پیدا می‌کنند.
$zipBaseName = caseDownloadBaseName($caseId, $root);
try {
    $siblings = [];
    $sst = db()->prepare('SELECT DISTINCT rel_path FROM case_files WHERE case_id = ? AND rel_path IS NOT NULL AND rel_path <> ""');
    $sst->execute([$caseId]);
    foreach ($sst->fetchAll(PDO::FETCH_COLUMN) as $rp) {
        $r = relPathRoot($rp)['root'] ?? null;
        if ($r !== null && $r !== '') $siblings[$r] = true;
    }
    $siblings = array_keys($siblings);
    sort($siblings, SORT_STRING);
    if (count($siblings) > 1) {
        $sameBase = [];
        foreach ($siblings as $r) {
            if (caseDownloadBaseName($caseId, $r) === $zipBaseName) $sameBase[] = $r;
        }
        if (count($sameBase) > 1) {
            $idx = array_search($root, $sameBase, true);
            $zipBaseName .= '_' . (($idx === false ? 0 : $idx) + 1);
        }
    }
} catch (\Throwable $e) {
    // اگر این بررسی ممکن نبود، همان نامِ ساده کافی است
}
if ($zipBaseName === '') {
    $zipBaseName = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '-', $root);
    $zipBaseName = trim((string) $zipBaseName, " _-.") ?: 'case';
}

// ─── ساخت لیست فایل‌های ZIP و ثبت لاگ دانلود ───
$zipFiles = [];
$toLog    = [];
foreach ($rows as $f) {
    // همان منطق دسترسیِ serve/download_case_file (شامل «فایل مرتبط»)
    $canOwn = userCanViewCaseId((int) $f['case_id'], $user);
    if (!$canOwn && !caseFileAccessibleViaLinks((int) $f['id'], $user)) {
        continue;
    }
    // حریم خصوصیِ طراحان: فایلِ آپلودشده توسط «طراحِ دیگر» داخلِ ZIP نمی‌آید
    if (!canSeeDesignerFile('case_file', (int) $f['id'], (int) ($f['uploader_id'] ?? 0), $user)) {
        continue;
    }
    $path = resolve_upload_path('cases/' . $caseId . '/' . $f['filename']);
    if (!is_file($path)) {
        continue;
    }
    $rel  = sanitizeRelPath($f['rel_path'] ?? null) ?? $root;
    // ⚠️ rel_path نامِ خودِ فایل را هم دارد → فقط پوشه‌های زیرین را برای ساختار ZIP نگه می‌داریم
    $inner = ($rel !== $root && str_starts_with($rel, $root . '/')) ? substr($rel, strlen($root) + 1) : '';
    $inner = trim(str_replace('\\', '/', (string) $inner), '/');
    $sub   = ($inner !== '') ? trim((string) dirname($inner), '/') : '';
    if ($sub === '.' || $sub === '') {
        $sub = '';
    }
    // ⚠️ نام فایل: خام → دست‌نخورده (فقط پیشوندِ قدیمیِ خودکار حذف می‌شود)
    //    طراحی نهایی → با پیشوندِ نام‌گذاری (خواستهٔ کاربر)
    $isDesignFile = caseFileIsDesign($f['file_type'] ?? null, $f['original_name'] ?? null);
    $orig = caseFileDownloadName($f['original_name'] ?? null, $caseId, $rel, $isDesignFile);
    if ($orig === '') {
        $orig = basename((string) $f['filename']);
    }
    $name = $zipBaseName . '/' . ($sub !== '' ? $sub . '/' : '') . $orig;
    $zipFiles[] = ['path' => $path, 'name' => $name];
    $toLog[] = $f;
}

if (empty($zipFiles)) {
    http_response_code(404);
    die('فایل قابل‌دانلودی در این پوشه نیست.');
}
// ─── فایل متنی «اطلاعات کیس» همراه فایل‌ها ───
// توضیحات کیس (و برای کاستوم اباتمنت: نوع اسکن‌بادی / فیکسچر / نحوهٔ اتصال) تا وقتی
// فایل‌ها از سامانه خارج می‌شوند، این اطلاعات هم دستِ کاربر باشد.
$caseInfoText = caseInfoTextForDownload($caseId);
if ($caseInfoText !== '') {
    $zipFiles[] = ['content' => $caseInfoText, 'name' => $zipBaseName . '/case_info.txt'];
}
// ─── ساخت ZIP در storage (بیرون از وب) ───
$storageDir = __DIR__ . '/../storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0775, true);
}
$safeRoot  = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '-', $root);
$safeRoot  = trim((string) $safeRoot, " _-.") ?: 'folder';
$zipFsName = 'casefolder_' . $caseId . '_' . $safeRoot . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.zip';
$zipPath   = $storageDir . '/' . $zipFsName;

$zipErrors = [];
if (!buildZipFromFiles($zipFiles, $zipPath, $zipErrors)) {
    http_response_code(500);
    die('خطا در ساخت فایل ZIP (' . htmlspecialchars(implode(', ', $zipErrors)) . ')');
}

// ─── ثبت لاگ دانلود (چه کسی / کدام فایل‌ها / نوع) ───
foreach ($toLog as $f) {
    log_case_activity($caseId, 'file_download', json_encode([
        'file_id' => (int) $f['id'],
        'file'    => $f['original_name'] ?? '',
        'type'    => ($f['file_type'] ?? '') === 'final_design' ? 'design' : 'raw',
        'via'     => 'folder_zip',
        'folder'  => $root,
    ], JSON_UNESCAPED_UNICODE));
}

// ─── ارسال به کاربر ───
// نامِ فایل ZIP: {شماره کیس}_{نام بیمار}_{سایه}_{دندان}_{نام پوشه}
// مثال: 1481_KarimPoor_BL1_44_اسکن-فک-بالا.zip
// ⚠️ ۲۰۲۶-۱۱-۲۹: فقط نامِ پوشه (ریشهٔ ZIP) و نامِ ZIP طبق قاعده تغییر می‌کند؛
//    نامِ فایل‌های داخلِ پوشه دست‌نخورده می‌ماند تا رنگِ مدل‌ها (PLY/OBJ) لود شود.
$downloadName = str_replace(["\r", "\n", '"'], '', $zipBaseName . '.zip');
while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/zip');
// filename* برای نام‌های فارسی (نامِ پوشه) تا در مرورگر/دانلودمنیجر به‌هم نریزد
header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Length: ' . filesize($zipPath));
header('Cache-Control: private, max-age=0');
header('Pragma: public');
readfile($zipPath);
@unlink($zipPath);   // پاک‌سازی فایل موقت
exit;
