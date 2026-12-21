<?php
// pages/service.php — صفحهٔ اختصاصی هر خدمت (بدون قیمت)
// آدرس: pages/service.php?id=SERVICE_ID  یا  /service/SERVICE_ID
// قیمت‌ها در سایت عمومی نمایش داده نمی‌شوند؛ کاربر پس از ورود به پنل، لیست قیمت را در
// صفحهٔ اختصاصی pages/prices.php می‌بیند.

$PAGE = [
    'key'         => 'services',
    'path'        => 'pages/service.php',
    'title'       => 'خدمات لابراتوار دیجیتال اگزولب',
    'description' => 'معرفی خدمات لابراتوار دیجیتال دندانسازی اگزولب، جزئیات و شرایط هر خدمت.',
    'keywords'    => 'خدمات لابراتوار دندانسازی, لابراتوار دیجیتال, اگزولب, EXOLAB',
    'og_type'     => 'article',
];
require __DIR__ . '/../includes/public_bootstrap.php';

$serviceId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$service = $serviceId > 0 ? getPrice($serviceId) : null;
$visible = $service && ((int) ($service['active'] ?? 0) === 1) && empty($service['hide_on_site']);

if (!$visible) {
    http_response_code(404);
    $PAGE['title'] = 'خدمت یافت نشد | ' . SITE_NAME;
    $PAGE['robots'] = 'noindex, nofollow';
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl">
    <head>
        <?php public_head(); ?>
        <link rel="stylesheet" href="<?= public_asset('assets/css/style.css') ?>">
    </head>
    <body>
    <?php public_header(); ?>
    <main>
        <section class="section">
            <div class="container" style="text-align:center; padding:60px 20px;">
                <h1>خدمت مورد نظر یافت نشد</h1>
                <p>ممکن است این خدمت حذف یا از سایت پنهان شده باشد.</p>
                <a class="btn" href="<?= public_url('pages/services.php') ?>">بازگشت به فهرست خدمات</a>
            </div>
        </section>
    </main>
    <?php public_footer_and_scripts(); ?>
    </body>
    </html>
    <?php
    exit;
}

$title = trim((string) ($service['title'] ?? ''));
$descRaw = trim((string) ($service['description'] ?? ''));
$category = trim((string) ($service['category'] ?? ''));
if ($category === '') $category = 'عمومی';

$metaDesc = trim(preg_replace('/\s+/u', ' ', strip_tags($descRaw)));
if (function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($metaDesc, 'UTF-8') > 160) {
    $metaDesc = mb_substr($metaDesc, 0, 157, 'UTF-8') . '…';
}
if ($metaDesc === '') {
    $metaDesc = $title . ' — خدمات لابراتوار دیجیتال دندانسازی ' . SITE_NAME;
}

$canonical = public_url('pages/service.php?id=' . $serviceId);
$PAGE['title']       = $title . ' | ' . SITE_NAME;
$PAGE['description'] = $metaDesc;
$PAGE['keywords']    = $title . ', ' . $category . ', لابراتوار دندانسازی, لابراتوار دیجیتال, ' . SITE_NAME . ', EXOLAB';
$PAGE['h1']          = $title;
$PAGE['breadcrumb']  = $title;
$PAGE['canonical']   = $canonical;
$PAGE['schema'] = [
    '@context' => 'https://schema.org',
    '@graph' => [
        public_breadcrumb_schema($title, $canonical),
        [
            '@type'       => 'Service',
            'name'        => $title,
            'description' => $descRaw !== '' ? $descRaw : $metaDesc,
            'serviceType' => $category,
            'url'         => $canonical,
            'provider'    => [
                '@type' => 'Organization',
                'name'  => SITE_NAME,
                'url'   => public_url('index.php'),
            ],
            'areaServed' => ['اسلامشهر', 'قزوین', 'تهران'],
        ],
    ],
];

// خدمات مرتبط: سایر خدمات فعال و قابل نمایش در همان دسته
$related = [];
foreach (getPrices() as $row) {
    if ((int) $row['id'] === $serviceId) continue;
    if (($row['category'] ?? '') !== ($service['category'] ?? '')) continue;
    $related[] = $row;
    if (count($related) >= 6) break;
}
if (empty($related)) {
    foreach (getPrices() as $row) {
        if ((int) $row['id'] === $serviceId) continue;
        $related[] = $row;
        if (count($related) >= 6) break;
    }
}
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
            <nav class="breadcrumb" aria-label="مسیر صفحه" style="display:flex; gap:8px; align-items:center; font-size:.85rem; color:#64748b; margin-bottom:18px; flex-wrap:wrap;">
                <a href="<?= public_url('index.php') ?>">خانه</a>
                <span style="opacity:.5">›</span>
                <a href="<?= public_url('pages/services.php') ?>">خدمات قابل ارائه</a>
                <span style="opacity:.5">›</span>
                <span><?= htmlspecialchars($title) ?></span>
            </nav>

            <span class="badge" style="display:inline-block; background:#eef6ff; color:#0f5cba; border-radius:999px; padding:4px 12px; font-size:.8rem; font-weight:700;"><?= htmlspecialchars($category) ?></span>
            <h1 style="margin:12px 0 16px;"><?= htmlspecialchars($title) ?></h1>

            <?php if ($descRaw !== ''): ?>
                <div style="max-width:820px; line-height:2.1; color:#334155; font-size:1.02rem;">
                    <?= nl2br(htmlspecialchars($descRaw)) ?>
                </div>
            <?php endif; ?>

            <div style="margin:28px 0; padding:16px 18px; border-radius:12px; background:#fffdf5; border:1px solid #fde68a; max-width:820px; line-height:2;">
                <strong>قیمت این خدمت:</strong>
                قیمت‌ها در سایت عمومی نمایش داده نمی‌شوند. برای مشاهدهٔ قیمت به‌روز این خدمت و سایر خدمات،
                <a href="<?= public_url('pages/prices.php') ?>">وارد صفحهٔ لیست قیمت شوید</a>
                (نیازمند ورود به پنل کاربری).
            </div>

            <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:34px;">
                <a class="btn" href="<?= public_url('pages/prices.php') ?>">مشاهدهٔ لیست قیمت</a>
                <a class="btn" href="<?= public_url('index.php#contact') ?>" style="background:#E5E7EB; color:#0F172A;">تماس و هماهنگی</a>
            </div>

            <?php if (!empty($related)): ?>
                <h2 style="font-size:1.25rem; border-right:4px solid #f5c518; padding-right:10px;">سایر خدمات قابل ارائه</h2>
                <div class="grid" style="margin-top:14px;">
                    <?php foreach ($related as $row): ?>
                        <article class="card">
                            <h3 style="margin-top:0;">
                                <a href="<?= public_url('pages/service.php?id=' . (int) $row['id']) ?>" style="color:inherit; text-decoration:none;">
                                    <?= htmlspecialchars((string) $row['title']) ?>
                                </a>
                            </h3>
                            <?php $ex = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($row['description'] ?? '')))); ?>
                            <p style="color:#475569; line-height:1.9;">
                                <?= htmlspecialchars(function_exists('mb_substr') && mb_strlen($ex, 'UTF-8') > 120 ? mb_substr($ex, 0, 120, 'UTF-8') . '…' : $ex) ?>
                            </p>
                            <p style="margin:0;">
                                <a class="btn" href="<?= public_url('pages/service.php?id=' . (int) $row['id']) ?>">جزئیات خدمت</a>
                            </p>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>
<?php public_footer_and_scripts(); ?>
