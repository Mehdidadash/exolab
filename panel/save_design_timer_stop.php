<?php
// panel/save_design_timer_stop.php
// توقف/فعال‌سازی دوبارهٔ تایمر طراحی توسط کارمند/لابراتوار (طراحی انجام شده، تحویل شده، لغو شده).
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

$isLabStaff = in_array($user['role'] ?? '', [
    'admin', 'branch_admin', 'staff', 'secretary', 'technician',
    'lab', 'outsource_lab', 'customer_lab', 'partner_lab', 'designer',
], true);
$canStop = $isLabStaff || has_permission('edit_cases') || has_permission('update_case_status') || is_designer_user($user);
if (!$canStop || !userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    die('دسترسی غیرمجاز.');
}

$back = 'view_case.php?id=' . $caseId . '#design-timer-stop';
$redirect = static function (string $param, string $code) use ($back): void {
    $base = substr($back, 0, strpos($back, '#'));
    $frag = substr($back, strpos($back, '#'));
    header('Location: ' . $base . '&' . $param . '=' . rawurlencode($code) . $frag);
    exit;
};

$caseChk = db()->prepare('SELECT id FROM cases WHERE id = ? LIMIT 1');
$caseChk->execute([$caseId]);
if (!$caseChk->fetchColumn()) {
    http_response_code(404);
    die('کیس یافت نشد.');
}

$stopped = !empty($_POST['stopped']) && (string) $_POST['stopped'] !== '0';
$reason = trim((string) ($_POST['reason'] ?? ''));
$note = trim((string) ($_POST['note'] ?? ''));
if (mb_strlen($note) > 250) $note = mb_substr($note, 0, 250);

try {
    if ($stopped) {
        $reasons = designTimerStopReasons();
        if ($reason === '') $reason = 'designed';
        if (!isset($reasons[$reason])) {
            $redirect('error', 'timer_stop_reason');
        }
        db()->prepare(
            'UPDATE cases
                SET design_timer_stopped_at = NOW(),
                    design_timer_stop_reason = ?,
                    design_timer_stop_note = ?,
                    design_timer_stopped_by = ?
              WHERE id = ?'
        )->execute([$reason, ($note !== '' ? $note : null), (int) ($user['id'] ?? 0), $caseId]);
        log_case_activity($caseId, 'design_timer_stop', json_encode([
            'reason' => $reason,
            'note' => $note,
        ], JSON_UNESCAPED_UNICODE));
        $redirect('msg', 'timer_stopped');
    } else {
        db()->prepare(
            'UPDATE cases
                SET design_timer_stopped_at = NULL,
                    design_timer_stop_reason = NULL,
                    design_timer_stop_note = NULL,
                    design_timer_stopped_by = NULL
              WHERE id = ?'
        )->execute([$caseId]);
        log_case_activity($caseId, 'design_timer_resume', null);
        $redirect('msg', 'timer_resumed');
    }
} catch (Throwable $e) {
    $redirect('error', 'timer_stop_failed');
}
