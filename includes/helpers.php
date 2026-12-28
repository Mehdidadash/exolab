<?php

require_once __DIR__ . '/icons.php';

// لایهٔ ۱ و ۳: رجیستری انواع فاکتور + جدول مشترک آیتم‌ها.
// این دو فایل هیچ وابستگی سنگینی ندارند و توابعشان با function_exists محافظت شده‌اند،
// پس بارگذاریشان برای همهٔ صفحات بی‌خطر است و همه‌جا در دسترس خواهند بود.
require_once __DIR__ . '/invoice_types.php';
require_once __DIR__ . '/invoice_items_table.php';
// منطقِ مشترکِ تب‌های «نرخ اختصاصی» در prices.php (font/doctor/clinic/lab/branch)
require_once __DIR__ . '/price_tabs.php';

function toPersianDigits($input) {
    $numbers = ['0','1','2','3','4','5','6','7','8','9'];
    $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    return str_replace($numbers, $persian, $input);
}

function formatAmountToman($value) {
    $clean = preg_replace('/[^\d\.\-]/', '', (string) $value);
    if ($clean === '' || !is_numeric($clean)) {
        return htmlspecialchars((string) $value);
    }

    $formatted = number_format((float) round($clean), 0, '.', ',');
    $formatted = str_replace(',', '٬', $formatted);
    return toPersianDigits($formatted) . ' تومان';
}

/**
 * Integer string of a toman amount for use inside <input> value attributes.
 * Prices never need decimals, so "1000000.00" → "1000000".
 */
function formatTomanInput($value) {
    if ($value === '' || $value === null) return '';
    return number_format((float) $value, 0, '.', '');
}

/**
 * Read-only dental chart for the VIEW-CASE page: renders the standard 32-tooth
 * chart and highlights the teeth selected on the case (and bridge connectors).
 * $teeth uses the same format as the picker, e.g. "26,42_43_44_45" or "11,12".
 */
function renderTeethChart($teeth) {
    $arches = [
        'upper' => [['18','17','16','15','14','13','12','11'], ['21','22','23','24','25','26','27','28']],
        'lower' => [['48','47','46','45','44','43','42','41'], ['31','32','33','34','35','36','37','38']],
    ];

    $selected = [];
    $bridges = [];
    $raw = str_replace('،', ',', (string) $teeth);
    foreach (explode(',', $raw) as $group) {
        $group = trim($group);
        if ($group === '') continue;
        $parts = array_filter(array_map('trim', explode('_', $group)), fn($t) => $t !== '');
        foreach ($parts as $t) {
            $n = (int) $t;
            if ($n > 0) $selected[$n] = true;
        }
        for ($i = 0; $i < count($parts) - 1; $i++) {
            $a = (int) $parts[$i];
            $b = (int) $parts[$i + 1];
            if ($a > 0 && $b > 0) $bridges[min($a, $b) . '-' . max($a, $b)] = true;
        }
    }

    $toothHtml = function ($t) use ($selected) {
        $sel = isset($selected[(int) $t]);
        $bg = $sel ? '#06b6d4' : '#ffffff';
        $color = $sel ? '#ffffff' : '#334155';
        return '<span style="display:inline-flex;flex-direction:column;align-items:center;gap:2px;min-width:30px;">'
            . '<span style="width:26px;height:26px;border:1px solid #cbd5e1;border-radius:50%;background:' . $bg . ';color:' . $color
            . ';font-size:11px;font-weight:' . ($sel ? '700' : '400') . ';display:flex;align-items:center;justify-content:center;">' . $t . '</span>'
            . '<span style="font-size:9px;color:#475569;">' . $t . '</span>'
            . '</span>';
    };
    // اسپنِ اتصال (bridge key): مثل پیکرِ فرمِ کیس، دقیقاً هم‌مرکز با دایرهٔ دندان‌ها
    // (وسطِ ارتفاعِ دایرهٔ ۲۶px → top:5px) تا «اتصال» بین خودِ دندان‌ها دیده شود،
    // نه زیرِ شماره‌ها. چون position:absolute است، ارتفاعِ ردیف را تغییر نمی‌دهد.
    $bridgeHtml = function ($a, $b) use ($bridges) {
        $active = isset($bridges[min($a, $b) . '-' . max($a, $b)]);
        $bg = $active ? '#d97706' : '#ffffff';
        $bd = $active ? '#b45309' : '#94a3b8';
        return '<span class="ctc-bridge' . ($active ? ' is-active' : '') . '"'
            . ' style="border-color:' . $bd . ';background:' . $bg . ';"></span>';
    };
    $halfHtml = function ($quad) use ($toothHtml, $bridgeHtml) {
        $h = '';
        foreach ($quad as $i => $t) {
            $h .= $toothHtml($t);
            if ($i < count($quad) - 1) $h .= $bridgeHtml($t, $quad[$i + 1]);
        }
        return $h;
    };
    $archHtml = function ($quads) use ($halfHtml, $bridgeHtml) {
        $firstHalf = $halfHtml($quads[0]);
        // اتصال میان‌خط (سانترال‌ها: ۱۱–۲۱ و ۴۱–۳۱) مثل پیکرِ فرمِ کیس **داخلِ خطِ وسط**
        // قرار می‌گیرد (نه به‌عنوان فرزندِ نیم‌فک). همان راه‌حلِ .case-bridge-key--midline
        // خطِ وسط کوتاه و بالامرتب است و کلیدِ اتصال با top ثابت پایین‌ترش می‌نشیند،
        // پس روی خط نمی‌افتد و دقیقاً بین دو سانترال وسط می‌ماند.
        $crossKey = $bridgeHtml($quads[0][count($quads[0]) - 1], $quads[1][0]);
        return '<div class="ctc-row">'
            . '<div class="ctc-half">' . $firstHalf . '</div>'
            . '<div class="ctc-midline">' . $crossKey . '</div>'
            . '<div class="ctc-half">' . $halfHtml($quads[1]) . '</div>'
            . '</div>';
    };

    return '<div class="case-teeth-chart">'
        . '<div class="ctc-arch-label">فک بالا</div>'
        . $archHtml($arches['upper'])
        . '<div class="ctc-arch-label">فک پایین</div>'
        . $archHtml($arches['lower'])
        . '</div>';
}

function normalizePersianDigits($input) {
    $numbers = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    $latin = ['0','1','2','3','4','5','6','7','8','9'];
    return str_replace($numbers, $latin, trim($input));
}

function parseDateInput($input) {
    $value = normalizePersianDigits($input);
    if ($value === '') {
        return '';
    }

    $value = str_replace(['.', '\\', '-', ' '], '/', $value);
    if (!preg_match('/^\d{4}\/\d{1,2}\/\d{1,2}$/', $value)) {
        return '';
    }

    [$year, $month, $day] = explode('/', $value);
    if ((int) $year >= 1300 && (int) $year <= 1500) {
        try {
            $jalali = \Morilog\Jalali\Jalalian::fromFormat('Y/m/d', $value);
            return $jalali->toCarbon()->toDateString();
        } catch (Throwable $e) {
            return '';
        }
    }

    try {
        $date = new DateTime($value);
        return $date->format('Y-m-d');
    } catch (Throwable $e) {
        return '';
    }
}

function toJalaliDate($gregorianDate) {
    if (empty($gregorianDate)) return '';
    try {
        $date = new DateTime($gregorianDate);
        $jalaliDate = \Morilog\Jalali\Jalalian::fromDateTime($date);
        return $jalaliDate->format('Y/m/d');
    } catch (\Throwable $e) {
        return $gregorianDate;
    }
}

/**
 * Convert Persian (Farsi) text to a readable Latin transliteration.
 * Used e.g. for ZIP file names so Persian patient names become Latin.
 * Example: "محمد حسینی" => "Mohammad Hosseini".
 *
 * Strategy (much better than pure letter-by-letter rules):
 *   1) Split into words and check a curated dictionary of common Iranian
 *      first/last names — these give the standard correct spellings
 *      ("حسینی" → "Hosseini", not "haseyni"; "محمد" → "Mohammad", not "mahamad").
 *   2) Unknown words fall back to an improved rule-based transliteration.
 * Persian omits most short vowels, so arbitrary names are still best-effort.
 */
function persian_to_finglish($text) {
    static $names = [
        // ── نام‌های کوچک ──
        'محمد' => 'Mohammad', 'محمدرضا' => 'Mohammadreza', 'محمدحسین' => 'Mohammadhossein',
        'محمدعلی' => 'Mohammadali', 'محمدامین' => 'Mohammadamin', 'علی' => 'Ali',
        'علیرضا' => 'Alireza', 'رضا' => 'Reza', 'حسین' => 'Hossein', 'حسن' => 'Hassan',
        'مهدی' => 'Mehdi', 'امیر' => 'Amir', 'امیرحسین' => 'Amirhossein', 'امیرعلی' => 'Amirali',
        'امیرمحمد' => 'Amirmohammad', 'سید' => 'Seyed', 'سعید' => 'Saeid', 'علی‌اکبر' => 'Aliakbar',
        'مرتضی' => 'Morteza', 'مجتبی' => 'Mojtaba', 'مصطفی' => 'Mostafa', 'احمد' => 'Ahmad',
        'حمید' => 'Hamid', 'حمیدرضا' => 'Hamidreza', 'کاظم' => 'Kazem', 'قاسم' => 'Ghasem',
        'عباس' => 'Abbas', 'ناصر' => 'Naser', 'داوود' => 'Davoud', 'حبیب' => 'Habib',
        'رحیم' => 'Rahim', 'کریم' => 'Karim', 'جواد' => 'Javad', 'محسن' => 'Mohsen',
        'فرهاد' => 'Farhad', 'بهرام' => 'Bahram', 'بابک' => 'Babak', 'کامران' => 'Kamran',
        'کیوان' => 'Keyvan', 'امید' => 'Omid', 'آرمان' => 'Arman', 'آرش' => 'Arash',
        'پیمان' => 'Peyman', 'شاهین' => 'Shahin', 'شهاب' => 'Shahab', 'روزبه' => 'Rouzbeh',
        'سیامک' => 'Siamak', 'سهراب' => 'Sohrab', 'سروش' => 'Soroush', 'میلاد' => 'Milad',
        'پارسا' => 'Parsa', 'ایلیا' => 'Ilya', 'آریا' => 'Arya', 'باران' => 'Baran',
        'فاطمه' => 'Fatemeh', 'زهرا' => 'Zahra', 'مریم' => 'Maryam', 'محدثه' => 'Mohaddeseh',
        'معصومه' => 'Masoumeh', 'رقیه' => 'Roghayeh', 'صدیقه' => 'Sedigheh', 'خدیجه' => 'Khadijeh',
        'نرگس' => 'Narges', 'لیلا' => 'Leila', 'سارا' => 'Sara', 'نگار' => 'Negar',
        'شیما' => 'Shima', 'شیدا' => 'Sheida', 'نسیم' => 'Nasim', 'الهام' => 'Elham',
        'مرجان' => 'Marjan', 'مهسا' => 'Mahsa', 'مینا' => 'Mina', 'نازنین' => 'Nazanin',
        'پریسا' => 'Parisa', 'سمیرا' => 'Samira', 'رویا' => 'Roya', 'شیرین' => 'Shirin',
        'آتنا' => 'Athena', 'هانیه' => 'Haniyeh', 'فائزه' => 'Faezeh', 'زینب' => 'Zeynab',
        'طاهره' => 'Tahereh', 'سمیه' => 'Somayeh', 'حمیده' => 'Hamideh', 'آزاده' => 'Azadeh',
        'مرضیه' => 'Marziyeh', 'محبوبه' => 'Mahboobeh', 'فریبا' => 'Fariba', 'فرشته' => 'Fereshteh',
        'مهین' => 'Mahin', 'پروین' => 'Parvin', 'اکرم' => 'Akram', 'اعظم' => 'Azam',
        'بتول' => 'Batoul', 'فرزانه' => 'Farzaneh', 'سمانه' => 'Samaneh', 'مونا' => 'Mona',
        'دنیا' => 'Donya', 'سحر' => 'Sahar', 'یاسمن' => 'Yasaman',
        // ── نام خانوادگی ──
        'حسینی' => 'Hosseini', 'حسینیان' => 'Hosseinian', 'محمدی' => 'Mohammadi',
        'محمدیان' => 'Mohammadian', 'رضایی' => 'Rezaei', 'رضوی' => 'Razavi',
        'احمدی' => 'Ahmadi', 'قاسمی' => 'Ghasemi', 'کاظمی' => 'Kazemi', 'موسوی' => 'Mousavi',
        'حیدری' => 'Heydari', 'نوری' => 'Nouri', 'کریمی' => 'Karimi', 'عباسی' => 'Abbasi',
        'جعفری' => 'Jafari', 'اکبری' => 'Akbari', 'صادقی' => 'Sadeghi', 'قربانی' => 'Ghorbani',
        'محمدزاده' => 'Mohammadzadeh', 'حسین‌زاده' => 'Hosseinzadeh', 'زاده' => 'Zadeh',
        'نادری' => 'Naderi', 'کمالی' => 'Kamali', 'شفیعی' => 'Shafiei', 'صالحی' => 'Salehi',
        'عباس‌نژاد' => 'Abbasnejad', 'نژاد' => 'Nejad', 'پور' => 'Pour', 'مقدم' => 'Moghaddam',
        'تقوی' => 'Taghavi', 'روحانی' => 'Rouhani', 'سلیمانی' => 'Soleimani',
        'مرادی' => 'Moradi', 'محمدپور' => 'Mohammadpour', 'رحیمی' => 'Rahimi',
        'یزدانی' => 'Yazdani', 'میرزایی' => 'Mirzaei', 'صادق‌زاده' => 'Sadeghzadeh',
        'امینی' => 'Amini', 'بابایی' => 'Babaei', 'جهانی' => 'Jahani', 'شفیع‌زاده' => 'Shafiezadeh',
        'غفاری' => 'Ghaffari', 'فلاحی' => 'Falahi', 'قلی‌زاده' => 'Gholizadeh',
        'طاهری' => 'Taheri', 'مظاهری' => 'Mazaheri', 'صفری' => 'Safari', 'کوهی' => 'Kouhi',
        'رستمی' => 'Rostami', 'صمدی' => 'Samadi', 'زارعی' => 'Zarei', 'مهدوی' => 'Mahdavi',
        'دبیری' => 'Dabiri', 'شریفی' => 'Sharifi', 'بهرامی' => 'Bahrami', 'فرجی' => 'Faraji',
        'نجفی' => 'Najafi', 'هاشمی' => 'Hashemi', 'حاجی' => 'Haji', 'پناهی' => 'Panahi',
        'خدایی' => 'Khodaei', 'علی‌پور' => 'Alipour', 'حسین‌پور' => 'Hosseinpour',
        'قنبری' => 'Ghanbari', 'سلطانی' => 'Soltani', 'عظیمی' => 'Azimi', 'گودرزی' => 'Goudarzi',
        'کیانی' => 'Kiani', 'مجیدی' => 'Majidi', 'یوسفی' => 'Yousefi', 'رحمانی' => 'Rahmani',
        'شاه‌حسینی' => 'Shahhosseini', 'ترکاشوند' => 'Torkashvand', 'رحمتی' => 'Rahmati',
        'مومنی' => 'Momeni', 'براتی' => 'Barati', 'معصومی' => 'Masoumi', 'داودی' => 'Davoudi',
        'شمس' => 'Shams', 'علیزاده' => 'Alizadeh', 'خلیلی' => 'Khalili', 'مصطفوی' => 'Mostafavi',
        'یعقوبی' => 'Yaghoubi', 'صفرزاده' => 'Safarzadeh', 'بهاری' => 'Bahari',
        'گل‌محمدی' => 'Golmohammadi', 'عظیم‌زاده' => 'Azimzadeh', 'ملکی' => 'Maleki',
        'قاسم‌پور' => 'Ghasempour', 'کرمی' => 'Karami', 'حقیقی' => 'Haghighi', 'فتحی' => 'Fathi',
        'باقری' => 'Bagheri', 'خسروی' => 'Khosravi', 'پورمند' => 'Pourmand', 'نجاری' => 'Najjari',
        'مظفری' => 'Mozaffari', 'شجاعی' => 'Shojaei', 'همتی' => 'Hemmati', 'رئیسی' => 'Raeisi',
        'جمشیدی' => 'Jamshidi', 'نعمتی' => 'Nematy', 'کبیری' => 'Kabiri', 'ایزدی' => 'Izadi',
        'پورمحمدی' => 'Pourmohammadi', 'آرزوبخش' => 'Arzoubakhsh', 'میرجوادی' => 'Mirjavadi',
        'یگانه' => 'Yeganeh', 'ساجدی' => 'Sajedi', 'خطیب' => 'Khatib', 'شیخی' => 'Sheikhi',
        'حسینی‌نژاد' => 'Hosseininejad',
        // ── کلمات متداول ──
        'خانم' => 'Khanom', 'خانوم' => 'Khanom', 'آقای' => 'Aghay', 'بیمار' => 'Bimar',
    ];
    // حذف نشانه‌ها و نیم‌فاصله
    $text = trim((string) $text);
    $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}\x{200C}]/u', '', $text);

    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $outParts = [];
    foreach ($words as $w) {
        if (isset($names[$w])) {
            $outParts[] = $names[$w];
            continue;
        }
        $outParts[] = ucfirst(persian_word_to_finglish_fallback($w));
    }
    return implode(' ', $outParts);
}

