<?php
// panel\save_price.php

require_once __DIR__ . '/auth.php';
require_admin();

require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: prices.php');
    exit;
}

// Detect AJAX (inline editing on prices.php) so we can return JSON.
$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);

$title = trim($_POST['title'] ?? '');
// نام اختصاری خدمت (اختیاری) — فقط وقتی در فرم فرستاده شده باشد تغییر می‌کند
$shortNameProvided = array_key_exists('short_name', $_POST);
$shortName = '';
if ($shortNameProvided) {
    $shortName = preg_replace('/\s+/u', ' ', trim(strip_tags((string) $_POST['short_name']))) ?? '';
    $shortName = mb_substr($shortName, 0, 24, 'UTF-8');
}
$description = trim($_POST['description'] ?? '');
$price = trim($_POST['price'] ?? '');
$category = normalizeServiceCategory($_POST['category'] ?? '');
$active = isset($_POST['active']) && $_POST['active'] === '1' ? 1 : 0;
$hideOnSiteProvided = array_key_exists('hide_on_site', $_POST);
$hideOnSite = $hideOnSiteProvided ? ((isset($_POST['hide_on_site']) && $_POST['hide_on_site'] === '1') ? 1 : 0) : 0;
$display_order = isset($_POST['display_order']) ? (int) $_POST['display_order'] : 0;

// قیمت‌گذاری خدمت: تعداد دستی + قیمت پله‌ای (فقط وقتی در فرم فرستاده شده باشند تغییر می‌کنند)
$qtyManualProvided = array_key_exists('qty_manual', $_POST);
$qtyManual = $qtyManualProvided ? (((string) $_POST['qty_manual'] === '1') ? 1 : 0) : null;
$baseUnitsProvided = array_key_exists('base_units', $_POST);
$baseUnits = $baseUnitsProvided ? max(1, (int) $_POST['base_units']) : null;
$extraProvided = array_key_exists('extra_unit_price', $_POST);
$extraUnitPrice = null;
if ($extraProvided) {
    $rawExtra = trim((string) $_POST['extra_unit_price']);
    $extraUnitPrice = ($rawExtra === '') ? null : max(0, (float) $rawExtra);
}

// ویژگی‌های خدمت: نیازمند طراحی + نیازمند انتخاب نوع اسکن‌بادی (اباتمنت/فیکسچر ایمپلنت).
// چون در جدولِ inline (prices.php) هم چک‌باکس‌ها همیشه فرستاده می‌شوند، مقدار صریح ذخیره می‌شود.
$designRequiredProvided   = array_key_exists('design_required', $_POST);
$designRequired           = $designRequiredProvided ? (((string) $_POST['design_required'] === '1') ? 1 : 0) : null;
$requiresScanBodyProvided = array_key_exists('requires_scan_body', $_POST);
$requiresScanBody         = $requiresScanBodyProvided ? (((string) $_POST['requires_scan_body'] === '1') ? 1 : 0) : null;
// نیازمند انتخاب «نحوهٔ اتصال» (نوع اتصال پروتز)
$requiresConnectionProvided = array_key_exists('requires_connection_type', $_POST);
$requiresConnection         = $requiresConnectionProvided ? (((string) $_POST['requires_connection_type'] === '1') ? 1 : 0) : null;
// نیازمند انتخاب «نوع فیکسچر» (کاستوم اباتمنت کره‌ای/اروپایی)
$requiresFixtureProvided  = array_key_exists('requires_fixture_type', $_POST);
$requiresFixture          = $requiresFixtureProvided ? (((string) $_POST['requires_fixture_type'] === '1') ? 1 : 0) : null;

// فی طراحی پیش‌فرضِ خدمت (فی هر واحد). خالی = بدون پیش‌فرض (NULL).
$defaultDesignFeeProvided = array_key_exists('default_design_fee', $_POST);
$defaultDesignFee = null;
if ($defaultDesignFeeProvided) {
    $raw = trim((string) $_POST['default_design_fee']);
    $defaultDesignFee = ($raw === '') ? null : max(0, (float) $raw);
}

