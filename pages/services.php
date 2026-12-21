<?php
// pages/services.php — فهرست خدمات قابل ارائه (بدون قیمت)
// قیمت‌ها از سایت عمومی حذف شده‌اند و فقط برای کاربران واردشده در pages/prices.php نمایش داده می‌شوند.

$PAGE = [
    'key'         => 'services',
    'path'        => 'pages/services.php',
    'title'       => 'خدمات قابل ارائه لابراتوار دیجیتال اگزولب',
    'description' => 'فهرست خدمات لابراتوار دیجیتال دندانسازی اگزولب: روکش زیرکونیا، لمینیت، اباتمنت، سرجیکال گاید، الاینر شفاف، نایت گارد و سایر خدمات CAD/CAM — همراه با توضیحات هر خدمت.',
    'keywords'    => 'خدمات لابراتوار دندانسازی, روکش زیرکونیا, لمینیت ای مکس, کاستوم اباتمنت, سرجیکال گاید, الاینر شفاف, نایت گارد, CAD CAM دندانپزشکی, اگزولب, EXOLAB',
    'h1'          => 'خدمات قابل ارائه',
    'lead'        => 'لابراتوار دیجیتال اگزولب خدمات طراحی و ساخت ترمیم‌های دندانی، ایمپلنت و ارتودنسی را با فناوری CAD/CAM ارائه می‌دهد. برای آشنایی با جزئیات هر خدمت، وارد صفحهٔ اختصاصی آن شوید.',
    'breadcrumb'  => 'خدمات قابل ارائه',
];
require __DIR__ . '/../includes/public_bootstrap.php';

$PAGE['title'] = 'خدمات قابل ارائه لابراتوار دیجیتال اگزولب | ' . SITE_NAME;

if (!function_exists('public_service_excerpt')) {
    function public_service_excerpt(string $text, int $len = 160): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)));
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $len ? mb_substr($text, 0, $len, 'UTF-8') . '…' : $text;
        }
        return strlen($text) > $len ? substr($text, 0, $len) . '…' : $text;
    }
}

$services = getPrices();

// گروه‌بندی خدمات بر اساس دسته (ترتیب نمایش همان ترتیب site_prices است)
$serviceGroups = [];
foreach ($services as $svc) {
    $cat = trim((string) ($svc['category'] ?? ''));
    if ($cat === '') $cat = 'سایر خدمات';
    if (!isset($serviceGroups[$cat])) $serviceGroups[$cat] = [];
    $serviceGroups[$cat][] = $svc;
}

$canonical = public_url('pages/services.php');
$itemList = [];
foreach (array_values($services) as $i => $svc) {
    $itemList[] = [
        '@type'    => 'ListItem',
        'position' => $i + 1,
        'name'     => (string) $svc['title'],
        'url'      => public_url('pages/service.php?id=' . (int) $svc['id']),
    ];
}
$PAGE['schema'] = [
    '@context' => 'https://schema.org',
    '@graph' => [
        public_breadcrumb_schema('خدمات قابل ارائه', $canonical),
        [
            '@type'           => 'CollectionPage',
            'name'            => $PAGE['h1'],
            'description'     => $PAGE['description'],
            'url'             => $canonical,
            'inLanguage'      => 'fa-IR',
            'mainEntity'      => [
                '@type'           => 'ItemList',
                'itemListElement' => $itemList,
            ],
        ],
    ],
];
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
                <span>خدمات قابل ارائه</span>
            </nav>
            <h1><?= htmlspecialchars($PAGE['h1']) ?></h1>
            <p style="max-width:820px; line-height:2; color:#334155;"><?= htmlspecialchars($PAGE['lead']) ?></p>

            <?php if (empty($services)): ?>
                <p class="empty">هنوز خدمتی برای نمایش ثبت نشده است.</p>
            <?php else: ?>
                <?php foreach ($serviceGroups as $catLabel => $groupServices): ?>
                    <div style="margin-top:30px;">
                        <h2 style="font-size:1.25rem; border-right:4px solid #f5c518; padding-right:10px;"><?= htmlspecialchars($catLabel) ?></h2>
                        <div class="grid" style="margin-top:14px;">
                            <?php foreach ($groupServices as $svc): ?>
                                <article class="card">
                                    <h3 style="margin-top:0;">
                                        <a href="<?= public_url('pages/service.php?id=' . (int) $svc['id']) ?>" style="color:inherit; text-decoration:none;">
                                            <?= htmlspecialchars((string) $svc['title']) ?>
                                        </a>
                                    </h3>
                                    <p style="line-height:1.9; color:#475569;">
                                        <?= htmlspecialchars(public_service_excerpt((string) ($svc['description'] ?? ''))) ?>
                                    </p>
                                    <p style="margin:0;">
                                        <a class="btn" href="<?= public_url('pages/service.php?id=' . (int) $svc['id']) ?>">جزئیات خدمت</a>
                                    </p>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <div style="margin-top:32px; padding:18px 20px; border-radius:12px; background:#f8fafc; border:1px solid #e2e8f0; line-height:2;">
                <strong>مشاهدهٔ قیمت خدمات:</strong>
                قیمت‌های به‌روز در سایت عمومی نمایش داده نمی‌شوند. برای مشاهدهٔ لیست قیمت،
                <a href="<?= public_url('panel/login.php') ?>?next=<?= rawurlencode('pages/prices.php') ?>">وارد پنل کاربری شوید</a>.
            </div>

            <div style="text-align:center; margin-top:26px;">
                <a class="btn" href="<?= public_url('index.php#contact') ?>">تماس و هماهنگی</a>
            </div>
        </div>
    </section>
</main>
<?php public_footer_and_scripts(); ?>