/** Improved rule-based fallback for a single Persian word (بدون فاصله). */
function persian_word_to_finglish_fallback(string $word): string {
    $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
    $out = '';
    $lastVowel = true;
    $wordStart = true;
    $vowelLetters = ['ا', 'آ', 'و', 'ی'];
    $consonantMap = [
        'ب' => 'b', 'پ' => 'p', 'ت' => 't', 'ث' => 's', 'ج' => 'j', 'چ' => 'ch', 'ح' => 'h',
        'خ' => 'kh', 'د' => 'd', 'ذ' => 'z', 'ر' => 'r', 'ز' => 'z', 'ژ' => 'zh', 'س' => 's',
        'ش' => 'sh', 'ص' => 's', 'ض' => 'z', 'ط' => 't', 'ظ' => 'z', 'غ' => 'gh', 'ف' => 'f',
        'ق' => 'gh', 'ک' => 'k', 'گ' => 'g', 'ل' => 'l', 'م' => 'm', 'ن' => 'n', 'ه' => 'h',
        'و' => 'v', 'ی' => 'y',
    ];
    $vowelMap = ['ا' => 'a', 'آ' => 'a', 'ء' => '', 'ة' => 'h'];
    foreach ($chars as $i => $ch) {
        $next = $chars[$i + 1] ?? '';
        $prev = $chars[$i - 1] ?? '';
        if ($ch === 'ع') {
            if ($wordStart) {
                $out .= 'a';
                $lastVowel = true;
            } else {
                $lastVowel = true;
            }
            $wordStart = false;
            continue;
        }
        if ($ch === 'و') {
            if ($wordStart || in_array($next, $vowelLetters, true)) {
                $seg = 'v';
                $isV = false;
            } else {
                $seg = 'ou';
                $isV = true;
            }
        } elseif ($ch === 'ی') {
            if ($wordStart || in_array($next, $vowelLetters, true)) {
                $seg = 'y';
                $isV = false;
            } elseif ($prev !== '' && !in_array($prev, $vowelLetters, true) && $next !== '' && !in_array($next, $vowelLetters, true)) {
                $seg = 'ey';
                $isV = true;
            } else {
                $seg = 'i';
                $isV = true;
            }
        } elseif (isset($vowelMap[$ch])) {
            $seg = $vowelMap[$ch];
            $isV = true;
        } elseif (isset($consonantMap[$ch])) {
            $seg = $consonantMap[$ch];
            $isV = false;
        } else {
            $out .= $ch;
            $lastVowel = true;
            $wordStart = true;
            continue;
        }
        if (!$isV && !$lastVowel && $out !== '') {
            $out .= 'a';
        }
        $out .= $seg;
        $lastVowel = $isV;
        $wordStart = false;
    }
    return $out;
}

function toJalaliDateFormatted($gregorianDate) {
    if (empty($gregorianDate)) return '';
    try {
        $date = new DateTime($gregorianDate);
        $jalaliDate = \Morilog\Jalali\Jalalian::fromDateTime($date);
        return toPersianDigits($jalaliDate->format('Y/m/d'));
    } catch (\Throwable $e) {
        return $gregorianDate;
    }
}

/**
 * تاریخ شمسی با ارقام لاتین و خط تیره برای نام فایل (مثلاً: 1405-06-20).
 */
function jalaliDateForFilename($gregorianDate): string {
    if (empty($gregorianDate)) return '';
    try {
        $date = new DateTime($gregorianDate);
        return \Morilog\Jalali\Jalalian::fromDateTime($date)->format('Y-m-d');
    } catch (\Throwable $e) {
        return (string) $gregorianDate;
    }
}

/**
 * دسته‌های مجازِ خدمت — همه‌جا یکسان (فرم قیمت، جدول قیمت‌ها، لیست قیمت PDF).
 *   دندانپزشکان = خدماتِ اصلیِ مطب/کلینیک
 *   همکاری      = خدماتی که برای لابراتوارهای همکار انجام می‌شود
 *   عمومی       = خدمات عمومی/سایر
 *   مشترک       = بین دندانپزشک و همکار مشترک است
 */
function serviceCategories(): array {
    return ['دندانپزشکان', 'همکاری', 'عمومی', 'مشترک'];
}

/**
 * نگاشتِ دسته‌های قدیمی/آزاد به دسته‌های مجاز.
 * (قبلاً دسته متنِ آزاد بود: «پزشکان»، «همکار»، ... → اکنون فقط چهار مقدارِ بالا.)
 * مقدارِ ناشناخته/خالی → «عمومی».
 */
function normalizeServiceCategory(?string $category): string {
    $c = trim((string) $category);
    if ($c === '') return 'عمومی';
    $map = [
        'پزشکان'      => 'دندانپزشکان',
        'پزشک'        => 'دندانپزشکان',
        'دندانپزشک'  => 'دندانپزشکان',
        'همکار'       => 'همکاری',
        'عمومی'       => 'عمومی',
        'مشترک'       => 'مشترک',
        'دندانپزشکان' => 'دندانپزشکان',
        'همکاری'      => 'همکاری',
    ];
    return $map[$c] ?? 'عمومی';
}

/**
 * رنگ‌های استاندارد سایه (VITA/Bleach). فقط همین‌ها در فرم کیس قابل انتخاب‌اند؛
 * سایه‌های غیراستاندارد (مثل نوریتاکه NW0/NW0.5) باید در «توضیحات» نوشته شوند.
 */
function caseShadeOptions(): array {
    return [
        'A1'   => '#d7cdc1', 'A2'   => '#d5c8b8', 'A3'   => '#d1bea9',
        'A3.5' => '#ccb499', 'A4'   => '#c7aa89',
        'B1'   => '#dad4c3', 'B2'   => '#d8d1ba', 'B3'   => '#cec29c', 'B4' => '#cebf92',
        'C1'   => '#cac5be', 'C2'   => '#c9c3ba', 'C3'   => '#b9afa2', 'C4' => '#b4a897',
        'D2'   => '#d1c5bd', 'D3'   => '#c8b8ac', 'D4'   => '#cdbdb1',
        '0M1'  => '#e8e6e3', '0M2'  => '#e1dfdb', '0M3'  => '#dbd8d1', '0M4' => '#d8d2ca',
        'BL1'  => '#f0f0ef', 'BL2'  => '#eae9e6', 'BL3'  => '#e3e1de', 'BL4' => '#dddad5',
    ];
}

/** رنگ مربوط به یک کد سایه (یا رشتهٔ خالی اگر استاندارد نباشد). */
function caseShadeColor(?string $code): string {
    if ($code === null || trim($code) === '') return '';
    $opts = caseShadeOptions();
    return $opts[strtoupper(trim($code))] ?? '';
}

/**
 * گروه‌های رنگ سایه — هر گروه یک ردیف جداگانه در فرم (A / B / C / D / 0M / BL).
 */
function caseShadeGroups(): array {
    $all = caseShadeOptions();
    $order = [
        'A'  => ['A1', 'A2', 'A3', 'A3.5', 'A4'],
        'B'  => ['B1', 'B2', 'B3', 'B4'],
        'C'  => ['C1', 'C2', 'C3', 'C4'],
        'D'  => ['D2', 'D3', 'D4'],
        '0M' => ['0M1', '0M2', '0M3', '0M4'],
        'BL' => ['BL1', 'BL2', 'BL3', 'BL4'],
    ];
    $groups = [];
    foreach ($order as $name => $codes) {
        $row = [];
        foreach ($codes as $c) {
            if (isset($all[$c])) $row[$c] = $all[$c];
        }
        if ($row) $groups[$name] = $row;
    }
    return $groups;
}

/**
 * Human-readable file size (e.g. "۱.۲ مگابایت").
 */
function formatFileSize($bytes): string {
    $bytes = (int) $bytes;
    if ($bytes >= 1073741824) return toPersianDigits(round($bytes / 1073741824, 1)) . ' گیگابایت';
    if ($bytes >= 1048576)   return toPersianDigits(round($bytes / 1048576, 1)) . ' مگابایت';
    if ($bytes >= 1024)      return toPersianDigits(round($bytes / 1024, 1)) . ' کیلوبایت';
    return toPersianDigits((string) $bytes) . ' بایت';
}

/**
 * محدودیت‌های آپلود بر اساس تنظیمات PHP (به بایت / تعداد).
 * برای نمایش به کاربر و بررسی قبل از ارسال استفاده می‌شود.
 */
function uploadLimits(): array {
    $toBytes = function ($v): int {
        $v = trim((string) $v);
        if ($v === '' || $v === '-1') return 0;   // ۰ = بدون محدودیت
        $unit = strtolower(substr($v, -1));
        $num = (float) $v;
        if ($unit === 'g') $num *= 1073741824;
        elseif ($unit === 'm') $num *= 1048576;
        elseif ($unit === 'k') $num *= 1024;
        return (int) $num;
    };
    return [
        'max_file'  => $toBytes(ini_get('upload_max_filesize')),
        'post_max'  => $toBytes(ini_get('post_max_size')),
        'max_files' => (int) (ini_get('max_file_uploads') ?: 20),
    ];
}

/**
 * سقف تعداد فایل‌هایی که کاربر می‌تواند در یک «آپلود پوشه» انتخاب کند.
 * (هم در JS برای هشدار زودهنگام و هم در سرور برای رد کردن استفاده می‌شود.)
 */
function uploadFolderMaxFiles(): int {
    return 300;
}

/**
 * پاک‌سازی «مسیر نسبیِ» فایل داخل پوشهٔ آپلودشده.
 *
 * ورودی نمونه:  'اسکن فک بالا/تصاویر/a.png'   یا   'folder\\sub\\b.stl'
 * خروجی: مسیری با جداکنندهٔ '/'، بدون بک‌اسلش، بدون «.» و «..»، بدون بخش خالی،
 * بدون کاراکتر کنترلی، بدون اسلش ابتدایی/انتهایی — یا null اگر مسیر بی‌اعتبار باشد.
 *
 * نکته: فقط برای «نمایش و گروه‌بندی» استفاده می‌شود؛ فایل‌ها همیشه با نام
 * تصادفیِ تخت روی سرور ذخیره می‌شوند، پس این مسیر هرگز به فایل‌سیستم نمی‌رسد.
 */
function sanitizeRelPath(?string $path, int $maxLen = 480): ?string {
    $path = (string) $path;
    if ($path === '') {
        return null;
    }
    // جداکننده‌ها → '/'
    $path = str_replace(['\\', "\0"], ['/', ''], $path);
    $path = str_replace("\r", '', $path);
    $parts = [];
    foreach (explode('/', $path) as $seg) {
        $seg = trim($seg);
        // حذف کاراکترهای کنترلی و اسلش‌های تکراری/تهی
        $seg = preg_replace('/[\x00-\x1F\x7F]+/u', '', $seg);
        $seg = trim((string) $seg, " \t.");
        if ($seg === '' || $seg === '.' || $seg === '..') {
            continue;
        }
        // جلوگیری از پیشوندهای خطرناک ویندوزی (C: و …)
        $seg = str_replace(':', '_', $seg);
        if (mb_strlen($seg) > 120) {
            $seg = mb_substr($seg, 0, 120);
        }
        $parts[] = $seg;
    }
    if (empty($parts)) {
        return null;
    }
    $rel = implode('/', $parts);
    if (mb_strlen($rel) > $maxLen) {
        $rel = mb_substr($rel, 0, $maxLen);
    }
    return $rel;
}

/**
 * «پوشهٔ ریشه» یک مسیر نسبی (اولین بخش) و «بقیهٔ مسیر».
 * برای ساختِ درخت در نمایش فایل‌ها استفاده می‌شود.
 * خروجی: ['root' => 'اسکن فک بالا', 'rest' => 'تصاویر/a.png'] یا null.
 */
/**
 * کلید پوشهٔ منطقی یک فایل از روی rel_path (برای یکتاسازی نام نمایشی در همان پوشه).
 * null/خالی → ریشهٔ کیس؛ «پوشه/فایل.stl» → «پوشه»؛ مسیر تک‌بخشی → خودِ پوشه.
 */
function caseFileFolderScope(?string $relPath): string {
    $rel = sanitizeRelPath($relPath);
    if ($rel === null || $rel === '') return '';
    if (strpos($rel, '/') !== false) {
        $dir = dirname($rel);
        return ($dir === '.' || $dir === '/') ? '' : trim($dir, '/');
    }
    return $rel;
}

/** نام پوشهٔ فیزیکی امن برای ذخیره روی دیسک (بر اساس مسیر منطقی؛ مسیرهای خیلی بلند → هش). */
function caseUploadPhysicalDirFromPath(?string $dirPath): string {
    $dir = sanitizeRelPath($dirPath);
    if ($dir === null || $dir === '') return '';
    $dir = trim(str_replace('\\', '/', $dir), '/');
    if ($dir === '') return '';
    if (mb_strlen($dir) > 120) {
        return 'd_' . substr(sha1($dir), 0, 24);
    }
    return $dir;
}

/** زیرپوشهٔ فیزیکی یک فایل از روی rel_path (بدون نام فایل). */
function caseFilePhysicalDir(?string $relPath): string {
    $rel = sanitizeRelPath($relPath);
    if ($rel === null || $rel === '') return '';
    if (strpos($rel, '/') !== false) {
        $dir = dirname($rel);
        return ($dir === '.' || $dir === '/') ? '' : caseUploadPhysicalDirFromPath($dir);
    }
    return caseUploadPhysicalDirFromPath($rel);
}

/** نام ذخیره‌سازیِ نسبی (نسبت به پوشهٔ کیس/کاربر) شامل زیرپوشهٔ فیزیکی + نام ذخیره‌شده. */
function storeNameInFolder(?string $relPath, string $safeStoredName): string {
    $phys = caseFilePhysicalDir($relPath);
    return ($phys !== '' ? $phys . '/' : '') . $safeStoredName;
}

/** ساخت پوشهٔ فیزیکیِ مقصد برای فایل کیس (نسبت به uploads) و برگرداندن مسیر کامل. */
function ensureCaseFileFolderDir(int $caseId, ?string $relPath): string {
    if ($caseId <= 0) return '';
    $phys = caseFilePhysicalDir($relPath);
    if ($phys === '') return '';
    return ensure_uploads_dir('cases/' . $caseId . '/' . $phys);
}

/** ساخت پوشهٔ فیزیکیِ مقصد برای آپلود کتابخانه (نسبت به uploads/user). */
function ensureUserUploadFolderDir(?string $relPath): string {
    $phys = caseFilePhysicalDir($relPath);
    if ($phys === '') return '';
    return ensure_uploads_dir('user/' . $phys);
}

/** پاک‌کردن پوشه‌های خالی از یک مسیر به بالا تا stopDir (بی‌صدا). */
function cleanupEmptyUploadDirs(string $dir, string $stopDir): void {
    $stop = rtrim(str_replace('\\', '/', $stopDir), '/');
    $cur  = rtrim(str_replace('\\', '/', $dir), '/');
    if ($stop === '' || $cur === '') return;
    $guard = 0;
    while ($guard++ < 30 && $cur !== '' && $cur !== $stop && strpos($cur, $stop . '/') === 0) {
        if (!@rmdir($cur)) break;
        $parent = str_replace('\\', '/', dirname($cur));
        if ($parent === $cur) break;
        $cur = rtrim($parent, '/');
    }
}

function relPathRoot(?string $relPath): ?array {
    $rel = sanitizeRelPath($relPath);
    if ($rel === null) {
        return null;
    }
    $pos = strpos($rel, '/');
    if ($pos === false) {
        return ['root' => $rel, 'rest' => ''];
    }
    return ['root' => substr($rel, 0, $pos), 'rest' => substr($rel, $pos + 1)];
}

/**
 * آیا این فایل «عضو یک پوشهٔ آپلودشده» است؟ (یعنی rel_path دارد و حداقل دو بخش)
 * فایل‌های تکی و بایگانی‌های ZIP ساخته‌شده از پوشه، عضوِ درخت محسوب نمی‌شوند.
 *
 * ⚠️ استثنا: اگر کاربر با فیلد «پوشه» در فرم آپلود، پوشهٔ جدیدی ساخته باشد
 * (مثلاً «عکس‌ها») و فقط یک فایل داخلش ریخته باشد، rel_path آن تک‌بخشی است اما
 * باید هم‌چنان داخل پوشه نمایش داده شود. پس تشخیص «عضویت در پوشه» را از روی
 * فلگِ جداگانه می‌گیریم، نه فقط تعداد بخش‌ها.
 */
function isFolderUploadFile(?string $relPath, bool $inUserFolder = false): bool {
    $rel = sanitizeRelPath($relPath);
    if ($rel === null) {
        return false;
    }
    return $inUserFolder || strpos($rel, '/') !== false;
}

/**
 * پیشوندِ نام فایل برای «فایل‌های داخل پوشهٔ طراحی نهایی»:
 *   {شماره کیس}_{سایه}_{نام بیمار}_{شماره قبض}
 * (به‌صورت خودکار هنگام آپلود به ابتدای نام هر فایلِ داخل پوشه اضافه می‌شود.)
 * اگر هیچ جزئی معتبری نباشد، رشتهٔ خالی برمی‌گردد (یعنی نام‌گذاری انجام نشود).
 *
 * @param array       $caseRow ردیف کیس (id, patient_name, shade, receipt_number)
 * @param string|null $suffix  جزء اختیاری که بعد از شمارهٔ قبض و پیش از نام اصلی می‌آید
 */
function caseFileNamingPrefix(array $caseRow, ?string $suffix = null): string {
    $caseId  = trim((string) ($caseRow['id'] ?? ''));
    $shade   = trim((string) ($caseRow['shade'] ?? ''));
    // نام بیمار: فینگلیش، فاصله → '-' (چون داخل نام فایل و لینک دانلود استفاده می‌شود)
    $patient = trim((string) persian_to_finglish($caseRow['patient_name'] ?? ''));
    $patient = trim((string) preg_replace('/\s+/u', '-', $patient), '-');
    $receipt = trim((string) ($caseRow['receipt_number'] ?? ''));

    $parts = array_filter([$caseId, $shade, $patient, $receipt], fn($p) => $p !== '');
    if ($suffix !== null && $suffix !== '') {
        $parts[] = $suffix;
    }
    if (empty($parts)) {
        return '';
    }
    $prefix = implode('_', $parts);
    // پاکسازی نهایی: فقط کاراکترهای امنِ نام فایل
    $prefix = (string) preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '-', $prefix);
    $prefix = (string) preg_replace('/-{2,}/', '-', $prefix);
    return trim($prefix, " _-.");
}

