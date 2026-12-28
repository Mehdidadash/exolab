<?php
// panel/save_aligner_stage_status.php
// ثبت/تغییر/پاک‌کردن وضعیت مراحل ساخت الاینر شفاف (ارسال به ساخت، ارسال به وکیوم، تحویل شد، تکرار ساخت).
//
// ورودی (POST):
//   case_id, action = 'set' | 'clear'
//   jaw = 'upper' | 'lower' | 'both'
//   from, to = شمارهٔ مرحله (از/تا)
//   status (برای action=set) = sent_production | sent_vacuum | delivered | remake
//   note (اختیاری، برای action=set)
//   _csrf_token (یا هدر X-CSRF-Token)
//
// خروجی: ریدایرکت به view_case.php?id=…#aligner-stage-status (با msg/error در آدرس)
require_once __DIR__ . '/auth.php';
require_login();

$user = current_user();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('روش درخواست مجاز نیست.');
}

$sessionToken = $_SESSION['_csrf_token'] ?? '';
$token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($token === '' || $sessionToken === '' || !hash_equals($sessionToken, $token)) {
    http_response_code(403);
    die('توکن امنیتی نامعتبر است. صفحه را رفرش کنید.');
}

$caseId = !empty($_POST['case_id']) ? (int) $_POST['case_id'] : 0;
if ($caseId <= 0) {
    http_response_code(400);
    die('کیس مشخص نشده است.');
}

$canManage = is_admin() || has_permission('edit_cases') || has_permission('update_case_status')
    || has_permission('upload_files') || is_designer_user($user);
if (!$canManage || !userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    die('دسترسی غیرمجاز.');
}

$back = 'view_case.php?id=' . $caseId . '#aligner-stage-status';
$redirect = function (string $param, string $msg) use ($back) {
    $sep = (strpos($back, '?') !== false) ? '&' : '?';
    // باید قبل از # قرار بگیرد
    $base = substr($back, 0, strpos($back, '#'));
    $frag = substr($back, strpos($back, '#'));
    header('Location: ' . $base . $sep . $param . '=' . rawurlencode($msg) . $frag);
    exit;
};

$st = db()->prepare('SELECT id, service_id, location_type, aligner_upper_stages, aligner_lower_stages FROM cases WHERE id = ? LIMIT 1');
$st->execute([$caseId]);
$case = $st->fetch();
if (!$case) {
    http_response_code(404);
    die('کیس یافت نشد.');
}
if (!serviceIsAligner((int) $case['service_id'])) {
    $redirect('error', 'این کیس از نوع «طرح درمان الاینر» نیست.');
}

$action = (string) ($_POST['action'] ?? 'set');
if (!in_array($action, ['set', 'clear'], true)) {
    $redirect('error', 'درخواست نامعتبر است.');
}

$jaw = strtolower(trim((string) ($_POST['jaw'] ?? '')));
if (!in_array($jaw, ['upper', 'lower', 'both'], true)) {
    $redirect('error', 'فک انتخاب‌شده معتبر نیست.');
}
$loc = (string) ($case['location_type'] ?? 'both');
if ($loc === 'upper' && in_array($jaw, ['lower', 'both'], true)) {
    $redirect('error', 'این کیس فقط فک بالا دارد.');
}
if ($loc === 'lower' && in_array($jaw, ['upper', 'both'], true)) {
    $redirect('error', 'این کیس فقط فک پایین دارد.');
}

$normNum = function ($v): int {
    $v = trim((string) $v);
    if (function_exists('normalizePersianDigits')) $v = normalizePersianDigits($v);
    return (int) $v;
};
$from = $normNum($_POST['from'] ?? 0);
$to = $normNum($_POST['to'] ?? 0);
if ($from < 1 || $to < $from) {
    $redirect('error', 'بازهٔ مراحل معتبر نیست (از مرحله باید کمتر یا مساوی تا مرحله باشد).');
}
if (($to - $from) > 200) {
    $redirect('error', 'بازهٔ مراحل بیش از حد بزرگ است.');
}

$maxUpper = !empty($case['aligner_upper_stages']) ? (int) $case['aligner_upper_stages'] : 0;
$maxLower = !empty($case['aligner_lower_stages']) ? (int) $case['aligner_lower_stages'] : 0;

if ($action === 'clear') {
    $removed = clearCaseAlignerStageStatusRange($caseId, $jaw, $from, $to);
    if ($removed > 0) {
        log_case_activity($caseId, 'aligner_stage_status_clear', json_encode([
            'jaw' => $jaw, 'from' => $from, 'to' => $to, 'removed' => $removed,
        ], JSON_UNESCAPED_UNICODE));
        $redirect('msg', 'وضعیت ' . toPersianDigits((string) $removed) . ' مرحله پاک شد.');
    }
    $redirect('msg', 'برای این بازه وضعیتی ثبت نشده بود.');
}

$status = trim((string) ($_POST['status'] ?? ''));
$note = trim((string) ($_POST['note'] ?? ''));
$options = alignerStageStatusOptions();
if (!isset($options[$status])) {
    $redirect('error', 'وضعیت انتخاب‌شده معتبر نیست.');
}

$res = setCaseAlignerStageStatusRange(
    $caseId,
    $jaw,
    $from,
    $to,
    $status,
    ($note !== '' ? $note : null),
    (int) ($user['id'] ?? 0),
    $maxUpper,
    $maxLower
);
if (empty($res['ok'])) {
    $err = (string) ($res['error'] ?? 'db_error');
    $errMsg = 'ثبت وضعیت مراحل انجام نشد.';
    if ($err === 'range_over_max') {
        $errMsg = 'بازهٔ مراحل از تعداد کل مراحل ثبت‌شده برای این فک بیشتر است.';
    } elseif ($err === 'bad_range') {
        $errMsg = 'بازهٔ مراحل معتبر نیست.';
    } elseif ($err === 'db_error') {
        $errMsg = 'خطای پایگاه داده هنگام ذخیرهٔ وضعیت مراحل.';
    }
    $redirect('error', $errMsg);
}

$jawLabel = ['upper' => 'فک بالا', 'lower' => 'فک پایین', 'both' => 'هر دو فک'][$jaw] ?? $jaw;
$rangeLabel = ($from === $to)
    ? 'مرحله ' . toPersianDigits((string) $from)
    : 'مراحل ' . toPersianDigits((string) $from) . ' تا ' . toPersianDigits((string) $to);
log_case_activity($caseId, 'aligner_stage_status_set', json_encode([
    'jaw' => $jaw,
    'from' => $from,
    'to' => $to,
    'status' => $status,
    'note' => $note,
    'count' => (int) ($res['count'] ?? 0),
], JSON_UNESCAPED_UNICODE));

$redirect('msg', $jawLabel . ' — ' . $rangeLabel . ' به «' . $options[$status]['label'] . '» تغییر کرد.');
