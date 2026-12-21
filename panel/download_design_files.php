<?php
// panel/download_design_files.php
// دانلود تجمیعی فایل‌های آپلودشده توسط «طراح» کیس‌های انتخابی به‌صورت ZIP.
//
// ★ ساختار ZIP:
//   - اگر فایل‌های طراحی داخل یک پوشه باشند، **نامِ همان پوشه** در ریشهٔ ZIP می‌آید
//     (مثلاً `1382_Ali Akabar Hamazah Ai_A3_25_26/...`) و زیرپوشه‌های داخلش حفظ می‌شوند.
//   - اگر فایل در ریشهٔ آپلود باشد (بدون rel_path) → زیر پوشهٔ `case_{id}/` می‌رود.
//   - نام هر فایل همان نامی است که در صفحهٔ مشاهدهٔ کیس دیده می‌شود
//     (پیشوندِ {شماره‌کیس}_{سایه}_{بیمار}_{قبض} + نام اصلی).
require_once __DIR__ . '/auth.php';
require_login();

// دسترسی: مدیر/مدیر شعبه یا کاربر دارای مجوز ویرایش/مشاهده فایل
if (!is_admin() && !has_permission('view_case_files') && !has_permission('edit_cases')) {
    http_response_code(403);
    die('دسترسی غیرمجاز');
}

// قفلِ فایلِ نشست را آزاد کن: ساختِ ZIP طولانی است و در این مدت بقیهٔ درخواست‌های
// همین کاربر (پولینگ اعلان‌ها، جدول‌ها، تب‌های جدید) پشتِ قفل می‌مانند و به تایم‌اوت/503 می‌رسند.
panel_close_session_early();

$raw = $_POST['case_ids'] ?? $_GET['case_ids'] ?? [];
$caseIds = array_values(array_unique(array_filter(array_map('intval', (array) $raw), fn($v) => $v > 0)));

if (empty($caseIds)) {
    http_response_code(400);
    die('کیسی انتخاب نشده است.');
}

