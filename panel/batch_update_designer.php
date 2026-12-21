<?php
// panel/batch_update_designer.php
// Batch-change the designer of selected cases and recompute the design fee /
// total so financials stay correct.
require_once __DIR__ . '/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method']);
    exit;
}

// CSRF via header
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
$sessionToken = $_SESSION['_csrf_token'] ?? '';
if (empty($sessionToken) || !hash_equals($sessionToken, $token)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'csrf_invalid']);
    exit;
}

// Permission: admins and roles that can edit cases
// + «مدیر طراح»: فقط برای کیس‌های تیمِ خودش (قاعده در canAssignDesignerOnCase).
$actor = current_user();
$actorIsDesignManager = isDesignManagerUser($actor);
if (!has_role('admin') && !has_permission('edit_cases')
    && !in_array($actor['role'] ?? '', ['branch_admin', 'staff', 'secretary', 'technician'], true)
    && !$actorIsDesignManager) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'forbidden']);
    exit;
}

$caseIds = $_POST['case_ids'] ?? [];
$designerId = !empty($_POST['designer_id']) ? (int) $_POST['designer_id'] : 0;

if (empty($caseIds) || !is_array($caseIds)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'invalid_params']);
    exit;
}

// Validate designer if provided
if ($designerId > 0) {
    $chk = db()->prepare('SELECT id, is_designer FROM users WHERE id = ?');
    $chk->execute([$designerId]);
    $designerRow = $chk->fetch();
    if (!$designerRow || empty($designerRow['is_designer'])) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'invalid_designer']);
        exit;
    }
    // مدیر طراح فقط می‌تواند به اعضای تیمِ خودش (یا خودش) بسپارد
    if ($actorIsDesignManager && !has_permission('edit_cases')
        && !in_array($designerId, designerScopeIds($actor), true)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'designer_not_in_team']);
        exit;
    }
}

$updated = 0;
$errors = [];

$caseStmt = db()->prepare('SELECT * FROM cases WHERE id = ?');
$updStmt = db()->prepare('UPDATE cases SET designer_id = ?, design_fee = ?, total_price = ?, updated_at = NOW() WHERE id = ?');

foreach ($caseIds as $cid) {
    $cid = (int) $cid;
    if ($cid <= 0) continue;

    $caseStmt->execute([$cid]);
    $case = $caseStmt->fetch();
    if (!$case) {
        $errors[] = "کیس #{$cid} یافت نشد";
        continue;
    }

    // A case already billed in a designer invoice must not be re-assigned
    if (!empty($case['designer_invoice_id'])) {
        $errors[] = "کیس #{$cid} قبلاً در فاکتور طراحی شماره {$case['designer_invoice_id']} ثبت شده است";
        continue;
    }

    // «مدیر طراح» فقط کیس‌هایی را می‌تواند جابه‌جا کند که طراحشان خودش یا
    // یکی از زیرمجموعه‌هایش باشد (یعنی طراحی به او محول شده است).
    if (!canAssignDesignerOnCase($case, $actor)) {
        $errors[] = "کیس #{$cid}: دسترسی به طراحی این کیس ندارید (فقط کیس‌های تیم خودتان)";
        continue;
    }

    // Recompute design fee for the new designer.
    // design_fee = فی (نرخ هر واحد طراحی)، نه جمع کل.
    $qty = (int) ($case['quantity'] ?? 1);
    $unitPrice = (float) ($case['unit_price'] ?? 0);
    if ($designerId > 0) {
        $unitFee = getApplicableDesignFee($designerId, (int) ($case['service_id'] ?? 0));
        $newDesignFee = $unitFee !== null ? round($unitFee) : 0;
    } else {
        $newDesignFee = 0;
    }
    // Total is the work price only – design fee is billed separately
    $newTotal = round($unitPrice * $qty);

    $updStmt->execute([$designerId > 0 ? $designerId : null, $newDesignFee, $newTotal, $cid]);
    $updated++;

    audit_log_save('case_designer', $cid, 'تغییر طراح کیس');
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => $updated > 0,
    'updated' => $updated,
    'errors' => $errors
], JSON_UNESCAPED_UNICODE);
