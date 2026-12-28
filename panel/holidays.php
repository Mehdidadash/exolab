<?php
// panel/holidays.php
// مدیریت روزهای تعطیل (برای محاسبهٔ مهلت طراحی) — افزودن/ویرایش/حذف دستی و
// بارگذاری از فایل JSON (مثل IranHollidaysJSON) یا فایل آپلودی.
require_once __DIR__ . '/auth.php';
require_login();

$user = current_user();
$canManage = is_admin()
    || has_permission('edit_cases')
    || (function_exists('canManageScanAppointments') && canManageScanAppointments($user));
if (!$canManage) {
    panel_layout_start('روزهای تعطیل');
    echo '<div class="form-card"><p>این بخش برای مدیران و کاربران مجاز است. شما دسترسی ندارید.</p>'
       . '<p><a class="btn" href="dashboard.php">بازگشت به داشبورد</a></p></div>';
    panel_layout_end();
    exit;
}

if (empty($_SESSION['_csrf_token'])) {
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['_csrf_token'];

/** دریافت محتوای یک URL با محافظت زمانی؛ null در صورت خطا. */
function holidaysFetchUrl(string $url, int $timeout = 20): ?string {
    $url = trim($url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') return null;
    // اگر کاربر لینک صفحهٔ GitHub (…/blob/…) بدهد، به نسخهٔ raw تبدیل شود
    if (($host === 'github.com' || $host === 'www.github.com') && !empty($parts['path'])
        && preg_match('#^/([^/]+)/([^/]+)/blob/(.+)$#', (string) $parts['path'], $gm)) {
        $url = 'https://raw.githubusercontent.com/' . $gm[1] . '/' . $gm[2] . '/' . $gm[3];
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
    }
    // محافظت پایه در برابر آدرس‌های داخلی
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host)) {
        return null;
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'EXOLAB-HolidaysImporter/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $code >= 200 && $code < 300) ? (string) $body : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 1, 'user_agent' => 'EXOLAB-HolidaysImporter/1.0']]);
    $body = @file_get_contents($url, false, $ctx);
    return $body !== false ? (string) $body : null;
}

// ─── پردازش POST ───
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $redir = static function (string $qs): void {
        header('Location: holidays.php' . ($qs !== '' ? '?' . $qs : ''));
        exit;
    };

    if ($action === 'add') {
        $date = normalizeHolidayInputDate((string) ($_POST['date'] ?? ''));
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($date === '') $redir('error=bad_date');
        if (mb_strlen($title) > 255) $title = mb_substr($title, 0, 255);
        try {
            db()->prepare('INSERT INTO case_holidays (holiday_date, title, source) VALUES (?, ?, "manual")
                           ON DUPLICATE KEY UPDATE title = VALUES(title), source = "manual"')
                ->execute([$date, ($title !== '' ? $title : null)]);
        } catch (Throwable $e) {
            $redir('error=db');
        }
        $redir('msg=added');
    }

    if ($action === 'update') {
        $id = (int) ($_POST['id'] ?? 0);
        $date = normalizeHolidayInputDate((string) ($_POST['date'] ?? ''));
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($id <= 0 || $date === '') $redir('error=bad_date');
        if (mb_strlen($title) > 255) $title = mb_substr($title, 0, 255);
        try {
            db()->prepare('UPDATE case_holidays SET holiday_date = ?, title = ?, source = "manual" WHERE id = ?')
                ->execute([$date, ($title !== '' ? $title : null), $id]);
        } catch (Throwable $e) {
            $redir('error=duplicate');
        }
        $redir('msg=saved');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            try { db()->prepare('DELETE FROM case_holidays WHERE id = ?')->execute([$id]); } catch (Throwable $e) {}
        }
        $redir('msg=deleted');
    }

    if ($action === 'import') {
        $url = trim((string) ($_POST['url'] ?? ''));
        $body = null;
        $source = '';
        if (!empty($_FILES['json_file']['tmp_name']) && (int) ($_FILES['json_file']['error'] ?? 0) === UPLOAD_ERR_OK) {
            $body = @file_get_contents($_FILES['json_file']['tmp_name']);
            if ($body === false) $body = null;
            $source = 'file-upload';
        } elseif ($url !== '') {
            $body = holidaysFetchUrl($url);
            $source = 'url-' . (string) parse_url($url, PHP_URL_HOST);
        }
        if ($body === null || trim($body) === '') $redir('error=fetch');
        $res = importCaseHolidaysFromJson($body, $source !== '' ? $source : 'import');
        if (empty($res['ok'])) $redir('error=import_' . rawurlencode((string) $res['error']));
        $redir('msg=imported&n=' . (int) $res['holidays'] . '&new=' . (int) $res['saved']);
    }

    $redir('');
}