/**
 * آیا این نامِ پوشه، خروجیِ خودکارِ دستگاه اسکن است؟
 * نمونه‌های واقعی: «P2026-11-04_200301-alikhani-man-man»، «20261104_200301»،
 * «2026-11-04_20-03-01». این‌ها را در نامِ فایلِ ZIP نمی‌آوریم (خواستهٔ کاربر: نامِ کوتاه‌تر).
 */
function caseIsMachineFolderName(string $name): bool
{    $n = trim($name);
    if ($n === '') {
        return false;
    }
    // P2026-11-04_200301-...  یا  2026-11-04_200301
    if (preg_match('/^P?\s*\d{4}-\d{2}-\d{2}[_\-T ]\d{2}[:\-]?\d{2}/i', $n)) {
        return true;
    }
    // 20261104_200301
    if (preg_match('/^\d{8}[_\-]\d{4,6}/', $n)) {
        return true;
    }
    // P20261104200301
    if (preg_match('/^P\d{8,}$/i', $n)) {
        return true;
    }
    return false;
}

/**
 * کوتاه‌کردنِ یک برچسب در نامِ فایل — بدون بریدنِ وسطِ کلمه (کلمات با «-» جدا شده‌اند)
 * و بدون حذفِ همهٔ برچسب وقتی بریدن نتیجه‌یخیلی کوتاه می‌دهد.
 */
function caseShortenLabel(string $value, int $max = 20): string
{
    $value = trim($value);
    if ($max < 4 || mb_strlen($value) <= $max) {
        return $value;
    }
    $cut = mb_substr($value, 0, $max);
    // اگر کاراکترِ بعدی ادامهٔ همان کلمه است، تا آخرین «-» عقب برو
    $next = mb_substr($value, $max, 1);
    if ($next !== '' && $next !== '-' && strpos($cut, '-') !== false) {
        $pos = strrpos($cut, '-');
        if ($pos !== false && $pos >= 6) {
            $cut = substr($cut, 0, $pos);
        }
    }
    $cut = trim($cut, " -_.");
    return $cut !== '' ? $cut : trim(mb_substr($value, 0, $max), " -_.");
}

/**
 * نامِ پایهٔ فایل‌های ZIP دانلود — خوانا و شاملِ شمارهٔ کیس:
 *   {شماره کیس}_{نام بیمار (فینگلیش)}_{سایه}_{دندان}[_{نام پوشه}]
 *
 * مثال: `1481_KarimPoor_BL1_44` یا `1481_KarimPoor_BL1_44_اسکن-فک-بالا`
 *
 * چرا: قبلاً ZIPِ «دانلود پوشه» به نامِ خودِ پوشهٔ آپلودی ذخیره می‌شد؛ اگر آن پوشه
 * خروجیِ دستگاه اسکن بود (مثل `P2026-10-29_143404-karimpour-rabiei-rabiei`) هیچ
 * نشانی از شمارهٔ کیس و نام بیمار در نامِ فایل نبود و طراح نمی‌توانست کارها را
 * از هم تشخیص دهد.
 *
 * کوتاه‌سازی (خواستهٔ کاربر ۲۰۲۶-۱۱-۰۸):
 *   • اگر نامِ پوشه خروجیِ ماشینیِ دستگاه اسکن باشد، **حذف** می‌شود.
 *   • نام پوشه حداکثر ۲۰ و نام بیمار حداکثر ۲۴ کاراکتر (بدون بریدن وسطِ کلمهٔ جدا‌شده با «-»).
 *
 * @param int         $caseId     شناسهٔ کیس
 * @param string|null $folderName نام پوشه (اختیاری — برای ZIPهای تک‌پوشه‌ای)
 */
function caseDownloadBaseName(int $caseId, ?string $folderName = null): string
{
    if ($caseId <= 0) {
        return 'case';
    }
    // کشِ ردیف کیس (در یک درخواست چند بار برای شعبه‌های مختلف صدا زده می‌شود)
    static $caseCache = [];
    if (!array_key_exists($caseId, $caseCache)) {
        $caseCache[$caseId] = [];
        try {
            $st = db()->prepare('SELECT id, patient_name, shade, teeth FROM cases WHERE id = ? LIMIT 1');
            $st->execute([$caseId]);
            $caseCache[$caseId] = $st->fetch() ?: [];
        } catch (Throwable $e) {
            $caseCache[$caseId] = [];
        }
    }
    $row = $caseCache[$caseId];

    $patient = '';
    if (function_exists('persian_to_finglish')) {
        $patient = trim((string) persian_to_finglish((string) ($row['patient_name'] ?? '')));
    }
    $patient = trim((string) preg_replace('/\s+/u', '-', $patient), '-');
    // کوتاه‌سازیِ نامِ بیمار (بدون بریدن وسطِ بخشِ جداشده با «-»)
    $patient = caseShortenLabel($patient, 24);

    $shade = trim((string) ($row['shade'] ?? ''));

    // دندان‌ها: «26,42_43_44» → همان‌طور می‌ماند؛ فقط فاصله‌ها خط تیره می‌شوند.
    // ⚠️ «_» = دندان‌های چسبیده (بریج) و «,» = جدا — این دو نباید به هم تبدیل شوند
    //    (قبلاً هر دو به «-» تبدیل می‌شدند و اطلاعاتِ چسبیده/جدا از نام فایل حذف می‌شد).
    $teeth = trim((string) ($row['teeth'] ?? ''));
    if ($teeth !== '') {
        $teeth = str_replace(['،', ';'], ',', $teeth);
        $teeth = (string) preg_replace('/\s*,\s*/u', ',', $teeth);   // فاصله‌های اطراف ویرگول
        $teeth = (string) preg_replace('/\s*_\s*/u', '_', $teeth);   // فاصله‌های اطراف آندرلاین
        $teeth = (string) preg_replace('/\s+/u', '-', $teeth);       // فاصله → خط تیره
        $teeth = trim($teeth, '-,_.');
    }

    $folder = trim((string) $folderName);
    $folder = (string) preg_replace('/\s+/u', '-', $folder);
    // نامِ ماشینیِ دستگاه اسکن → در نامِ ZIP نمی‌آید (نام کوتاه‌تر و خوانا‌تر)
    if ($folder !== '' && caseIsMachineFolderName($folder)) {
        $folder = '';
    }
    // پوشه‌ای که خودش با «شماره کیس_» شروع می‌شود (خروجیِ قاعدهٔ قبلیِ نام‌گذاری) تکراری است
    if ($folder !== '' && preg_match('/^' . $caseId . '[_-]/', $folder)) {
        $folder = '';
    }
    $folder = trim($folder, '-_.');
    $folder = caseShortenLabel($folder, 20);

    $parts = array_filter(
        [(string) $caseId, $patient, $shade, $teeth, $folder],
        fn($p) => $p !== ''
    );

    $base = implode('_', $parts);
    // فقط کاراکترهای امنِ نام فایل
    $base = (string) preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '_', $base);
    $base = (string) preg_replace('/_+/', '_', $base);
    $base = trim($base, " _.");

    return $base !== '' ? $base : ('case_' . $caseId);
}

/**
 * متنِ فایلِ «case_info.txt» که همراهِ فایل‌های خام (ZIP) دانلود می‌شود.
 *
 * چرا: وقتی اسکن‌های خام از سامانه دانلود و به لابراتوار/طراح داده می‌شوند، توضیحاتِ
 * کیس، وضعیتِ «درخواست کست» و (برای کاستوم اباتمنت) نوع اسکن‌بادی/فیکسچر/اتصال باید
 * همراهشان باشد.
 *
 * @return string متنِ آمادهٔ نوشتن در فایل (UTF-8 با BOM) — برای کیسِ معتبر همیشه متنی برمی‌گرداند
 */
function caseInfoTextForDownload(int $caseId): string
{
    if ($caseId <= 0) {
        return '';
    }
    try {
        $st = db()->prepare(
            'SELECT c.id, c.patient_name, c.shade, c.teeth, c.location_type, c.description,
                    c.received_date, c.service_id, c.scan_body_type_id, c.fixture_type_id,
                    c.connection_type, c.case_cast_requested,
                    p.title AS service_title, u.full_name AS doctor_name
             FROM cases c
             LEFT JOIN site_prices p ON c.service_id = p.id
             LEFT JOIN users u ON c.doctor_id = u.id
             WHERE c.id = ? LIMIT 1'
        );
        $st->execute([$caseId]);
        $case = $st->fetch();
    } catch (Throwable $e) {
        return '';
    }
    if (!$case) {
        return '';
    }

    $desc = trim((string) ($case['description'] ?? ''));
    $serviceTitle = trim((string) ($case['service_title'] ?? ''));
    $isCustomAbutment = serviceTitleIsCustomAbutment($serviceTitle)
        || serviceRequiresScanBody((int) ($case['service_id'] ?? 0));

    $sbName = !empty($case['scan_body_type_id']) ? scanBodyTypeName((int) $case['scan_body_type_id']) : '';
    $ftName = !empty($case['fixture_type_id']) ? fixtureTypeName((int) $case['fixture_type_id']) : '';
    $conn   = connectionTypeLabel((string) ($case['connection_type'] ?? ''));

    // خواستهٔ کاربر: این فایل متنی همیشه داخل ZIPِ دانلود باشد (حتی اگر توضیحی ثبت نشده باشد) —
    // چون وضعیت «درخواست کست» هم باید به لابراتوار/طراح برسد.

    $lines = [];
    $lines[] = 'اطلاعات کیس #' . $caseId;
    $lines[] = str_repeat('=', 34);
    $lines[] = 'بیمار: ' . (trim((string) ($case['patient_name'] ?? '')) !== '' ? $case['patient_name'] : '—');
    $lines[] = 'پزشک: ' . (trim((string) ($case['doctor_name'] ?? '')) !== '' ? $case['doctor_name'] : '—');
    $lines[] = 'خدمت: ' . ($serviceTitle !== '' ? $serviceTitle : '—');
    $lines[] = 'تاریخ دریافت: ' . toJalaliDateFormatted($case['received_date'] ?? null);
    $lines[] = 'مکان / دندان: ' . formatCaseLocation($case['location_type'] ?? '', $case['teeth'] ?? '');
    if (trim((string) ($case['shade'] ?? '')) !== '') {
        $lines[] = 'رنگ: ' . $case['shade'];
    }
    $lines[] = 'درخواست کست از طراح: ' . (!empty($case['case_cast_requested']) ? 'بله — برای این کیس کست لازم است' : 'خیر');

    if ($sbName !== '' || $ftName !== '' || $conn !== '') {
        $lines[] = '';
        $lines[] = $isCustomAbutment ? 'مشخصات کاستوم اباتمنت:' : 'مشخصات اسکن‌بادی / فیکسچر / اتصال:';
        if ($sbName !== '') { $lines[] = '- نوع اسکن‌بادی: ' . $sbName; }
        if ($ftName !== '') { $lines[] = '- نوع فیکسچر: ' . $ftName; }
        if ($conn !== '')   { $lines[] = '- نحوهٔ اتصال: ' . $conn; }
    }

    if ($desc !== '') {
        $lines[] = '';
        $lines[] = 'توضیحات کیس:';
        $lines[] = $desc;
    }

    $lines[] = '';

    // BOM برای اینکه Notepad ویندوز متنِ فارسی را درست نشان دهد.
    return "\xEF\xBB\xBF" . implode("\r\n", $lines);
}

/**
 * افزودن پیشوندِ نام‌گذاری به یک نام فایل — بدون دوباره‌کاری اگر از قبل پیشوند دارد.
 *   addCaseFilePrefix('scan.stl', '1252_A2_Fatemeh-Khani_14')
 *      → '1252_A2_Fatemeh-Khani_14_scan.stl'
 */
function addCaseFilePrefix(string $fileName, string $prefix): string {
    // نام فایل باید تخت باشد (اسلش/بک‌اسلش داخل نام مجاز نیست)
    $fileName = trim(basename(str_replace('\\', '/', $fileName)));
    if ($prefix === '' || $fileName === '') {
        return $fileName;
    }
    if ($fileName === $prefix || str_starts_with($fileName, $prefix . '_')) {
        return $fileName;   // از قبل پیشوند دارد → دوباره اضافه نکن
    }
    // محدودیت طول ستون original_name (varchar 255): در صورت نیاز، بدنهٔ نام را کوتاه کن
    if (mb_strlen($prefix . '_' . $fileName) > 250) {
        $ext  = pathinfo($fileName, PATHINFO_EXTENSION);
        $base = pathinfo($fileName, PATHINFO_FILENAME);
        $room = 250 - mb_strlen($prefix) - 1 - ($ext !== '' ? mb_strlen($ext) + 1 : 0);
        if ($room > 1) {
            $fileName = mb_substr($base, 0, $room) . ($ext !== '' ? '.' . $ext : '');
        }
    }
    return $prefix . '_' . $fileName;
}

/**
 * پیشوندِ نام فایل برای «فایل‌های خام (اسکن) که داخل یک پوشه آپلود شده‌اند»:
 *   {نام پوشه}_{شماره کیس}_{نام پوشه}
 *
 * ساختارِ نهاییِ نام نمایشی = «پیشوند + '_' + نام اصلیِ فایل»، یعنی:
 *   اسکن‌فک‌بالا_1252_اسکن‌فک‌بالا_scan.stl
 *
 * (درخواست کاربر: اول نام پوشه، بعد شماره کیس، بعد آندرلاین، بعد تکرارِ نام پوشه.)
 *
 * @param string $folderName نام پوشهٔ ریشه (مثلاً «اسکن فک بالا»)
 * @param int    $caseId     شناسهٔ کیس
 * @return string پیشوند (یا '' اگر نام پوشه یا شماره کیس موجود نباشد)
 */
function caseFolderFilePrefix(string $folderName, int $caseId): string
{
    $folder = trim($folderName);
    if ($folder === '' || $caseId <= 0) {
        return '';
    }
    // داخلِ نام فایل، فاصله → '-' (همان قاعدهٔ بقیهٔ نام‌گذاری‌ها)
    $folder = (string) preg_replace('/\s+/u', '-', $folder);
    // فقط کاراکترهای امنِ نام فایل
    $folder = (string) preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]+/u', '-', $folder);
    $folder = trim($folder, " _-.");

    if ($folder === '' || mb_strlen($folder) > 120) {
        $folder = mb_substr($folder, 0, 120);
    }
    if ($folder === '') {
        return '';
    }
    return $folder . '_' . $caseId . '_' . $folder;
}

/**
 * ★ نقطهٔ واحدِ نام‌گذاری خودکار فایل‌های کیس ★
 *
 * همهٔ مسیرهای آپلود (صفحهٔ کیس‌ها، مشاهدهٔ کیس، کتابخانه) باید **فقط** از این
 * تابع استفاده کنند تا نام‌گذاری در همه‌جا یکسان بماند و هرگز از هم دور نشود.
 *
 * قواعدِ نام‌گذاری:
 *   • نوع «طراحی نهایی»          → {شماره کیس}_{سایه}_{بیمار}_{قبض}_{نام فایل}
 *   • فایلِ خام (پوشه‌ای یا تکی)  → **بدون پیشوند** (نام اصلی حفظ می‌شود)
 *
 * ⚠️ چرا فایل‌های خام دیگر پیشوند نمی‌گیرند (۲۰۲۶-۱۱-۲۹):
 *   نرم‌افزارهای طراحی (exocad و…) بافت/رنگ را با **نام و مسیر نسبیِ** فایل‌های همراه
 *   (jpg/bmt) پیدا می‌کنند. با تغییرِ نامِ فایلِ خام داخل پوشه، رنگِ مدل‌های PLY/OBJ
 *   لود نمی‌شد. پس فقط «نامِ پوشه» (و نامِ ZIP) طبق قاعده تغییر می‌کند، نه نامِ فایل‌ها.
 *
 * @param int         $caseId     شناسهٔ کیس
 * @param string|null $fileType   نوع فایل ('final_design' / 'raw_scan' / …)
 * @param string|null $folderName نام پوشهٔ ریشه (برای سازگاری با فراخوانی‌های قبلی)
 * @param bool        $isInFolder آیا فایل عضو یک پوشهٔ آپلودشده است؟
 * @return string پیشوند آماده (یا '' اگر نام‌گذاری لازم نیست)
 */
function caseFilePrefixForUpload(int $caseId, ?string $fileType, ?string $folderName = null, bool $isInFolder = false): string
{
    // فایل‌های «طراحی نهایی» همیشه پیشوندِ کاملِ کیس را می‌گیرند
    if ($fileType === 'final_design') {
        $st = db()->prepare('SELECT id, patient_name, shade, receipt_number FROM cases WHERE id = ? LIMIT 1');
        $st->execute([$caseId]);
        $row = $st->fetch();
        return $row ? caseFileNamingPrefix($row) : '';
    }

    // فایل‌های خام (پوشه‌ای یا تکی): نامِ اصلی حفظ می‌شود
    // (نامِ پوشه/فایلِ ZIP طبق قاعده تغییر می‌کند، نه نامِ فایلِ داخل آن)
    return '';
}

/**
 * ★ نقطهٔ واحدِ ساختِ نام نمایشیِ فایلِ کیس ★
 *
 * پیشوند را (در صورت لزوم) اضافه می‌کند و یکتا می‌سازد. همهٔ مسیرهای آپلود
 * باید از این تابع استفاده کنند تا نتیجه همیشه یکسان باشد.
 *
 * @param int         $caseId     شناسهٔ کیس
 * @param string      $fileName   نام اصلیِ فایل
 * @param string|null $fileType   نوع فایل
 * @param bool        $isInFolder آیا فایل داخل یک پوشهٔ آپلودشده است؟
 * @param string|null $folderName نام پوشهٔ ریشه (برای نام‌گذاری فایل‌های خام پوشه‌ای)
 */