// طراح پیش‌فرضِ این خدمت:
//   ''  → NULL (زنجیرهٔ عادی پزشک/شعبه/سراسری)
//   '0' → 0 (بدون طراح)
//   >0  → همان طراح (فقط اگر واقعاً طراحِ فعال باشد)
$defaultDesignerProvided = array_key_exists('default_designer_id', $_POST);
$defaultDesignerId = null;
if ($defaultDesignerProvided) {
    $rawDesigner = trim((string) $_POST['default_designer_id']);
    if ($rawDesigner === '') {
        $defaultDesignerId = null;
    } elseif ((int) $rawDesigner > 0) {
        $defaultDesignerId = isValidDesignerId((int) $rawDesigner) ? (int) $rawDesigner : null;
    } else {
        $defaultDesignerId = 0;
    }
}

if ($title === '' || $price === '') {
    if ($isAjax) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'missing', 'message' => 'عنوان و قیمت الزامی است.']);
        exit;
    }
    header('Location: price_form.php?error=missing');
    exit;
}

if (!empty($_POST['id'])) {
    // فقط فیلدهایی که فرستاده شده‌اند تغییر می‌کنند (COALESCE برای مقدارهای حفظ‌شدنی)
    $setParts = [
        'title = ?', 'short_name = COALESCE(?, short_name)', 'description = ?', 'price = ?',
        'category = ?', 'active = ?', 'display_order = ?', 'hide_on_site = COALESCE(?, hide_on_site)',
    ];
    $params = [$title, ($shortNameProvided ? $shortName : null), $description, $price, $category, $active, $display_order, ($hideOnSiteProvided ? $hideOnSite : null)];
    if ($qtyManualProvided)  { $setParts[] = 'qty_manual = ?';       $params[] = $qtyManual; }
    if ($baseUnitsProvided)  { $setParts[] = 'base_units = ?';       $params[] = $baseUnits; }
    if ($extraProvided)      { $setParts[] = 'extra_unit_price = ?'; $params[] = $extraUnitPrice; }
    if ($designRequiredProvided)     { $setParts[] = 'design_required = ?';          $params[] = $designRequired; }
    if ($requiresScanBodyProvided)   { $setParts[] = 'requires_scan_body = ?';       $params[] = $requiresScanBody; }
    if ($requiresConnectionProvided) { $setParts[] = 'requires_connection_type = ?'; $params[] = $requiresConnection; }
    if ($requiresFixtureProvided)    { $setParts[] = 'requires_fixture_type = ?';    $params[] = $requiresFixture; }
    if ($defaultDesignFeeProvided) { $setParts[] = 'default_design_fee = ?'; $params[] = $defaultDesignFee; }
    if ($defaultDesignerProvided)  { $setParts[] = 'default_designer_id = ?'; $params[] = $defaultDesignerId; }
    $params[] = (int) $_POST['id'];
    $stmt = db()->prepare('UPDATE site_prices SET ' . implode(', ', $setParts) . ' WHERE id = ?');
    $stmt->execute($params);
} else {
    $stmt = db()->prepare('INSERT INTO site_prices (title, short_name, description, price, category, active, display_order, hide_on_site, qty_manual, base_units, extra_unit_price, design_required, requires_scan_body, requires_connection_type, requires_fixture_type, default_design_fee, default_designer_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $title, ($shortName === '' ? null : $shortName), $description, $price, $category, $active, $display_order, $hideOnSite,
        ($qtyManualProvided ? $qtyManual : 0),
        ($baseUnitsProvided ? $baseUnits : 1),
        ($extraProvided ? $extraUnitPrice : null),
        ($designRequiredProvided ? $designRequired : 1),
        ($requiresScanBodyProvided ? $requiresScanBody : 0),
        ($requiresConnectionProvided ? $requiresConnection : 0),
        ($requiresFixtureProvided ? $requiresFixture : 0),
        ($defaultDesignFeeProvided ? $defaultDesignFee : null),
        ($defaultDesignerProvided ? $defaultDesignerId : null),
    ]);
}

$savedId = !empty($_POST['id']) ? (int) $_POST['id'] : (int) db()->lastInsertId();
audit_log_save('price', $savedId, 'قیمت');

if ($isAjax) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'id' => $savedId]);
    exit;
}

header('Location: prices.php');
exit;
