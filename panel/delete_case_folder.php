<?php
// panel/delete_case_folder.php
// حذف یک «پوشهٔ آپلودشده» از یک کیس — یعنی حذف همهٔ فایل‌های داخل آن پوشه
// (و زیرپوشه‌هایش). خودِ پوشه روی دیسک وجود ندارد (فایل‌ها تخت ذخیره می‌شوند)؛
// پس حذف یعنی پاک‌کردن ردیف‌ها + فایل‌های فیزیکی.
//
// ورودی POST:  case_id  — شناسهٔ کیس
//              folder   — نام پوشهٔ ریشه (بخش اول rel_path)
//              _csrf_token یا هدر X-CSRF-Token
//
// دسترسی: مدیر، یا کسی که مجوز edit_cases/upload_files دارد و کیس را می‌بیند.
require_once __DIR__ . '/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method']);
    exit;
}

// ─── CSRF ───
$token = $_POST['_csrf_token'] ?? '';
if (empty($token)) {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
}
if (empty($_SESSION['_csrf_token']) || !hash_equals((string) $_SESSION['_csrf_token'], (string) $token)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'csrf']);
    exit;
}

$user   = current_user();
$caseId = !empty($_POST['case_id']) ? (int) $_POST['case_id'] : 0;
$folder = sanitizeRelPath((string) ($_POST['folder'] ?? ''));

if ($caseId <= 0) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'invalid_case']);
    exit;
}
if ($folder === null) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'invalid_folder']);
    exit;
}
$root = relPathRoot($folder)['root'] ?? null;
if ($root === null) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'invalid_folder']);
    exit;
}
// برای حذفِ زیرپوشه هم مسیرِ کامل ملاک است (نه فقط ریشه) تا پوشهٔ والد حذف نشود.
$folderFull = (string) $folder;

// ─── دسترسی ───
// مدیر (شامل مدیر شعبه) یا دارندهٔ مجوزهای فایل → هر پوشه.
// در غیر این صورت «خود آپلودکننده» فقط پوشه‌ای که همهٔ فایل‌هایش را خودش آپلود کرده است.
$canManageAll = is_admin()
    || has_permission('edit_cases')
    || has_permission('upload_files')
    || has_permission('upload_design_files');
if (!userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'دسترسی غیرمجاز.']);
    exit;
}

try {
    // فایل‌های همین پوشه (و زیرپوشه‌هایش)
    $st = db()->prepare(
        'SELECT id, filename, uploader_id, rel_path FROM case_files
         WHERE case_id = ? AND (rel_path = ? OR rel_path LIKE ?)'
    );
    $st->execute([$caseId, $folderFull, $folderFull . '/%']);
    $rows = $st->fetchAll();

    if (empty($rows)) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'notfound', 'message' => 'فایلی در این پوشه یافت نشد.']);
        exit;
    }

    if (!$canManageAll) {
        $uid = (int) ($user['id'] ?? 0);
        $allMine = true;
        $realCount = 0;
        $keepMine = false;
        foreach ($rows as $r) {
            $rel = (string) ($r['rel_path'] ?? '');
            $up  = (int) ($r['uploader_id'] ?? 0);
            if (substr($rel, -5) === '.keep') {
                if ($up === $uid) $keepMine = true;
                continue;
            }
            $realCount++;
            if ($up !== $uid) { $allMine = false; break; }
        }
        $canManage = ($realCount > 0 && $allMine) || ($realCount === 0 && $keepMine);
        if (!$canManage) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'فقط مدیر یا آپلودکنندهٔ فایل‌های این پوشه می‌تواند آن را حذف کند.']);
            exit;
        }
    }

    $del = db()->prepare('DELETE FROM case_files WHERE id = ?');
    $deleted = 0;
    $caseDir = uploads_path('cases/' . $caseId);
    foreach ($rows as $r) {
        // فایل فیزیکی (هر دو مکان: ریشهٔ جدید و مکان قدیمی)
        $path = resolve_upload_path('cases/' . $caseId . '/' . $r['filename']);
        if (is_file($path)) {
            @unlink($path);
            if (function_exists('cleanupEmptyUploadDirs')) cleanupEmptyUploadDirs(dirname($path), $caseDir);
        }
        $legacy = legacy_uploads_path('cases/' . $caseId . '/' . $r['filename']);
        if ($legacy !== $path && is_file($legacy)) @unlink($legacy);

        $del->execute([$r['id']]);
        $deleted++;
    }
    if (function_exists('cleanupEmptyUploadDirs') && function_exists('caseUploadPhysicalDirFromPath')) {
        $physFolder = caseUploadPhysicalDirFromPath($folderFull);
        if ($physFolder !== '') {
            $folderAbs = uploads_path('cases/' . $caseId . '/' . $physFolder);
            if (is_dir($folderAbs)) cleanupEmptyUploadDirs($folderAbs, $caseDir);
        }
    }

    log_case_activity($caseId, 'file_delete', 'حذف پوشهٔ «' . $folderFull . '» با ' . $deleted . ' فایل');

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => true,
        'deleted' => $deleted,
        'folder'  => $folderFull,
    ], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    error_log('delete_case_folder: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'server', 'message' => 'خطای سرور.']);
    exit;
}
