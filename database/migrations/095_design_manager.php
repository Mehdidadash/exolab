<?php
/**
 * 095 — سلسله‌مراتبِ طراحی: «مدیر طراح» و «طراحِ زیرمجموعه»
 *
 * دو نوع طراح:
 *   • مدیر طراح  → users.is_design_manager = 1
 *       همهٔ کیس‌های طراحانِ زیرمجموعه‌اش را می‌بیند و می‌تواند طراحی را بین آن‌ها
 *       جابه‌جا کند یا از آن‌ها بگیرد. (فقط کیس‌هایی که طراحشان خودش یا زیرمجموعه‌اش است.)
 *   • طراح       → users.design_manager_id = شناسهٔ مدیرش
 *       فقط کیس‌های خودش را می‌بیند و نامِ طراحانِ بیرونِ تیم برایش ماسک می‌شود.
 *
 * ستون‌ها با ensureDesignerHierarchyColumns() هم به‌صورت خودکار ساخته می‌شوند تا
 * روی دیتابیس‌های قدیمی/هاست بدون اجرای مهاجرت هم صفحه‌ها کار کنند؛ این فایل
 * همان کار را رسمی و یک‌باره انجام می‌دهد.
 */

// db() معمولاً توسط migrate.php بارگذاری شده است؛ برای اجرای مستقیم هم امن باشد.
if (!function_exists('db')) {
    require_once __DIR__ . '/../../panel/db.php';
}

ensureDesignerHierarchyColumns(db());

// اطمینان از اینکه «مدیر طراح» فقط بین کاربرانِ طراح است (دادهٔ ناسازگار پاک شود).
try {
    db()->exec("UPDATE users SET is_design_manager = 0 WHERE is_design_manager = 1 AND is_designer = 0 AND role <> 'designer'");
} catch (Throwable $e) {
    error_log('migration 095 (is_design_manager cleanup): ' . $e->getMessage());
}

// مدیرِ یک طراح نباید خودش باشد.
try {
    db()->exec("UPDATE users SET design_manager_id = NULL WHERE design_manager_id = id");
} catch (Throwable $e) {
    error_log('migration 095 (self manager cleanup): ' . $e->getMessage());
}

echo "OK — users.is_design_manager / users.design_manager_id آماده است.\n";