$ph = implode(',', array_fill(0, count($caseIds), '?'));
// فایل‌های «طراحی نهایی» کیس‌های انتخابی.
// ⚠️ قبلاً شرطِ `cf.uploader_id = c.designer_id` هم بود؛ ولی در عمل مدیر/کارمند
// (یا هر کاربرِ دیگری) هم فایل طراحی را آپلود می‌کند و آن شرط باعث می‌شد برای
// بسیاری از کیس‌ها هیچ فایلی پیدا نشود (صفحهٔ «فایل طراحی یافت نشد»). نوعِ فایل
// (`final_design`) به‌تنهایی مرجعِ درست است.
// ستون‌های نام‌گذاری کیس هم لازم است تا نام داخل ZIP با صفحهٔ مشاهدهٔ کیس یکسان شود.
$stmt = db()->prepare("
    SELECT cf.case_id, cf.filename, cf.original_name, cf.rel_path, cf.file_type, cf.id, cf.uploader_id,
           c.received_date, c.shade, c.patient_name, c.receipt_number,
           cf.created_at AS file_created
    FROM case_files cf
    JOIN cases c ON c.id = cf.case_id
    WHERE cf.case_id IN ($ph)
      AND (cf.file_type = 'final_design'
           OR (cf.file_type IS NULL AND LOWER(RIGHT(cf.filename, 4)) = '.rar'))
    ORDER BY cf.case_id ASC, cf.id ASC
");
$stmt->execute($caseIds);
$rows = $stmt->fetchAll();
// حریم خصوصیِ طراحان: فقط فایل‌هایی که کاربر مجاز به دیدنشان است داخل ZIP می‌روند.
$designZipUser = current_user();
$rows = array_values(array_filter($rows, static function ($f) use ($designZipUser) {
    return canSeeDesignerFile('case_file', (int) $f['id'], (int) ($f['uploader_id'] ?? 0), $designZipUser);
}));

if (empty($rows)) {
    http_response_code(404);
    echo '<meta charset="utf-8"><body style="font-family:Tahoma;padding:40px;text-align:center;">'
        . '<h3>فایل طراحی برای کیس‌های انتخاب‌شده یافت نشد</h3>'
        . '<p>توجه: فقط فایل‌هایی با نوع «طراحی نهایی» که توسط طراحِ هر کیس آپلود شده‌اند دانلود می‌شوند.</p>'
        . '<a href="cases.php" style="color:#0F172A;">بازگشت به کیس‌ها</a></body>';
    exit;
}

$zipName = 'design_files_' . jalaliDateForFilename(date('Y-m-d'));

// ── حالتِ عیب‌یابی: ?diag=1 ──
// بدونِ ساختِ ZIP، وضعیتِ محیط و حجمِ فایل‌های انتخابی را نشان می‌دهد.
// (برای وقتی که «503» می‌گیریم و باید بدانیم سقفِ زمان/حافظه است یا نبودِ ZipArchive…)
if (!empty($_GET['diag'])) {
    $tmpDirChk = __DIR__ . '/../storage';
    $totalBytes = 0; $fileCount = 0; $missing = 0;
    foreach ($rows as $rr) {
        $p = resolve_upload_path('cases/' . $rr['case_id'] . '/' . $rr['filename']);
        if (!is_file($p)) { $missing++; continue; }
        $fileCount++;
        $totalBytes += (int) filesize($p);
    }
    $rowsOut = [
        'case_ids'            => $caseIds,
        'db_rows'             => count($rows),
        'files_on_disk'       => $fileCount,
        'missing_files'       => $missing,
        'total_size_mb'       => round($totalBytes / 1048576, 1),
        'ziparchive'          => class_exists('ZipArchive') ? 'ok' : 'MISSING',
        'storage_writable'    => (is_dir($tmpDirChk) && is_writable($tmpDirChk)) ? 'ok' : 'NOT WRITABLE',
        'storage_path'        => realpath($tmpDirChk) ?: $tmpDirChk,
        'sys_temp_writable'   => (function_exists('sys_get_temp_dir') && is_writable(sys_get_temp_dir())) ? 'ok' : 'no',
        'memory_limit'        => (string) ini_get('memory_limit'),
        'max_execution_time'  => (string) ini_get('max_execution_time'),
        'set_time_limit_disabled' => (function_exists('set_time_limit') && !in_array('set_time_limit', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) ? 'no' : 'maybe-disabled',
        'php_version'         => PHP_VERSION,
        // وضعیتِ نشست (برای عیب‌یابیِ لاگ‌اوت‌های پراکنده)
        'session_save_path'   => (string) session_save_path(),
        'session_save_writable' => is_writable((string) session_save_path()) ? 'ok' : 'NOT WRITABLE',
        'session_gc_maxlifetime' => (string) ini_get('session.gc_maxlifetime'),
        'session_cookie_lifetime' => (string) ini_get('session.cookie_lifetime'),
        'session_cookie_secure'   => (string) ini_get('session.cookie_secure'),
        'session_cookie_samesite' => (string) ini_get('session.cookie_samesite'),
        'session_strict_mode'     => (string) ini_get('session.use_strict_mode'),
    ];
    header('Content-Type: text/html; charset=utf-8');
    echo '<meta charset="utf-8"><body style="font-family:Tahoma;direction:rtl;padding:24px;max-width:820px;margin:auto;">';
    echo '<h3>عیب‌یابیِ دانلود طراحی‌ها</h3><table style="border-collapse:collapse;width:100%;font-size:.9rem;">';
    foreach ($rowsOut as $k => $v) {
        echo '<tr><td style="border:1px solid #e5e7eb;padding:6px 10px;background:#f8fafc;white-space:nowrap;">'
            . htmlspecialchars((string) $k) . '</td><td style="border:1px solid #e5e7eb;padding:6px 10px;">'
            . htmlspecialchars(is_array($v) ? implode(',', $v) : (string) $v) . '</td></tr>';
    }
    echo '</table><p style="color:#525252;font-size:.85rem;">اگر «total_size_mb» خیلی بزرگ است، تعداد کیس‌ها را کمتر انتخاب کنید.</p>';
    echo '<a href="cases.php" style="color:#0F172A;">بازگشت به کیس‌ها</a></body>';
    exit;
}

// ── منابع ──
// ساختِ ZIP طراحی‌ها می‌تواند بسیار سنگین باشد (۱۰۰ها فایل ۳بعدی). روی هاستِ
// اشتراکی اگر PHP به سقفِ حافظه/زمان بخورد یا پروسه کشته شود، به‌جای فایل یک
// پاسخِ **503** برمی‌گردد (نه پیامِ قابل‌فهم). این‌جا سقف‌ها را بالا می‌بریم و
// فایل‌های از قبل فشرده را بدونِ فشرده‌سازی (CM_STORE) بسته‌بندی می‌کنیم تا
// زمان/CPU چند برابر کاهش پیدا کند.
@ini_set('memory_limit', '512M');
@set_time_limit(0);
@ignore_user_abort(true);

// مسیرِ موقت: ترجیحاً storage/، وگرنه پوشهٔ موقتِ سیستم (اگر storage قابل نوشتن نباشد)
$tmpDir = __DIR__ . '/../storage';
if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
    $sysTmp = function_exists('sys_get_temp_dir') ? sys_get_temp_dir() : '';
    if ($sysTmp !== '' && is_dir($sysTmp) && is_writable($sysTmp)) {
        $tmpDir = $sysTmp;
    }
}
$outPath = rtrim($tmpDir, "/\\") . DIRECTORY_SEPARATOR . 'tmp_' . bin2hex(random_bytes(6)) . '_' . $zipName . '.zip';

// اگر PHP به هر دلیلی (OOM/timeout) وسطِ کار کشته شود، فایلِ نیمه‌کاره بماند و
// خطا در error_log هاست ثبت شود تا علت پیدا شود.
register_shutdown_function(function () use ($outPath) {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        @unlink($outPath);
        if (function_exists('exolab_log_throttled')) {
            exolab_log_throttled('design_zip_fatal', $err['message'] . ' @ ' . ($err['file'] ?? '?') . ':' . ($err['line'] ?? '?'), 60);
        }
    }
});

