<?php
// panel/rename_upload_folder.php
// تغییر نامِ یک «پوشهٔ آپلودشده» در کتابخانهٔ فایل‌ها.
//
// مفهومِ «نام پوشه» در این پروژه: بخشِ اولِ مسیرِ نسبیِ فایل‌ها (rel_path) — مثل
// «پوشهٔ اسکن/فایل.stl» که نامِ پوشه همان «پوشهٔ اسکن» است. پس تغییر نام به‌معنای
// به‌روزرسانی rel_path همهٔ فایل‌های داخل آن پوشه است.
//
// دسترسی: مدیر سیستم، مدیر شعبه، یا صاحبِ همهٔ فایل‌های آن پوشه.
// (مثل delete_upload_folder.php: فایل‌هایی که کاربر مالکشان نیست، دست‌نخورده می‌مانند.)
require_once __DIR__ . '/auth.php';
require_login();
require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: uploads.php');
    exit;
}

$user   = current_user();
$folder = sanitizeRelPath((string) ($_POST['folder'] ?? ''));
$scopeAll = !empty($_POST['all']) && (is_admin() || ($user['role'] ?? '') === 'designer');
$scopeUser = !empty($_POST['user']) ? (int) $_POST['user'] : 0;
$newRaw = trim((string) ($_POST['new_name'] ?? ''));

$redirectBack = 'uploads.php' . ($scopeAll ? '?tab=all' : '');
$backErr = static function (string $back, string $code): void {
    header('Location: ' . $back . (strpos($back, '?') === false ? '?' : '&') . 'error=' . $code);
    exit;
};

if ($folder === null || $folder === '') {
    $backErr($redirectBack, 'invalid_folder');
}

// ─── اعتبارسنجی نامِ جدید ───
// همان قواعدِ sanitizeRelPath: فقط نامِ یک سگمنت، بدون / \ .. و کاراکترهای کنترلی.
$newName = sanitizeRelPath($newRaw);
if ($newName === null || $newName === '' || strpos($newName, '/') !== false) {
    $backErr($redirectBack, 'bad_name');
}

// والدِ پوشه حفظ می‌شود: a/b/c  →  a/b/<new>  (پشتیبانی از زیرپوشه)
$slash      = strrpos($folder, '/');
$parentPath = ($slash === false) ? '' : substr($folder, 0, $slash);
$oldName    = ($slash === false) ? $folder : substr($folder, $slash + 1);
$newFolder  = ($parentPath === '') ? $newName : ($parentPath . '/' . $newName);

if ($newFolder === $folder) {
    header('Location: ' . $redirectBack . (strpos($redirectBack, '?') === false ? '?' : '&') . 'msg=renamed&n=0');
    exit;
}

// ─── فایل‌های این پوشه (و زیرپوشه‌هایش) ───
$sql = 'SELECT id, user_id, rel_path FROM user_uploads WHERE (rel_path = ? OR rel_path LIKE ?)';
$params = [$folder, $folder . '/%'];
if (!$scopeAll) {
    // حالت «فایل‌های من» → فقط آپلودهای خود کاربر تغییر می‌کنند
    $sql .= ' AND user_id = ?';
    $params[] = (int) $user['id'];
} elseif ($scopeUser > 0) {
    // کتابخانهٔ مشترک: فقط پوشهٔ همان آپلودکننده (سگمنت گروه)
    $sql .= ' AND user_id = ?';
    $params[] = $scopeUser;
}
$st = db()->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

if (empty($rows)) {
    $backErr($redirectBack, 'notfound');
}

// ─── بررسی تکراری نبودن نامِ جدید (در همان محدوده، به‌جز خودِ این ردیف‌ها) ───
$idList = implode(',', array_fill(0, count($rows), '?'));
$dupSql = 'SELECT COUNT(*) FROM user_uploads WHERE (rel_path = ? OR rel_path LIKE ?) AND id NOT IN (' . $idList . ')';
$dupParams = [$newFolder, $newFolder . '/%'];
foreach ($rows as $r) { $dupParams[] = (int) $r['id']; }
if (!$scopeAll) {
    $dupSql .= ' AND user_id = ?';
    $dupParams[] = (int) $user['id'];
} elseif ($scopeUser > 0) {
    $dupSql .= ' AND user_id = ?';
    $dupParams[] = $scopeUser;
}
try {
    $dup = db()->prepare($dupSql);
    $dup->execute($dupParams);
    if ((int) $dup->fetchColumn() > 0) {
        $backErr($redirectBack, 'duplicate');
    }
} catch (Throwable $e) {
    // اگر چک تکراری بودن خطا داد، از آن عبور می‌کنیم (بهتر از بلاک کردنِ کاربر)
}

// ─── به‌روزرسانی rel_path همهٔ فایل‌ها ───
// «folder/rest» → «newFolder/rest»  (فایلِ بدون زیرمسیر: «folder» → «newFolder»)
$upd = db()->prepare('UPDATE user_uploads SET rel_path = ? WHERE id = ?');
$renamed = 0;
foreach ($rows as $r) {
    $rel = (string) $r['rel_path'];
    if ($rel === $folder) {
        $rest = '';
    } elseif (strpos($rel, $folder . '/') === 0) {
        $rest = substr($rel, strlen($folder) + 1);
    } else {
        continue;   // نباید پیش بیاید (کوئری بالا فقط همان‌ها را می‌آورد)
    }
    $newRel = $rest === '' ? $newFolder : ($newFolder . '/' . $rest);
    try {
        $upd->execute([$newRel, (int) $r['id']]);
        $renamed++;
    } catch (Throwable $e) {
        // احتمال برخورد با کلید یکتای rel_path — از این فایل عبور کن
    }
}

audit_log_save('user_upload_folder', 0, 'تغییر نام پوشهٔ آپلود: ' . $folder . ' → ' . $newFolder);
header('Location: ' . $redirectBack . (strpos($redirectBack, '?') === false ? '?' : '&') . 'msg=renamed&n=' . $renamed);
exit;