function caseFileDisplayName(int $caseId, string $fileName, ?string $fileType, bool $isInFolder = false, ?string $folderName = null, ?string $relPath = null): string
{
    $prefix = caseFilePrefixForUpload($caseId, $fileType, $folderName, $isInFolder);
    if ($prefix === '') {
        return uniqueCaseFileName($caseId, $fileName, $relPath);
    }
    return uniqueCaseFileName($caseId, addCaseFilePrefix(basename($fileName), $prefix), $relPath);
}

/**
 * پیشوندِ نام‌گذاریِ «طراحی نهایی» برای یک کیس (با کش — چون در ساخت ZIP برای هر فایل صدا زده می‌شود).
 * همان خروجیِ `caseFileNamingPrefix()` روی ردیفِ همان کیس.
 */
function caseFileNamingPrefixForCase(int $caseId): string
{
    static $cache = [];
    if (array_key_exists($caseId, $cache)) {
        return $cache[$caseId];
    }
    $prefix = '';
    if ($caseId > 0) {
        try {
            $st = db()->prepare('SELECT id, patient_name, shade, receipt_number FROM cases WHERE id = ? LIMIT 1');
            $st->execute([$caseId]);
            $row = $st->fetch();
            if ($row) {
                $prefix = caseFileNamingPrefix($row);
            }
        } catch (\Throwable $e) {
            $prefix = '';
        }
    }
    return $cache[$caseId] = $prefix;
}

/**
 * آیا این فایل «طراحی نهایی» است؟ (برای تصمیمِ نام‌گذاری هنگام دانلود)
 * قاعده: `file_type = final_design`؛ و فایل‌های قدیمیِ بدونِ نوع که `rar` هستند.
 */
function caseFileIsDesign(?string $fileType, ?string $originalName = null): bool
{
    $t = trim((string) $fileType);
    if ($t === 'final_design') {
        return true;
    }
    if ($t === '') {
        return strtolower((string) pathinfo((string) $originalName, PATHINFO_EXTENSION)) === 'rar';
    }
    return false;
}

/**
 * ★ نامِ فایل برای «دانلود» ★
 *
 * قاعده (خواستهٔ کاربر ۲۰۲۶-۱۱-۲۹ + اصلاح ۲۰۲۶-۱۲-۰۱):
 *   • فایل‌های **خام**: نامِ اصلی حفظ می‌شود و پیشوندهای خودکار حذف می‌شوند — چون
 *     نرم‌افزارهایی مثل exocad بافت/رنگِ مدل (PLY/OBJ/…) را با نام و مسیرِ نسبیِ
 *     فایل‌های همراه پیدا می‌کنند.
 *   • فایل‌های **طراحی نهایی**: نام **نباید** دست‌نخورده باشد؛ پیشوندِ نام‌گذاری
 *     ({شماره کیس}_{سایه}_{بیمار}_{قبض}) باید سرِ جایش بماند (و اگر نبود اضافه شود).
 *
 * @param string|null $storedName        نامِ ذخیره‌شده (`original_name`)
 * @param int|null    $caseId            شناسهٔ کیس
 * @param string|null $relPath           مسیر نسبی فایل داخل درخت (برای حذفِ دقیقِ پیشوندِ پوشه)
 * @param bool        $keepDesignPrefix  true = فایل «طراحی نهایی» است ⇒ پیشوندِ طراحی حفظ/تأمین شود
 */
function caseFileDownloadName(?string $storedName, ?int $caseId = null, ?string $relPath = null, bool $keepDesignPrefix = false): string
{
    $name = basename(trim((string) $storedName));
    if ($name === '') {
        return '';
    }

    // ۱) حذفِ دقیقِ پیشوندِ پوشه بر اساس rel_path
    $root = null;
    if ($relPath !== null && trim($relPath) !== '') {
        $root = relPathRoot($relPath)['root'] ?? null;
    }
    if ($root !== null && $root !== '' && $caseId !== null && $caseId > 0) {
        $prefix = caseFolderFilePrefix($root, (int) $caseId);
        if ($prefix !== '') {
            $withSep = $prefix . '_';
            $len = mb_strlen($withSep);
            if (mb_strlen($name) > $len && mb_substr($name, 0, $len) === $withSep) {
                $name = mb_substr($name, $len);
            }
        }
    }

    // ۲) حالتِ عمومی (فایل‌های قدیمی‌ای که rel_path ندارند): {پوشه}_{شماره کیس}_{پوشه}_{نام اصلی}
    if (preg_match('/^(.{1,150}?)_(\d{1,10})_\1_(.+)$/u', $name, $m) && $m[3] !== '') {
        $name = $m[3];
    }

    // ── طراحی نهایی: پیشوند باید بماند (و اگر نبود، اضافه شود) ──
    if ($keepDesignPrefix) {
        $prefix = ($caseId !== null && $caseId > 0) ? caseFileNamingPrefixForCase((int) $caseId) : '';
        return $prefix !== '' ? addCaseFilePrefix($name, $prefix) : $name;
    }

    // ۳) فایلِ خام: پیشوندِ «طراحی نهایی» هم حذف می‌شود
    $candidates = [];
    if ($caseId !== null && $caseId > 0) {
        $candidates[] = (int) $caseId;
    }
    if (preg_match('/^(\d{1,10})_/', $name, $mm)) {
        $candidates[] = (int) $mm[1];
    }
    foreach (array_unique($candidates) as $cid) {
        if ($cid <= 0) {
            continue;
        }
        $prefix = caseFileNamingPrefixForCase($cid);
        if ($prefix === '') {
            continue;
        }
        $withSep = $prefix . '_';
        $len = mb_strlen($withSep);
        if (mb_strlen($name) > $len && mb_substr($name, 0, $len) === $withSep) {
            $name = mb_substr($name, $len);
            break;
        }
    }

    return $name;
}

/**
 * ساختِ یک فایل ZIP از مجموعه‌ای فایل و برگرداندن نتیجه.
 *
 * @param array    $files   هر عضو: ['path' => مسیر واقعی روی دیسک, 'name' => نام داخل ZIP]
 *                          یا ['content' => متنِ آماده, 'name' => نام داخل ZIP] برای فایلِ ساخته‌شده در حافظه
 * @param string   $zipPath مسیر کاملِ خروجی ZIP (روی دیسک)
 * @param string[] $errors  کدهای خطا در صورت شکست به این آرایه اضافه می‌شوند
 * @return bool true اگر فایل ZIP با حداقل یک عضو ساخته شد
 */
function buildZipFromFiles(array $files, string $zipPath, array &$errors = []): bool
{
    if (!class_exists('ZipArchive')) {
        $errors[] = 'zip_unsupported';
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        $errors[] = 'zip_open_failed';
        return false;
    }
    $used  = [];
    $added = 0;
    foreach ($files as $f) {
        $path    = (string) ($f['path'] ?? '');
        $content = array_key_exists('content', $f) ? (string) $f['content'] : null;
        if ($content === null && ($path === '' || !is_file($path))) {
            continue;
        }
        $name = str_replace('\\', '/', (string) ($f['name'] ?? basename($path)));
        $name = ltrim((string) preg_replace('#/+#', '/', $name), '/');
        // حذف بخش‌های خطرناک مسیر (ZIP Slip)
        $safe = [];
        foreach (explode('/', $name) as $seg) {
            $seg = trim((string) preg_replace('/[\x00-\x1F]+/u', '', $seg));
            if ($seg === '' || $seg === '.' || $seg === '..') {
                continue;
            }
            $safe[] = $seg;
        }
        $name = implode('/', $safe);
        if ($name === '') {
            $name = ($path !== '' ? basename($path) : 'file.txt');
        }
        // جلوگیری از نام تکراری داخل ZIP
        if (isset($used[$name])) {
            $pi  = pathinfo($name);
            $dir = ($pi['dirname'] ?? '') !== '.' ? $pi['dirname'] . '/' : '';
            $i = 1;
            do {
                $name = $dir . $pi['filename'] . " ($i)." . ($pi['extension'] ?? '');
                $i++;
            } while (isset($used[$name]));
        }
        $used[$name] = true;
        if ($content !== null) {
            $zip->addFromString($name, $content);   // فایلِ متنیِ ساخته‌شده در حافظه
        } else {
            $zip->addFile($path, $name);
        }
        $added++;
    }
    $zip->close();
    if ($added === 0) {
        @unlink($zipPath);
        $errors[] = 'no_files_to_zip';
        return false;
    }
    return true;
}

/**
 * فهرستِ واحدِ پسوندهای مجازِ آپلود (کیس/کتابخانه) — برای اعتبارسنجی و استخراج ZIP.
 * ⚠️ اگر پسوندی به لیست اضافه شد، این آرایه هم باید هم‌گام شود.
 */
function uploadAllowedExtensions(): array {
    return ['stl', 'ply', 'xyz', 'stp', 'step', 'obj', 'mtl', '3mf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp',
        'rar', 'zip', 'pdf', 'matrix4', 'dentalproject', 'iftscan', 'constructioninfo', 'dcm', 'dicom',
        'txt', 'xml', 'json', 'html', 'htm'];
}

/** MIME یک فایل بر اساس پسوند (برای ثبت در ستون mime بعد از استخراج ZIP). */
function uploadMimeForExtension(string $ext): string {
    $ext = strtolower($ext);
    $map = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp',
        'stl' => 'model/stl', 'ply' => 'application/octet-stream', 'obj' => 'model/obj', 'mtl' => 'model/mtl',
        'stp' => 'application/step', 'step' => 'application/step',
        '3mf' => 'application/vnd.ms-package.3dmanufacturing-3dmodel+xml',
        'pdf' => 'application/pdf', 'zip' => 'application/zip', 'rar' => 'application/x-rar-compressed',
        'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml', 'json' => 'application/json; charset=utf-8',
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'dcm' => 'application/dicom', 'dicom' => 'application/dicom',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}

/**
 * نامِ پوشه‌ای که فایل ZIP با آن استخراج می‌شود: نام خودِ فایل ZIP بدون پسوند.
 * فقط یک سگمنتِ امن (بدون / و \ و ..) برمی‌گردد.
 */
function zipFolderBaseName(string $zipOriginalName): string {
    $name = trim((string) $zipOriginalName);
    if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) === 'zip') {
        $name = (string) pathinfo($name, PATHINFO_FILENAME);
    }
    $safe = sanitizeRelPath($name);
    if ($safe === null || $safe === '') {
        return 'zip';
    }
    $root = explode('/', $safe)[0];
    if (mb_strlen($root) > 100) {
        $root = mb_substr($root, 0, 100);
    }
    return $root !== '' ? $root : 'zip';
}

/**
 * یک مسیرِ پوشهٔ یکتا برای استخراج ZIP می‌سازد (اگر پوشهٔ هم‌نام وجود داشته باشد
 * پسوند «(2)» و … اضافه می‌شود تا فایل‌ها با پوشهٔ قبلی قاطی نشوند).
 *
 * @param string $table  نام جدول (داخلی: case_files یا user_uploads)
 * @param string $scopeSql شرطِ دامنه (مثلاً case_id = ?)
 * @param array  $scopeParams پارامترهای شرط دامنه
 */
function uniqueZipFolderPrefix(PDO $pdo, string $table, string $scopeSql, array $scopeParams, string $parentPath, string $base): string {
    $allowedTables = ['case_files', 'user_uploads'];
    if (!in_array($table, $allowedTables, true)) {
        $table = 'case_files';
    }
    $parent = trim($parentPath, '/');
    $i = 1;
    while ($i <= 200) {
        $name = ($i === 1) ? $base : ($base . ' (' . $i . ')');
        $candidate = ($parent === '') ? $name : ($parent . '/' . $name);
        $st = $pdo->prepare('SELECT 1 FROM `' . $table . '` WHERE ' . $scopeSql . ' AND (rel_path = ? OR rel_path LIKE ?) LIMIT 1');
        $st->execute(array_merge($scopeParams, [$candidate, $candidate . '/%']));
        if (!$st->fetchColumn()) {
            return $candidate;
        }
        $i++;
    }
    return ($parent === '') ? $base : ($parent . '/' . $base);
}

/**
 * استخراج امنِ یک فایل ZIP روی دیسک: هر عضو (با پسوند مجاز) با نامِ تصادفیِ تخت در
 * $destDir ذخیره می‌شود و مسیرِ نسبیِ نمایشیِ آن داخل پوشهٔ $folderPrefix برمی‌گردد.
 *
 * محافظت‌ها: ZIP-Slip (sanitizeRelPath)، حذف فایل‌های سیستمی (__MACOSX، .DS_Store…)،
 * سقف تعداد فایل (uploadFolderMaxFiles) و سقف حجمِ استخراج‌شده (۱ گیگابایت).
 *
 * @return array<int, array{stored:string, original_name:string, rel_path:string, size:int, ext:string, mime:string}>
 */
function extractZipToFolderEntries(string $zipPath, string $folderPrefix, string $destDir, array $allowedExts, array &$errors = []): array {
    $out = [];
    if (!class_exists('ZipArchive')) {
        $errors[] = 'zip_unsupported';
        return $out;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        $errors[] = 'zip_open_failed';
        return $out;
    }
    if (!is_dir($destDir)) {
        @mkdir($destDir, 0775, true);
    }
    $maxFiles = uploadFolderMaxFiles();
    $maxBytes = 1024 * 1024 * 1024; // ۱ گیگابایت سقف حجم خام
    $totalBytes = 0;
    $folderPrefix = trim(str_replace('\\', '/', $folderPrefix), '/');

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entryName = $zip->getNameIndex($i);
        if ($entryName === false) {
            continue;
        }
        $entryName = str_replace('\\', '/', (string) $entryName);
        if ($entryName === '' || substr($entryName, -1) === '/') {
            continue; // پوشه
        }
        if (strpos($entryName, '__MACOSX/') === 0) {
            continue;
        }
        $baseRaw = basename($entryName);
        if ($baseRaw === '' || $baseRaw[0] === '.' || in_array(strtolower($baseRaw), ['_thumbs.db', 'thumbs.db', 'desktop.ini'], true)) {
            continue;
        }
        $safeRel = sanitizeRelPath($entryName);
        if ($safeRel === null || $safeRel === '') {
            continue;
        }
        $ext = strtolower((string) pathinfo($safeRel, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
            continue;
        }
        if (count($out) >= $maxFiles) {
            $errors[] = 'zip_too_many_files';
            break;
        }
        $stat = $zip->statIndex($i);
        $expected = (int) ($stat['size'] ?? 0);
        if ($totalBytes + $expected > $maxBytes) {
            $errors[] = 'zip_too_large';
            break;
        }
        $relPath = ($folderPrefix !== '') ? ($folderPrefix . '/' . $safeRel) : $safeRel;
        if (mb_strlen($relPath) > 480) {
            $errors[] = 'zip_path_too_long';
            continue;
        }
        // پوشهٔ فیزیکی واقعی متناظر با مسیر نسبیِ فایل ساخته می‌شود تا نام‌های
        // یکسان در پوشه‌های مختلف با هم تداخل نداشته باشند.
        $physicalDir = caseFilePhysicalDir($relPath);
        $targetDir = rtrim($destDir, '/\\');
        if ($physicalDir !== '') {
            $targetDir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $physicalDir);
            if (!is_dir($targetDir)) @mkdir($targetDir, 0775, true);
        }
        $safe = bin2hex(random_bytes(8)) . '.' . $ext;
        $destFile = $targetDir . DIRECTORY_SEPARATOR . $safe;
        $storedRelPath = ($physicalDir !== '' ? $physicalDir . '/' : '') . $safe;
        $written = 0;
        $ok = false;
        $in = $zip->getStream($entryName);
        if ($in !== false) {
            $fh = @fopen($destFile, 'wb');
            if ($fh) {
                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    if ($chunk === false) break;
                    if ($chunk === '') continue;
                    $written += strlen($chunk);
                    if ($totalBytes + $written > $maxBytes) {
                        $errors[] = 'zip_too_large';
                        break 2;
                    }
                    fwrite($fh, $chunk);
                }
                fclose($fh);
                $ok = true;
            }
            fclose($in);
        } else {
            // پشتیبان برای ZIPهایی که getStream روی‌شان کار نمی‌کند
            $data = $zip->getFromIndex($i);
            if ($data !== false) {
                $written = strlen($data);
                if ($totalBytes + $written <= $maxBytes && file_put_contents($destFile, $data) !== false) {
                    $ok = true;
                }
            }
        }
        if (!$ok) {
            @unlink($destFile);
            continue;
        }
        @chmod($destFile, 0644);
        $totalBytes += $written;
        $out[] = [
            'stored'        => $storedRelPath,
            'original_name' => basename($safeRel),
            'rel_path'      => $relPath,
            'size'          => $written,
            'ext'           => $ext,
            'mime'          => uploadMimeForExtension($ext),
        ];
    }
    $zip->close();
    return $out;
}

/**
 * فایل ZIP آپلودشدهٔ «کیس» را داخل پوشه‌ای هم‌نام (بدون پسوند zip) استخراج می‌کند و
 * ردیف‌های case_files را می‌سازد. خودِ ZIP ذخیره نمی‌شود (فقط tmp موقت استفاده می‌شود).
 *
 * @param string|null $relPathHint مسیر نسبیِ ارسالیِ همین فایل ZIP (برای تشخیص پوشهٔ مقصد)
 * @return array{extracted:int, folder:string, errors:array, ids:array}
 */