try {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('zip_extension_missing');
    }
    $zip = new ZipArchive();
    if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('zip_open_failed: ' . $outPath);
    }
} catch (Throwable $e) {
    if (function_exists('exolab_log_throttled')) {
        exolab_log_throttled('design_zip_open', $e->getMessage(), 60);
    }
    http_response_code(500);
    die('<meta charset="utf-8"><body style="font-family:Tahoma;padding:40px;text-align:center;">'
        . '<h3>خطا در ساخت فایل ZIP</h3>'
        . '<p>لطفاً تعداد کیس‌های انتخاب‌شده را کمتر کنید یا چند دقیقهٔ دیگر دوباره امتحان کنید.</p>'
        . '<a href="cases.php" style="color:#0F172A;">بازگشت به کیس‌ها</a></body>');
}

$added = 0;
$used = [];

// ── نامِ پوشهٔ هر کیس داخل ZIP ──
// قاعدهٔ کاربر:
//   • اگر فایل‌های طراحی داخل یک پوشه باشند (rel_path دارای ریشه مثل
//     «1382_Ali Akabar Hamazah Ai_A3_25_26/...») → همان نامِ پوشه به‌جای case_{id}
//     قرار می‌گیرد و محتویاتش مستقیم داخل آن می‌رود.
//   • اگر فایل‌ها در ریشهٔ آپلود باشند (بدون rel_path) → case_{id} ساخته می‌شود.
// نامِ پوشه از اولین فایلِ آن کیس که rel_path دارد گرفته می‌شود. اگر برای چند کیس
// نامِ پوشه یکسان بود، برای جلوگیری از ادغام/تداخل، case_{id} پیشوند می‌شود.
$caseFolder = [];   // case_id => نام پوشه (root)
foreach ($rows as $r) {
    $cid = (int) $r['case_id'];
    if (isset($caseFolder[$cid])) continue;
    $rpFx = relPathRoot($r['rel_path'] ?? null);
    // مثل منطقِ پایین: پوشه است اگر چندبخشی باشد یا تک‌بخشیِ بدون پسوند
    $isFolderFx = $rpFx && ($rpFx['rest'] !== '' || pathinfo($rpFx['root'], PATHINFO_EXTENSION) === '');
    $caseFolder[$cid] = $isFolderFx ? (string) $rpFx['root'] : '';
}
// یکتاسازی: حذفِ تکراری‌ها و خالی‌ها
$seenFolders = [];
foreach ($caseFolder as $cid => $name) {
    if ($name === '') continue;
    $key = mb_strtolower($name);
    if (isset($seenFolders[$key])) {
        // نام تکراری بین دو کیس → برای دومی از case_{id} استفاده کن
        $caseFolder[$cid] = '';
    } else {
        $seenFolders[$key] = $cid;
    }
}

