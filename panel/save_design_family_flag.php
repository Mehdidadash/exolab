<?php
// panel/save_design_family_flag.php
// تغییر تیک «طراحی این کیس شامل کیس اصلی/زیرمجموعه‌ها هم هست».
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

$back = 'view_case.php?id=' . $caseId . '#design-timing';
// کد پیام کوتاه در URL؛ متن کامل در view_case نمایش داده می‌شود
$redirect = static function (string $param, string $code, string $extra = '') use ($back): void {
    $base = substr($back, 0, strpos($back, '#'));
    $frag = substr($back, strpos($back, '#'));
    header('Location: ' . $base . '&' . $param . '=' . rawurlencode($code) . $extra . $frag);
    exit;
};

$family = getCaseDesignFamilyIds($caseId);
if (count($family) <= 1) {
    $redirect('error', 'family_no_family');
}

$on = !empty($_POST['cover_family']) && (string) $_POST['cover_family'] !== '0';
$res = setCaseDesignCoversFamily($caseId, $on, (int) ($user['id'] ?? 0));
if (empty($res['ok'])) {
    $redirect('error', 'family_failed');
}

log_case_activity($caseId, 'design_family_flag', json_encode([
    'on' => $on,
    'covered' => (int) ($res['covered'] ?? 0),
    'removed' => (int) ($res['removed'] ?? 0),
], JSON_UNESCAPED_UNICODE));

if ($on) {
    $cov = (int) ($res['covered'] ?? 0);
    $redirect('msg', $cov > 0 ? 'family_on_applied' : 'family_on', $cov > 0 ? ('&c=' . $cov) : '');
}
$redirect('msg', 'family_off');
