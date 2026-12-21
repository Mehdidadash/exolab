<?php
// pages/prices.php — لیست قیمت خدمات (فقط برای کاربران واردشده به پنل)
// قیمت‌ها از سایت عمومی مخفی شده‌اند؛ این صفحه فقط پس از ورود کاربر قابل مشاهده است
// و برای موتورهای جستجو هم noindex است.

$PAGE = [
    'key'         => 'prices',
    'path'        => 'pages/prices.php',
    'title'       => 'لیست قیمت خدمات | ' . (defined('SITE_NAME') ? SITE_NAME : 'EXOLAB'),
    'description' => 'لیست قیمت خدمات لابراتوار دیجیتال اگزولب — ویژه کاربران واردشده به پنل.',
    'keywords'    => 'لیست قیمت خدمات, قیمت خدمات لابراتوار دندانسازی, اگزولب, EXOLAB',
    'h1'          => 'لیست قیمت خدمات',
    'lead'        => 'قیمت‌های به‌روز خدمات لابراتوار دیجیتال اگزولب — ویژه کاربران واردشده به پنل.',
    'breadcrumb'  => 'لیست قیمت خدمات',
    'robots'      => 'noindex, nofollow',
];
require __DIR__ . '/../includes/public_bootstrap.php';
require_once __DIR__ . '/../panel/auth.php';

// فقط کاربران واردشده
if (!is_logged_in()) {
    $loginUrl = public_url('panel/login.php') . '?next=' . rawurlencode('pages/prices.php');
    header('Location: ' . $loginUrl);
    exit;
}

$PAGE['title'] = 'لیست قیمت خدمات | ' . SITE_NAME;
$PAGE['canonical'] = public_url('pages/prices.php');
$PAGE['schema'] = [];

$user = current_user();
$prices = getPrices();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <?php public_head(); ?>
    <link rel="stylesheet" href="<?= public_asset('assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= public_asset('assets/css/lightbox.css') ?>">
</head>
<body>
<?php public_header(); ?>
<main>
    <section class="section">
        <div class="container">
            <nav class="breadcrumb" aria-label="مسیر صفحه" style="display:flex; gap:8px; align-items:center; font-size:.85rem; color:#64748b; margin-bottom:18px;">
                <a href="<?= public_url('index.php') ?>">خانه</a>
                <span style="opacity:.5">›</span>
                <span>لیست قیمت خدمات</span>
            </nav>

            <h1><?= htmlspecialchars($PAGE['h1']) ?></h1>
            <p style="line-height:2; color:#334155;">
                <?= htmlspecialchars($PAGE['lead']) ?>
                <?php if ($user): ?>
                    <br>
                    <small style="color:#166534;">کاربر واردشده: <strong><?= htmlspecialchars((string) ($user['full_name'] ?? '')) ?></strong></small>
                <?php endif; ?>
            </p>

            <?php if (empty($prices)): ?>
                <p class="empty">هنوز قیمتی ثبت نشده است. لطفاً در پنل مدیریت اضافه کنید.</p>
            <?php else: ?>
                <div class="price-grid">
                    <?php foreach ($prices as $item): ?>
                        <article class="price-card">
                            <h3><a href="<?= public_url('pages/service.php?id=' . (int) $item['id']) ?>" style="color:inherit; text-decoration:none;"><?= htmlspecialchars((string) $item['title']) ?></a></h3>
                            <p><?= nl2br(htmlspecialchars((string) ($item['description'] ?? ''))) ?></p>
                            <span class="price"><?= formatAmountToman($item['price']) ?></span>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div style="margin-top:26px; display:flex; gap:10px; flex-wrap:wrap;">
                <a class="btn" href="<?= public_url('panel/dashboard.php') ?>">بازگشت به پنل</a>
                <a class="btn" href="<?= public_url('pages/services.php') ?>" style="background:#E5E7EB; color:#0F172A;">فهرست خدمات بدون قیمت</a>
            </div>
        </div>
    </section>
</main>
<?php public_footer_and_scripts(); ?>