foreach ($rows as $r) {
    $filePath = resolve_upload_path('cases/' . $r['case_id'] . '/' . $r['filename']);
    if (!file_exists($filePath)) continue;

    // ── پیشوندِ نام‌گذاری (نقطهٔ واحد: caseFileNamingPrefix) ──
    // دقیقاً همان منطقی که هنگام آپلود استفاده شده، تا نام نمایش‌داده‌شده در
    // صفحهٔ مشاهدهٔ کیس و نام داخل ZIP یکی باشد.
    $prefix = '';
    if (($r['file_type'] ?? null) === 'final_design') {
        $prefix = caseFileNamingPrefix([
            'id'             => $r['case_id'],
            'shade'          => $r['shade'] ?? '',
            'patient_name'   => $r['patient_name'] ?? '',
            'receipt_number' => $r['receipt_number'] ?? '',
        ]);
    }
    $baseName = basename((string) $r['original_name']);
    if ($prefix !== '') {
        $baseName = addCaseFilePrefix($baseName, $prefix);
    }

    // ── ساختار پوشه: همان قاعدهٔ صفحهٔ مشاهدهٔ کیس ──
    // پوشه است اگر rel_path چندبخشی باشد، یا تک‌بخشی و بدون پسوند فایل.
    $rp = relPathRoot($r['rel_path'] ?? null);
    $isFolder = $rp && (
        $rp['rest'] !== ''
        || pathinfo($rp['root'], PATHINFO_EXTENSION) === ''
    );

    $cid = (int) $r['case_id'];
    $folderName = $caseFolder[$cid] ?? '';

    if ($isFolder && $folderName !== '') {
        // ریشهٔ پوشه = خودِ نامِ پوشهٔ طراحی (جای case_{id})؛ فقط زیرپوشه‌های داخلش حفظ می‌شوند
        $rel = sanitizeRelPath($r['rel_path']);
        $rest = ($rel !== null && str_contains($rel, '/')) ? substr($rel, strpos($rel, '/') + 1) : '';
        $dir = ($rest !== '' && str_contains($rest, '/')) ? dirname($rest) : '';
        $inner = ($dir !== '' && $dir !== '.') ? $dir . '/' . $baseName : $baseName;
        $entryBase = $folderName . '/' . ltrim(str_replace('\\', '/', $inner), '/');
    } else {
        // فایل در ریشهٔ آپلود → داخل پوشهٔ case_{id}
        $entryBase = 'case_' . $cid . '/' . ltrim(str_replace('\\', '/', $baseName), '/');
    }

    // ── یکتا‌سازی نامِ تکراری داخل ZIP ──
    $entry = $entryBase;
    $i = 1;
    while (isset($used[$entry])) {
        $p = pathinfo($entryBase);
        $dirPart = (($p['dirname'] ?? '') !== '.' && ($p['dirname'] ?? '') !== '') ? $p['dirname'] . '/' : '';
        $entry = $dirPart . $p['filename'] . "_($i)" . (($p['extension'] ?? '') !== '' ? '.' . $p['extension'] : '');
        $i++;
    }
    $used[$entry] = true;
    $idx = $zip->addFile($filePath, $entry);
    if ($idx !== false && $zip->numFiles > 0) {
        // فایل‌های از قبل فشرده (zip/rar/عکس/۳بعدی) را "ذخیره" کن، نه فشرده‌سازی —
        // وگرنه CPU/زمان زیاد می‌شود و روی هاستِ اشتراکی به 503 می‌رسد.
        $ext = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        if (in_array($ext, ['zip', 'rar', '7z', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'stl', 'ply', '3mf', 'dcm', 'dicom', 'pdf'], true)) {
            @$zip->setCompressionIndex($zip->numFiles - 1, ZipArchive::CM_STORE);
        }
    }
    $added++;
}
$zipClosed = $zip->close();

if ($added === 0) {
    @unlink($outPath);
    http_response_code(404);
    die('فایلی در سرور یافت نشد.');
}

// ثبت لاگ دانلود طراحی برای هر کیس (چه کسی / چه زمانی)
// اگر جدولِ لاگ مشکل داشت، دانلود نباید شکست بخورد (قبلاً استثنا → صفحهٔ خطا/503).
$loggedCases = [];
foreach ($rows as $r) {
    $cid = (int) $r['case_id'];
    if (isset($loggedCases[$cid])) continue;
    $loggedCases[$cid] = 1;
    try {
        log_case_activity($cid, 'file_download', json_encode(['type' => 'design', 'files' => $added], JSON_UNESCAPED_UNICODE));
    } catch (\Throwable $e) {
        // لاگ مهم نیست — دانلود ادامه پیدا می‌کند
    }
}

header('Content-Type: application/zip');
// ⚠️ نام فایل در هر دانلود یکتاست تا دانلود‌منیجر (IDM) فایل را «قبلاً دانلودشده»
// نبیند و هرگز از کش/نسخهٔ قبلی استفاده نکند. (فایل روی سرور موقتی است و بعد پاک می‌شود.)
$dlName = 'design_files_' . jalaliDateForFilename(date('Y-m-d')) . '_' . date('His') . '.zip';
header('Content-Disposition: attachment; filename="' . $dlName . '"; filename*=UTF-8\'\'' . rawurlencode($dlName));
header('Content-Length: ' . filesize($outPath));
// جلوگیری از استفادهٔ کش/نسخهٔ قبلی توسط مرورگر یا دانلود‌منیجر
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('X-Accel-Buffering: no');

// ارسالِ تکه‌تکه (۸ مگابایتی) تا حافظهٔ PHP پر نشود
$fp = @fopen($outPath, 'rb');
if ($fp) {
    while (!feof($fp)) {
        echo fread($fp, 8 * 1024 * 1024);
        @flush();
    }
    fclose($fp);
} else {
    readfile($outPath);
}
@unlink($outPath);
exit;
