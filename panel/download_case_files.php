<?php
// panel/download_case_files.php
// دانلود هم‌زمان «فایل‌های خام» کیس‌های انتخاب‌شده (ZIP).
// فقط فایل‌های خام (اسکن) دانلود می‌شوند — نه فایل‌های طراحی و نه عکس‌های بیمار:
//   - file_type = 'raw_scan' → خام
//   - file_type IS NULL و پسوند rar نباشد → خام (فایل‌های قدیمی)
// فایل‌های طراحی (final_design یا rar) توسط «دانلود طراحی‌ها» دانلود می‌شوند.
require_once __DIR__ . '/auth.php';
require_login();

$caseIds = array_values(array_filter(array_map('intval', $_POST['case_ids'] ?? [])));
$caseIds = array_unique($caseIds);
if (empty($caseIds)) {
    http_response_code(400);
    echo '<meta charset="utf-8"><body style="font-family:Tahoma;padding:40px;text-align:center;">'
        . '<h3>کیسی انتخاب نشده است.</h3><a href="cases.php">بازگشت به کیس‌ها</a></body>';
    exit;
}

$user = current_user();

// قفلِ نشست را آزاد کن (ساختِ ZIP ممکن است طولانی باشد)
panel_close_session_early();
// ─── محدوده دسترسی: هر طرف فقط کیس‌های خودش را می‌تواند دانلود کند ───
$scopeSql = '';
$scopeParams = [];
if ($user['role'] === 'designer') {
    // طراح فقط کیس‌های خودش؛ «مدیر طراح» کیس‌های طراحانِ زیرمجموعه‌اش را هم دارد.
    $designerIds = designerScopeIds($user);
    if (empty($designerIds)) $designerIds = [(int) $user['id']];
    $scopeSql = ' AND c.designer_id IN (' . implode(',', array_fill(0, count($designerIds), '?')) . ')';
    foreach ($designerIds as $dId) $scopeParams[] = (int) $dId;
} elseif (in_array($user['role'] ?? '', ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true)) {
    $scopeSql = ' AND (c.lab_id = ? OR c.outsourced_lab_id = ?)';
    $scopeParams[] = (int) $user['id'];
    $scopeParams[] = (int) $user['id'];
} elseif (!is_admin() && !has_permission('view_all_cases') && !has_permission('view_case_files') && !has_permission('edit_cases')) {
    http_response_code(403);
    die('دسترسی غیرمجاز');
}

$ph = implode(',', array_fill(0, count($caseIds), '?'));
$stmt = db()->prepare("
    SELECT cf.id, cf.case_id, cf.filename, cf.original_name, cf.rel_path, cf.uploader_id, c.received_date, cf.created_at AS file_created
    FROM case_files cf
    JOIN cases c ON c.id = cf.case_id
    WHERE cf.case_id IN ($ph) $scopeSql
      AND (cf.file_type = 'raw_scan'
           OR (cf.file_type IS NULL AND LOWER(RIGHT(cf.filename, 4)) <> '.rar'))
    ORDER BY cf.case_id ASC, cf.id ASC
");
$stmt->execute(array_merge($caseIds, $scopeParams));
$rows = $stmt->fetchAll();
// حریم خصوصیِ طراحان: فایلِ آپلودشده توسط «طراحِ دیگر» داخلِ ZIP نمی‌آید
$rows = array_values(array_filter($rows, static function ($f) use ($user) {
    return canSeeDesignerFile('case_file', (int) $f['id'], (int) ($f['uploader_id'] ?? 0), $user);
}));

if (empty($rows)) {
    http_response_code(404);
    echo '<meta charset="utf-8"><body style="font-family:Tahoma;padding:40px;text-align:center;">'
        . '<h3>فایل خامی برای کیس‌های انتخاب‌شده یافت نشد</h3>'
        . '<p>توجه: فقط فایل‌های خام (اسکن) دانلود می‌شوند؛ فایل‌های طراحی را از «دانلود طراحی‌ها» بگیرید.</p>'
        . '<a href="cases.php" style="color:#0F172A;">بازگشت به کیس‌ها</a></body>';
    exit;
}

$zipName = 'scan_' . jalaliDateForFilename(date('Y-m-d')) . '.zip';

// ── منابع و پاکسازیِ فایل‌های موقتِ قدیمی ──
// اگر یک دانلودِ قبلی وسطِ کار قطع شده باشد، ZIPهای نیمه‌کاره در storage می‌مانند و
// دیسک را پر می‌کنند (که روی هاستِ اشتراکی خودش باعثِ 503 می‌شود).
@ini_set('memory_limit', '512M');
@set_time_limit(0);
$tmpDir = __DIR__ . '/../storage';
if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
    $sysTmp = function_exists('sys_get_temp_dir') ? sys_get_temp_dir() : '';
    if ($sysTmp !== '' && is_dir($sysTmp) && is_writable($sysTmp)) {
        $tmpDir = $sysTmp;
    }
}
foreach ((array) glob(rtrim($tmpDir, "/\\") . DIRECTORY_SEPARATOR . '*.zip') as $stale) {
    if (is_file($stale) && filemtime($stale) < time() - 3600) {
        @unlink($stale);
    }
}
$outPath = rtrim($tmpDir, "/\\") . DIRECTORY_SEPARATOR . $zipName;
$zip = new ZipArchive();
if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    die('خطا در ایجاد فایل ZIP');
}

