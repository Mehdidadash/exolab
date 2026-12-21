<?php
// panel/users.php
// مدیریت کاربران — مدیر کل: همهٔ کاربران | مدیر شعبه: فقط کاربرانِ شعبهٔ خودش.
require_once __DIR__ . '/auth.php';
require_login();
if (!can_manage_users()) { http_response_code(403); die('دسترسی غیرمجاز'); }

$isRoot = is_root_admin();
$myBranchId = managed_users_branch_id();

$allRoles = assignable_user_roles();

if ($isRoot) {
    $users = db()->query("SELECT * FROM users ORDER BY role ASC, full_name ASC")->fetchAll();
} else {
    // مدیر شعبه: تنظیماتِ **همهٔ کاربران** را می‌تواند ببیند/ویرایش کند (به‌جز «مدیر سیستم»
    // و «مدیر شعبه» که فقط مدیر کل آن‌ها را مدیریت می‌کند). چون طراحی بین شعبه‌ها مشترک
    // است، طراحانِ سراسری (بدون شعبه) هم در همین لیست می‌آیند.
    $users = db()->query("SELECT * FROM users
        WHERE role NOT IN ('admin', 'branch_admin')
        ORDER BY (branch_id IS NULL) ASC, branch_id ASC, role ASC, full_name ASC")->fetchAll();
}

// نامِ «مدیران طراح» — برای نمایش «زیرمجموعهٔ …» کنار نامِ هر طراح (یک کوئری).
$designManagerNames = [];
try {
    foreach (db()->query("SELECT id, full_name FROM users WHERE is_design_manager = 1")->fetchAll() as $m) {
        $designManagerNames[(int) $m['id']] = (string) $m['full_name'];
    }
} catch (Throwable $e) {
    $designManagerNames = [];
}

$msg = trim((string) ($_GET['msg'] ?? ''));
$err = trim((string) ($_GET['error'] ?? ''));

panel_layout_start('مدیریت کاربران');
?>
<div style="margin-bottom: 18px; display:flex; gap:10px; flex-wrap:wrap;">
    <a class="btn" href="user_form.php">افزودن کاربر جدید</a>
    <a class="btn" href="dashboard.php" style="background:#E5E7EB; color:#0F172A;">بازگشت</a>
</div>

<?php if ($msg === 'deleted'): ?><p style="color:#166534; font-weight:bold;">کاربر حذف شد.</p><?php endif; ?>
<?php if ($err === 'not_allowed'): ?><p style="color:#b91c1c; font-weight:bold;">شما اجازهٔ مدیریت این کاربر را ندارید.</p><?php endif; ?>
<?php if ($err === 'cannot_delete_admin'): ?><p style="color:#b91c1c; font-weight:bold;">کاربر مدیر اصلی قابل حذف نیست.</p><?php endif; ?>

<?php if (!$isRoot): ?>
    <div class="form-card" style="margin-bottom:16px; background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af;">
        شما به‌عنوان <b>مدیر شعبه</b> می‌توانید تنظیماتِ <b>همهٔ کاربران</b> (پزشک، کلینیک،
        لابراتوار، کارمند، طراح و مدیر طراح — در هر شعبه‌ای) را باز کنید و ویرایش کنید.
        فقط «مدیر سیستم» و «مدیر شعبه» هستند که ساخت/ویرایششان با مدیر کل است، و
        <b>حذف</b> کاربر همچنان فقط برای کاربرانِ شعبهٔ خودتان مجاز است.
        <div style="margin-top:6px; font-size:0.85rem;">
            شعبهٔ هر کاربر هنگام ویرایش دست‌نخورده می‌ماند.
        </div>
    </div>
<?php endif; ?>

<?php if (empty($users)): ?>
    <p class="empty">هیچ کاربری یافت نشد.</p>
<?php else: ?>
<div style="overflow-x:auto;">
<table class="datatable display">
    <thead>
    <tr>
        <th>نام</th>
        <th>نام کاربری</th>
        <th>ایمیل</th>
        <th>تلفن</th>
        <th>نقش</th>
        <th>شعبه</th>
        <th>طراح</th>
        <th>وضعیت</th>
        <th>آخرین ورود</th>
        <th>عملیات</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($users as $u): ?>
        <tr>
            <td><?= htmlspecialchars($u['full_name']) ?></td>
            <td><?= htmlspecialchars($u['username']) ?></td>
            <td><?= htmlspecialchars($u['email'] ?? '—') ?></td>
            <td><?= htmlspecialchars($u['phone'] ?? '—') ?></td>
            <td><span class="badge"><?= htmlspecialchars($allRoles[$u['role']] ?? $u['role']) ?></span></td>
            <td><?php
                $ub = $u['branch_id'] ? getBranch((int) $u['branch_id']) : null;
                if ($ub) {
                    echo htmlspecialchars($ub['name']);
                } elseif (!empty($u['is_designer'])) {
                    echo '<span style="color:#9ca3af;">کل/سراسری (طراح)</span>';
                } else {
                    echo '<span style="color:#9ca3af;">کل/سراسری</span>';
                }
            ?></td>
            <td><?php
                // «طراح» یا «مدیر طراح»؟ + نامِ مدیرِ این طراح (اگر عضو تیم کسی باشد)
                if (!empty($u['is_design_manager'])) {
                    echo '<span class="badge" style="background:#ede9fe; color:#5b21b6;">مدیر طراح</span>';
                } elseif (!empty($u['is_designer'])) {
                    echo '✅';
                } else {
                    echo '—';
                }
                $mgrId = (int) ($u['design_manager_id'] ?? 0);
                if ($mgrId > 0) {
                    $mgrName = $designManagerNames[$mgrId] ?? ('#' . $mgrId);
                    echo '<div style="font-size:0.75rem; color:#6b7280;">زیرمجموعهٔ ' . htmlspecialchars($mgrName) . '</div>';
                }
            ?></td>
            <td><span class="badge" style="background:<?= $u['active'] ? '#dcfce7' : '#fee2e2' ?>; color:<?= $u['active'] ? '#166534' : '#991b1b' ?>;">
                <?= $u['active'] ? 'فعال' : 'غیرفعال' ?>
            </span></td>
            <td style="font-size:0.85rem;"><?= $u['last_login'] ? toJalaliDateFormatted($u['last_login']) : '—' ?></td>
            <td class="actions">
                <?php
                // ویرایش: مدیر شعبه برای همهٔ کاربران (به‌جز ادمین/مدیر شعبه).
                // حذف: فقط کاربرانِ شعبهٔ خودش (can_manage_target_user).
                $canEditRow   = (int) $u['id'] !== 1 && can_edit_target_user($u);
                $canDeleteRow = (int) $u['id'] !== 1 && can_manage_target_user($u);
                ?>
                <?= action_dropdown(
                    'user_view.php?id=' . (int) $u['id'],
                    $canEditRow ? 'user_form.php?id=' . (int) $u['id'] : null,
                    $canDeleteRow ? 'delete_user.php' : null,
                    $canDeleteRow ? (int) $u['id'] : 0
                ) ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php panel_layout_end(); ?>