function storeCaseZipAsFolder(int $caseId, string $zipPath, string $zipOriginalName, string $uploadDir, ?string $fileType, ?string $description, int $uploaderId, ?string $relPathHint = null): array {
    $parent = '';
    $hint = sanitizeRelPath($relPathHint);
    if ($hint !== null && $hint !== '') {
        if (strtolower((string) pathinfo($hint, PATHINFO_EXTENSION)) === 'zip') {
            $hint = str_replace('\\', '/', $hint);
            $slash = strrpos($hint, '/');
            $parent = ($slash !== false) ? substr($hint, 0, $slash) : '';
        } else {
            $parent = $hint; // پوشهٔ مقصد انتخاب‌شده در فرم
        }
    }
    $base = zipFolderBaseName($zipOriginalName);
    $errors = [];
    $folderPrefix = uniqueZipFolderPrefix(db(), 'case_files', 'case_id = ?', [$caseId], $parent, $base);
    $entries = extractZipToFolderEntries($zipPath, $folderPrefix, $uploadDir, uploadAllowedExtensions(), $errors);
    if (empty($entries)) {
        return ['extracted' => 0, 'folder' => $folderPrefix, 'errors' => $errors, 'ids' => []];
    }
    $ins = db()->prepare(
        'INSERT INTO case_files (case_id, filename, original_name, rel_path, description, file_type, mime, size, uploader_id, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    $ids = [];
    foreach ($entries as $e) {
        try {
            $ins->execute([$caseId, $e['stored'], $e['original_name'], $e['rel_path'], $description, $fileType, $e['mime'], $e['size'], $uploaderId]);
            $ids[] = (int) db()->lastInsertId();
        } catch (\Throwable $ex) {
            @unlink(rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $e['stored']));
            $errors[] = 'db_insert_error';
        }
    }
    return ['extracted' => count($ids), 'folder' => $folderPrefix, 'errors' => $errors, 'ids' => $ids];
}

/**
 * فایل ZIP آپلودشده در «کتابخانهٔ فایل‌ها» (user_uploads) را داخل پوشه‌ای هم‌نام
 * استخراج می‌کند و ردیف‌ها را می‌سازد. خودِ ZIP ذخیره نمی‌شود.
 *
 * @return array{extracted:int, folder:string, errors:array, ids:array}
 */
function storeUserZipAsFolder(int $userId, ?int $caseId, string $zipPath, string $zipOriginalName, string $uploadDir, ?string $fileType, ?string $description, ?string $relPathHint = null): array {
    $parent = '';
    $hint = sanitizeRelPath($relPathHint);
    if ($hint !== null && $hint !== '') {
        if (strtolower((string) pathinfo($hint, PATHINFO_EXTENSION)) === 'zip') {
            $hint = str_replace('\\', '/', $hint);
            $slash = strrpos($hint, '/');
            $parent = ($slash !== false) ? substr($hint, 0, $slash) : '';
        } else {
            $parent = $hint;
        }
    }
    $base = zipFolderBaseName($zipOriginalName);
    $errors = [];
    $folderPrefix = uniqueZipFolderPrefix(db(), 'user_uploads', 'user_id = ?', [$userId], $parent, $base);
    $entries = extractZipToFolderEntries($zipPath, $folderPrefix, $uploadDir, uploadAllowedExtensions(), $errors);
    if (empty($entries)) {
        return ['extracted' => 0, 'folder' => $folderPrefix, 'errors' => $errors, 'ids' => []];
    }
    $ins = db()->prepare(
        'INSERT INTO user_uploads (user_id, case_id, filename, original_name, rel_path, description, file_type, mime, size, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    $ids = [];
    foreach ($entries as $e) {
        try {
            $ins->execute([$userId, $caseId, $e['stored'], $e['original_name'], $e['rel_path'], $description, $fileType, $e['mime'], $e['size']]);
            $ids[] = (int) db()->lastInsertId();
        } catch (\Throwable $ex) {
            @unlink(rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $e['stored']));
            $errors[] = 'db_insert_error';
        }
    }
    return ['extracted' => count($ids), 'folder' => $folderPrefix, 'errors' => $errors, 'ids' => $ids];
}

/**
 * پیام فارسیِ قابل‌فهم برای کدهای خطای آپلود (فایل‌های کیس / آپلودهای کاربر).
 * کدها در upload_case_files.php ساخته می‌شوند: upload_error_{idx}_{phpCode} و …
 */
function uploadErrorLabel(string $code): string {
    if (preg_match('/^upload_error_(\d+)_(\d+)$/', $code, $m)) {
        $which = 'فایل شماره ' . toPersianDigits((string) ((int) $m[1] + 1)) . ': ';
        $label = match ((int) $m[2]) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل از محدودیت سرور بیشتر است.',
            UPLOAD_ERR_PARTIAL => 'فایل کامل ارسال نشد (اتصال قطع شد یا حجم/زمان زیاد بود). دوباره تلاش کنید؛ برای چند فایل، گزینهٔ ZIP را فعال کنید.',
            UPLOAD_ERR_NO_FILE => 'فایلی انتخاب نشده بود.',
            UPLOAD_ERR_NO_TMP_DIR => 'پوشهٔ موقتِ سرور در دسترس نیست (با پشتیبانی هاست تماس بگیرید).',
            UPLOAD_ERR_CANT_WRITE => 'نوشتن فایل روی سرور ناموفق بود.',
            UPLOAD_ERR_EXTENSION => 'آپلود توسط یکی از افزونه‌های سرور متوقف شد.',
            default => 'خطای نامشخص در آپلود (کد ' . toPersianDigits((string) (int) $m[2]) . ').',
        };
        return $which . $label;
    }
    if (preg_match('/^ext_not_allowed_(.+)$/', $code, $m)) {
        return 'پسوند «' . $m[1] . '» مجاز نیست.';
    }
    if (str_starts_with($code, 'move_failed')) {
        return 'انتقال فایل روی سرور ناموفق بود (دسترسی پوشه را بررسی کنید).';
    }
    if ($code === 'folder_too_many_files') {
        return 'تعداد فایل‌های پوشه از حد مجاز (' . toPersianDigits((string) uploadFolderMaxFiles()) . ' فایل در هر ارسال) بیشتر است؛ پوشه را به بخش‌های کوچک‌تر تقسیم کنید.';
    }
    if ($code === 'invalid_file_name') {
        return 'نام یکی از فایل‌ها نامعتبر است (نام فایل را کوتاه‌تر یا ساده‌تر کنید).';
    }
    return match ($code) {
        'db_insert_error'   => 'فایل روی سرور ذخیره شد اما ثبت آن در دیتابیس ناموفق بود.',
        'cannot_create_dir' => 'ساخت پوشهٔ آپلود ناموفق بود (دسترسی پوشه را بررسی کنید).',
        'zip_open_failed'   => 'ساخت فایل ZIP ناموفق بود؛ بدون ZIP دوباره تلاش کنید.',
        'zip_failed'        => 'بستهٔ ZIP ساخته نشد (احتمالاً حجم/دسترسی)؛ بدون ZIP دوباره تلاش کنید.',
        'no_compressible_files' => 'هیچ فایلِ مجازی برای بسته‌بندی پیدا نشد؛ فقط پوشه‌های خالی انتخاب شده‌اند.',
        'zip_unsupported'   => 'افزونهٔ ZIP روی سرور فعال نیست؛ فایل ZIP بدون استخراج ذخیره شد.',
        'zip_too_many_files' => 'تعداد فایل‌های داخل ZIP از حد مجاز (' . toPersianDigits((string) uploadFolderMaxFiles()) . ') بیشتر است؛ بخشی از فایل‌ها استخراج نشدند.',
        'zip_too_large'     => 'حجم استخراج‌شدهٔ ZIP از حد مجاز (۱ گیگابایت) بیشتر است؛ بخشی از فایل‌ها استخراج نشدند.',
        'zip_path_too_long' => 'مسیر یکی از فایل‌های داخل ZIP بیش از حد طولانی است و استخراج نشد.',
        default             => 'خطا: ' . $code,
    };
}

/**
 * Config for the «نوع فایل» selector on uploads (options + badge colors).
 */
function caseFileTypeConfig(): array {
    $options = [
        'raw_scan'      => 'اسکن خام',
        'final_design'  => 'طراحی نهایی',
        'patient_photo' => 'عکس بیمار',
        'design_html'   => 'HTML طراحی',
        'other'         => 'سایر',
    ];
    $badge = [
        'raw_scan'      => ['اسکن خام', '#e0f2fe', '#0369a1'],
        'final_design'  => ['طراحی نهایی', '#dcfce7', '#166534'],
        'patient_photo' => ['عکس بیمار', '#fef3c7', '#92400e'],
        'design_html'   => ['HTML طراحی', '#ede9fe', '#5b21b6'],
        'other'         => ['سایر', '#f3f4f6', '#374151'],
    ];
    return ['options' => $options, 'badge' => $badge];
}

/** Default «نوع فایل» بر اساس نقش: طراح → طراحی نهایی؛ بقیه → اسکن خام. */
function caseFileTypeDefault(array $user): string {
    $isDesigner = (($user['role'] ?? '') === 'designer') || !empty($user['is_designer']);
    return $isDesigner ? 'final_design' : 'raw_scan';
}

/** Badge «نوع فایل» برای نمایش: اول نوع ذخیره‌شده، وگرنه تشخیص خودکار از پسوند. */
function caseFileBadge(?string $fileType, string $ext): string {
    $cfg = caseFileTypeConfig();
    if ($fileType && isset($cfg['badge'][$fileType])) {
        [$label, $bg, $color] = $cfg['badge'][$fileType];
        return '<span style="background:' . $bg . '; color:' . $color . '; border-radius:6px; padding:0 6px; white-space:nowrap;">' . $label . '</span>';
    }
    $map = [
        'stl' => ['اسکن/مدل', '#dcfce7', '#166534'], 'ply' => ['اسکن/مدل', '#dcfce7', '#166534'],
        'xyz' => ['مدل سه‌بعدی', '#e0e7ff', '#3730a3'],
        'stp' => ['مدل سه‌بعدی', '#e0e7ff', '#3730a3'], 'step' => ['مدل سه‌بعدی', '#e0e7ff', '#3730a3'],
        'obj' => ['مدل سه‌بعدی', '#e0e7ff', '#3730a3'], '3mf' => ['مدل سه‌بعدی', '#e0e7ff', '#3730a3'],
        'mtl' => ['مدل سه‌بعدی', '#e0e7ff', '#3730a3'],
        'jpg' => ['تصویر/کنترل', '#fef9c3', '#854d0e'], 'jpeg' => ['تصویر/کنترل', '#fef9c3', '#854d0e'],
        'png' => ['تصویر/کنترل', '#fef9c3', '#854d0e'], 'gif' => ['تصویر/کنترل', '#fef9c3', '#854d0e'],
        'webp' => ['تصویر/کنترل', '#fef9c3', '#854d0e'], 'bmp' => ['تصویر/کنترل', '#fef9c3', '#854d0e'],
        'zip' => ['بایگانی', '#f3f4f6', '#374151'], 'rar' => ['بایگانی', '#f3f4f6', '#374151'],
        'pdf' => ['PDF', '#fee2e2', '#991b1b'],
        // فایل‌های خروجیِ دستگاه‌های اسکن (ورودی پزشک)
        'matrix4' => ['فایل اسکنر', '#cffafe', '#155e75'], 'dentalproject' => ['فایل اسکنر', '#cffafe', '#155e75'],
        'iftscan' => ['فایل اسکنر', '#cffafe', '#155e75'], 'constructioninfo' => ['فایل اسکنر', '#cffafe', '#155e75'],
        'dcm' => ['فایل اسکنر', '#cffafe', '#155e75'],
        'dicom' => ['فایل اسکنر', '#cffafe', '#155e75'],
        'txt' => ['متنی', '#f3f4f6', '#374151'], 'xml' => ['متنی', '#f3f4f6', '#374151'],
        'json' => ['متنی', '#f3f4f6', '#374151'],
        'html' => ['HTML طراحی', '#ede9fe', '#5b21b6'], 'htm' => ['HTML طراحی', '#ede9fe', '#5b21b6'],
    ];
    $t = $map[strtolower((string) $ext)] ?? ['سایر', '#f3f4f6', '#374151'];
    return '<span style="background:' . $t[1] . '; color:' . $t[2] . '; border-radius:6px; padding:0 6px; white-space:nowrap;">' . $t[0] . '</span>';
}

/**
 * Human-readable elapsed time (e.g. "۲ ساعت و ۱۵ دقیقه پیش").
 * Used to show how long ago scan files were added / how long a case is waiting.
 * Returns '' on invalid input.
 */
function formatElapsedTime($datetime) {
    if (empty($datetime)) return '';
    try {
        $dt = new DateTime($datetime);
    } catch (\Throwable $e) {
        return '';
    }
    $now = new DateTime();
    $diff = $now->diff($dt);
    if ($diff->invert) return ''; // future date → treat as just now

    $days = (int) $diff->days;
    $hours = (int) $diff->h;
    $mins = (int) $diff->i;

    if ($days >= 365) {
        $y = intdiv($days, 365);
        return toPersianDigits((string) $y) . ' سال پیش';
    }
    if ($days >= 30) {
        $m = intdiv($days, 30);
        return toPersianDigits((string) $m) . ' ماه پیش';
    }
    if ($days >= 1) {
        return toPersianDigits((string) $days) . ' روز و ' . toPersianDigits((string) $hours) . ' ساعت پیش';
    }
    if ($hours >= 1) {
        return toPersianDigits((string) $hours) . ' ساعت و ' . toPersianDigits((string) $mins) . ' دقیقه پیش';
    }
    if ($mins >= 1) {
        return toPersianDigits((string) $mins) . ' دقیقه پیش';
    }
    return 'لحظاتی پیش';
}

/** مدت‌زمان به فارسی برای نمایش میزان تأخیر (مثلاً «۲ روز و ۳ ساعت»). */
function formatDurationFa(int $seconds): string {
    $seconds = max(0, $seconds);
    if ($seconds <= 0) return '۰';
    $days  = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $mins  = intdiv($seconds % 3600, 60);
    $parts = [];
    if ($days > 0) $parts[] = toPersianDigits((string) $days) . ' روز';
    if ($hours > 0) $parts[] = toPersianDigits((string) $hours) . ' ساعت';
    if ($days === 0 && $mins > 0) $parts[] = toPersianDigits((string) $mins) . ' دقیقه';
    if (empty($parts)) return 'کمتر از یک دقیقه';
    return implode(' و ', $parts);
}

/**
 * Jalali date + time for display (e.g. "۱۴۰۵/۰۵/۲۸ - ۱۴:۳۰").
 */
function toJalaliDateTimeFormatted($gregorianDate) {
    if (empty($gregorianDate)) return '';
    try {
        $date = new DateTime($gregorianDate);
        $jalaliDate = \Morilog\Jalali\Jalalian::fromDateTime($date);
        $time = $date->format('H:i');
        return toPersianDigits($jalaliDate->format('Y/m/d')) . ' - ' . toPersianDigits($time);
    } catch (\Throwable $e) {
        return $gregorianDate;
    }
}

function toJalaliDateWithMonth($gregorianDate) {
    if (empty($gregorianDate)) return '';
    $months = [
        'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'
    ];
    try {
        $date = new DateTime($gregorianDate);
        $jalaliDate = \Morilog\Jalali\Jalalian::fromDateTime($date);
        $year = $jalaliDate->getYear();
        $month = $jalaliDate->getMonth();
        $day = $jalaliDate->getDay();
        return toPersianDigits((string) $day) . ' ' . $months[$month - 1] . ' ' . toPersianDigits((string) $year);
    } catch (\Throwable $e) {
        return $gregorianDate;
    }
}

function formatCaseLocation($locationType, $teeth)
{
    $map = [
        'teeth' => 'دندان',
        'upper' => 'فک بالا',
        'lower' => 'فک پایین',
        'both' => 'هر دو',
    ];

    if (empty($locationType)) {
        return $teeth ? htmlspecialchars($teeth) : '—';
    }

    $label = $map[$locationType] ?? htmlspecialchars($locationType);
    if (!empty($teeth)) {
        return $label . ' (' . htmlspecialchars($teeth) . ')';
    }

    return $label;
}
function parseJalaliToGregorian($jalaliDate) {
    $value = trim($jalaliDate);
    if ($value === '') return '';

    // Convert Persian digits to Latin
    $value = normalizePersianDigits($value);

    // Remove any non-digit characters (except maybe allow slashes? but we'll just extract numbers)
    preg_match_all('/\d+/', $value, $matches);
    $numbers = $matches[0] ?? [];
    if (count($numbers) < 3) {
        // Not enough numbers; try using parseDateInput as fallback
        $fallback = parseDateInput($value);
        if ($fallback !== '') return $fallback;
        return '';
    }

    // Take first three numbers as year, month, day
    list($year, $month, $day) = array_slice($numbers, 0, 3);
    $month = str_pad($month, 2, '0', STR_PAD_LEFT);
    $day = str_pad($day, 2, '0', STR_PAD_LEFT);
    $dateStr = $year . '/' . $month . '/' . $day;

    // If year is between 1300 and 1500, treat as Jalali
    if ($year >= 1300 && $year <= 1500) {
        try {
            // Use the library to convert
            $jalali = \Morilog\Jalali\Jalalian::fromFormat('Y/m/d', $dateStr);
            return $jalali->toCarbon()->toDateString(); // returns YYYY-MM-DD
        } catch (\Throwable $e) {
            // Log error if possible
            if (function_exists('error_log')) {
                error_log('Jalali conversion failed for: ' . $dateStr . ' - ' . $e->getMessage());
            }
            return '';
        }
    } else {
        // Assume Gregorian
        try {
            $dt = new DateTime($dateStr);
            return $dt->format('Y-m-d');
        } catch (\Throwable $e) {
            return '';
        }
    }
}

// =====================================================
// CSRF Protection Helpers
// =====================================================
function csrf_token() {
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
}

function csrf_meta() {
    return '<meta name="csrf-token" content="' . csrf_token() . '">';
}

function verify_csrf($token = null) {
    if ($token === null) {
        $token = $_POST['_csrf_token'] ?? '';
        // Also check X-CSRF-Token header (hosting security filters may strip POST field)
        if (empty($token)) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        }
    }
    if (empty($_SESSION['_csrf_token']) || !hash_equals($_SESSION['_csrf_token'], $token)) {
        return false;
    }
    return true;
}