$added = 0;
$used = [];
$baseNames = [];   // کشِ نام پایهٔ هر کیس (یک کوئری به‌ازای هر کیس، نه هر فایل)
foreach ($rows as $r) {
    $filePath = resolve_upload_path('cases/' . $r['case_id'] . '/' . $r['filename']);
    if (!file_exists($filePath)) continue;
    // پوشهٔ داخل زیپ: «{شماره کیس}_{نام بیمار}_{سایه}_{دندان}» — تا وقتی کاربر فایل را
    // از ZIP خارج می‌کند، نامِ پوشه هم نشانی از کیس/بیمار داشته باشد.
    $cid = (int) $r['case_id'];
    if (!isset($baseNames[$cid])) {
        $baseNames[$cid] = caseDownloadBaseName($cid);
    }
    $caseBase = $baseNames[$cid];
    // نام داخل زیپ: **نام اصلیِ فایل** (دست‌نخورده) — فقط پیشوندِ خودکارِ قدیمی حذف میشود.
    // دلیل: نرم‌افزار طراحی (exocad و…) بافت/رنگ را با نامِ نسبیِ فایل‌های همراه پیدا میکند؛
    // اگر نام عوض شود رنگ مدل‌های PLY/OBJ لود نمیشود. (در صورت تکرار: نام_(1).ext)
    $origName = caseFileDownloadName($r['original_name'] ?? null, $cid, $r['rel_path'] ?? null);
    if ($origName === '') {
        $origName = basename((string) $r['filename']);
    }
    $entryBase = $caseBase . '/' . $origName;
    $entry = $entryBase;
    $i = 1;
    while (isset($used[$entry])) {
        $p = pathinfo($entryBase);
        $entry = $p['dirname'] . '/' . $p['filename'] . "_($i)." . ($p['extension'] ?? '');
        $i++;
    }
    $used[$entry] = true;
    $zip->addFile($filePath, $entry);
    $added++;
}

// ─── فایل متنی «اطلاعات کیس» داخل پوشهٔ هر کیس ───
// توضیحات کیس (و برای کاستوم اباتمنت: نوع اسکن‌بادی / فیکسچر / نحوهٔ اتصال) همراه
// فایل‌های خام می‌آید تا وقتی اسکن‌ها از سامانه خارج می‌شوند این اطلاعات گم نشود.
$infoAdded = 0;
foreach (array_keys($baseNames) as $cid) {
    $infoText = caseInfoTextForDownload((int) $cid);
    if ($infoText === '') {
        continue;
    }
    $entry = $baseNames[$cid] . '/case_info.txt';
    $i = 1;
    while (isset($used[$entry])) {
        $i++;
        $entry = $baseNames[$cid] . '/case_info (' . $i . ').txt';
    }
    $used[$entry] = true;
    $zip->addFromString($entry, $infoText);
    $infoAdded++;
}
$zip->close();

if ($added === 0) {
    @unlink($outPath);
    http_response_code(404);
    die('فایلی در سرور یافت نشد.');
}

// ─── ثبت لاگ دانلود برای هر کیس ───
$loggedCases = [];
foreach ($rows as $r) {
    $cid = (int) $r['case_id'];
    if (isset($loggedCases[$cid])) continue;
    $loggedCases[$cid] = 1;
    log_case_activity($cid, 'file_download', json_encode(['type' => 'raw', 'files' => $added], JSON_UNESCAPED_UNICODE));
}

header('Content-Type: application/zip');
// نامِ یکتا در هر دانلود تا دانلود‌منیجر (IDM) فایل را «قبلاً دانلودشده» نبیند.
// برای یک کیس، نامِ خوانا مثل «1481_KarimPoor_BL1_44.zip» و برای چند کیس، نامِ تاریخ‌دار.
$dlBase = (count($caseIds) === 1)
    ? caseDownloadBaseName((int) reset($caseIds))
    : 'scan_' . jalaliDateForFilename(date('Y-m-d')) . '_' . date('His');
$dlName = $dlBase . '.zip';
header('Content-Disposition: attachment; filename="' . $dlName . '"; filename*=UTF-8\'\'' . rawurlencode($dlName));
header('Content-Length: ' . filesize($outPath));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
readfile($outPath);
@unlink($outPath);
exit;
