<?php
// panel/reset_design_timer.php
// شروع تایمر جدید / ریست تایمر طراحی برای مراحل و اصلاحات مجدد یک کیس.
//
// ورودی POST:
//   case_id
//   start_value = 'now' یا 'file:<file_id>' (شروع از زمان آپلود یک فایل خام)
//   note (اختیاری)
//   _csrf_token
//
// خروجی: ریدایرکت به view_case.php?id=...#design-timing
require_once __DIR__ . '/auth.php';
require_login();
require_csrf();

$user = current_user();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('روش درخواست مجاز نیست.');
}

$caseId = !empty($_POST['case_id']) ? (int) $_POST['case_id'] : 0;
if ($caseId <= 0) {
    http_response_code(400);
    die('کیس مشخص نشده است.');
}

$canManage = is_admin() || has_permission('edit_cases') || has_permission('update_case_status')
    || has_permission('upload_design_files') || is_designer_user($user);
if (!$canManage || !userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    die('دسترسی غیرمجاز.');
}

$backBase = 'view_case.php?id=' . $caseId . '#design-timing';
// کد پیام کوتاه در URL (پیام کامل در view_case نمایش داده می‌شود)
$redirect = static function (string $param, string $code) use ($backBase): void {
    $base = substr($backBase, 0, strpos($backBase, '#'));
    $frag = substr($backBase, strpos($backBase, '#'));
    header('Location: ' . $base . '&' . $param . '=' . rawurlencode($code) . $frag);
    exit;
};

$caseChk = db()->prepare('SELECT id FROM cases WHERE id = ? LIMIT 1');
$caseChk->execute([$caseId]);
if (!$caseChk->fetchColumn()) {
    http_response_code(404);
    die('کیس یافت نشد.');
}

$startValue = trim((string) ($_POST['start_value'] ?? 'now'));
$startedAt = ''; // حالت now → در resetCaseDesignTimer از ساعت دیتابیس استفاده می‌شود

if (str_starts_with($startValue, 'file:')) {
    $fileId = (int) substr($startValue, 5);
    if ($fileId <= 0) {
        $redirect('error', 'timer_start_missing');
    }
    $st = db()->prepare(
        "SELECT created_at, file_type
           FROM case_files
          WHERE id = ? AND case_id = ?
          LIMIT 1"
    );
    $st->execute([$fileId, $caseId]);
    $f = $st->fetch();
    if (!$f || empty($f['created_at'])) {
        $redirect('error', 'timer_start_missing');
    }
    if (in_array(strtolower(trim((string) ($f['file_type'] ?? ''))), ['final_design', 'design_html'], true)) {
        $redirect('error', 'timer_start_design');
    }
    $startedAt = (string) $f['created_at'];
}

// ساختار تایمر جدید: تعداد ساعت مهلت قابل ویرایش است
$hoursRaw = trim((string) ($_POST['hours'] ?? ''));
if (function_exists('normalizePersianDigits')) $hoursRaw = normalizePersianDigits($hoursRaw);
$hours = $hoursRaw !== '' ? (int) $hoursRaw : 0;
if ($hours < 1 || $hours > 1000) {
    $redirect('error', 'timer_hours');
}

$note = trim((string) ($_POST['note'] ?? ''));
$res = resetCaseDesignTimer($caseId, $startedAt, $note, (int) ($user['id'] ?? 0), $hours);
if (empty($res['ok'])) {
    $redirect('error', 'timer_reset_failed');
}

log_case_activity($caseId, 'design_timer_reset', json_encode([
    'started_at' => $res['started_at'] ?? $startedAt,
    'hours' => $hours,
    'note' => $note,
], JSON_UNESCAPED_UNICODE));

$redirect('msg', 'timer_reset');