function require_csrf() {
    if (!verify_csrf()) {
        http_response_code(403);
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'csrf_invalid', 'message' => 'CSRF token نامعتبر است. لطفاً صفحه را Refresh کنید.']);
        } else {
            die('CSRF token نامعتبر است. لطفاً صفحه را Refresh کنید.');
        }
        exit;
    }
}

// =====================================================
// Audit Logging Helpers
// =====================================================
function audit_log(string $action, string $entityType = null, int $entityId = null, string $details = null): void
{
    $userId = null;
    if (function_exists('current_user')) {
        $user = current_user();
        $userId = $user['id'] ?? null;
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $stmt = db()->prepare(
        'INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, ip_address, created_at) 
         VALUES (?, ?, ?, ?, ?, ?, NOW())'
    );
    $stmt->execute([$userId, $action, $entityType, $entityId, $details, $ip]);
}

function audit_log_save(string $entityType, int $entityId, string $label): void
{
    $action = isset($_POST['id']) && !empty($_POST['id']) ? 'update' : 'create';
    audit_log("{$action}_{$entityType}", $entityType, $entityId, "{$label} #{$entityId}");
}

function audit_log_delete(string $entityType, int $entityId, string $label): void
{
    audit_log("delete_{$entityType}", $entityType, $entityId, "حذف {$label} #{$entityId}");
}

// =====================================================
// Case Activity Log Helpers (لاگ فعالیت‌های هر کیس)
// =====================================================
/**
 * ثبت رویداد روی یک کیس (ایجاد، ویرایش، آپلود/دانلود فایل، مشاهده، کامنت، تغییر وضعیت و...).
 * جزئیات می‌تواند رشته‌ی ساده یا JSON باشد.
 */
function log_case_activity(int $caseId, string $action, ?string $details = null): void
{
    if ($caseId <= 0) return;
    try {
        $userId = null;
        if (function_exists('current_user')) {
            $user = current_user();
            $userId = $user['id'] ?? null;
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = db()->prepare('INSERT INTO case_activity_log (case_id, user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$caseId, $userId, $action, $details, $ip]);
    } catch (\Throwable $e) {
        // لاگ نباید جریان اصلی را بشکند
        error_log('case_activity_log: ' . $e->getMessage());
    }
}

/** ردیف‌های لاگ یک کیس (جدیدترین اول). */
function getCaseActivityLog(int $caseId): array
{
    $stmt = db()->prepare('SELECT l.*, u.full_name AS user_name, u.role AS user_role FROM case_activity_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.case_id = ? ORDER BY l.id DESC LIMIT 500');
    $stmt->execute([$caseId]);
    return $stmt->fetchAll();
}

// =====================================================
// «درخواست کست از طراح» روی کیس
// =====================================================
// وقتی بخشی از کار (کست/مدل) به طراح یا لابراتوار سپرده می‌شود، کیس با پرچمِ
// cases.case_cast_requested = ۱ نشانه‌گذاری می‌شود. طراحِ کیس در لیست کیس‌ها
// نشانِ «کست» می‌بیند و می‌تواند با فیلتر «درخواست کست» کارهایش را جدا کند.

/** آیا روی این کیس درخواست کست ثبت شده است؟ */
function caseHasCastRequest(?array $case): bool
{
    if (!is_array($case)) return false;
    return !empty($case['case_cast_requested']);
}

/**
 * تنظیم/برداشتنِ درخواست کست روی یک کیس.
 * @param int    $caseId  شناسهٔ کیس
 * @param bool   $on      true = فعال، false = برداشتن
 * @param int    $userId  کاربرِ ثبت‌کننده
 */
function setCaseCastRequest(int $caseId, bool $on, int $userId = 0): void
{
    if ($caseId <= 0) return;
    if ($userId <= 0 && function_exists('current_user')) {
        $u = current_user();
        $userId = (int) ($u['id'] ?? 0);
    }
    try {
        if ($on) {
            $st = db()->prepare('UPDATE cases SET case_cast_requested = 1, cast_requested_at = NOW(), cast_requested_by = ?, updated_at = NOW() WHERE id = ?');
            $st->execute([$userId ?: null, $caseId]);
        } else {
            $st = db()->prepare('UPDATE cases SET case_cast_requested = 0, cast_requested_at = NULL, cast_requested_by = NULL, updated_at = NOW() WHERE id = ?');
            $st->execute([$caseId]);
        }
    } catch (\Throwable $e) {
        // ستون هنوز ساخته نشده (دیتابیسِ قدیمی) → بی‌صدا نادیده بگیر تا ذخیرهٔ کیس نشکند
        error_log('setCaseCastRequest: ' . $e->getMessage());
    }
}

/** برچسبِ کوچکِ «کست» برای جدول‌ها و صفحهٔ کیس. */
function caseCastBadge(): string
{
    return '<span class="case-cast-badge" title="برای این کیس درخواست کست ثبت شده است" '
        . 'style="display:inline-block; background:#ede9fe; color:#5b21b6; border:1px solid #ddd6fe; '
        . 'border-radius:6px; padding:1px 7px; font-size:0.72rem; font-weight:700; white-space:nowrap;">🦷 کست</span>';
}

// =====================================================
// «فوری» بودنِ کیس — اولویتِ طراحی
// =====================================================
// کاربر می‌تواند در فرمِ ایجاد/ویرایش کیس آن را «فوری» علامت بزند
// (cases.is_urgent). طراح در ستونِ اولِ جدولِ کیس‌ها و در صفحهٔ کیس نشانِ
// 🔥 «فوری» می‌بیند و می‌تواند کار را در اولویتِ طراحی قرار دهد.

/** آیا این کیس «فوری» علامت خورده است؟ */
function caseIsUrgent(?array $case): bool
{
    if (!is_array($case)) return false;
    return !empty($case['is_urgent']);
}

/** برچسبِ «فوری» برای جدولِ کیس‌ها و صفحهٔ کیس. */
function caseUrgentBadge(bool $large = false): string
{
    $pad   = $large ? '3px 10px' : '1px 7px';
    $size  = $large ? '0.8rem' : '0.72rem';
    return '<span class="case-urgent-badge" title="این کیس فوری است — در اولویتِ طراحی" '
        . 'style="display:inline-block; background:#fee2e2; color:#b91c1c; border:1px solid #fecaca; '
        . 'border-radius:6px; padding:' . $pad . '; font-size:' . $size . '; font-weight:700; white-space:nowrap;">🔥 فوری</span>';
}

/**
 * آدرس پایهٔ عمومیِ برنامه (بدون اسلش انتهایی) — برای ساخت لینک‌های مطلق مثل QR روی برچسب.
 *   لوکال (XAMPP):  http://localhost/exolab
 *   روی هاست:        https://exolab.ir
 * ترتیب تشخیص: مقدار APP_URL در .env (اگر کامل داده شده باشد) → تشخیص خودکار از
 * هدرهای درخواست + محلِ همین فایلِ اجراشده (پوشهٔ panel چسبیده به ریشهٔ برنامه).
 */
function appBaseUrl(): string
{
    if (class_exists('EnvLoader')) {
        EnvLoader::load();
        $configured = trim((string) EnvLoader::get('APP_URL', ''));
        if ($configured !== '') return rtrim($configured, '/');
    }

    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $scheme = $https ? 'https' : 'http';

    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    if ($host === '') $host = 'localhost';

    // مسیر برنامه: از محل اسکریپت جاری محاسبه می‌شود تا هم /exolab (لوکال) و هم / (هاست) درست باشد.
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $root = $script !== '' ? dirname(dirname($script)) : '';
    if ($root === '/' || $root === '.' || $root === '\\') $root = '';

    return $scheme . '://' . $host . $root;
}

// =====================================================
// ادغامِ نام‌های مستعارِ لابراتوار (Lab alias / canonical id)
// =====================================================
//
// در طول زمان، کارِ یک لابراتوار گاهی زیرِ شناسهٔ کاربرِ دیگری (اشتباه/قدیمی) ثبت شده
// است؛ مثلاً کارهای «لابراتوار شعبهٔ قزوین» (کاربر ۳۱) قبلاً روی حساب کاربر ۱۳
// (`فاطمه حسینی`) در `cases.outsourced_lab_id` و `outsource_invoices.lab_id` درج شده‌اند.
// این توابع اجازه می‌دهند چنین شناسه‌هایی به لابراتوارِ کانونیکال نگاشت شوند تا
// گزارش‌ها (به‌ویژه بدهی/طلبِ لابراتوار و خالص بدهی شعبه) اعداد را یک‌پارچه نشان دهند.
//
// نکته: نگاشت پیش‌فرض خالی است و می‌توان آن را با فیلترِ
// `exolab_lab_user_aliases` یا تنظیمِ ثابتِ `EXOLAB_LAB_ALIASES` تغییر داد.

/**
 * نگاشتِ «شناسهٔ کاربرِ مستعار ⇒ شناسهٔ لابراتوارِ کانونیکال».
 *
 * @return array<int,int>
 */
function labUserAliasMap(): array
{
    $aliases = [
        // ۱۳ ⇒ ۳۱ : کارهای لابراتوار شعبهٔ قزوین که اشتباهاً زیر کاربر ۱۳ ثبت شده‌اند.
        13 => 31,
    ];

    // امکان بازنویسی از طریق فیلتر (برای ماژول‌های بعدی/تنظیمات محیطی).
    if (function_exists('apply_filters')) {
        /** @var mixed $filtered */
        $filtered = apply_filters('exolab_lab_user_aliases', $aliases);
        if (is_array($filtered)) {
            $aliases = $filtered;
        }
    } elseif (defined('EXOLAB_LAB_ALIASES') && is_array(EXOLAB_LAB_ALIASES)) {
        $aliases = EXOLAB_LAB_ALIASES;
    }

    $out = [];
    foreach ($aliases as $from => $to) {
        $from = (int) $from;
        $to   = (int) $to;
        if ($from > 0 && $to > 0 && $from !== $to) {
            $out[$from] = $to;
        }
    }
    return $out;
}

/**
 * شناسهٔ کانونیکالِ یک کاربرِ لابراتوار را برمی‌گرداند.
 * اگر شناسهٔ ورودی مستعار باشد، به شناسهٔ کانونیکالش نگاشت می‌شود؛ در غیر این صورت
 * خودِ شناسه بازگردانده می‌شود. زنجیرهٔ نگاشت‌ها هم به‌صورت بازگشتی حل می‌شوند.
 */
function labCanonicalId(int $labId): int
{
    $aliases = labUserAliasMap();
    $seen = [];
    $id = $labId;
    while ($id > 0 && isset($aliases[$id]) && !isset($seen[$id])) {
        $seen[$id] = true;
        $id = (int) $aliases[$id];
    }
    return $id;
}

/**
 * فهرستِ شناسه‌های کانونیکالِ یک مجموعه شناسه (تکراری‌ها حذف می‌شوند).
 *
 * @param  array<int,int|string> $ids
 * @return array<int,int>
 */
function labCanonicalIdList(array $ids): array
{
    $out = [];
    foreach ($ids as $id) {
        $cid = labCanonicalId((int) $id);
        if ($cid > 0) {
            $out[$cid] = true;
        }
    }
    return array_keys($out);
}

// =====================================================
// بدهی طرف‌حساب‌ها (پزشک / کلینیک / لابراتوار / شعبه)
// =====================================================

/**
 * ⭐ قاعدهٔ بنیادی: «هر کیس دقیقاً یک پرداخت‌کننده دارد.»
 *
 * پرداخت‌کنندهٔ هر کیس با اولویت زیر تعیین می‌شود و کیس **فقط** در محاسبهٔ همان
 * طرف‌حساب می‌آید (هیچ کیسی در دو طرف حساب نمی‌شود):
 *
 *   ۱) `case_type = 'lab_in'` (کار از لابراتوار همکار) → لابراتوارِ `lab_id`
 *      (طرف‌حساب ما لابراتوار است؛ پزشکِ روی کیس به ما بدهکار نیست)
 *   ۲) `case_type = 'lab_out'` (برون‌سپاری به لابراتوار) یا برون‌سپاری جانبی
 *      → پزشک/کلینیکِ صاحب کار (بدهی او مستقل از حساب ما با لابراتوار است؛
 *      سهم لابراتوار از بدهی پزشک/کلینیک کسر نمی‌شود)
 *   ۳) `clinic_id` پر باشد → کلینیک
 *   ۴) وگرنه → پزشک
 *
 * سپس برای هر طرف‌حساب:
 *   بدهی کل        = مجموع هزینهٔ کیس‌های خودش  − مجموع پرداختی‌های خودش
 *   بدهی فاکتورشده = مجموع مبلغ فاکتورهای خودش  − مجموع پرداختی‌های خودش
 *   بدهی فاکتورنشده = بدهی کل − بدهی فاکتورشده
 *   ⇒ پرداختی فقط یک بار کسر می‌شود و همیشه «فاکتورشده + فاکتورنشده = کل».
 *
 * منابع فاکتور/پرداختی:
 *   • پزشک/کلینیک/لابراتوار → `doctor_invoices` (فاکتور) و `doctor_payments` (پرداختی)
 *     – لابراتوار: فاکتورهای `INV-LAB%` (doctor_id یا doctor_name = خودش)
 *     – پزشک/کلینیک: فاکتورهای غیرِ `INV-LAB%`
 *   • شعبه → `branch_receivables` (فاکتور) و `doctor_payments` (پرداختی، با
 *     `branch_receivable_id` — از مهاجرت ۰۸۹ به بعد)
 *
 * @param string $party  'doctor' | 'clinic' | 'lab' | 'branch'
 * @param int    $userId شناسهٔ کاربر (یا شناسهٔ شعبه در حالت 'branch')
 * @param array  $opts   اختیاری: ['branch_id' => ?int]
 *                              در حالت 'branch': ['viewer_branch_id' => ?int, 'is_root' => bool]
 * @return array{
 *     total: float, invoiced: float, uninvoiced: float, paid: float,
 *     invoiced_raw: float, uninvoiced_raw: float,
 *     invoiced_count: int, uninvoiced_count: int, invoice_count: int, party: string
 * }
 */
function partyDebtBreakdown(string $party, int $userId, array $opts = []): array
{
    $out = [
        'party'            => $party,
        'invoiced'         => 0.0,
        'uninvoiced'       => 0.0,
        'paid'             => 0.0,
        'paid_raw'         => 0.0,   // کل پرداختی قبل از تفکیک
        'paid_lab'         => 0.0,   // سهمِ لابراتوار از پرداختی (تفکیک‌شده)
        'invoiced_raw'     => 0.0,
        'uninvoiced_raw'   => 0.0,
        'inv_lab_share'    => 0.0,   // سهمِ آیتم‌های لابراتواری در فاکتور
        'invoiced_count'   => 0,
        'uninvoiced_count' => 0,
        'invoice_count'    => 0,
    ];
    $branchId = array_key_exists('branch_id', $opts) ? $opts['branch_id'] : null;

    try {
        $db = db();

        // ══════════════════════════════════════════════════════════════
        // حالت «شعبه»: حجمِ کارِ انجام‌شده بین شعبه‌ها + فاکتورهای بین‌شعبه‌ای
        // ══════════════════════════════════════════════════════════════
        // مبنای بدهی بین دو شعبه، **کیس‌های بین‌شعبه‌ای** است:
        //   کیسی که مالکش این شعبه است ولی از شعبهٔ دیگر آمده (source_branch_id)
        //   → این شعبه کار را برای آن شعبه انجام داده (طلبِ این شعبه).
        // علاوه بر آن، فاکتورهای `branch_receivables` و پرداختی‌هایشان هم لحاظ می‌شوند.
        if ($party === 'branch') {
            $viewerBranch = array_key_exists('viewer_branch_id', $opts) ? (int) $opts['viewer_branch_id'] : 0;

            // ── ۱) کیس‌های بین‌شعبه‌ای (کارِ انجام‌شده) ──
            $cw = ['c.branch_id = ?', 'c.source_branch_id IS NOT NULL',
                   'c.status_id <> 5', 'COALESCE(c.total_price, 0) > 0'];
            $cp = [$userId];
            if ($viewerBranch > 0 && $viewerBranch !== $userId) {
                $cw[] = 'c.source_branch_id = ?';
                $cp[] = $viewerBranch;
            }
            $st = $db->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(c.total_price), 0) AS total
                                FROM cases c WHERE ' . implode(' AND ', $cw));
            $st->execute($cp);
            $cr = $st->fetch() ?: ['cnt' => 0, 'total' => 0];
            $out['uninvoiced_count'] = (int) $cr['cnt'];
            $out['uninvoiced_raw']   = (float) $cr['total'];

            // ── ۲) فاکتورهای بین‌شعبه‌ای (branch_receivables) ──
            $bw = [];
            $bp = [];
            if ($viewerBranch > 0 && $viewerBranch !== $userId) {
                $bw[] = '((br.branch_id = ? AND br.partner_branch_id = ?) OR (br.branch_id = ? AND br.partner_branch_id = ?))';
                $bp[] = $userId; $bp[] = $viewerBranch;
                $bp[] = $viewerBranch; $bp[] = $userId;
            } else {
                $bw[] = 'br.branch_id = ?';
                $bp[] = $userId;
            }
            $bwSql = implode(' AND ', $bw);

            $st = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(br.total_amount), 0) AS total
                                FROM branch_receivables br WHERE $bwSql");
            $st->execute($bp);
            $br = $st->fetch() ?: ['cnt' => 0, 'total' => 0];
            $out['invoice_count'] = (int) $br['cnt'];
            $out['invoiced_raw']  = (float) $br['total'];

            $st = $db->prepare("SELECT COALESCE(SUM(p.amount), 0)
                                FROM doctor_payments p
                                JOIN branch_receivables br ON br.id = p.branch_receivable_id
                                WHERE $bwSql");
            $st->execute($bp);
            $out['paid']     = (float) $st->fetchColumn();
            $out['paid_raw'] = $out['paid'];

            // بدهی کلِ بین‌شعبه‌ای = کارِ انجام‌شده (کیس‌ها) + فاکتورها − پرداختی‌ها
            $out['total']      = ($out['uninvoiced_raw'] + $out['invoiced_raw']) - $out['paid'];
            $out['invoiced']   = $out['invoiced_raw'] - $out['paid'];
            $out['uninvoiced'] = $out['uninvoiced_raw'];
            return $out;
        }

        // ══════════════════════════════════════════════════════════════
        // پزشک / کلینیک / لابراتوار
        // ══════════════════════════════════════════════════════════════
        //
        // ── شرطِ مالکیت کیس (هر کیس فقط یک پرداخت‌کننده) ──
        //   • «کار از لابراتوار همکار» (lab_in) → لابراتوار (طرف‌حساب ما)
        //   • «برون‌سپاری به لابراتوار» (lab_out) و برون‌سپاری جانبی → پزشک/کلینیک
        //     (بدهی پزشک/کلینیک مستقل از حساب ما با لابراتوار است)
        //   • کلینیک (clinic_id) → کلینیک ؛ وگرنه → پزشک
        $labInCond    = "COALESCE(c.case_type, 'doctor') = 'lab_in'";
        $notLabInCond = "(c.case_type IS NULL OR c.case_type <> 'lab_in')";
        // سهم لابراتوار در فاکتور پزشک/کلینیک فقط برای کیس‌های lab_in (کار از لابراتوار) است
        $labCond = $labInCond;

        if ($party === 'lab') {
            // لابراتوار فقط بابت کیس‌های «کار از لابراتوار همکار» طرف‌حساب ماست.
            $caseOwnerSql = "($labInCond AND c.lab_id = ?)";
            $caseOwnerParams = [$userId];
            // فاکتور لابراتوار: INV-LAB صادرشده به نام خودش
            $invoiceOwnerSql = "(i.invoice_number LIKE 'INV-LAB%' AND (i.doctor_id = ? OR (i.doctor_id IS NULL AND i.doctor_name = (SELECT full_name FROM users WHERE id = ?))))";
            $invoiceOwnerParams = [$userId, $userId];
            $payOwnerSql = "(dp.doctor_id = ? OR (dp.doctor_id IS NULL AND dp.doctor_name = (SELECT full_name FROM users WHERE id = ?)))";
            $payOwnerParams = [$userId, $userId];
        } elseif ($party === 'clinic') {
            // کلینیک: کیس‌های clinic_id = این کلینیک به‌جز «کار از لابراتوار همکار» (lab_in).
            $caseOwnerSql = "c.clinic_id = ? AND $notLabInCond";
            $caseOwnerParams = [$userId];
            $invoiceOwnerSql = "i.doctor_id = ? AND i.invoice_number NOT LIKE 'INV-LAB%'";
            $invoiceOwnerParams = [$userId];
            $payOwnerSql = 'dp.doctor_id = ?';
            $payOwnerParams = [$userId];
        } else { // doctor
            // پزشک: کیس‌های خودش (بدون کلینیک) به‌جز «کار از لابراتوار همکار» (lab_in).
            // کیس‌های lab_out و برون‌سپاری جانبی هم بدهی پزشک هستند.
            $caseOwnerSql = "c.doctor_id = ? AND c.clinic_id IS NULL AND $notLabInCond";
            $caseOwnerParams = [$userId];
            $invoiceOwnerSql = "i.doctor_id = ? AND i.invoice_number NOT LIKE 'INV-LAB%'";
            $invoiceOwnerParams = [$userId];
            $payOwnerSql = 'dp.doctor_id = ?';
            $payOwnerParams = [$userId];
        }

        // ── ۱) مجموع مبلغ فاکتورها ──
        //
        // ⚠️ تفکیک فاکتور: فقط کیس‌های «کار از لابراتوار همکار» (lab_in) مالیِ لابراتوارند،
        //    پس اگر روی فاکتور پزشک/کلینیک هم آمده باشند باید از فاکتور او جدا شوند.
        //    کیس‌های lab_out (برون‌سپاری) و برون‌سپاری جانبی متعلق به پزشک/کلینیک‌اند
        //    و از فاکتور او جدا نمی‌شوند (حساب لابراتوار مستقل است).
        //    مبنای تفکیک: `invoice_items` (هر آیتم به کیس خودش وصل است).
        $invWhere = [$invoiceOwnerSql];
        $invParams = $invoiceOwnerParams;
        if ($branchId !== null && $branchId > 0 && $party !== 'lab') {
            $invWhere[] = "COALESCE(i.branch_id, (SELECT u2.branch_id FROM users u2 WHERE u2.id = i.doctor_id)) = ?";
            $invParams[] = (int) $branchId;
        }
        $invWhereSql = implode(' AND ', $invWhere);

        if ($party === 'lab') {
            // لابراتوار: کل مبلغ فاکتورهای INV-LAB خودش.
            $st = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(i.total_amount), 0) AS total
                                FROM doctor_invoices i WHERE $invWhereSql");
            $st->execute($invParams);
            $invRow = $st->fetch() ?: ['cnt' => 0, 'total' => 0];
            $out['invoice_count'] = (int) $invRow['cnt'];
            $out['invoiced_raw']  = (float) $invRow['total'];
            $out['inv_lab_share'] = 0.0;
        } else {
            // پزشک/کلینیک: اقلامِ فاکتور بر اساس مالکیتِ کیس تفکیک می‌شوند.
            //   own      = آیتم‌های بدون کیس (تخفیف) + آیتم‌های کیسِ خودی
            //   labShare = آیتم‌های کیسِ لابراتواری (از فاکتور کسر می‌شود)
            // شرطِ «کیسِ خودی» = دقیقاً همان `$caseOwnerSql` (با alias «c»).
            $ownSql = "COALESCE(SUM(CASE
                        WHEN ii.case_id IS NULL THEN ii.total_amount
                        WHEN ($caseOwnerSql) THEN ii.total_amount
                        ELSE 0 END), 0)";
            $labSql = "COALESCE(SUM(CASE
                        WHEN ii.case_id IS NOT NULL AND $labCond
                        THEN ii.total_amount ELSE 0 END), 0)";
            $st = $db->prepare("SELECT $ownSql AS own_amount, $labSql AS lab_amount,
                    COUNT(DISTINCT i.id) AS inv_cnt
                FROM doctor_invoices i
                LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
                LEFT JOIN cases c ON c.id = ii.case_id
                WHERE $invWhereSql");
            // پارامترها: اول پارامترهای شرطِ کیسِ خودی (که در CASE آمده‌اند)، بعد پارامترهای فاکتور.
            $st->execute(array_merge($caseOwnerParams, $invParams));
            $sp = $st->fetch() ?: ['own_amount' => 0, 'lab_amount' => 0, 'inv_cnt' => 0];
            $out['invoice_count'] = (int) $sp['inv_cnt'];
            $out['invoiced_raw']  = (float) $sp['own_amount'];
            $out['inv_lab_share'] = (float) $sp['lab_amount'];

            // اگر هیچ آیتمی ثبت نشده بود (دادهٔ قدیمی)، مبلغ کل فاکتور مبنا می‌شود.
            $st = $db->prepare("SELECT COALESCE(SUM(i.total_amount), 0) FROM doctor_invoices i WHERE $invWhereSql");
            $st->execute($invParams);
            $invTotal = (float) $st->fetchColumn();
            if ($out['invoiced_raw'] + $out['inv_lab_share'] < 0.01 && $invTotal > 0) {
                $out['invoiced_raw'] = $invTotal;
            }
        }

        // ── ۲) مجموع پرداختی‌ها ──
        //   پرداختیِ کل، سپس تفکیک به نسبت (کل فاکتور = خودی + لابراتواری).
        $payWhere = [$payOwnerSql];
        $payParams = $payOwnerParams;
        if ($branchId !== null && $branchId > 0) {
            $payWhere[] = 'dp.branch_id = ?';
            $payParams[] = (int) $branchId;
        }
        $st = $db->prepare('SELECT COALESCE(SUM(dp.amount), 0) FROM doctor_payments dp WHERE ' . implode(' AND ', $payWhere));
        $st->execute($payParams);
        $out['paid_raw'] = (float) $st->fetchColumn();

        if ($party !== 'lab' && ($out['inv_lab_share'] ?? 0) > 0.01) {
            $totalInv = $out['invoiced_raw'] + $out['inv_lab_share'];
            $ownShare = $totalInv > 0 ? ($out['invoiced_raw'] / $totalInv) : 1.0;
            $out['paid']     = $out['paid_raw'] * $ownShare;   // سهمِ خودی
            $out['paid_lab'] = $out['paid_raw'] - $out['paid'];
        } else {
            $out['paid']     = $out['paid_raw'];
            $out['paid_lab'] = 0.0;
        }

        // ── ۳) مجموع هزینهٔ کیس‌های خودش ──
        $caseWhere = [$caseOwnerSql, 'c.status_id <> 5', 'COALESCE(c.total_price, 0) > 0'];
        $caseParams = $caseOwnerParams;
        if ($branchId !== null && $branchId > 0) {
            $caseWhere[] = 'c.branch_id = ?';
            $caseParams[] = (int) $branchId;
        }
        $st = $db->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(c.total_price), 0) AS total
                            FROM cases c WHERE ' . implode(' AND ', $caseWhere));
        $st->execute($caseParams);
        $caseRow = $st->fetch() ?: ['cnt' => 0, 'total' => 0];
        $out['uninvoiced_count'] = (int) $caseRow['cnt'];
        $out['uninvoiced_raw']   = (float) $caseRow['total'];

        // ── ۴) بدهی‌ها ──
        //   بدهی کل        = هزینهٔ کیس‌های خودش − پرداختیِ سهمِ خودی
        //   بدهی فاکتورشده = مبلغ فاکتورِ خودی   − پرداختیِ سهمِ خودی
        //   بدهی فاکتورنشده = بدهی کل − بدهی فاکتورشده
        $out['total']      = $out['uninvoiced_raw'] - $out['paid'];
        $out['invoiced']   = $out['invoiced_raw']   - $out['paid'];
        $out['uninvoiced'] = $out['total'] - $out['invoiced'];
    } catch (\Throwable $e) {
        // اگر جدول‌ها/ستون‌های مرتبط موجود نبودند، صفحه نباید بشکند.
        return $out;
    }

    return $out;
}