// ─── بارگذاری خودکار تعطیلات سال جاری در اولین بازدید (وقتی جدول خالی است) ───
$holidayCount = 0;
try { $holidayCount = (int) db()->query('SELECT COUNT(*) FROM case_holidays')->fetchColumn(); } catch (Throwable $e) { $holidayCount = 0; }
$curJalaliYear = 1405;
try { $curJalaliYear = (int) \Morilog\Jalali\Jalalian::now()->format('Y'); } catch (Throwable $e) {}
if ($holidayCount === 0 && empty($_GET['no_seed']) && $curJalaliYear > 0) {
    $seedUrl = 'https://raw.githubusercontent.com/iyazdanicharati/IranHollidaysJSON/main/' . $curJalaliYear . '.json';
    $body = holidaysFetchUrl($seedUrl, 12);
    if ($body !== null) {
        $res = importCaseHolidaysFromJson($body, 'iran-' . $curJalaliYear);
        if (!empty($res['ok']) && (int) $res['holidays'] > 0) {
            header('Location: holidays.php?msg=seeded&n=' . (int) $res['holidays']);
            exit;
        }
    }
}

$holidays = [];
try {
    $holidays = db()->query('SELECT * FROM case_holidays ORDER BY holiday_date ASC, id ASC')->fetchAll();
} catch (Throwable $e) { $holidays = []; }

$weekdayFa = [
    'Saturday' => 'شنبه', 'Sunday' => 'یکشنبه', 'Monday' => 'دوشنبه', 'Tuesday' => 'سه‌شنبه',
    'Wednesday' => 'چهارشنبه', 'Thursday' => 'پنجشنبه', 'Friday' => 'جمعه',
];
$msg = trim((string) ($_GET['msg'] ?? ''));
$err = trim((string) ($_GET['error'] ?? ''));
$defaultUrl = 'https://raw.githubusercontent.com/iyazdanicharati/IranHollidaysJSON/main/' . ($curJalaliYear ?: 1405) . '.json';

