<?php
// panel/delete_aligner_delivery.php — حذف یک تحویلِ مرحلهٔ الاینر
// اگر تحویل فاکتور شده باشد، ردیفِ مربوطه در فاکتور هم حذف و جمعِ فاکتور بازمحاسبه می‌شود.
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
    die('توکن امنیتی نامعتبر است.');
}

$id = !empty($_POST['id']) ? (int) $_POST['id'] : 0;
if ($id <= 0) { http_response_code(400); die('شناسه مشخص نشده.'); }

$st = db()->prepare('SELECT * FROM case_aligner_deliveries WHERE id = ? LIMIT 1');
$st->execute([$id]);
$d = $st->fetch();
if (!$d) { http_response_code(404); die('تحویل یافت نشد.'); }

$caseId = (int) $d['case_id'];
$canManage = is_admin() || has_permission('edit_cases') || has_permission('update_case_status')
    || has_permission('upload_files') || is_designer_user($user);
if (!$canManage || !userCanViewCaseId($caseId, $user)) {
    http_response_code(403);
    die('دسترسی غیرمجاز.');
}

$back = 'view_case.php?id=' . $caseId . '#aligner';
$sep = (strpos($back, '?') !== false) ? '&' : '?';

// تحویلِ فاکتورشده هم قابل حذف است؛ ردیفِ فاکتور حذف و جمعِ فاکتور بازمحاسبه می‌شود.
$invoiceId = (int) ($d['invoice_id'] ?? 0);
try {
    $affectedInvoice = deleteCaseAlignerDelivery($id);
    $stillThere = db()->prepare('SELECT COUNT(*) FROM case_aligner_deliveries WHERE id = ?');
    $stillThere->execute([$id]);
    if ((int) $stillThere->fetchColumn() > 0) {
        throw new RuntimeException('delete_failed');
    }
    log_case_activity($caseId, 'aligner_delivery_delete', json_encode([
        'id' => $id,
        'date' => $d['delivered_date'],
        'invoice_id' => $invoiceId ?: null,
    ], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    header('Location: ' . $back . $sep . 'error=' . rawurlencode('حذف انجام نشد.'));
    exit;
}

$msg = 'تحویل حذف شد.';
if ($affectedInvoice > 0) {
    $msg .= ' ردیف مربوطه از فاکتور #' . $affectedInvoice . ' حذف و جمع فاکتور به‌روزرسانی شد.';
}
header('Location: ' . $back . $sep . 'msg=' . rawurlencode($msg));
exit;