/**
 * ⭐ «خالص حسابِ هر شعبه» — تصویر لحظه‌ای (مستقل از بازهٔ تاریخ).
 *
 * برای هر شعبه، خالصِ حساب با هر طرف‌حساب در چهار گروه برمی‌گردد:
 *   doctors  = پزشکان   (فاکتور INV-… )
 *   clinics  = کلینیک‌ها (فاکتور INV-CLN…)
 *   labs     = لابراتوارهای **همین شعبه**  (INV-LAB منهای فاکتور برون‌سپاری)
 *   branches = شعبه‌های همکار (فاکتور طلب از شعبه + کار بین‌شعبه‌ایِ صورتحساب‌نشده)
 *
 * علامت‌ها: مثبت = طرف‌حساب به این شعبه بدهکار است، منفی = این شعبه به طرف‌حساب بدهکار است.
 *
 * ── قواعدِ «هر مبلغ دقیقاً یک بار» (منبعِ باگِ قبلی) ──────────────────────
 *  ۱) کیسی که «فاکتور طلب از شعبه» دارد (`cases.receivable_invoice_id`) فقط از راه
 *     همان فاکتور حساب می‌شود؛ نه به‌عنوان کارِ فاکتورنشده و نه از راه فاکتورِ
 *     برون‌سپاری‌اش. (قبلاً هم فاکتور و هم کیس شمرده می‌شد ⇒ بدهی چند برابر.)
 *  ۲) کیسی که فاکتور برون‌سپاری دارد (`cases.outsource_invoice_id`) از راه همان
 *     فاکتور حساب می‌شود، نه به‌عنوان «کارِ فاکتورنشده».
 *  ۳) هر رابطه‌ای که طرفِ آن **لابراتوارِ شعبهٔ دیگر** باشد، در گروه «شعبه‌های همکار»
 *     حساب می‌شود (پول به آن شعبه می‌رود)، نه در گروه لابراتوارها.
 *  ۴) نتیجه: خالصِ هر دو شعبه با هم قرینه است (Σ = ۰) و هیچ مبلغی دو بار نمی‌آید.
 *
 * ── بیش‌پرداخت ────────────────────────────────────────────────────────────
 * اگر شعبه‌ای بیشتر از مبلغ فاکتورِ طلب پرداخت کند، `due` منفی می‌شود و همان‌طور
 * منفی (به‌عنوان طلبِ ما از آن شعبه) در محاسبه می‌ماند — هیچ‌جا صفر/گُرِد نمی‌شود.
 * مقدار بیش‌پرداخت هم در کلید `overpaid` هر ردیف برگردانده می‌شود.
 *
 * @return array{
 *   names:  array<int,string>,
 *   groups: array<int,array{doctors:array,labs:array,clinics:array,branches:array}>,
 *   totals: array<int,array<string,float>>
 * }
 */