panel_layout_start('روزهای تعطیل');
?>
<link rel="stylesheet" href="../assets/css/persian-datepicker.min.css">
<style>
    .hol-head{ display:flex; gap:10px; flex-wrap:wrap; align-items:center; justify-content:space-between; margin-bottom:14px; }
    .hol-card{ background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; margin-bottom:14px; }
    .hol-grid{ display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:10px; align-items:end; }
    .hol-grid .fg{ display:flex; flex-direction:column; gap:4px; }
    .hol-grid label{ font-size:.82rem; font-weight:600; color:#334155; }
    .hol-grid input[type="text"], .hol-grid input[type="url"], .hol-grid input[type="file"]{ padding:7px 9px; border:1px solid #d1d5db; border-radius:7px; }
    .hol-msg{ margin:10px 0; padding:10px 12px; border-radius:8px; font-size:.9rem; line-height:1.9; }
    .hol-msg.ok{ background:#f0fdf4; border:1px solid #86efac; color:#166534; }
    .hol-msg.err{ background:#fef2f2; border:1px solid #fca5a5; color:#991b1b; }
    .hol-modal{ position:fixed; inset:0; display:none; align-items:center; justify-content:center; background:rgba(0,0,0,.45); z-index:9999; }
    .hol-modal .hol-box{ background:#fff; border-radius:12px; width:460px; max-width:96%; padding:18px; box-shadow:0 10px 30px rgba(0,0,0,.25); }
</style>

<div class="hol-head">
    <div>
        <h3 style="margin:0;">🗓 روزهای تعطیل</h3>
        <p style="margin:4px 0 0; color:#64748b; font-size:.86rem;">
            این روزها (به‌همراه جمعه‌ها) در محاسبهٔ مهلت ۴۸/۷۲ ساعتهٔ طراحی حساب نمی‌شوند. تاریخ‌ها شمسی نمایش داده می‌شوند.
        </p>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
        <span class="badge" style="background:#ede9fe; color:#5b21b6; font-size:.9rem;"><?= toPersianDigits((string) count($holidays)) ?> روز تعطیل</span>
        <a class="btn" href="cases.php" style="background:#E5E7EB; color:#0F172A;">بازگشت به کیس‌ها</a>
    </div>
</div>

<?php if ($msg === 'added'): ?><div class="hol-msg ok">✅ روز تعطیل اضافه شد.</div><?php endif; ?>
<?php if ($msg === 'saved'): ?><div class="hol-msg ok">✅ تغییرات ذخیره شد.</div><?php endif; ?>
<?php if ($msg === 'deleted'): ?><div class="hol-msg ok">✅ روز تعطیل حذف شد.</div><?php endif; ?>
<?php if ($msg === 'imported'): ?><div class="hol-msg ok">✅ بارگذاری انجام شد — <?= toPersianDigits((string) ((int) ($_GET['n'] ?? 0))) ?> تعطیل ثبت/به‌روزرسانی شد<?= isset($_GET['new']) ? ' (' . toPersianDigits((string) ((int) $_GET['new'])) . ' مورد جدید)' : '' ?>.</div><?php endif; ?>
<?php if ($msg === 'seeded'): ?><div class="hol-msg ok">✅ تعطیلات سال جاری به‌صورت خودکار بارگذاری شد (<?= toPersianDigits((string) ((int) ($_GET['n'] ?? 0))) ?> روز).</div><?php endif; ?>
<?php if ($err !== ''):
    $errMap = [
        'bad_date' => 'تاریخ واردشده معتبر نیست.',
        'duplicate' => 'این تاریخ قبلاً به‌عنوان تعطیل ثبت شده است.',
        'db' => 'خطا در ذخیره‌سازی.',
        'fetch' => 'دریافت فایل از آدرس ناموفق بود (اینترنت/آدرس را بررسی کنید).',
    ];
    $errTxt = $errMap[$err] ?? ('خطا: ' . $err);
?>
<div class="hol-msg err">⚠️ <?= htmlspecialchars($errTxt) ?></div>
<?php endif; ?>

<div class="hol-card">
    <h4 style="margin:0 0 8px;">➕ افزودن روز تعطیل</h4>
    <form method="post" class="hol-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="fg">
            <label for="hol-date">تاریخ (شمسی)</label>
            <input type="text" id="hol-date" name="date" placeholder="۱۴۰۵/۰۱/۰۱" required style="cursor:pointer;">
        </div>
        <div class="fg">
            <label for="hol-title">عنوان (اختیاری)</label>
            <input type="text" id="hol-title" name="title" placeholder="مثلاً عید نوروز">
        </div>
        <div>
            <button class="btn" style="background:#0F172A; color:#fff;">افزودن</button>
        </div>
    </form>
</div>

<div class="hol-card">
    <h4 style="margin:0 0 8px;">⬇ بارگذاری از فایل JSON (IranHollidaysJSON)</h4>
    <p style="margin:0 0 10px; color:#64748b; font-size:.82rem; line-height:1.8;">
        آدرس فایل JSON سال موردنظر را وارد کنید یا فایل را انتخاب کنید. موارد <code style="direction:ltr;">isHoliday=true</code>
        اضافه/به‌روزرسانی می‌شوند و بعد از بارگذاری می‌توانید هر روز را دستی ویرایش یا حذف کنید.
    </p>
    <form method="post" enctype="multipart/form-data" class="hol-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="import">
        <div class="fg" style="grid-column:1/-1;">
            <label for="hol-url">آدرس JSON</label>
            <input type="url" id="hol-url" name="url" value="<?= htmlspecialchars($defaultUrl) ?>" placeholder="https://raw.githubusercontent.com/.../1405.json" style="direction:ltr; text-align:left;">
        </div>
        <div class="fg">
            <label for="hol-file">یا فایل JSON از رایانه</label>
            <input type="file" id="hol-file" name="json_file" accept=".json,application/json">
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <button class="btn" style="background:#06B6D4; color:#fff;">بارگذاری</button>
        </div>
    </form>
</div>

<div class="hol-card">
    <h4 style="margin:0 0 10px;">📋 فهرست روزهای تعطیل</h4>
    <div style="overflow-x:auto;">
    <table class="datatable display" style="width:100%; font-size:.9rem;">
        <thead>
        <tr>
            <th>تاریخ شمسی</th>
            <th>روز هفته</th>
            <th>عنوان</th>
            <th>منبع</th>
            <th style="width:130px;">عملیات</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($holidays as $h):
            $gDate = (string) $h['holiday_date'];
            $jDate = function_exists('toJalaliDateFormatted') ? toJalaliDateFormatted($gDate) : $gDate;
            $weekday = $weekdayFa[date('l', strtotime($gDate))] ?? '—';
            ?>
            <tr>
                <td data-order="<?= htmlspecialchars($gDate) ?>"><strong><?= htmlspecialchars($jDate) ?></strong></td>
                <td><?= htmlspecialchars($weekday) ?></td>
                <td><?= htmlspecialchars((string) ($h['title'] ?? '')) ?: '—' ?></td>
                <td style="font-size:.78rem; color:#64748b; direction:ltr; text-align:left;"><?= htmlspecialchars((string) ($h['source'] ?? '')) ?: '—' ?></td>
                <td style="white-space:nowrap;">
                    <button type="button" class="btn js-hol-edit"
                            data-id="<?= (int) $h['id'] ?>"
                            data-date="<?= htmlspecialchars($jDate, ENT_QUOTES) ?>"
                            data-title="<?= htmlspecialchars((string) ($h['title'] ?? ''), ENT_QUOTES) ?>"
                            style="background:#fef3c7; color:#92400e; padding:3px 9px;">✏️ ویرایش</button>
                    <form method="post" style="display:inline-block; margin:0;" onsubmit="return confirm('روز «<?= htmlspecialchars($jDate, ENT_QUOTES) ?>» از فهرست تعطیلات حذف شود؟');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) $h['id'] ?>">
                        <button class="btn" style="background:#fee2e2; color:#991b1b; padding:3px 9px;">🗑 حذف</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if (empty($holidays)): ?>
        <p class="empty" style="margin:8px 0 0;">هنوز روز تعطیلی ثبت نشده است. از فرم بالا استفاده کنید.</p>
    <?php endif; ?>
</div>

<div id="hol-edit-modal" class="hol-modal">
    <div class="hol-box">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:10px;">
            <h4 style="margin:0;">✏️ ویرایش روز تعطیل</h4>
            <button type="button" id="hol-edit-close" class="btn" style="background:#E5E7EB; color:#0F172A; padding:4px 12px;">✕</button>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" id="hol-edit-id" value="">
            <div class="fg" style="margin-bottom:10px;">
                <label for="hol-edit-date">تاریخ (شمسی)</label>
                <input type="text" id="hol-edit-date" name="date" required style="width:100%; padding:7px 9px; border:1px solid #d1d5db; border-radius:7px; cursor:pointer;">
            </div>
            <div class="fg" style="margin-bottom:10px;">
                <label for="hol-edit-title">عنوان</label>
                <input type="text" id="hol-edit-title" name="title" style="width:100%; padding:7px 9px; border:1px solid #d1d5db; border-radius:7px;">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" id="hol-edit-cancel" class="btn" style="background:#E5E7EB; color:#0F172A;">انصراف</button>
                <button class="btn" style="background:#06B6D4; color:#fff;">ذخیره</button>
            </div>
        </form>
    </div>
</div>

<script src="../assets/js/persian-date.min.js"></script>
<script src="../assets/js/persian-datepicker.min.js"></script>
<script>
(function(){
    function initPicker(sel){
        if (typeof jQuery === 'undefined' || !jQuery.fn || !jQuery.fn.persianDatepicker) return;
        var $el = jQuery(sel);
        if (!$el.length) return;
        try {
            $el.persianDatepicker({ format: 'YYYY/MM/DD', calendarType: 'persian', initialValue: false, persianDigit: true, autoClose: true });
            $el.off('click focus').on('click focus', function(){ try { jQuery(this).persianDatepicker('show'); } catch(e){} });
        } catch(e) {}
    }
    initPicker('#hol-date');
    initPicker('#hol-edit-date');

    var modal = document.getElementById('hol-edit-modal');
    function closeModal(){ if (modal) modal.style.display = 'none'; }
    document.querySelectorAll('.js-hol-edit').forEach(function(btn){
        btn.addEventListener('click', function(){
            if (!modal) return;
            document.getElementById('hol-edit-id').value = btn.getAttribute('data-id') || '';
            document.getElementById('hol-edit-date').value = btn.getAttribute('data-date') || '';
            document.getElementById('hol-edit-title').value = btn.getAttribute('data-title') || '';
            modal.style.display = 'flex';
        });
    });
    var c1 = document.getElementById('hol-edit-close');
    var c2 = document.getElementById('hol-edit-cancel');
    if (c1) c1.addEventListener('click', closeModal);
    if (c2) c2.addEventListener('click', closeModal);
    if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });
})();
</script>

<?php panel_layout_end(); ?>
