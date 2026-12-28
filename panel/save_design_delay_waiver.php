<?php
// panel/save_design_delay_waiver.php
// صفر کردن / بازگرداندن تأخیر طراحی یک کیس — فقط مدیر کل یا مدیر شعبه.
require_once __DIR__ . '/auth.php';
require_login();
require_csrf();

$user = current_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('روش درخواست مجاز نیست.');
}

if (!is_admin()) {
    http_response_code(403);
    die('فقط مدیر کل یا مدیر شعبه می‌تواند تأخیر طراحی را صفر کند.');
}

$caseId = !empty($_POST['case_id']) ? (int) $_POST['case_id'] : 0;
if ($caseId <= 0) {
    http_response_code(400);
    die('کیس مشخص نشده است.');
}
if (!userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    die('این کیس در محدودهٔ دسترسی شما نیست.');
}

$returnTo = (string) ($_POST['return_to'] ?? 'view');
$back = ($returnTo === 'report')
    ? 'design_delays.php'
    : ('view_case.php?id=' . $caseId . '#design-timing');
$redirect = static function (string $param, string $code) use ($back): void {
    $frag = '';
    $base = $back;
    if (strpos($back, '#') !== false) {
        $base = substr($back, 0, strpos($back, '#'));
        $frag = substr($back, strpos($back, '#'));
    }
    $sep = (strpos($base, '?') !== false) ? '&' : '?';
    header('Location: ' . $base . $sep . $param . '=' . rawurlencode($code) . $frag);
    exit;
};

$waive = !empty($_POST['waive']) && (string) $_POST['waive'] !== '0';
$note = trim((string) ($_POST['note'] ?? ''));
if (mb_strlen($note) > 250) $note = mb_substr($note, 0, 250);

try {
    if ($waive) {
        db()->prepare(
            'UPDATE cases
                SET design_delay_waived_at = NOW(),
                    design_delay_waived_by = ?,
                    design_delay_waived_note = ?
              WHERE id = ?'
        )->execute([(int) ($user['id'] ?? 0), ($note !== '' ? $note : null), $caseId]);
        log_case_activity($caseId, 'design_delay_waive', json_encode(['note' => $note], JSON_UNESCAPED_UNICODE));
        $redirect('msg', 'delay_waived');
    }
    db()->prepare(
        'UPDATE cases
            SET design_delay_waived_at = NULL,
                design_delay_waived_by = NULL,
                design_delay_waived_note = NULL
          WHERE id = ?'
    )->execute([$caseId]);
    log_case_activity($caseId, 'design_delay_unwaive', null);
    $redirect('msg', 'delay_restored');
} catch (Throwable $e) {
    $redirect('error', 'delay_waive_failed');
}