function branchNetBreakdown(): array
{
    $result = ['names' => [], 'groups' => [], 'totals' => []];

    try {
        $branches = getAllBranches();
    } catch (\Throwable $e) {
        $branches = [];
    }
    foreach ($branches as $br) {
        $result['names'][(int) $br['id']] = (string) $br['name'];
    }
    if (!isset($result['names'][1])) {
        $result['names'][1] = 'شعبه اصلی';
    }
    foreach (array_keys($result['names']) as $bId) {
        $result['groups'][$bId] = ['doctors' => [], 'clinics' => [], 'labs' => [], 'branches' => []];
    }

    // شعبه‌ای که در جدول branches نیست (مثلاً حذف شده) هم باید کارتش ساخته شود،
    // وگرنه مبالغِ آن بی‌صدا از گزارش می‌افتند.
    $registerBranch = static function ($id) use (&$result): void {
        $id = (int) $id;
        if ($id <= 0) {
            return;
        }
        if (!isset($result['names'][$id])) {
            $result['names'][$id] = 'شعبه ' . $id;
        }
        if (!isset($result['groups'][$id])) {
            $result['groups'][$id] = ['doctors' => [], 'clinics' => [], 'labs' => [], 'branches' => []];
        }
    };

    try {
        $db = db();

        // کشِ شعبهٔ هر کاربر (جلوگیری از کوئری تکراری داخل حلقه‌ها)
        $branchOfUser = static function (int $uid): int {
            static $cache = [];
            if ($uid <= 0) {
                return 0;
            }
            if (!array_key_exists($uid, $cache)) {
                $cache[$uid] = 0;
                try {
                    $st = db()->prepare('SELECT branch_id FROM users WHERE id = ?');
                    $st->execute([$uid]);
                    $cache[$uid] = (int) ($st->fetchColumn() ?: 0);
                } catch (\Throwable $e) {
                }
            }
            return $cache[$uid];
        };
        $fallbackBranch = static function ($branchId, int $userId) use ($branchOfUser): int {
            $b = (int) ($branchId ?: 0);
            if ($b <= 0) {
                $b = $branchOfUser($userId);
            }
            return $b > 0 ? $b : 1;
        };

        // ── خالصِ بین‌شعبه‌ای: [creditor][debtor] = ['recv','pay','overpaid'] ──
        $brAgg = [];
        // $invoiced = بخشِ «فاکتورشده منهای پرداخت‌شده» از این مبلغ (۰ = کار فاکتورنشده)
        $addPair = static function (int $creditor, int $debtor, float $amount, float $overpaid = 0.0, float $invoiced = 0.0) use (&$brAgg, $registerBranch) {
            if ($creditor <= 0 || $debtor <= 0 || $creditor === $debtor) {
                return;
            }
            if (abs($amount) < 0.005 && $overpaid <= 0.005) {
                return;
            }
            $registerBranch($creditor);
            $registerBranch($debtor);
            if (!isset($brAgg[$creditor][$debtor])) {
                $brAgg[$creditor][$debtor] = ['recv' => 0.0, 'pay' => 0.0, 'invoiced' => 0.0, 'overpaid' => 0.0, 'overpaid_mine' => false];
            }
            if (!isset($brAgg[$debtor][$creditor])) {
                $brAgg[$debtor][$creditor] = ['recv' => 0.0, 'pay' => 0.0, 'invoiced' => 0.0, 'overpaid' => 0.0, 'overpaid_mine' => false];
            }
            $brAgg[$creditor][$debtor]['recv'] += $amount;
            $brAgg[$debtor][$creditor]['pay'] += $amount;
            $brAgg[$creditor][$debtor]['invoiced'] += $invoiced;
            $brAgg[$debtor][$creditor]['invoiced'] -= $invoiced;
            if ($overpaid > 0.005) {
                // «overpaid_mine» = این شعبه (صاحبِ کارت) بوده که بیشتر پرداخت کرده
                $brAgg[$creditor][$debtor]['overpaid'] += $overpaid;
                $brAgg[$creditor][$debtor]['overpaid_mine'] = false;
                $brAgg[$debtor][$creditor]['overpaid'] += $overpaid;
                $brAgg[$debtor][$creditor]['overpaid_mine'] = true;
            }
        };

        // مبلغِ برون‌سپاریِ یک کیس (همان منطقِ getUninvoicedInboundPartnerCases)
        $caseOutsourceAmount = static function (array $row): float {
            $isLabOut = (($row['case_type'] ?? '') === 'lab_out');
            $qty = $isLabOut ? (int) ($row['quantity'] ?? 1) : (int) ($row['outsourced_qty'] ?? 0);
            if ($qty <= 0) {
                return 0.0;
            }
            $svcId = $isLabOut ? (int) ($row['service_id'] ?? 0) : (int) ($row['outsourced_service_id'] ?? 0);
            $labId = $isLabOut ? (int) ($row['lab_id'] ?? 0) : (int) ($row['outsourced_lab_id'] ?? 0);
            $rate = ($row['outsourced_rate'] !== null && $row['outsourced_rate'] !== '')
                ? (float) $row['outsourced_rate']
                : (float) (getOutsourceRate($labId, $svcId, (int) ($row['branch_id'] ?? 0)) ?? 0.0);
            return $rate > 0 ? (float) round($rate * $qty) : 0.0;
        };

        // ═══════════════ ۱) پزشکان و کلینیک‌ها ═══════════════
        try {
            $stmt = $db->query("
                SELECT i.branch_id, i.doctor_id, i.invoice_number,
                       COALESCE(u.full_name, i.doctor_name, '—') AS party,
                       u.role AS urole,
                       i.total_amount, COALESCE(pa.applied, 0) AS applied
                FROM doctor_invoices i
                LEFT JOIN users u ON u.id = i.doctor_id
                LEFT JOIN (SELECT invoice_id, SUM(amount_applied) AS applied
                           FROM doctor_payment_invoices GROUP BY invoice_id) pa ON pa.invoice_id = i.id
            ");
            $agg = [];
            foreach ($stmt->fetchAll() as $r) {
                // فاکتورهای لابراتوار در بخش ۲ حساب می‌شوند
                if (strpos((string) $r['invoice_number'], 'INV-LAB') === 0) {
                    continue;
                }
                $bId = $fallbackBranch($r['branch_id'] ?? 0, (int) $r['doctor_id']);
                $isClinic = ($r['urole'] === 'clinic') || (strpos((string) $r['invoice_number'], 'INV-CLN') === 0);
                $group = $isClinic ? 'clinics' : 'doctors';
                $uid = (int) $r['doctor_id'];
                $key = $uid . '|' . $r['party'];
                if (!isset($agg[$bId][$group][$key])) {
                    $agg[$bId][$group][$key] = ['name' => $r['party'], 'amount' => 0.0, 'count' => 0, 'uid' => $uid];
                }
                $agg[$bId][$group][$key]['amount'] += (float) $r['total_amount'] - (float) $r['applied'];
                $agg[$bId][$group][$key]['count']++;
            }
            foreach ($agg as $bId => $groupItems) {
                if (!isset($result['groups'][$bId])) {
                    continue;
                }
                foreach ($groupItems as $g => $items) {
                    foreach ($items as $it) {
                        if (abs($it['amount']) < 0.01) {
                            continue;
                        }
                        $result['groups'][$bId][$g][] = $it;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        // ═══════════════ ۲) لابراتوارها ═══════════════
        $labAgg = [];   // [branchId][key] = ['name','recv','pay','count','uid']
        $labRow = static function (int $bId, string $key, string $name, int $uid) use (&$labAgg, $registerBranch): void {
            if ($bId <= 0) {
                return;
            }
            $registerBranch($bId);
            if (!isset($labAgg[$bId][$key])) {
                $labAgg[$bId][$key] = ['name' => $name, 'recv' => 0.0, 'pay' => 0.0, 'count' => 0, 'uid' => $uid];
            }
        };

        // ۲-الف) فاکتورهای INV-LAB (لابراتوار به ما بدهکار است)
        try {
            $stmt = $db->query("
                SELECT i.id, i.branch_id, i.doctor_id, i.doctor_name,
                       COALESCE(u.full_name, i.doctor_name, '—') AS party,
                       u.branch_id AS lab_branch,
                       i.total_amount, COALESCE(pa.applied, 0) AS applied,
                       (SELECT COUNT(*) FROM invoice_items ii
                         WHERE ii.invoice_id = i.id AND ii.case_id IS NOT NULL) AS case_cnt,
                       (SELECT COUNT(*) FROM invoice_items ii
                          JOIN cases c2 ON c2.id = ii.case_id
                         WHERE ii.invoice_id = i.id AND c2.receivable_invoice_id IS NOT NULL) AS rec_cnt
                FROM doctor_invoices i
                LEFT JOIN users u ON u.id = i.doctor_id
                LEFT JOIN (SELECT invoice_id, SUM(amount_applied) AS applied
                           FROM doctor_payment_invoices GROUP BY invoice_id) pa ON pa.invoice_id = i.id
                WHERE i.invoice_number LIKE 'INV-LAB%'
            ");
            foreach ($stmt->fetchAll() as $r) {
                // کیس‌های همین فاکتور از راه «فاکتور طلب از شعبه» رفته‌اند → دوباره شمرده نشود
                if ((int) ($r['rec_cnt'] ?? 0) > 0) {
                    continue;
                }
                $due = (float) $r['total_amount'] - (float) $r['applied'];
                if (abs($due) < 0.005) {
                    continue;
                }
                $bId = $fallbackBranch($r['branch_id'] ?? 0, (int) $r['doctor_id']);
                $labBranch = (int) ($r['lab_branch'] ?? 0);
                $labId = (int) ($r['doctor_id'] ?? 0);
                if ($labBranch > 0 && $labBranch !== $bId) {
                    // لابراتوارِ شعبهٔ دیگر → رابطهٔ بین‌شعبه‌ای (طلبِ این شعبه از آن شعبه)
                    $addPair($bId, $labBranch, $due, 0.0, $due);
                    continue;
                }
                $key = ($labId ?: $r['party']) . '|' . $r['party'];
                $labRow($bId, $key, (string) $r['party'], $labId);
                $labAgg[$bId][$key]['recv'] += $due;
                $labAgg[$bId][$key]['count']++;
            }
        } catch (\Throwable $e) {
        }

        // ۲-ب) کارهای فاکتورنشدهٔ لابراتوری (lab_id پر)
        try {
            $stmt = $db->query("
                SELECT c.id, c.lab_id, c.branch_id, c.source_branch_id, c.case_type,
                       COALESCE(c.total_price, 0) AS price,
                       c.service_id, c.quantity, c.outsourced_lab_id, c.outsourced_service_id,
                       c.outsourced_qty, c.outsourced_rate,
                       c.receivable_invoice_id, c.outsource_invoice_id,
                       COALESCE(u.full_name, CONCAT('لابراتوار #', c.lab_id)) AS party,
                       u.branch_id AS lab_branch
                FROM cases c
                LEFT JOIN users u ON u.id = c.lab_id
                WHERE c.lab_id IS NOT NULL
                  AND c.invoice_id IS NULL
                  AND c.status_id <> 5
            ");
            foreach ($stmt->fetchAll() as $r) {
                // پوشش‌داده‌شده با فاکتور طلب از شعبه یا فاکتور برون‌سپاری → این‌جا نه
                if (!empty($r['receivable_invoice_id']) || !empty($r['outsource_invoice_id'])) {
                    continue;
                }
                $bId = $fallbackBranch($r['branch_id'] ?? 0, (int) $r['lab_id']);
                $labId = (int) $r['lab_id'];
                $labBranch = (int) ($r['lab_branch'] ?? 0);

                if ($r['case_type'] === 'lab_in') {
                    // کار از لابراتوار → لابراتوار به ما بدهکار است
                    $amt = (float) $r['price'];
                    if ($amt <= 0) {
                        continue;
                    }
                    if ($labBranch > 0 && $labBranch !== $bId) {
                        $addPair($bId, $labBranch, $amt);
                        continue;
                    }
                    $key = $labId . '|' . $r['party'];
                    $labRow($bId, $key, (string) $r['party'], $labId);
                    $labAgg[$bId][$key]['recv'] += $amt;
                    $labAgg[$bId][$key]['count']++;
                    continue;
                }

                // ما کار به لابراتوار داده‌ایم → بدهیِ ما
                $amt = $caseOutsourceAmount($r);
                if ($amt <= 0) {
                    continue;
                }
                // اگر همین کیس رابطهٔ بین‌شعبه‌ای دارد، در بخش ۳ حساب می‌شود (نه این‌جا)
                $srcBranch = (int) ($r['source_branch_id'] ?? 0);
                if ($srcBranch > 0 && $srcBranch !== $bId) {
                    continue;
                }
                if ($labBranch > 0 && $labBranch !== $bId) {
                    $addPair($labBranch, $bId, $amt);
                    continue;
                }
                $key = $labId . '|' . $r['party'];
                $labRow($bId, $key, (string) $r['party'], $labId);
                $labAgg[$bId][$key]['pay'] += $amt;
                $labAgg[$bId][$key]['count']++;
            }
        } catch (\Throwable $e) {
        }

        // ۲-ج) فاکتورهای برون‌سپاری (ما به لابراتوار بدهکاریم)
        try {
            $stmt = $db->query("
                SELECT oi.id, oi.lab_id, oi.branch_id, oi.total_amount,
                       COALESCE(u.full_name, CONCAT('لابراتوار #', oi.lab_id)) AS party,
                       u.branch_id AS lab_branch,
                       COALESCE(ep.paid, 0) AS paid,
                       (SELECT COUNT(*) FROM cases c
                         WHERE c.outsource_invoice_id = oi.id) AS case_cnt,
                       (SELECT COUNT(*) FROM cases c
                         WHERE c.outsource_invoice_id = oi.id AND c.receivable_invoice_id IS NOT NULL) AS rec_cnt
                FROM outsource_invoices oi
                LEFT JOIN users u ON u.id = oi.lab_id
                LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid
                           FROM expense_payments WHERE expense_type = 'outsource' GROUP BY invoice_id) ep ON ep.invoice_id = oi.id
            ");
            foreach ($stmt->fetchAll() as $r) {
                // کیس‌های همین فاکتور از راه «فاکتور طلب از شعبه» هم صورتحساب شده‌اند → دوباره شمرده نشود
                if ((int) ($r['rec_cnt'] ?? 0) > 0) {
                    continue;
                }
                $due = (float) $r['total_amount'] - (float) $r['paid'];
                if (abs($due) < 0.005) {
                    continue;
                }
                $labId = (int) $r['lab_id'];
                $labBranch = (int) ($r['lab_branch'] ?? 0);
                // شعبهٔ بدهکار = شعبهٔ صادرکنندهٔ فاکتور برون‌سپاری
                $ownerBranch = (int) ($r['branch_id'] ?: 0);
                if ($ownerBranch <= 0) {
                    $ownerBranch = $labBranch > 0 ? $labBranch : 1;
                }
                if ($labBranch > 0 && $labBranch !== $ownerBranch) {
                    // لابراتوارِ شعبهٔ دیگر → بدهیِ این شعبه به آن شعبه
                    $addPair($labBranch, $ownerBranch, $due, 0.0, $due);
                    continue;
                }
                $key = $labId . '|' . $r['party'];
                $labRow($ownerBranch, $key, (string) $r['party'], $labId);
                $labAgg[$ownerBranch][$key]['pay'] += $due;
                $labAgg[$ownerBranch][$key]['count']++;
            }
        } catch (\Throwable $e) {
        }

        // ۲-د) برون‌سپاریِ جانبیِ فاکتورنشده (outsourced_lab_id پر)
        try {
            $stmt = $db->query("
                SELECT c.id, c.outsourced_lab_id, c.branch_id, c.source_branch_id,
                       c.outsourced_service_id, c.outsourced_rate, c.outsourced_qty,
                       c.case_type, c.lab_id, c.receivable_invoice_id, c.service_id,
                       c.quantity, COALESCE(c.total_price, 0) AS price,
                       COALESCE(u.full_name, CONCAT('لابراتوار #', c.outsourced_lab_id)) AS party,
                       u.branch_id AS lab_branch
                FROM cases c
                LEFT JOIN users u ON u.id = c.outsourced_lab_id
                WHERE c.outsourced_lab_id IS NOT NULL
                  AND c.outsource_invoice_id IS NULL
                  AND c.status_id <> 5
                  AND c.outsourced_service_id IS NOT NULL
                  AND COALESCE(c.outsourced_qty, 0) > 0
            ");
            foreach ($stmt->fetchAll() as $r) {
                // همان لابراتوار مالکِ کیس است → در ۲-ب آمده
                if ((int) ($r['lab_id'] ?? 0) === (int) $r['outsourced_lab_id']) {
                    continue;
                }
                if (!empty($r['receivable_invoice_id'])) {
                    continue;
                }
                $bId = $fallbackBranch($r['branch_id'] ?? 0, (int) $r['outsourced_lab_id']);
                $srcBranch = (int) ($r['source_branch_id'] ?? 0);
                if ($srcBranch > 0 && $srcBranch !== $bId) {
                    continue;   // رابطهٔ بین‌شعبه‌ای → بخش ۳
                }
                $amt = $caseOutsourceAmount($r);
                if ($amt <= 0) {
                    continue;
                }
                $labId = (int) $r['outsourced_lab_id'];
                $labBranch = (int) ($r['lab_branch'] ?? 0);
                if ($labBranch > 0 && $labBranch !== $bId) {
                    $addPair($labBranch, $bId, $amt);
                    continue;
                }
                $key = $labId . '|' . $r['party'];
                $labRow($bId, $key, (string) $r['party'], $labId);
                $labAgg[$bId][$key]['pay'] += $amt;
                $labAgg[$bId][$key]['count']++;
            }
        } catch (\Throwable $e) {
        }

        foreach ($labAgg as $bId => $items) {
            if (!isset($result['groups'][$bId])) {
                continue;
            }
            foreach ($items as $it) {
                $net = $it['recv'] - $it['pay'];
                if (abs($net) < 0.01) {
                    continue;
                }
                $result['groups'][$bId]['labs'][] = [
                    'name'   => $it['name'],
                    'amount' => $net,
                    'recv'   => $it['recv'],
                    'pay'    => $it['pay'],
                    'count'  => $it['count'],
                    'uid'    => $it['uid'],
                ];
            }
        }

        // ═══════════════ ۳) شعبه‌های همکار ═══════════════
        // ۳-الف) فاکتورهای طلب از شعبه (due ممکن است به‌خاطر بیش‌پرداخت منفی باشد)
        try {
            $stmt = $db->query("
                SELECT br.id, br.invoice_number, br.branch_id, br.partner_branch_id, br.total_amount,
                       COALESCE(p.paid, 0) AS paid
                FROM branch_receivables br
                LEFT JOIN (SELECT branch_receivable_id, SUM(amount) AS paid
                           FROM doctor_payments
                           WHERE branch_receivable_id IS NOT NULL
                           GROUP BY branch_receivable_id) p ON p.branch_receivable_id = br.id
            ");
            foreach ($stmt->fetchAll() as $r) {
                $own = (int) ($r['branch_id'] ?? 0);
                $partner = (int) ($r['partner_branch_id'] ?? 0);
                if ($own <= 0 || $partner <= 0) {
                    continue;
                }
                $total = (float) $r['total_amount'];
                $paid = (float) $r['paid'];
                $due = $total - $paid;
                $overpaid = $paid > $total + 0.005 ? ($paid - $total) : 0.0;
                $addPair($own, $partner, $due, $overpaid, $due);
            }
        } catch (\Throwable $e) {
        }

        // ۳-ب) کارِ بین‌شعبه‌ایِ صورتحساب‌نشده (نه فاکتور طلب دارد، نه فاکتور برون‌سپاری)
        try {
            $stmt = $db->query("
                SELECT c.id, c.branch_id AS owner_branch, c.source_branch_id, c.case_type,
                       c.lab_id, c.outsourced_lab_id, c.service_id, c.outsourced_service_id,
                       c.quantity, c.outsourced_qty, c.outsourced_rate,
                       c.receivable_invoice_id, c.outsource_invoice_id
                FROM cases c
                WHERE c.source_branch_id IS NOT NULL
                  AND (c.branch_id IS NULL OR c.branch_id <> c.source_branch_id)
                  AND c.receivable_invoice_id IS NULL
                  AND c.outsource_invoice_id IS NULL
                  AND c.status_id <> 5
            ");
            foreach ($stmt->fetchAll() as $r) {
                $owner = (int) ($r['owner_branch'] ?? 0);       // شعبه‌ای که باید پرداخت کند
                $maker = (int) ($r['source_branch_id'] ?? 0);   // شعبه‌ای که کار را انجام داده
                if ($owner <= 0 || $maker <= 0 || $owner === $maker) {
                    continue;
                }
                $row = $r;
                $row['branch_id'] = $owner;
                $amt = $caseOutsourceAmount($row);
                if ($amt <= 0) {
                    continue;
                }
                // maker کار را انجام داده → owner به maker بدهکار است
                $addPair($maker, $owner, $amt);
            }
        } catch (\Throwable $e) {
        }

        foreach ($brAgg as $own => $partners) {
            if (!isset($result['groups'][$own])) {
                continue;
            }
            foreach ($partners as $partnerId => $io) {
                $net = $io['recv'] - $io['pay'];
                if (abs($net) < 0.01 && empty($io['overpaid'])) {
                    continue;
                }
                $result['groups'][$own]['branches'][] = [
                    'name'     => $result['names'][$partnerId] ?? ('شعبه ' . $partnerId),
                    'amount'   => $net,
                    'recv'     => $io['recv'],
                    'pay'      => $io['pay'],
                    'invoiced' => (float) ($io['invoiced'] ?? 0),
                    'overpaid' => $io['overpaid'],
                    'overpaid_mine' => !empty($io['overpaid_mine']),
                    'uid'      => $partnerId,
                    'count'    => 0,
                ];
            }
        }
    } catch (\Throwable $e) {
        // گزارش نباید صفحه را بشکند
    }

    // مرتب‌سازی نزولی بر اساس قدرمطلق + جمعِ هر گروه
    foreach ($result['groups'] as $bId => $groups) {
        $totals = [];
        foreach ($groups as $g => $items) {
            usort($items, static fn($a, $b) => abs($b['amount']) <=> abs($a['amount']));
            $result['groups'][$bId][$g] = $items;
            $totals[$g] = array_sum(array_map(static fn($x) => (float) $x['amount'], $items));
        }
        $totals['grand'] = array_sum($totals);
        $result['totals'][$bId] = $totals;
    }

    return $result;
}