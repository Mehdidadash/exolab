<?php
// panel/view_case.php
require_once __DIR__ . '/auth.php';
require_login();

// CSRF token for AJAX actions
if (empty($_SESSION['_csrf_token'])) {
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['_csrf_token'];
session_write_close();

$id = !empty($_GET['id']) ? (int) $_GET['id'] : 0;
$case = null;
$files = [];
$user = current_user();
$isDoctor = ($user['role'] === 'doctor');
$isDesigner = ($user['role'] === 'designer');

if ($id) {
    $sql = 'SELECT c.*, u.full_name AS doctor_name, u.notes AS doctor_notes, p.title AS service_title, d.full_name AS designer_name,
                   cs.name AS status_name, lab.full_name AS lab_name,
                   olab.full_name AS outsourced_lab_name, os.title AS outsourced_service_title
            FROM cases c
            LEFT JOIN users u ON c.doctor_id = u.id
            LEFT JOIN site_prices p ON c.service_id = p.id
            LEFT JOIN users d ON c.designer_id = d.id
            LEFT JOIN case_statuses cs ON c.status_id = cs.id
            LEFT JOIN users lab ON c.lab_id = lab.id
            LEFT JOIN users olab ON c.outsourced_lab_id = olab.id
            LEFT JOIN site_prices os ON c.outsourced_service_id = os.id
            WHERE c.id = ?';
    $stmt = db()->prepare($sql);
    $stmt->execute([$id]);
    $case = $stmt->fetch() ?: null;

    // ---- کنترل دسترسی -------------------------------------------------------
    // ملاک، «رابطهٔ کاربر با کیس» است، نه فقط نامِ نقش: پزشکِ کیس، طراحِ کیس،
    // لابراتوارِ کیس، لابراتوارِ برون‌سپاری، پزشکانِ زیرمجموعهٔ کلینیک، و در نهایت
    // کارکنان با مجوزِ view_all_cases در محدودهٔ شعبه (منطق در userCanViewCase()).
    // بنابراین کاربری که هم‌زمان «لابراتوار برون‌سپاری» و «طراح» است، اگر هر کدام
    // از این دو رابطه برقرار باشد، اجازهٔ دیدن دارد.
    if ($case && !userCanViewCase((int) $id, $user, $case)) {
        die('دسترسی غیرمجاز — این کیس به حساب کاربری شما مرتبط نیست (کیس #' . (int) $id . ').');
    }

    if ($case) {
        $fstmt = db()->prepare('SELECT cf.*, u.full_name AS uploader_name, u.role AS uploader_role, u.id AS uploader_uid FROM case_files cf LEFT JOIN users u ON u.id = cf.uploader_id WHERE cf.case_id = ? ORDER BY cf.id ASC');
        $fstmt->execute([$id]);
        $files = $fstmt->fetchAll();
        // حریم خصوصیِ طراحان: فایل‌هایی که «طراحِ دیگری» آپلود کرده به این کاربر نشان داده نمی‌شوند
        // (مگر هم‌تیمی/مدیر باشد یا مدیر شعبه/ادمین برای همان فایل دسترسی داده باشد).
        $files = array_values(array_filter($files, static function ($f) use ($user) {
            return canSeeDesignerFile('case_file', (int) ($f['id'] ?? 0), (int) ($f['uploader_id'] ?? 0), $user);
        }));

        // Get sub-cases (children)
        $subStmt = db()->prepare(
            'SELECT c.*, p.title AS service_title, cs.name AS status_name
             FROM cases c
             LEFT JOIN site_prices p ON c.service_id = p.id
             LEFT JOIN case_statuses cs ON c.status_id = cs.id
             WHERE c.parent_id = ?
             ORDER BY c.id ASC'
        );
        $subStmt->execute([$id]);
        $subCases = $subStmt->fetchAll();

        // Get parent case if this is a sub-case
        $parentCase = null;
        if ($case['parent_id']) {
            $pStmt = db()->prepare(
                'SELECT c.*, p.title AS service_title
                 FROM cases c
                 LEFT JOIN site_prices p ON c.service_id = p.id
                 WHERE c.id = ?'
            );
            $pStmt->execute([$case['parent_id']]);
            $parentCase = $pStmt->fetch();
        }

        // لاگ مشاهده صفحه‌ی مشاهده کیس (چه کسی و چه زمانی)
        log_case_activity((int) $case['id'], 'view', 'مشاهده صفحه کیس');
    }
}

$statuses = getAllCaseStatuses();
// طراحانِ قابل انتخاب برای «محول کردن طراحی»: مدیران/کارمندان → همه؛
// مدیر طراح/طراح → فقط خودش و زیرمجموعه‌اش.
$designers = getAssignableDesigners($user);
// طراح پیش‌فرض (برای کیس‌هایی که خدمتشان طراحی لازم دارد)
$defaultDesignerForForm = getDefaultDesigner();
$defaultDesignerId = $defaultDesignerForForm ? (int) $defaultDesignerForForm['id'] : 0;
// طراحِ همین کیس ممکن است غیرفعال یا از شعبه‌ای دیگر باشد و در لیستِ فرم نباشد؛
// در آن صورت گزینه‌اش را اضافه می‌کنیم تا هنگام ویرایش، طراحِ کیس از دست نرود.
// (فقط اگر بیننده اجازهٔ دیدنِ نامِ او را داشته باشد — مدیر طراح نباید نامِ طراحِ
//  خارج از تیمش را ببیند.)
$caseDesignerId = (int) ($case['designer_id'] ?? 0);
$caseDesignerInList = false;
foreach ($designers as $d) {
    if ((int) $d['id'] === $caseDesignerId) { $caseDesignerInList = true; break; }
}
if ($caseDesignerId && !$caseDesignerInList && canSeeDesignerNameOf($caseDesignerId, $user)) {
    $ddStmt = db()->prepare('SELECT id, full_name, is_default_designer FROM users WHERE id = ? LIMIT 1');
    $ddStmt->execute([$caseDesignerId]);
    $ddRow = $ddStmt->fetch();
    if ($ddRow) { array_unshift($designers, $ddRow); }
}
$labs = getAllLabs();
// لیست لابراتوارهای «مقصدِ برون‌سپاری» بدون لابراتوارِ خودِ شعبه (مقصد برای کیسِ فعلی)
$editLabs    = getOutsourceLabOptions((int) ($case['lab_id'] ?? 0));
$editOutLabs = getOutsourceLabOptions((int) ($case['outsourced_lab_id'] ?? 0));
$doctors = getAllDoctors();
// پزشکِ همین کیس ممکن است در لیستِ فیلترشدهٔ شعبه نباشد (کیس‌های بین‌شعبه‌ای).
// در آن صورت گزینه‌اش را به لیست اضافه می‌کنیم تا در فرم ویرایش انتخابی وجود داشته باشد
// و doctor_id خالی/نامعتبر ارسال نشود.
$caseDoctorId = (int) ($case['doctor_id'] ?? 0);
$caseDoctorInList = false;
foreach ($doctors as $d) {
    if ((int) $d['id'] === $caseDoctorId) { $caseDoctorInList = true; break; }
}
if ($caseDoctorId && !$caseDoctorInList) {
    $dStmt = db()->prepare('SELECT id, full_name AS name FROM users WHERE id = ? LIMIT 1');
    $dStmt->execute([$caseDoctorId]);
    $dRow = $dStmt->fetch();
    if ($dRow) { array_unshift($doctors, $dRow); }
}
$prices = getAllPrices();
// انواع اسکن‌بادی فعال — برای فیلدِ «نوع اسکن‌بادی» در فرم ویرایش کیس
// (فقط برای خدماتی که requires_scan_body دارند نمایش داده می‌شود).
$scanBodyTypesForCase = getScanBodyTypes();
// انواع فیکسچر فعال — برای فیلدِ «نوع فیکسچر» در فرم ویرایش کیس
// (فقط برای خدماتی که requires_fixture_type دارند — کاستوم اباتمنت کره‌ای/اروپایی — نمایش داده می‌شود).
$fixtureTypesForCase = getFixtureTypes();
// Whether the current user may edit this case (admin / staff / secretary …)
$canEditCase = has_role('admin') || has_role('branch_admin') || has_permission('edit_cases');
// چه کسی می‌تواند متن کامنت/توضیح فایل را به یادداشت پزشک اضافه کند
// (طراح = نقشِ designer یا کاربری که تیکِ «طراح» دارد)
$canAppendNote = is_admin() || is_designer_user($user) || in_array($user['role'] ?? '', ['technician'], true);
// آیا کاربر می‌تواند فایل‌ها را بین کیس‌ها وصل/جدا کند؟
// (هم‌ارزِ گیتِ permission در link_case_file_to_case.php و unlink_case_file_from_case.php)
$canLinkFiles = is_admin()
    || has_permission('upload_files') || has_permission('upload_design_files') || has_permission('edit_cases')
    || is_designer_user($user) || in_array($user['role'] ?? '', ['doctor'], true);

panel_layout_start('مشاهده کیس');
// مودالِ مسدودکنندهٔ خطای آپلود — تا وقتی کاربر خطا را تأیید نکند، صفحه باز می‌ماند
require_once __DIR__ . '/../includes/upload_error_modal.php';
?>
<style>
    /* ── بزرگ‌ترکردن کلیِ فونت‌های صفحهٔ مشاهدهٔ کیس ──
       فقط روی همین صفحه اثر دارد و بلوک‌های سه‌بعدی/آپلود (که اندازهٔ ثابت دارند)
       را با استثنا بیرون می‌گذارد. */
    .form-card{ font-size:1.02rem; }
    .form-card h3{ font-size:1.85rem; line-height:1.6; }
    .form-card h4{ font-size:1.25rem; line-height:1.7; }
    .form-card label{ font-size:1rem; }
    .form-card p, .form-card li{ line-height:1.95; }
    .form-card table{ font-size:1rem; }
    .form-card table td, .form-card table th{ padding:8px 10px; }
    .form-card .btn{ font-size:.95rem; }
    .form-card small{ font-size:.86rem; }
    /* استثناها: نمایشگر سه‌بعدی، آپلود فایل و مودال‌های فنی */
    #viewer, #viewer-overlay, #case-upload-box, #webview-wrap, #webview-frame, .modal{ font-size:initial; }
</style>
<div class="form-card">
    <?php if (!$case): ?>
        <p>کیسی یافت نشد.</p>
    <?php else: ?>
        <?php if (!empty($case['archived_at'])): ?>
        <div style="background:#f1f5f9; border:1px solid #cbd5e1; border-radius:8px; padding:10px 12px; margin-bottom:12px; color:#334155; line-height:1.9;">
            📦 این کیس <b>آرشیو شده</b> است (کیس قدیمیِ «مرحلهٔ الاینر» که به یک «تحویل مرحله» در کیس طرح درمان تبدیل شده).
            از لیست‌ها پنهان است، ولی فاکتورها و سابقه‌اش دست‌نخورده مانده‌اند.
        </div>
        <?php endif; ?>
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:8px;">
            <h3 style="margin:0; font-size:1.85rem; line-height:1.6;">
                <?php if (caseIsUrgent($case)): ?>
                    <span style="vertical-align:middle; margin-left:6px;"><?= caseUrgentBadge(true) ?></span>
                <?php endif; ?>
                کیس #<?= htmlspecialchars($case['id']) ?> — <?= htmlspecialchars($case['patient_name']) ?>
                <?php if (!empty($case['service_title'])): ?><span style="font-size:1.15rem; font-weight:700; color:#0369a1;">| خدمت: <?= htmlspecialchars($case['service_title']) ?></span><?php endif; ?>
                <?php if (!empty($case['receipt_number'])): ?><span style="font-size:1rem; font-weight:600; color:#64748b;">/ <?= htmlspecialchars($case['receipt_number']) ?></span><?php endif; ?>
            </h3>
            <?php if ($canEditCase): ?>
                <a href="#" id="edit-case-btn" class="btn" style="background:#06B6D4; color:#fff;">✏️ ویرایش کیس</a>
            <?php endif; ?>
        </div>

        <?php
        $isRestricted = in_array($user['role'] ?? '', ['doctor', 'clinic']);
        $isDesigner = ($user['role'] === 'designer');
        $hideFinancial = $isRestricted || $isDesigner;
        // کاربران بیرونی (پزشک/کلینیک/لابراتوار همکار و برون‌سپاری): نام طراحِ واقعی و
        // لابراتوارهای مرتبط با کیس نباید دیده شود؛ به‌جای طراح، «طراح پیش‌فرض» نشان داده می‌شود.
        $isExternalViewer = isExternalCaseViewer($user);
        $extDesignerName = $isExternalViewer ? defaultDesignerDisplayName() : '';

        // Whether the viewer can open this case's doctor profile (designers need it to see the gallery)
        $canViewDoctorProfile = false;
        if (!empty($case['doctor_id'])) {
            $did = (int) $case['doctor_id'];
            $canViewDoctorProfile = has_role('admin')
                || (is_designer_user($user) && designerCanAccessUser($did))
                || (has_role('doctor') && $did === (int) $user['id'])
                || (has_role('clinic') && canAccessDoctor($did));
        }
        ?>

        <?php
        $typeLabels = [
            'doctor' => 'کیس دکتر',
            'lab_in' => 'کار از لابراتوار همکار',
            'lab_out' => 'برونسپاری به لابراتوار',
        ];
        $caseTypeLabel = $typeLabels[$case['case_type'] ?? 'doctor'] ?? 'کیس دکتر';

        // Cross-branch perspective: when a branch user views a case, show whether
        // it is work received from a partner branch ("کار از لابراتوار همکار")
        // or work we outsourced to a partner branch ("برون‌سپاری").
        $myBranchId = currentBranchId();
        if ($myBranchId === null && is_root_admin()) $myBranchId = 1;   // مدیر کل = شعبهٔ مرکزی
        $caseBranchId   = !empty($case['branch_id']) ? (int) $case['branch_id'] : 0;
        $caseSrcBranchId = !empty($case['source_branch_id']) ? (int) $case['source_branch_id'] : 0;
        $inboundPartner = $myBranchId !== null && $caseSrcBranchId === $myBranchId && $caseBranchId !== $myBranchId;
        $outboundPartner = $myBranchId !== null && $caseBranchId === $myBranchId && $caseSrcBranchId !== 0 && $caseSrcBranchId !== $myBranchId;
        $isLabInCross = ($case['case_type'] ?? '') === 'lab_in' && $caseSrcBranchId !== 0 && $caseSrcBranchId !== $caseBranchId;

        $branchLabel = '';
        $branchBadge = '';
        if ($inboundPartner) {
            $branchBadge = '<span class="badge" style="background:#dcfce7; color:#166534;">کار از لابراتوار همکار</span>';
            $branchLabel = 'شعبه/لابراتوار ارسال‌کننده';
        } elseif ($outboundPartner) {
            $branchBadge = '<span class="badge" style="background:#fef3c7; color:#92400e;">برون‌سپاری به همکار</span>';
            $branchLabel = 'شعبه/لابراتوار گیرنده';
        } elseif ($isLabInCross) {
            $branchBadge = '<span class="badge" style="background:#dcfce7; color:#166534;">کار از لابراتوار همکار</span>';
            $branchLabel = 'شعبه/لابراتوار مبدا';
        }
        // Fetch the partner branch name for display (طرفِ مقابل = شعبهٔ مالکِ کیس برای گیرنده، وگرنه شعبهٔ مقصد)
        $partnerBranchName = '';
        if ($inboundPartner || $isLabInCross || $outboundPartner) {
            $partnerBranchId = $inboundPartner ? $caseBranchId : $caseSrcBranchId;
            if ($partnerBranchId > 0) {
                $pb = db()->prepare('SELECT name FROM branches WHERE id = ?');
                $pb->execute([$partnerBranchId]);
                $partnerBranchName = (string) $pb->fetchColumn();
            }
        }

        // پزشک‌ها همیشه کیس خود را «کیس دکتر» می‌بینند — جزئیات برون‌سپاری/همکار برایشان
        // نمایش داده نمی‌شود (نه عنوان نوع کیس، نه برچسب و نه نام شعبهٔ همکار).
        // همین محدودیت برای همهٔ کاربران بیرونی (پزشک/کلینیک/لابراتوار) اعمال می‌شود تا
        // «لابراتوارهای مرتبط با کیس» برایشان افشا نشود.
        if ($isDoctor) {
            $caseTypeLabel = 'کیس دکتر';
        }
        if ($isExternalViewer) {
            $branchBadge = '';
            $branchLabel = '';
            $partnerBranchName = '';
        }
        ?>

        <?php
        // اگر بیننده «انجام‌دهنده/گیرندهٔ کارِ برون‌سپاری» باشد، به‌جای قیمتِ خرده‌فروشیِ
        // شعبهٔ مالک، مبلغِ خودش (نرخ برون‌سپاری × تعداد) نمایش داده شود.
        // مثال: لابراتوار مرکزی روی کیسِ lab_outِ قزوین → ۵٬۰۰۰٬۰۰۰ (نه ۹٬۵۰۰٬۰۰۰).
        $viewerProviderFee = null;
        $provLabId = 0;
        $cTypeP = $case['case_type'] ?? '';
        if ($cTypeP === 'lab_out') {
            $provLabId = (int) ($case['lab_id'] ?? 0);
        } elseif (!empty($case['outsourced_lab_id']) && (int) ($case['outsourced_qty'] ?? 0) > 0) {
            $provLabId = (int) $case['outsourced_lab_id'];
        }
        if ($provLabId > 0) {
            $mbx = currentBranchId();
            if ($mbx === null && is_root_admin()) $mbx = 1;   // مدیر کل = شعبهٔ مرکزی
            // ⚠️ صاحبِ کیس همیشه «قیمتِ خودِ کیس» را می‌بیند؛ نرخِ برون‌سپاری فقط برای
            // طرفِ انجام‌دهنده/شعبهٔ همکار معنا دارد. (باگ: مدیر شعبه‌ای که لابراتوارِ
            // انجام‌دهنده هم به همان شعبه تعلق داشت، نرخِ مخارج را به‌جای فیِ دریافتی می‌دید.)
            $isLabRoleUser = in_array($user['role'] ?? '', ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true);
            $caseOwnerBr = (int) ($case['branch_id'] ?? 0);
            $viewerOwnsCase = !$isLabRoleUser && $mbx !== null && $caseOwnerBr > 0 && $mbx === $caseOwnerBr;
            if (!$viewerOwnsCase) {
                $isCaseProvider = $isLabRoleUser && $provLabId === (int) $user['id'];
                if (!$isCaseProvider) {
                    $plb = db()->prepare('SELECT branch_id FROM users WHERE id = ?');
                    $plb->execute([$provLabId]);
                    $plbId = (int) $plb->fetchColumn();
                    $isCaseProvider = ($mbx !== null && $plbId > 0 && $plbId === $mbx);
                }
                if ($isCaseProvider) {
                    $viewerProviderFee = getInboundReceivableAmount($case);
                }
            }
        }
        ?>

        <?php
        // ─── اطلاعات کیس: هر آیتم یک جفتِ «برچسب/مقدار» است. روی مانیتورهای بزرگ در
        // گریدِ ۴ستونه (= ۸ ستونِ برچسب/مقدار) چیده می‌شود و روی موبایل به یک ستون
        // می‌رسد؛ آیتم‌های بلند (دندان‌ها، توضیحات، مبالغ بین‌شعبه‌ای) تمام‌عرض‌اند.
        $infoItems = [];

        $infoItems[] = [
            'label' => 'نوع کیس',
            'value' => htmlspecialchars($caseTypeLabel) . ($branchBadge ? ' ' . $branchBadge : ''),
        ];
        $infoItems[] = [
            'label' => 'پزشک',
            'value' => $canViewDoctorProfile
                ? '<a href="doctor_view.php?id=' . (int) $case['doctor_id'] . '">' . htmlspecialchars($case['doctor_name'] ?? '—') . '</a>'
                : htmlspecialchars($case['doctor_name'] ?? '—'),
        ];

        if ($branchBadge && $partnerBranchName) {
            $infoItems[] = ['label' => $branchLabel, 'value' => htmlspecialchars($partnerBranchName), 'wide' => true, 'style' => 'background:#f8fafc;'];
        }

        if (!$isExternalViewer && !$hideFinancial && ($inboundPartner || $outboundPartner)) {
            $crossAmt = getInboundReceivableAmount($case);
            $crossNote = $inboundPartner
                ? 'این مبلغ همان هزینه برون‌سپاری است که شعبه مبدا برای این کیس به ما پرداخت می‌کند.'
                : 'این مبلغ همان هزینه برون‌سپاری است که ما برای این کیس به شعبه گیرنده می‌پردازیم.';
            $infoItems[] = [
                'label' => $inboundPartner ? 'طلب ما از شعبه مبدا' : 'بدهی ما به شعبه گیرنده',
                'value' => formatAmountToman($crossAmt) . ' تومان'
                    . '<small style="display:block; font-weight:400; color:#525252; margin-top:2px;">' . $crossNote . '</small>',
                'wide' => true,
                'style' => 'background:' . ($inboundPartner ? '#f0fdf4' : '#fffbeb') . ';',
                'valueStyle' => 'color:' . ($inboundPartner ? '#166534' : '#92400e') . '; font-weight:700;',
            ];
        }

        $infoItems[] = ['label' => 'شماره قبض', 'value' => htmlspecialchars($case['receipt_number'] ?? '—')];
        $infoItems[] = ['label' => 'خدمت', 'value' => htmlspecialchars($case['service_title'] ?? '—')];
        // نوع اسکن‌بادی و نوع اتصال (فقط وقتی روی کیس ثبت شده باشند)
        if (!empty($case['scan_body_type_id'])) {
            $sbName = scanBodyTypeName((int) $case['scan_body_type_id']);
            if ($sbName !== '') {
                $infoItems[] = ['label' => '🧩 نوع اسکن‌بادی', 'value' => htmlspecialchars($sbName)];
            }
        }
        if (isValidConnectionType($case['connection_type'] ?? null)) {
            $infoItems[] = ['label' => '🔩 نوع اتصال', 'value' => htmlspecialchars(connectionTypeLabel((string) $case['connection_type']))];
        }
        if (!empty($case['fixture_type_id'])) {
            $ftName = fixtureTypeName((int) $case['fixture_type_id']);
            if ($ftName !== '') {
                $infoItems[] = ['label' => '🔧 نوع فیکسچر', 'value' => htmlspecialchars($ftName)];
            }
        }
        $infoItems[] = ['label' => 'تاریخ دریافت', 'value' => htmlspecialchars(toJalaliDateFormatted($case['received_date']))];
        $infoItems[] = ['label' => 'مکان / دندان', 'value' => htmlspecialchars(formatCaseLocation($case['location_type'], $case['teeth']))];

        if (($case['location_type'] ?? '') === 'teeth' && !empty($case['teeth'])) {
            $infoItems[] = [
                'label' => 'دندان‌های انتخاب‌شده',
                // نمودار تمام‌عرض: خودِ چارت روی مانیتور بزرگ کشیده می‌شود تا نیمهٔ صفحه خالی نماند.
                'value' => '<div class="ci-teeth-wrap">' . renderTeethChart($case['teeth']) . '</div>',
                'wide' => true,
                'stack' => true,
            ];
        }

        $shCode = trim((string) ($case['shade'] ?? ''));
        $shHex  = caseShadeColor($shCode);
        $infoItems[] = [
            'label' => 'سایه',
            'value' => $shCode === '' ? '—' : htmlspecialchars($shCode),
            'style' => $shHex !== '' ? 'background:' . $shHex . ';' : '',
            'valueStyle' => $shHex !== '' ? 'font-weight:700; color:#1f2937;' : '',
        ];
        $infoItems[] = ['label' => 'تعداد', 'value' => toPersianDigits((int) ($case['quantity'] ?? 1))];
        $infoItems[] = ['label' => 'وضعیت', 'value' => '<span class="badge">' . htmlspecialchars(visibleStatusName($case['status_name'] ?? '—', $user)) . '</span>'];

        if (!$isExternalViewer && !$isDesigner) {
            $labInfoLabel = ($case['case_type'] ?? '') === 'lab_in' ? 'کار از لابراتوار'
                : ((($case['case_type'] ?? '') === 'lab_out') ? 'برون‌سپاری به لابراتوار' : 'لابراتوار');
            $infoItems[] = ['label' => $labInfoLabel, 'value' => htmlspecialchars($case['lab_name'] ?? '—')];
        }
        if (canSeeDesignerInfo()) {
            $infoItems[] = ['label' => 'طراح', 'value' => htmlspecialchars(designerNameForDisplay((int) ($case['designer_id'] ?? 0), (string) ($case['designer_name'] ?? ''), $user))];
        } else {
            // کاربران بیرونی: نام طراحِ واقعی محرمانه است → فقط برچسبِ «طراح پیش‌فرض»
            // (هیچ نامی از طراح — چه طراحِ این کیس، چه طراحِ پیش‌فرض — فاش نمی‌شود.)
            $infoItems[] = [
                'label' => 'طراح',
                'value' => '<span style="color:#64748b;">' . htmlspecialchars($extDesignerName !== '' ? $extDesignerName : '—') . '</span>',
            ];
        }
        // ── درخواست کست از طراح ──
        // طراح (و کاربران داخلی) باید فوراً ببینند که این کیس به کست نیاز دارد.
        if (caseHasCastRequest($case)) {
            $castWhen = !empty($case['cast_requested_at']) ? toJalaliDateTimeFormatted((string) $case['cast_requested_at']) : '';
            $infoItems[] = [
                'label' => 'درخواست کست',
                'value' => caseCastBadge()
                    . ' <span style="color:#5b21b6; font-weight:700;">درخواست کست ثبت شده است</span>'
                    . ($castWhen !== '' ? '<small style="display:block; font-weight:400; color:#6b7280; margin-top:2px;">زمان درخواست: ' . htmlspecialchars($castWhen) . '</small>' : ''),
                'wide' => true,
                'style' => 'background:#faf5ff; border-right:4px solid #8b5cf6;',
                'itemClass' => 'ci-cast-item',
            ];
        }
        // کلینیک: کلینیکِ ثبت‌شده روی خودِ کیس (cases.clinic_id)؛ اگر خالی بود، کلینیک‌های
        // پزشکِ کیس نمایش داده می‌شود تا پزشکی که در دو کلینیک کار می‌کند مشخص باشد.
        // (برای پزشک/کلینیک هم نمایش داده می‌شود؛ اطلاعاتِ مالی نیست.)
        $caseClinicName = '';
        if (!empty($case['clinic_id'])) {
            $ccSt = db()->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
            $ccSt->execute([(int) $case['clinic_id']]);
            $caseClinicName = (string) $ccSt->fetchColumn();
        }
        $docClinicNames = getUserClinicNames((int) ($case['doctor_id'] ?? 0));
        if ($caseClinicName !== '') {
            $clinicValue = htmlspecialchars($caseClinicName) . '<span style="color:#0369a1;"> 🏥 این کیس</span>';
        } elseif ($docClinicNames) {
            $clinicValue = htmlspecialchars(implode('، ', $docClinicNames));
        } else {
            $clinicValue = '—';
        }
        $infoItems[] = ['label' => 'کلینیک', 'value' => $clinicValue];
        if (!$isExternalViewer && !empty($case['outsourced_lab_name']) && !empty($case['outsourced_qty'])) {
            $outsourcedTxt = htmlspecialchars($case['outsourced_lab_name'])
                . ' — ' . htmlspecialchars($case['outsourced_service_title'] ?? 'خدمت')
                . ' (تعداد: ' . toPersianDigits((int) $case['outsourced_qty']) . ')';
            if (isset($case['outsourced_rate']) && $case['outsourced_rate'] !== null) {
                $outsourcedTxt .= ' — نرخ: ' . toPersianDigits(number_format((float) $case['outsourced_rate'])) . ' تومان';
            }
            $infoItems[] = ['label' => 'برون‌سپاری جانبی', 'value' => $outsourcedTxt, 'wide' => true, 'style' => 'background:#f0fdf4;'];
        }
        if (!$hideFinancial) {
            if ($viewerProviderFee !== null) {
                $infoItems[] = [
                    'label' => 'سهم لابراتوار (برون‌سپاری)',
                    'value' => formatAmountToman($viewerProviderFee) . ' تومان'
                        . '<small style="display:block; font-weight:400; color:#525252; margin-top:2px;">مبلغ قابل دریافت بابت انجام این کیس (نرخ برون‌سپاری × تعداد).</small>',
                    'wide' => true,
                    'style' => 'background:#f0fdf4;',
                    'valueStyle' => 'color:#166534; font-weight:700;',
                ];
            } else {
                $infoItems[] = ['label' => 'فی (تومان)', 'value' => $case['unit_price'] ? formatAmountToman($case['unit_price']) : '—'];
                // فی طراحی (نرخ هر واحد) + جمع طراحی (فی × تعداد)
                $designUnit = (float) ($case['design_fee'] ?? 0);
                $designQty  = (int) ($case['quantity'] ?? 1);
                if ($designUnit > 0) {
                    $infoItems[] = ['label' => 'فی طراحی', 'value' => formatAmountToman($designUnit) . ' تومان'
                        . ($designQty > 1 ? '<small style="display:block; font-weight:400; color:#525252; margin-top:2px;">جمع طراحی: ' . formatAmountToman($designUnit * $designQty) . ' تومان (' . toPersianDigits($designQty) . ' واحد)</small>' : '')];
                } else {
                    $infoItems[] = ['label' => 'فی طراحی', 'value' => '—'];
                }
                $infoItems[] = ['label' => 'جمع کل', 'value' => $case['total_price'] ? formatAmountToman($case['total_price']) : '—', 'valueStyle' => 'font-weight:700;'];
            }
        }
        if (!empty($case['doctor_notes'])) {
            // توضیحات پزشک: کشویی (details) + نشانگرِ توجه وقتی خالی نیست.
            // دکمهٔ «پرچم» هشدار بصری است تا بینندهٔ کیس متوجه وجود یادداشت شود.
            $infoItems[] = [
                'label' => '<span class="ci-flag" title="توضیحات پزشک ثبت شده است">⚑</span> توضیحات پزشک',
                'labelRaw' => true,
                'value' => '<details class="ci-details ci-doctor-notes">'
                    . '<summary class="ci-details-summary">'
                    . '<span class="ci-flag" title="یادداشت پزشک دارد">⚑</span>'
                    . '<span>مشاهدهٔ توضیحات پزشک</span>'
                    . '<span class="ci-details-caret">▶</span>'
                    . '</summary>'
                    . '<div class="ci-details-body" style="white-space:pre-wrap; direction:rtl; text-align:right; unicode-bidi:plaintext; line-height:2;">'
                    . nl2br(htmlspecialchars($case['doctor_notes']))
                    . '</div>'
                    . '</details>',
                'wide' => true,
                'style' => 'background:#fffbeb; border-right:4px solid #f59e0b;',
                'itemClass' => 'ci-doctor-notes-item',
            ];
        }
        if (!empty($case['description'])) {
            // توضیحات کیس: پررنگ و درشت تا بیش از بقیهٔ فیلدها به چشم بیاید.
            $infoItems[] = [
                'label' => '📝 توضیحات',
                'value' => '<div class="ci-description" style="white-space:pre-wrap; line-height:2;">' . nl2br(htmlspecialchars($case['description'])) . '</div>',
                'wide' => true,
                'style' => 'background:#eff6ff; border-right:4px solid #2563eb;',
                'itemClass' => 'ci-description-item',
            ];
        }

        // ─── الاینر شفاف: طرح درمان (یک‌بار) + تحویل مرحله‌ای (هر بار چند مرحله برای هر فک) ───
        $isAlignerCase     = serviceIsAligner((int) ($case['service_id'] ?? 0));
        $alignerDeliveries = $isAlignerCase ? getCaseAlignerDeliveries((int) $case['id']) : [];
        $alignerTotals     = $isAlignerCase ? getCaseAlignerTotals((int) $case['id'])
                                            : ['upper' => 0, 'lower' => 0, 'count' => 0, 'amount' => 0.0, 'last_upper' => 0, 'last_lower' => 0];
        $alignerStageSvc   = $isAlignerCase ? alignerStageServiceId((int) $case['service_id']) : 0;
        $alignerStageRow   = $alignerStageSvc ? getPrice($alignerStageSvc) : null;
        $alignerStagePrice = $alignerStageRow ? (float) $alignerStageRow['price'] : 0;
        $alignerJaw        = (string) ($case['location_type'] ?? 'both');
        if (!in_array($alignerJaw, ['upper', 'lower', 'both'], true)) {
            $alignerJaw = 'both';   // الاینر همیشه فک‌محور است
        }
        $alignerJawUpper   = in_array($alignerJaw, ['upper', 'both'], true);
        $alignerJawLower   = in_array($alignerJaw, ['lower', 'both'], true);
        $alignerMaxUpper   = !empty($case['aligner_upper_stages']) ? (int) $case['aligner_upper_stages'] : 0;
        $alignerMaxLower   = !empty($case['aligner_lower_stages']) ? (int) $case['aligner_lower_stages'] : 0;
        ?>
        <style>
            /* اطلاعات کیس: شبکهٔ فشردهٔ برچسب/مقدار.
               • خطوط جداکنندهٔ پررنگ‌تر تا مرزِ هر فیلد واضح باشد.
               • هر فیلد پس‌زمینهٔ راه‌راهِ ملایم دارد تا چشم سریع‌تر ردیف را دنبال کند. */
            .case-info-grid{
                display:grid;
                grid-template-columns:repeat(4, minmax(0, 1fr));
                border:1px solid #cbd5e1;
                border-radius:10px;
                overflow:hidden;
                background:#fff;
                margin:12px 0;
            }
            .case-info-grid .ci-item{
                display:flex; align-items:baseline; gap:6px;
                padding:7px 10px; min-width:0;
                border-bottom:1px solid #dbe3ee; border-left:1px solid #dbe3ee;
            }
            .case-info-grid .ci-item.ci-wide{ grid-column:1 / -1; }
            .case-info-grid .ci-item.ci-stack{ flex-direction:column; gap:2px; align-items:stretch; }
            .case-info-grid .ci-label{
                color:#475569; font-weight:700; white-space:nowrap; font-size:.95rem;
                flex:0 0 auto;
            }
            .case-info-grid .ci-value{
                min-width:0; overflow-wrap:anywhere; font-size:1.02rem;
                /* مقدارها ستون‌بندی‌شده و خوانا: اعداد هم‌تراز و بدون شکستِ زشت */
                line-height:1.85;
            }
            /* ارزش‌های عددی (مبلغ/تعداد) هم‌عرض و هم‌تراز */
            .case-info-grid .ci-value b{ font-weight:700; }
            /* ── «توضیحات»: پررنگ‌تر و درشت‌تر از بقیهٔ فیلدها تا به چشم بیاید ── */
            .case-info-grid .ci-description-item .ci-label{ font-size:1.05rem; color:#1e3a8a; }
            .case-info-grid .ci-description{
                font-size:1.18rem; font-weight:700; color:#0f172a; line-height:2.1;
            }
            /* ── «توضیحات پزشک»: کشویی + نشانگرِ توجه (پرچم ⚑) ── */
            .case-info-grid .ci-flag{
                color:#b45309; font-size:1.05rem; line-height:1;
            }
            .case-info-grid .ci-doctor-notes-item .ci-label{ color:#92400e; }
            .ci-details{ display:block; }
            .ci-details > summary.ci-details-summary{
                cursor:pointer; list-style:none; outline:none;
                display:inline-flex; align-items:center; gap:8px;
                background:#fef3c7; color:#92400e; border:1px solid #fcd34d;
                border-radius:8px; padding:5px 12px; font-weight:700; font-size:1rem;
            }
            .ci-details > summary.ci-details-summary::-webkit-details-marker{ display:none; }
            .ci-details > summary.ci-details-summary:hover{ background:#fde68a; }
            .ci-details-caret{ transition:transform .2s; display:inline-block; font-size:.8rem; }
            .ci-details[open] .ci-details-caret{ transform:rotate(90deg); }
            .ci-details .ci-details-body{
                margin-top:8px; padding:10px 12px; background:#fff;
                border:1px dashed #fcd34d; border-radius:8px; font-size:1.05rem;
            }
            /* نمودار دندان: تمام‌عرضِ کارت را پر کند (نه فقط نیمهٔ چپ). */
            .case-info-grid .ci-teeth-wrap{ width:100%; padding:4px 0 2px; }
            /* خطِ جداکنندهٔ عمودی روشن‌تر روی ستون‌ها: هر فیلد مرزِ مشخصی دارد */
            .case-info-grid .ci-item:hover{ background:#f1f5f9; }
            @media (max-width:1300px){ .case-info-grid{ grid-template-columns:repeat(3, minmax(0, 1fr)); } }
            @media (max-width:1000px){ .case-info-grid{ grid-template-columns:repeat(2, minmax(0, 1fr)); } }
            @media (max-width:560px){ .case-info-grid{ grid-template-columns:1fr; } }
        </style>
        <div class="case-info-grid">
            <?php foreach ($infoItems as $it): ?>
                <div class="ci-item<?= !empty($it['wide']) ? ' ci-wide' : '' ?><?= !empty($it['stack']) ? ' ci-stack' : '' ?><?= !empty($it['itemClass']) ? ' ' . htmlspecialchars($it['itemClass'], ENT_QUOTES) : '' ?>"<?= !empty($it['style']) ? ' style="' . htmlspecialchars($it['style'], ENT_QUOTES) . '"' : '' ?>>
                    <span class="ci-label"><?= !empty($it['labelRaw']) ? $it['label'] : htmlspecialchars($it['label']) ?>:</span>
                    <span class="ci-value"<?= !empty($it['valueStyle']) ? ' style="' . htmlspecialchars($it['valueStyle'], ENT_QUOTES) . '"' : '' ?>><?= $it['value'] ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($isAlignerCase): ?>
        <?php
        $alMsg = trim((string) ($_GET['msg'] ?? ''));
        $alErr = trim((string) ($_GET['error'] ?? ''));
        $canEditAligner = is_admin() || has_permission('edit_cases') || has_permission('update_case_status') || is_designer_user($user);
        $alRemUp = $alignerMaxUpper > 0 ? max(0, $alignerMaxUpper - $alignerTotals['upper']) : null;
        $alRemLo = $alignerMaxLower > 0 ? max(0, $alignerMaxLower - $alignerTotals['lower']) : null;
        // ویرایشِ یک تحویلِ موجود (تاریخ/تعداد/از مرحله)
        $alEditId = !empty($_GET['edit_delivery']) ? (int) $_GET['edit_delivery'] : 0;
        $alEdit = null;
        if ($alEditId > 0) {
            foreach ($alignerDeliveries as $alRow) {
                if ((int) $alRow['id'] === $alEditId) { $alEdit = $alRow; break; }
            }
        }

        // وضعیت مراحل ساخت الاینر (ارسال به ساخت / وکیوم / تحویل شد / تکرار ساخت)
        $alStageOptions = alignerStageStatusOptions();
        $alStageGroups = getCaseAlignerStageStatusGroups((int) $case['id']);
        $alStageJawLabels = ['upper' => 'فک بالا', 'lower' => 'فک پایین', 'both' => 'هر دو فک'];
        $alStageJawChoices = [];
        if ($alignerJawUpper) $alStageJawChoices['upper'] = 'فک بالا';
        if ($alignerJawLower) $alStageJawChoices['lower'] = 'فک پایین';
        if ($alignerJawUpper && $alignerJawLower) $alStageJawChoices['both'] = 'هر دو فک';
        ?>
        <div class="form-card" id="aligner" style="margin-top:18px; border:1px solid #ddd6fe; background:#faf5ff;">
            <h3 style="margin:0 0 8px; color:#5b21b6;">🦷 مراحل الاینر شفاف</h3>
            <?php if ($alMsg !== ''): ?>
                <p style="color:#166534; font-weight:700; margin:0 0 8px;">✅ <?= htmlspecialchars($alMsg) ?></p>
            <?php endif; ?>
            <?php if ($alErr !== ''): ?>
                <p style="color:#b91c1c; font-weight:700; margin:0 0 8px;">⚠️ <?= htmlspecialchars($alErr) ?></p>
            <?php endif; ?>
            <p style="color:#525252; margin:0 0 10px; line-height:1.9;">
                طرح درمان یک‌بار صادر می‌شود؛ مرحله‌های الاینر هر بار به‌تعداد دلخواه برای هر فک ثبت می‌شوند
                و در فاکتورِ ماهِ <b>تاریخ همان تحویل</b> می‌آیند.
            </p>

            <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
                <?php if ($alignerJawUpper): ?>
                <div style="background:#fff; border:1px solid #ddd6fe; border-radius:10px; padding:8px 14px; font-size:.9rem;">
                    <b>فک بالا</b> —
                    <?php if ($alignerMaxUpper > 0): ?>
                        تحویل‌شده <strong><?= toPersianDigits((string) $alignerTotals['upper']) ?></strong> از <strong><?= toPersianDigits((string) $alignerMaxUpper) ?></strong>
                        (باقی‌مانده: <?= toPersianDigits((string) $alRemUp) ?>)
                    <?php else: ?>
                        تحویل‌شده <strong><?= toPersianDigits((string) $alignerTotals['upper']) ?></strong> مرحله (تعداد کل ثبت نشده)
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($alignerJawLower): ?>
                <div style="background:#fff; border:1px solid #ddd6fe; border-radius:10px; padding:8px 14px; font-size:.9rem;">
                    <b>فک پایین</b> —
                    <?php if ($alignerMaxLower > 0): ?>
                        تحویل‌شده <strong><?= toPersianDigits((string) $alignerTotals['lower']) ?></strong> از <strong><?= toPersianDigits((string) $alignerMaxLower) ?></strong>
                        (باقی‌مانده: <?= toPersianDigits((string) $alRemLo) ?>)
                    <?php else: ?>
                        تحویل‌شده <strong><?= toPersianDigits((string) $alignerTotals['lower']) ?></strong> مرحله (تعداد کل ثبت نشده)
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div style="background:#fff; border:1px solid #ddd6fe; border-radius:10px; padding:8px 14px; font-size:.9rem;">
                    تحویل‌ها: <strong><?= toPersianDigits((string) $alignerTotals['count']) ?></strong> بار —
                    مبلغ تحویل‌ها: <strong><?= formatAmountToman($alignerTotals['amount']) ?></strong> تومان
                </div>
            </div>

            <?php // ── وضعیت مراحل ساخت (ارسال به ساخت / ارسال به وکیوم / تحویل شد / تکرار ساخت) ── ?>
            <div id="aligner-stage-status" style="background:#fff; border:1px solid #ddd6fe; border-radius:10px; padding:12px; margin-bottom:14px;">
                <h4 style="margin:0 0 8px; color:#5b21b6;">🧩 وضعیت مراحل ساخت</h4>
                <?php if (empty($alStageGroups)): ?>
                    <p class="empty" style="margin:0 0 10px;">هنوز وضعیتی برای مراحل ساخت ثبت نشده است.</p>
                <?php else: ?>
                    <div style="overflow-x:auto; margin-bottom:10px;">
                        <table style="width:100%; border-collapse:collapse; font-size:.86rem;">
                            <thead>
                                <tr style="background:#f5f3ff; color:#4c1d95;">
                                    <th style="padding:6px 8px; border:1px solid #e9e5f5;">فک</th>
                                    <th style="padding:6px 8px; border:1px solid #e9e5f5;">مرحله‌ها</th>
                                    <th style="padding:6px 8px; border:1px solid #e9e5f5;">وضعیت</th>
                                    <th style="padding:6px 8px; border:1px solid #e9e5f5;">توضیح</th>
                                    <th style="padding:6px 8px; border:1px solid #e9e5f5;">آخرین تغییر</th>
                                    <?php if ($canEditAligner): ?><th style="padding:6px 8px; border:1px solid #e9e5f5;">ویرایش</th><th style="padding:6px 8px; border:1px solid #e9e5f5;"></th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($alStageGroups as $grp):
                                $gJaw = (string) $grp['jaw'];
                                $gFrom = (int) $grp['from'];
                                $gTo = (int) $grp['to'];
                                $gStatus = (string) $grp['status'];
                                $gOpt = $alStageOptions[$gStatus] ?? ['label' => $gStatus, 'icon' => '•', 'color' => '#334155', 'bg' => '#f1f5f9', 'border' => '#e2e8f0'];
                                $gStageTxt = ($gFrom === $gTo)
                                    ? 'مرحله ' . toPersianDigits((string) $gFrom)
                                    : 'مراحل ' . toPersianDigits((string) $gFrom) . ' تا ' . toPersianDigits((string) $gTo);
                            ?>
                                <tr>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center; font-weight:700;"><?= htmlspecialchars($alStageJawLabels[$gJaw] ?? $gJaw) ?></td>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;"><?= $gStageTxt ?></td>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;">
                                        <span style="display:inline-block; background:<?= htmlspecialchars($gOpt['bg'], ENT_QUOTES) ?>; color:<?= htmlspecialchars($gOpt['color'], ENT_QUOTES) ?>; border:1px solid <?= htmlspecialchars($gOpt['border'], ENT_QUOTES) ?>; border-radius:999px; padding:2px 10px; font-weight:700; font-size:.8rem;">
                                            <?= htmlspecialchars($gOpt['icon'] . ' ' . $gOpt['label']) ?>
                                        </span>
                                    </td>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5; font-size:.82rem; color:#475569;"><?= htmlspecialchars((string) $grp['note']) ?></td>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5; font-size:.78rem; color:#64748b; text-align:center; white-space:nowrap;">
                                        <?= !empty($grp['updated_at']) ? htmlspecialchars(toJalaliDateTimeFormatted((string) $grp['updated_at'])) : '—' ?>
                                        <?php if (!empty($grp['updated_by_name'])): ?><br><?= htmlspecialchars((string) $grp['updated_by_name']) ?><?php endif; ?>
                                    </td>
                                    <?php if ($canEditAligner): ?>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5;">
                                        <form method="post" action="save_aligner_stage_status.php" style="display:flex; gap:4px; align-items:center; flex-wrap:wrap; margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                                            <input type="hidden" name="action" value="set">
                                            <input type="hidden" name="jaw" value="<?= htmlspecialchars($gJaw, ENT_QUOTES) ?>">
                                            <input type="hidden" name="from" value="<?= $gFrom ?>">
                                            <input type="hidden" name="to" value="<?= $gTo ?>">
                                            <select name="status" required style="padding:3px 6px; font-size:.78rem; border:1px solid #cbd5e1; border-radius:6px;">
                                                <?php foreach ($alStageOptions as $optKey => $optRow): ?>
                                                    <option value="<?= htmlspecialchars($optKey, ENT_QUOTES) ?>" <?= $gStatus === $optKey ? 'selected' : '' ?>><?= htmlspecialchars($optRow['icon'] . ' ' . $optRow['label']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <input type="text" name="note" maxlength="250" value="<?= htmlspecialchars((string) $grp['note']) ?>" placeholder="توضیح" style="width:110px; padding:3px 6px; font-size:.78rem; border:1px solid #cbd5e1; border-radius:6px;">
                                            <button class="btn" style="background:#7c3aed; color:#fff; padding:2px 8px; font-size:.76rem;">ذخیره</button>
                                        </form>
                                    </td>
                                    <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;">
                                        <form method="post" action="save_aligner_stage_status.php" onsubmit="return confirm('وضعیت این مراحل پاک شود؟');" style="margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                                            <input type="hidden" name="action" value="clear">
                                            <input type="hidden" name="jaw" value="<?= htmlspecialchars($gJaw, ENT_QUOTES) ?>">
                                            <input type="hidden" name="from" value="<?= $gFrom ?>">
                                            <input type="hidden" name="to" value="<?= $gTo ?>">
                                            <button class="btn" style="background:#fee2e2; color:#991b1b; padding:2px 8px; font-size:.76rem;">🗑</button>
                                        </form>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($canEditAligner && !empty($alStageJawChoices)): ?>
                <form method="post" action="save_aligner_stage_status.php" style="display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; background:#faf5ff; border:1px dashed #c4b5fd; border-radius:8px; padding:10px; margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                    <input type="hidden" name="action" value="set">
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:.78rem;">فک</label>
                        <select name="jaw" required style="padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                            <?php foreach ($alStageJawChoices as $jk => $jl): ?>
                                <option value="<?= htmlspecialchars($jk, ENT_QUOTES) ?>"><?= htmlspecialchars($jl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:.78rem;">از مرحله</label>
                        <input type="number" name="from" min="1" value="1" required style="width:80px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:.78rem;">تا مرحله</label>
                        <input type="number" name="to" min="1" value="1" required style="width:80px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:.78rem;">وضعیت</label>
                        <select name="status" required style="padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                            <?php foreach ($alStageOptions as $optKey => $optRow): ?>
                                <option value="<?= htmlspecialchars($optKey, ENT_QUOTES) ?>"><?= htmlspecialchars($optRow['icon'] . ' ' . $optRow['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:.78rem;">توضیح (اختیاری)</label>
                        <input type="text" name="note" maxlength="250" placeholder="مثلاً ارسال به لابراتوار" style="width:160px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                    </div>
                    <button class="btn" style="background:#7c3aed; color:#fff;">اعمال وضعیت</button>
                </form>
                <?php elseif ($canEditAligner && empty($alStageJawChoices)): ?>
                    <p style="margin:0; font-size:.82rem; color:#92400e;">نوع فک‌های این کیس مشخص نیست (فک بالا/پایین). ابتدا در اطلاعات کیس نوع فک را مشخص کنید.</p>
                <?php endif; ?>
            </div>

            <?php if ($canEditAligner && $alEdit): ?>
            <?php
            $alEditUpQty = (int) ($alEdit['upper_qty'] ?? 0);
            $alEditLoQty = (int) ($alEdit['lower_qty'] ?? 0);
            $alShowUp = $alignerJawUpper || $alEditUpQty > 0;
            $alShowLo = $alignerJawLower || $alEditLoQty > 0;
            ?>
            <form method="post" action="save_aligner_delivery.php" style="background:#fff; border:1px solid #f59e0b; border-radius:10px; padding:12px; margin-bottom:14px;">
                <?= csrf_field() ?>
                <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" value="<?= (int) $alEdit['id'] ?>">
                <h4 style="margin:0 0 8px; color:#b45309;">✏️ ویرایش تحویلِ <?= htmlspecialchars(toJalaliDateFormatted((string) $alEdit['delivered_date'])) ?></h4>
                <?php if (!empty($alEdit['invoice_id'])): ?>
                    <p style="margin:0 0 10px; font-size:.82rem; color:#92400e; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:6px 10px; line-height:1.8;">
                        این تحویل در فاکتور <b>#<?= (int) $alEdit['invoice_id'] ?></b> آمده است؛ با ذخیره، ردیفِ همان فاکتور و جمعِ آن هم به‌روزرسانی می‌شود.
                    </p>
                <?php endif; ?>
                <div class="form-group" style="margin-bottom:8px; max-width:240px;">
                    <label for="al-date-edit">تاریخ تحویل</label>
                    <input type="text" id="al-date-edit" name="delivered_date" value="<?= htmlspecialchars(toJalaliDateFormatted((string) $alEdit['delivered_date'])) ?>" placeholder="۱۴۰۵/۰۹/۰۱" required style="cursor:pointer;">
                </div>
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(120px, 1fr)); gap:8px;">
                    <?php if ($alShowUp): ?>
                    <div class="form-group" style="margin:0;">
                        <label>فک بالا — از مرحله</label>
                        <input type="number" name="upper_from" min="1" value="<?= $alEditUpQty > 0 ? (int) $alEdit['upper_from'] : '' ?>">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label>فک بالا — تعداد مرحله</label>
                        <input type="number" name="upper_qty" min="0" value="<?= $alEditUpQty ?>">
                    </div>
                    <?php endif; ?>
                    <?php if ($alShowLo): ?>
                    <div class="form-group" style="margin:0;">
                        <label>فک پایین — از مرحله</label>
                        <input type="number" name="lower_from" min="1" value="<?= $alEditLoQty > 0 ? (int) $alEdit['lower_from'] : '' ?>">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label>فک پایین — تعداد مرحله</label>
                        <input type="number" name="lower_qty" min="0" value="<?= $alEditLoQty ?>">
                    </div>
                    <?php endif; ?>
                </div>
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:8px; margin-top:8px;">
                    <div class="form-group" style="margin:0;">
                        <label>فی هر مرحله (تومان)</label>
                        <input type="number" name="unit_price" min="0" value="<?= (int) ($alEdit['unit_price'] ?? 0) ?>">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label>توضیح (اختیاری)</label>
                        <input type="text" name="note" maxlength="200" value="<?= htmlspecialchars((string) ($alEdit['note'] ?? '')) ?>">
                    </div>
                </div>
                <div style="display:flex; gap:8px; margin-top:10px; align-items:center;">
                    <button class="btn" style="background:#f59e0b; color:#fff;">ذخیرهٔ تغییرات</button>
                    <a class="btn" href="view_case.php?id=<?= (int) $case['id'] ?>#aligner" style="background:#E5E7EB; color:#0F172A;">انصراف</a>
                    <button type="submit" form="al-del-edit" class="btn" style="background:#fee2e2; color:#991b1b;">🗑 حذف این تحویل</button>
                </div>
            </form>
            <?php // فرمِ حذف باید بیرون از فرمِ ویرایش باشد (تودرتویی فرم مجاز نیست) ?>
            <form id="al-del-edit" method="post" action="delete_aligner_delivery.php"
                  onsubmit="return confirm('<?= !empty($alEdit['invoice_item_id'])
                        ? 'این تحویل از فاکتور #' . (int) $alEdit['invoice_id'] . ' هم حذف می‌شود. مطمئنید؟'
                        : (!empty($alEdit['invoice_id'])
                            ? 'این تحویل به فاکتور #' . (int) $alEdit['invoice_id'] . ' وصل است. حذف شود؟'
                            : 'این تحویل حذف شود؟') ?>');"
                  style="margin:0; display:none;">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $alEdit['id'] ?>">
            </form>
            <?php endif; ?>

            <?php if (!empty($alignerDeliveries)): ?>
            <div style="overflow-x:auto; margin-bottom:14px;">
                <table style="width:100%; border-collapse:collapse; font-size:.88rem; background:#fff;">
                    <thead>
                        <tr style="background:#ede9fe; color:#4c1d95;">
                            <th style="padding:6px 8px; border:1px solid #ddd6fe;">تاریخ تحویل</th>
                            <?php if ($alignerJawUpper): ?><th style="padding:6px 8px; border:1px solid #ddd6fe;">فک بالا (مراحل)</th><?php endif; ?>
                            <?php if ($alignerJawLower): ?><th style="padding:6px 8px; border:1px solid #ddd6fe;">فک پایین (مراحل)</th><?php endif; ?>
                            <th style="padding:6px 8px; border:1px solid #ddd6fe;">تعداد</th>
                            <th style="padding:6px 8px; border:1px solid #ddd6fe;">مبلغ</th>
                            <th style="padding:6px 8px; border:1px solid #ddd6fe;">فاکتور</th>
                            <th style="padding:6px 8px; border:1px solid #ddd6fe;">توضیح</th>
                            <?php if ($canEditAligner): ?><th style="padding:6px 8px; border:1px solid #ddd6fe;"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($alignerDeliveries as $d): ?>
                        <tr>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;"><?= htmlspecialchars(toJalaliDateFormatted($d['delivered_date'])) ?></td>
                            <?php if ($alignerJawUpper): ?>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;">
                                <?= (int) $d['upper_qty'] > 0 ? toPersianDigits((string) (int) $d['upper_from']) . ' تا ' . toPersianDigits((string) (int) $d['upper_to']) : '—' ?>
                            </td>
                            <?php endif; ?>
                            <?php if ($alignerJawLower): ?>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;">
                                <?= (int) $d['lower_qty'] > 0 ? toPersianDigits((string) (int) $d['lower_from']) . ' تا ' . toPersianDigits((string) (int) $d['lower_to']) : '—' ?>
                            </td>
                            <?php endif; ?>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;"><?= toPersianDigits((string) ((int) $d['upper_qty'] + (int) $d['lower_qty'])) ?></td>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;"><?= formatAmountToman($d['amount']) ?></td>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center;">
                                <?= !empty($d['invoice_id'])
                                    ? '<span style="color:#166534; font-weight:700;">#' . (int) $d['invoice_id'] . '</span>'
                                    : '<span style="color:#92400e;">فاکتور نشده</span>' ?>
                            </td>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; font-size:.82rem; color:#525252;"><?= htmlspecialchars((string) ($d['note'] ?? '')) ?></td>
                            <?php if ($canEditAligner): ?>
                            <td style="padding:6px 8px; border:1px solid #e9e5f5; text-align:center; white-space:nowrap;">
                                <a class="btn" href="view_case.php?id=<?= (int) $case['id'] ?>&edit_delivery=<?= (int) $d['id'] ?>#aligner"
                                   style="background:#fef3c7; color:#92400e; padding:2px 8px; font-size:.78rem;">✏️ ویرایش</a>
                                <form method="post" action="delete_aligner_delivery.php"
                                      onsubmit="return confirm('<?= !empty($d['invoice_item_id'])
                                            ? 'این تحویل از فاکتور #' . (int) $d['invoice_id'] . ' هم حذف می‌شود. مطمئنید؟'
                                            : (!empty($d['invoice_id'])
                                                ? 'این تحویل به فاکتور #' . (int) $d['invoice_id'] . ' وصل است. حذف شود؟'
                                                : 'این تحویل حذف شود؟') ?>');"
                                      style="display:inline-block; margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                                    <button class="btn" style="background:#fee2e2; color:#991b1b; padding:2px 8px; font-size:.78rem;">🗑 حذف</button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <p class="empty" style="margin:0 0 14px;">هنوز مرحله‌ای برای این کیس تحویل نشده است.</p>
            <?php endif; ?>

            <?php if ($canEditAligner): ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:14px;">
                <form method="post" action="save_aligner_delivery.php" style="background:#fff; border:1px solid #ddd6fe; border-radius:10px; padding:12px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                    <input type="hidden" name="action" value="delivery">
                    <h4 style="margin:0 0 10px; color:#5b21b6;">➕ تحویل مرحله‌های جدید</h4>
                    <div class="form-group" style="margin-bottom:8px;">
                        <label for="al-date">تاریخ تحویل</label>
                        <input type="text" id="al-date" name="delivered_date" value="<?= htmlspecialchars(toJalaliDateFormatted(date('Y-m-d'))) ?>" placeholder="۱۴۰۵/۰۹/۰۱" required style="cursor:pointer;">
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(120px, 1fr)); gap:8px;">
                        <?php if ($alignerJawUpper): ?>
                        <div class="form-group" style="margin:0;">
                            <label>فک بالا — از مرحله</label>
                            <input type="number" name="upper_from" min="1" value="<?= $alignerTotals['last_upper'] + 1 ?>">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label>تعداد مرحله</label>
                            <input type="number" name="upper_qty" min="0" value="2">
                        </div>
                        <?php endif; ?>
                        <?php if ($alignerJawLower): ?>
                        <div class="form-group" style="margin:0;">
                            <label>فک پایین — از مرحله</label>
                            <input type="number" name="lower_from" min="1" value="<?= $alignerTotals['last_lower'] + 1 ?>">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label>تعداد مرحله</label>
                            <input type="number" name="lower_qty" min="0" value="2">
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="form-group" style="margin:8px 0;">
                        <label>فی هر مرحله (تومان)</label>
                        <input type="number" name="unit_price" min="0" value="<?= $alignerStagePrice > 0 ? (int) $alignerStagePrice : '' ?>" placeholder="مثلاً ۱۲۰۰۰۰۰">
                        <?php if ($alignerStagePrice > 0): ?>
                            <small style="color:#64748b;">پیش‌فرض از خدمت «<?= htmlspecialchars((string) ($alignerStageRow['title'] ?? '')) ?>»</small>
                        <?php endif; ?>
                    </div>
                    <div class="form-group" style="margin:8px 0;">
                        <label>توضیح (اختیاری)</label>
                        <input type="text" name="note" maxlength="200">
                    </div>
                    <button class="btn" style="background:#7c3aed; color:#fff;">ثبت تحویل</button>
                </form>

                <form method="post" action="save_aligner_delivery.php" style="background:#fff; border:1px solid #ddd6fe; border-radius:10px; padding:12px; align-self:start;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                    <input type="hidden" name="action" value="plan">
                    <h4 style="margin:0 0 10px; color:#5b21b6;">⚙️ تعداد کل مراحل طرح درمان</h4>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(120px, 1fr)); gap:8px;">
                        <?php if ($alignerJawUpper): ?>
                        <div class="form-group" style="margin:0;">
                            <label>مراحل فک بالا</label>
                            <input type="number" name="upper_stages" min="0" value="<?= $alignerMaxUpper ?: '' ?>" placeholder="۱۲">
                        </div>
                        <?php endif; ?>
                        <?php if ($alignerJawLower): ?>
                        <div class="form-group" style="margin:0;">
                            <label>مراحل فک پایین</label>
                            <input type="number" name="lower_stages" min="0" value="<?= $alignerMaxLower ?: '' ?>" placeholder="۱۵">
                        </div>
                        <?php endif; ?>
                    </div>
                    <button class="btn" style="background:#5b21b6; color:#fff; margin-top:8px;">ذخیره</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
        <script>
        // تقویم شمسی برای فیلدهای «تاریخ تحویل» کارت الاینر (ثبت و ویرایش)
        document.addEventListener('DOMContentLoaded', function(){
            if (typeof jQuery === 'undefined' || !jQuery.fn || !jQuery.fn.persianDatepicker) return;
            ['al-date', 'al-date-edit'].forEach(function(id){
                var el = document.getElementById(id);
                if (!el) return;
                try {
                    jQuery(el).persianDatepicker({
                        format: 'YYYY/MM/DD', initialValue: false, persianDigit: true, autoClose: true
                    });
                } catch(e) {}
            });
        });
        </script>
        <?php endif; ?>

        <?php
        $allowedStatusIds = getAllowedStatusIdsForUser();
        $canChangeStatus = has_role('admin') || has_permission('edit_case_status') || has_permission('update_case_status');
        // تغییر طراح: مدیر/کارمند/منشی/تکنسین؛ و «مدیر طراح» فقط برای کیس‌های تیمِ خودش
        // (canAssignDesignerOnCase همین قاعده را اعمال می‌کند و batch_update_designer.php هم
        //  همان را سمت سرور بررسی می‌کند).
        $canChangeDesigner = canSeeDesignerInfo() && canAssignDesignerOnCase($case, $user);
        ?>
        <?php if ($canChangeStatus || $canChangeDesigner): ?>
        <style>
            /* تغییر وضعیت و تغییر طراح در یک ردیف؛ فیلد و دکمه کنار هم می‌مانند */
            .vc-actions-row{ display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:20px; }
            .vc-actions-row .form-card{ margin-top:0 !important; }
            .vc-actions-row h4{ margin:0 0 6px; }
            .vc-action-form{ display:flex; gap:8px; align-items:center; flex-wrap:nowrap; margin-top:8px; }
            .vc-action-form select{ flex:1 1 auto; min-width:0; }
            .vc-action-form .btn{ flex:0 0 auto; white-space:nowrap; }
            @media (max-width:900px){ .vc-actions-row{ grid-template-columns:1fr; } }
        </style>
        <div class="vc-actions-row">
            <?php if ($canChangeStatus): ?>
            <div class="form-card">
                <h4>تغییر وضعیت کیس</h4>
                <form id="case-status-form" method="post" class="vc-action-form">
                <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <select id="case-status-change" name="status_id">
                    <option value="">انتخاب وضعیت...</option>
                    <?php foreach ($statuses as $s):
                        if (!empty($allowedStatusIds) && !in_array((int)$s['id'], $allowedStatusIds, true)) continue;
                    ?>
                        <option value="<?= (int) $s['id'] ?>" <?= (int)($case['status_id'] ?? 0) === (int)$s['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars(visibleStatusName($s['name'], $user)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn" style="background:#06B6D4; color:#fff;">ثبت وضعیت</button>
            </form>
            <div id="case-status-msg" style="margin-top:8px; font-weight:bold;"></div>
        </div>
        <script>
        (function(){
            var form = document.getElementById('case-status-form');
            if (!form) return;
            var csrf = '<?= htmlspecialchars($csrf_token) ?>';
            form.addEventListener('submit', function(e){
                e.preventDefault();
                var msgEl = document.getElementById('case-status-msg');
                var sel = document.getElementById('case-status-change');
                var statusId = sel ? sel.value : '';
                if (!statusId) { if (msgEl) { msgEl.textContent = 'لطفاً یک وضعیت انتخاب کنید.'; msgEl.style.color = '#b91c1c'; } return; }
                var xhr = new XMLHttpRequest();
                xhr.open('POST', 'update_case_status.php', true);
                xhr.setRequestHeader('X-CSRF-Token', csrf);
                xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                xhr.onload = function(){
                    var resp = null;
                    try { resp = JSON.parse(xhr.responseText); } catch(e){}
                    if (xhr.status === 200 && resp && resp.success) {
                        if (msgEl) { msgEl.textContent = 'وضعیت کیس با موفقیت تغییر کرد.'; msgEl.style.color = '#166534'; }
                        var badge = document.querySelector('.badge');
                        if (badge && sel && sel.selectedIndex >= 0) {
                            var opt = sel.options[sel.selectedIndex];
                            if (opt) badge.textContent = opt.text;
                        }
                    } else {
                        if (msgEl) { msgEl.textContent = (resp && resp.message) ? resp.message : 'خطا در تغییر وضعیت.'; msgEl.style.color = '#b91c1c'; }
                    }
                };
                xhr.onerror = function(){ if (msgEl) { msgEl.textContent = 'خطا در اتصال به سرور.'; msgEl.style.color = '#b91c1c'; } };
                xhr.send('case_id=' + encodeURIComponent(form.case_id.value) + '&status_id=' + encodeURIComponent(statusId) + '&_csrf_token=' + encodeURIComponent(csrf));
            });
        })();
        </script>
        <?php endif; ?>

            <?php if ($canChangeDesigner): ?>
            <div class="form-card">
                <h4>تغییر طراح کیس</h4>
            <?php if (!empty($case['designer_invoice_id'])): ?>
                <p style="color:#b91c1c;">این کیس قبلاً در فاکتور طراحی ثبت شده و نمی‌توان طراح آن را تغییر داد.</p>
            <?php else: ?>
            <form id="case-change-designer-form" method="post" class="vc-action-form">
                <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                <select id="case-change-designer-select">
                    <option value="">بدون طراح (حذف طراح)</option>
                    <?php foreach ($designers as $des): ?>
                        <option value="<?= $des['id'] ?>" <?= (int)($case['designer_id'] ?? 0) === (int) $des['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($des['full_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn" style="background:#d97706; color:#fff;">تغییر طراح</button>
            </form>
            <div id="case-change-designer-msg" style="margin-top:8px; font-weight:bold;"></div>
            <small style="display:block; margin-top:6px; color:#525252;">فی طراحی و جمع کل بر اساس نرخ طراح جدید به‌صورت خودکار محاسبه می‌شود.</small>
            <?php endif; ?>
        </div>
        <script>
        (function(){
            var form = document.getElementById('case-change-designer-form');
            if (!form) return;
            var csrf = '<?= htmlspecialchars($csrf_token) ?>';
            form.addEventListener('submit', function(e){
                e.preventDefault();
                var msgEl = document.getElementById('case-change-designer-msg');
                var sel = document.getElementById('case-change-designer-select');
                var designerId = sel ? sel.value : '';
                var xhr = new XMLHttpRequest();
                xhr.open('POST', 'batch_update_designer.php', true);
                xhr.setRequestHeader('X-CSRF-Token', csrf);
                xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                xhr.onload = function(){
                    var resp = null;
                    try { resp = JSON.parse(xhr.responseText); } catch(e){}
                    if (xhr.status === 200 && resp && resp.success) {
                        if (msgEl) { msgEl.textContent = 'طراح کیس با موفقیت تغییر کرد.'; msgEl.style.color = '#166534'; }
                        setTimeout(function(){ location.reload(); }, 600);
                    } else {
                        var errMsg = 'خطا در تغییر طراح.';
                        if (resp && resp.errors && resp.errors.length) errMsg = resp.errors.join('، ');
                        else if (resp && resp.error) errMsg = 'خطا: ' + resp.error;
                        if (msgEl) { msgEl.textContent = errMsg; msgEl.style.color = '#b91c1c'; }
                    }
                };
                xhr.onerror = function(){ if (msgEl) { msgEl.textContent = 'خطا در اتصال به سرور.'; msgEl.style.color = '#b91c1c'; } };
                xhr.send('case_ids[]=' + encodeURIComponent(form.case_id.value) + '&designer_id=' + encodeURIComponent(designerId) + '&_csrf_token=' + encodeURIComponent(csrf));
            });
        })();
        </script>
        <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($parentCase): ?>
            <p><strong>کیس اصلی:</strong> <a href="view_case.php?id=<?= $parentCase['id'] ?>">#<?= $parentCase['id'] ?> - <?= htmlspecialchars($parentCase['patient_name']) ?> (<?= htmlspecialchars($parentCase['service_title']) ?>)</a></p>
        <?php endif; ?>

        <?php
        // ── نوبت‌های اسکن این کیس (نوبت‌دهی اسکن) ──
        // طراح نیازی به دیدن این بخش ندارد و برایش کاملاً پنهان می‌شود.
        $caseAppts      = getCaseScanAppointments((int) $case['id']);
        $saTypes        = scanAppointmentTypes();
        $saStatuses     = scanAppointmentStatuses();
        $canManageAppts = canManageScanAppointments();
        $showScanAppts  = !$isDesigner;
        ?>
        <?php if ($showScanAppts): ?>
        <div class="form-card" style="margin-top:20px;">
            <h4 style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin:0 0 8px;">
                <span>🗓 نوبت‌های اسکن این کیس</span>
                <span style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                    <?php if (count($caseAppts)): ?>
                        <span class="badge" style="background:#e0f2fe; color:#0369a1;"><?= toPersianDigits((string) count($caseAppts)) ?> نوبت</span>
                    <?php endif; ?>
                    <?php if ($canManageAppts): ?>
                        <a class="btn" href="scan_appointments.php?case_id=<?= (int) $case['id'] ?>&new=1" style="background:#0F172A; color:#fff; padding:5px 12px;">➕ ثبت نوبت اسکن</a>
                    <?php endif; ?>
                    <a class="btn" href="scan_appointments.php" style="background:#E5E7EB; color:#0F172A; padding:5px 12px;">تقویم نوبت‌ها</a>
                </span>
            </h4>
            <?php if (empty($caseAppts)): ?>
                <p class="empty" style="margin:0;">برای این کیس نوبتی ثبت نشده است.</p>
            <?php else: ?>
                <div style="display:grid; gap:8px;">
                    <?php foreach ($caseAppts as $ap):
                        $tMeta = $saTypes[(string) $ap['appt_type']] ?? ['label' => '—', 'icon' => '📌', 'color' => '#64748b'];
                        $sMeta = $saStatuses[(string) $ap['status']] ?? ['label' => '—', 'color' => '#64748b'];
                    ?>
                        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px; padding:8px 10px;">
                            <span style="background:<?= htmlspecialchars($tMeta['color']) ?>; color:#fff; border-radius:6px; padding:2px 8px; font-size:.78rem;"><?= $tMeta['icon'] ?> <?= htmlspecialchars($tMeta['label']) ?></span>
                            <strong><?= toJalaliDateFormatted((string) $ap['appt_date']) ?></strong>
                            <span><?= toPersianDigits(substr((string) $ap['start_time'], 0, 5)) ?><?= !empty($ap['end_time']) ? ' تا ' . toPersianDigits(substr((string) $ap['end_time'], 0, 5)) : '' ?></span>
                            <?php if (!empty($ap['needs_scan_body'])): ?>
                                <span style="background:#fef3c7; color:#92400e; border-radius:6px; padding:2px 8px; font-size:.78rem; font-weight:700;">🧩 اسکن‌بادی<?= !empty($ap['scan_body_type_name']) ? ': ' . htmlspecialchars((string) $ap['scan_body_type_name']) : '' ?></span>
                            <?php endif; ?>
                            <span style="background:<?= htmlspecialchars($sMeta['color']) ?>; color:#fff; border-radius:6px; padding:2px 8px; font-size:.78rem;"><?= htmlspecialchars($sMeta['label']) ?></span>
                            <?php if (!empty($ap['doctor_name'])): ?><span style="color:#475569; font-size:.85rem;">👨‍⚕️ <?= htmlspecialchars((string) $ap['doctor_name']) ?></span><?php endif; ?>
                            <?php if (!empty($ap['address'])): ?><span style="color:#64748b; font-size:.82rem;">📍 <?= htmlspecialchars((string) $ap['address']) ?></span><?php endif; ?>
                            <?php if (!empty($ap['notes'])): ?><span style="color:#64748b; font-size:.82rem; white-space:pre-wrap;">📝 <?= htmlspecialchars((string) $ap['notes']) ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; // showScanAppts (طراح این بخش را نمی‌بیند) ?>

        <div class="form-card" style="margin-top:20px;">
            <h4>پیام‌ها و کامنت‌ها</h4>
            <form method="post" action="save_comment.php" style="margin-bottom:16px;">
                <?= csrf_field() ?>
                <input type="hidden" name="entity_type" value="case">
                <input type="hidden" name="entity_id" value="<?= (int) $case['id'] ?>">
                <textarea name="message" rows="3" placeholder="پیام یا یادداشت برای این کیس..." required style="width:100%;"></textarea>
                <button type="submit" class="btn" style="margin-top:8px; background:#06B6D4; color:#fff;">ارسال پیام</button>
            </form>

            <?php $caseComments = getEntityComments('case', $case['id']); ?>
            <style>
                /* پیام‌ها و کامنت‌ها: دو ستونه در دسکتاپ، یک ستونه در موبایل */
                .vc-comments-grid{ display:grid; gap:10px; grid-template-columns:repeat(auto-fill, minmax(340px, 1fr)); align-items:start; }
                @media (max-width:700px){ .vc-comments-grid{ grid-template-columns:1fr; } }
                .vc-comment{ background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px; padding:10px 12px; }
            </style>
            <?php if (!empty($caseComments)): ?>
                <div class="vc-comments-grid">
                    <?php foreach ($caseComments as $comment):
                        $likeData = getCommentLikeData((int) $comment['id'], (int) $user['id']);
                        $canDelete = ((int) $comment['user_id'] === (int) $user['id'] || has_role('admin'));
                        // کاربران بیرونی (پزشک/کلینیک/لابراتوار) نامِ طراح/لابراتوار را در کامنت‌ها نمی‌بینند.
                        $commentAuthor = (string) ($comment['user_name'] ?? 'کاربر');
                        if ($isExternalViewer) {
                            $cRole = (string) ($comment['user_role'] ?? '');
                            $cId   = (int) ($comment['user_id'] ?? 0);
                            if ((int) $comment['user_id'] === (int) $user['id']) {
                                $commentAuthor = 'شما';
                            } elseif ($cRole === 'designer' || $cId === (int) ($case['designer_id'] ?? 0)) {
                                $commentAuthor = 'طراح کیس';
                            } elseif (in_array($cRole, ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true)
                                      || $cId === (int) ($case['lab_id'] ?? 0) || $cId === (int) ($case['outsourced_lab_id'] ?? 0)) {
                                $commentAuthor = 'لابراتوار';
                            } elseif (in_array($cRole, ['admin', 'branch_admin', 'staff', 'secretary', 'technician', 'operator', 'powder', 'courier', 'finance'], true)) {
                                $commentAuthor = 'کارشناس لابراتوار';
                            }
                        }
                        // نام‌های «لایک‌کننده‌ها» هم ماسک می‌شوند
                        $likeNames = $likeData['names'];
                        if ($isExternalViewer && !empty($likeNames)) {
                            $likeNames = array_map(function ($nm) use ($comment, $case, $user) {
                                $nm = (string) $nm;
                                if ($nm === (string) ($user['full_name'] ?? '')) return 'شما';
                                $st = db()->prepare('SELECT role FROM users WHERE full_name = ? LIMIT 1');
                                $st->execute([$nm]);
                                $r = (string) ($st->fetchColumn() ?: '');
                                if ($r === 'designer') return 'طراح کیس';
                                if (in_array($r, ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true)) return 'لابراتوار';
                                return $nm;
                            }, $likeNames);
                        }
                        ?>
                        <div class="vc-comment">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px; flex-wrap:wrap;">
                                <strong><?= htmlspecialchars($commentAuthor) ?></strong>
                                <span style="font-size:0.8rem; color:#6b7280;"><?= toJalaliDateTimeFormatted($comment['created_at']) ?></span>
                            </div>
                            <div style="white-space:pre-wrap; line-height:1.8;"><?= htmlspecialchars($comment['message']) ?></div>
                            <div style="margin-top:8px; display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                <button type="button" class="btn js-comment-like"
                                        data-comment="<?= (int) $comment['id'] ?>"
                                        data-liked="<?= $likeData['liked'] ? '1' : '0' ?>"
                                        style="background:<?= $likeData['liked'] ? '#fee2e2' : '#f3f4f6' ?>; color:<?= $likeData['liked'] ? '#b91c1c' : '#374151' ?>; padding:3px 10px; font-size:0.82rem;"
                                        title="<?= !empty($likeNames) ? htmlspecialchars(implode('، ', $likeNames)) : 'هنوز کسی لایک نکرده' ?>">
                                    ❤️ <span class="like-count"><?= toPersianDigits((string) $likeData['count']) ?></span>
                                </button>
                                <span class="like-names" style="font-size:0.78rem; color:#6b7280;"><?= !empty($likeNames) ? '❤️ ' . htmlspecialchars(implode('، ', $likeNames)) : '' ?></span>
                                <?php if ($canDelete): ?>
                                    <form method="post" action="save_comment.php" style="margin:0;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="comment_id" value="<?= (int) $comment['id'] ?>">
                                        <button type="submit" class="btn" style="background:#fee2e2; color:#991b1b; padding:4px 10px; font-size:0.8rem;">حذف</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canAppendNote): ?>
                                    <button type="button" class="btn js-append-note" data-text="<?= htmlspecialchars($comment['message']) ?>" style="background:#eef2ff; color:#3730a3; padding:3px 10px; font-size:0.8rem;" title="افزودن این کامنت به یادداشت پزشک">➕ به یادداشت پزشک</button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <script>
                (function(){
                    var csrf = '<?= htmlspecialchars($csrf_token) ?>';
                    document.addEventListener('click', function(e){
                        var btn = e.target.closest && e.target.closest('.js-comment-like');
                        if (!btn) return;
                        e.preventDefault();
                        var id = btn.getAttribute('data-comment');
                        var fd = new FormData();
                        fd.append('comment_id', id);
                        fd.append('_csrf_token', csrf);
                        fetch('toggle_comment_like.php', { method:'POST', headers:{ 'X-CSRF-Token': csrf }, body: fd })
                            .then(function(r){ return r.json().catch(function(){ return {success:false}; }); })
                            .then(function(res){
                                if (!res || !res.success) return;
                                var cnt = btn.querySelector('.like-count');
                                if (cnt) cnt.textContent = toPersianDigitsJs(res.count);
                                btn.setAttribute('data-liked', res.liked ? '1' : '0');
                                btn.style.background = res.liked ? '#fee2e2' : '#f3f4f6';
                                btn.style.color = res.liked ? '#b91c1c' : '#374151';
                                btn.title = (res.names && res.names.length) ? res.names.join('، ') : 'هنوز کسی لایک نکرده';
                                var nm = btn.parentNode ? btn.parentNode.querySelector('.like-names') : null;
                                if (nm) nm.textContent = (res.names && res.names.length) ? ('❤️ ' + res.names.join('، ')) : '';
                            });
                    });
                    function toPersianDigitsJs(n){
                        return String(n).replace(/[0-9]/g, function(d){ return '۰۱۲۳۴۵۶۷۸۹'[d]; });
                    }
                })();
                </script>
            <?php else: ?>
                <p class="empty">هنوز پیامی ثبت نشده است.</p>
            <?php endif; ?>
        </div>

        <script>
        (function(){
            var csrf = '<?= htmlspecialchars($csrf_token) ?>';
            document.addEventListener('click', function(e){
                var b = e.target.closest && e.target.closest('.js-append-note');
                if (!b) return;
                e.preventDefault();
                var text = b.getAttribute('data-text') || '';
                if (!text) { alert('متنی برای افزودن وجود ندارد.'); return; }
                if (!confirm('این متن به یادداشت پزشک این کیس اضافه شود؟')) return;
                var fd = new FormData();
                fd.append('case_id', '<?= (int) $case['id'] ?>');
                fd.append('text', text);
                fd.append('_csrf_token', csrf);
                fetch('append_doctor_note.php', { method:'POST', headers:{ 'X-CSRF-Token': csrf }, body: fd })
                    .then(function(r){ return r.json().catch(function(){ return {success:false}; }); })
                    .then(function(res){ alert(res && res.success ? '✅ به یادداشت پزشک اضافه شد.' : '❌ خطا در افزودن.'); })
                    .catch(function(){ alert('❌ خطا در ارتباط با سرور.'); });
            });
        })();
        </script>

        <div class="form-card" style="margin-top:20px;">
            <details id="case-activity-history" style="--bg:#fff;">
                <summary style="cursor:pointer; list-style:none; outline:none; font-size:1.05rem; font-weight:700; color:#0f172a; display:flex; align-items:center; gap:8px;">
                    <span id="activity-caret" style="transition:transform .2s; display:inline-block;">▶</span>
                    تاریخچه فعالیت‌های کیس
                    <?php $activityLog = getCaseActivityLog($case['id']); ?>
                    <?php if (!empty($activityLog)): ?>
                        <span class="badge" style="background:#e0e7ff; color:#3730a3;"><?= count($activityLog) ?></span>
                    <?php endif; ?>
                </summary>
                <div style="margin-top:10px;">
                    <?php if (!empty($activityLog)): ?>
                        <div style="max-height:340px; overflow-y:auto; display:flex; flex-direction:column; gap:6px; padding-left:4px;">
                            <?php
                            $actLabels = [
                                'create'        => ['ایجاد کیس', '#dcfce7', '#166534'],
                                'update'        => ['ویرایش کیس', '#fef9c3', '#854d0e'],
                                'file_upload'   => ['آپلود فایل', '#cffafe', '#155e75'],
                                'file_download' => ['دانلود فایل', '#ede9fe', '#5b21b6'],
                                'file_unlink'   => ['حذف اتصال فایل', '#fee2e2', '#991b1b'],
                                'view'          => ['مشاهده صفحه', '#f3f4f6', '#374151'],
                                'comment'       => ['کامنت', '#ffe4e6', '#9f1239'],
                                'note_append'   => ['یادداشت پزشک', '#fce7f3', '#9d174d'],
                                'status_change' => ['تغییر وضعیت', '#e0e7ff', '#3730a3'],
                                'appt_create'   => ['ثبت نوبت اسکن', '#e0f2fe', '#075985'],
                                'appt_update'   => ['ویرایش نوبت اسکن', '#e0f2fe', '#075985'],
                                'appt_delete'   => ['حذف نوبت اسکن', '#fee2e2', '#991b1b'],
                                'appt_status'   => ['تغییر وضعیت نوبت', '#e0f2fe', '#075985'],
                            ];
                            foreach ($activityLog as $log):
                                $act = $actLabels[$log['action']] ?? [$log['action'], '#f3f4f6', '#374151'];

                                // ─── شرح رخداد (details) ───
                                // ستون details تا قبل از این نمایش داده نمی‌شد و در نتیجه تغییرِ وضعیت‌ها
                                // در تاریخچه دیده نمی‌شدند. اکنون نمایش داده می‌شود.
                                $detailsRaw = trim((string) ($log['details'] ?? ''));
                                $detailsTxt = '';
                                if ($detailsRaw !== '') {
                                    if (str_starts_with($detailsRaw, '{')) {
                                        // رخدادهای ساختاریافته (مثل file_download) → فقط نام فایل
                                        $decoded = json_decode($detailsRaw, true);
                                        if (is_array($decoded)) {
                                            $detailsTxt = (string) ($decoded['file'] ?? $decoded['type'] ?? '');
                                        }
                                    } else {
                                        $detailsTxt = $detailsRaw;
                                    }
                                    // تغییرِ وضعیت: «تغییر وضعیت به: X» → فقط X، و برای کاربرانِ
                                    // بیرونی وضعیتِ «ارسال به لاب همکار» → «در حال انجام».
                                    if (($log['action'] ?? '') === 'status_change') {
                                        $detailsTxt = preg_replace('/^تغییر وضعیت به:\s*/u', '', $detailsTxt);
                                        $detailsTxt = visibleStatusName($detailsTxt, $user);
                                    }
                                    // نامِ وضعیت‌های ماسک‌شده ممکن است داخل متنِ رخدادهای دیگر هم
                                    // آمده باشد (مثل یادداشت‌ها) → برای کاربرِ بیرونی جایگزین می‌شود.
                                    if ($isExternalViewer && isMaskedExternalStatus($detailsTxt)) {
                                        $detailsTxt = externalStatusMaskLabel();
                                    }
                                }

                                // کاربران بیرونی (پزشک/کلینیک/لابراتوار) نامِ طراح و لابراتوارهای
                                // مرتبط با کیس را در تاریخچه هم نباید ببینند.
                                $actorName = (string) ($log['user_name'] ?? 'سیستم');
                                if ($isExternalViewer) {
                                    $actorId   = (int) ($log['user_id'] ?? 0);
                                    $actorRole = (string) ($log['user_role'] ?? '');
                                    $caseDesignerIds = array_filter([(int) ($case['designer_id'] ?? 0)]);
                                    $caseLabIds = array_filter([(int) ($case['lab_id'] ?? 0), (int) ($case['outsourced_lab_id'] ?? 0)]);
                                    if ($actorId === (int) ($user['id'] ?? 0)) {
                                        $actorName = 'شما';
                                    } elseif ($actorRole === 'designer' || in_array($actorId, $caseDesignerIds, true)) {
                                        $actorName = $extDesignerName !== '' ? $extDesignerName . ' (پیش‌فرض)' : 'طراح';
                                    } elseif (in_array($actorRole, ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true)
                                              || in_array($actorId, $caseLabIds, true)) {
                                        $actorName = 'لابراتوار';
                                    } elseif ($actorId <= 0 || $log['user_name'] === null) {
                                        $actorName = 'سیستم';
                                    }
                                }
                            ?>
                                <div style="display:flex; align-items:center; gap:8px; font-size:0.85rem; padding:6px 8px; background:#f9fafb; border:1px solid #e5e7eb; border-radius:6px; flex-wrap:wrap;">
                                    <span class="badge" style="background:<?= $act[1] ?>; color:<?= $act[2] ?>;"><?= htmlspecialchars($act[0]) ?></span>
                                    <span style="flex:1; min-width:120px;"><?= htmlspecialchars($actorName) ?></span>
                                    <?php if ($detailsTxt !== ''): ?>
                                        <span style="flex-basis:100%; color:#374151; font-size:0.82rem; background:#fff; border:1px dashed #e5e7eb; border-radius:5px; padding:3px 7px;"><?= htmlspecialchars($detailsTxt) ?></span>
                                    <?php endif; ?>
                                    <span style="color:#6b7280; font-size:0.78rem;">🕒 <?= toJalaliDateTimeFormatted($log['created_at']) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="empty">هنوز فعالیتی برای این کیس ثبت نشده است.</p>
                    <?php endif; ?>
                </div>
            </details>
        </div>
        <script>
        (function(){
            var d = document.getElementById('case-activity-history');
            if (!d) return;
            d.addEventListener('toggle', function(){
                var c = document.getElementById('activity-caret');
                if (c) c.style.transform = d.open ? 'rotate(90deg)' : '';
            });
        })();
        </script>

        <?php if (!empty($subCases)): ?>
            <h4>کیس‌های وابسته (زیرمجموعه)</h4>
            <ul>
                <?php foreach ($subCases as $sc): ?>
                    <li><a href="view_case.php?id=<?= $sc['id'] ?>">#<?= $sc['id'] ?> - <?= htmlspecialchars($sc['patient_name']) ?> (<?= htmlspecialchars($sc['service_title']) ?>)</a> – <span class="badge"><?= htmlspecialchars(visibleStatusName($sc['status_name'] ?? '', $user)) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if (has_permission('create_cases') || has_role('admin')): ?>
            <p style="margin-top:12px;"><a class="btn" href="cases.php?add_sub=<?= $case['id'] ?>" style="background:#0F172A; color:#fff;">➕ افزودن کیس زیرمجموعه</a></p>
        <?php endif; ?>

        <h4>فایل‌ها</h4>

        <?php
        // ── کنترل زمان طراحی ──
        // از زمان آپلود فایل خام (اسکن) تا آپلود طراحی نهایی؛ مهلت ۴۸ ساعت برای ≤۱۰ واحد
        // و ۷۲ ساعت برای >۱۰ واحد، با شروع از پنجرهٔ کاری ۷ تا ۱۶ و حذف جمعه/تعطیلات.
        $dtCycleStart = getCaseDesignCycleStart((int) $case['id']);
        $dtCoverage = getCaseDesignCoverage((int) $case['id'], $dtCycleStart);
        $dtCoverageAt = ($dtCoverage && !empty($dtCoverage['uploaded_at'])) ? (string) $dtCoverage['uploaded_at'] : null;
        $dtResets = getCaseDesignTimerResets((int) $case['id'], 10);
        $dtCycleHours = !empty($dtResets[0]['hours_override']) ? (int) $dtResets[0]['hours_override'] : null;
        $dtDefaultHours = $dtCycleHours ?: (((int) ($case['quantity'] ?? 1) > 10) ? 72 : 48);
        $dtFamilyIds = getCaseDesignFamilyIds((int) $case['id']);
        $dtHasFamily = count($dtFamilyIds) > 1;
        $dtFamilyFlag = $dtHasFamily ? getCaseDesignCoversFamilyFlag((int) $case['id']) : false;
        $dtStopReasons = designTimerStopReasons();
        $dtStopped = !empty($case['design_timer_stopped_at']);
        $dtStopReason = (string) ($case['design_timer_stop_reason'] ?? '');
        $dtStopNote = (string) ($case['design_timer_stop_note'] ?? '');
        $dtStopReasonMeta = $dtStopReasons[$dtStopReason] ?? ['label' => 'توقف شده', 'icon' => '⏹', 'color' => '#334155', 'bg' => '#f1f5f9', 'border' => '#cbd5e1'];
        $dtWaived = !empty($case['design_delay_waived_at']);
        $dtWaiveAt = (string) ($case['design_delay_waived_at'] ?? '');
        $dtWaiveNote = (string) ($case['design_delay_waived_note'] ?? '');
        $dtTz = new DateTimeZone('Asia/Tehran');
        $canResetDesignTimer = is_admin() || has_permission('edit_cases') || has_permission('update_case_status')
            || has_permission('upload_design_files') || is_designer_user($user);
        $dtCanStopTimer = $canResetDesignTimer || in_array($user['role'] ?? '', ['branch_admin','staff','secretary','technician','lab','outsource_lab','customer_lab','partner_lab'], true);
        // پیام‌های کوتاه (کد در URL) تا آدرس صفحه طولانی و زشت نشود؛ پیام‌های قدیمی خام هم پشتیبانی می‌شوند.
        $dtMsgRaw = trim((string) ($_GET['msg'] ?? ''));
        $dtErrRaw = trim((string) ($_GET['error'] ?? ''));
        $dtCoveredN = !empty($_GET['c']) ? (int) $_GET['c'] : 0;
        $dtMsgMap = [
            'family_on'         => 'تیک پوشش طراحی ثبت شد.',
            'family_on_applied' => 'تیک ثبت شد و پوشش طراحی برای ' . toPersianDigits((string) $dtCoveredN) . ' کیس اعمال شد.',
            'family_off'        => 'تیک پوشش طراحی برداشته شد.',
            'timer_reset'       => 'تایمر جدید طراحی ثبت شد و مهلت آن اعمال شد.',
            'timer_stopped'     => 'تایمر طراحی متوقف شد.',
            'timer_resumed'     => 'تایمر طراحی دوباره فعال شد.',
            'delay_waived'      => 'تأخیر طراحی این کیس صفر شد.',
            'delay_restored'    => 'تأخیر طراحی این کیس برگشت داده شد.',
        ];
        $dtErrMap = [
            'family_no_family'    => 'این کیس کیس اصلی یا زیرمجموعه‌ای ندارد.',
            'family_failed'       => 'ذخیرهٔ تیک پوشش طراحی انجام نشد.',
            'timer_reset_failed'  => 'ثبت تایمر جدید انجام نشد.',
            'timer_start_missing' => 'فایل انتخاب‌شده در این کیس یافت نشد.',
            'timer_start_design'  => 'نمی‌توان تایمر را از زمان فایل طراحی شروع کرد؛ یک فایل خام انتخاب کنید.',
            'timer_hours'         => 'ساعت مهلت تایمر باید بین ۱ تا ۱۰۰۰ باشد.',
            'timer_stop_failed'   => 'ثبت وضعیت توقف تایمر انجام نشد.',
            'timer_stop_reason'   => 'دلیل توقف تایمر را انتخاب کنید.',
            'delay_waive_failed'  => 'ثبت تغییر تأخیر انجام نشد.',
        ];
        $dtMsg = $dtMsgMap[$dtMsgRaw] ?? $dtMsgRaw;
        $dtErr = $dtErrMap[$dtErrRaw] ?? $dtErrRaw;
        $timingSource = caseFileDesignTimingFromRows($files, $dtCycleStart, $dtCoverageAt);
        $designTiming = !empty($timingSource['raw_at'])
            ? designDeadlineForRawUpload((string) $timingSource['raw_at'], (int) ($case['quantity'] ?? 1), $timingSource['design_at'], getCaseHolidaySet(), null, $dtCycleHours)
            : null;
        if ($designTiming && $dtWaived) {
            $designTiming['delay_waived'] = true;
            $designTiming['overdue'] = false;
            if ($designTiming['state'] === 'overdue') $designTiming['state'] = 'pending';
            if ($designTiming['state'] === 'done_late') $designTiming['state'] = 'done_on_time';
            $designTiming['remaining_hours'] = 0;
        }
        if ($designTiming && $dtStopped) {
            $designTiming['stopped'] = true;
            if (empty($designTiming['completed'])) {
                $designTiming['overdue'] = false;
                $designTiming['state'] = 'stopped';
                $designTiming['remaining_hours'] = 0;
            }
        }
        if ($designTiming) {
            $dtState = (string) ($designTiming['state'] ?? 'pending');
            $dtOverdue = ($dtState === 'overdue');
            $dtDone = !empty($designTiming['completed']);
            $dtLate = !empty($designTiming['late']) && empty($designTiming['delay_waived']);
            $dtHours = (int) ($designTiming['required_hours'] ?? 48);
            $dtExtra = (int) ($designTiming['extra_holiday_days'] ?? 0);
            $dtRawAt = (string) ($designTiming['raw_at'] ?? '');
            $dtStart = (string) ($designTiming['effective_start'] ?? '');
            $dtDeadline = (string) ($designTiming['deadline'] ?? '');
            $dtDesignAt = $designTiming['design_at'] ?? null;
            $dtElapsedH = (int) floor((float) ($designTiming['elapsed_hours'] ?? 0));
            $dtElapsedTxt = ($dtElapsedH >= 24)
                ? toPersianDigits((string) intdiv($dtElapsedH, 24)) . ' روز و ' . toPersianDigits((string) ($dtElapsedH % 24)) . ' ساعت'
                : toPersianDigits((string) $dtElapsedH) . ' ساعت';

            // میزان تأخیر واقعی (حتی برای کیس‌های تحویل‌شده یا تایمر متوقف‌شده) — مگر اینکه مدیر آن را صفر کرده باشد
            $dtLateSec = 0;
            if (empty($designTiming['delay_waived'])) {
                if ($dtDone && !empty($designTiming['late']) && !empty($designTiming['design_at'])) {
                    try {
                        $dts = (new DateTimeImmutable((string) $designTiming['design_at'], $dtTz))->getTimestamp();
                        $dtLateSec = max(0, $dts - (int) ($designTiming['deadline_ts'] ?? 0));
                    } catch (Throwable $e) {}
                } elseif ($dtStopped && !$dtDone && !empty($case['design_timer_stopped_at'])) {
                    try {
                        $sts = (new DateTimeImmutable((string) $case['design_timer_stopped_at'], $dtTz))->getTimestamp();
                        if ($sts > (int) ($designTiming['deadline_ts'] ?? 0)) {
                            $dtLateSec = $sts - (int) $designTiming['deadline_ts'];
                        }
                    } catch (Throwable $e) {}
                }
            }

            if ($dtDone && $dtLate) {
                $dtBorder = '#fdba74'; $dtBg = '#fff7ed'; $dtColor = '#9a3412';
                $dtTitle = '⏱ با تأخیر تحویل شد';
            } elseif ($dtDone) {
                $dtBorder = '#bbf7d0'; $dtBg = '#f0fdf4'; $dtColor = '#166534';
                $dtTitle = '✓ طراحی نهایی در مهلت آپلود شد';
            } elseif ($dtStopped) {
                $dtBorder = '#cbd5e1'; $dtBg = '#f8fafc'; $dtColor = '#334155';
                $dtTitle = '⏹ تایمر طراحی متوقف شده — ' . (string) ($dtStopReasonMeta['label'] ?? '');
            } elseif ($dtOverdue) {
                $dtBorder = '#fca5a5'; $dtBg = '#fef2f2'; $dtColor = '#b91c1c';
                $dtTitle = '⏰ مهلت طراحی گذشته و طراحی نهایی هنوز نیامده';
            } else {
                $dtBorder = '#fde68a'; $dtBg = '#fffbeb'; $dtColor = '#b45309';
                $dtTitle = '⏳ در انتظار طراحی نهایی';
            }
        ?>
        <div id="design-timing" style="margin:12px 0; padding:12px 14px; border-radius:10px; border:1px solid <?= $dtBorder ?>; background:<?= $dtBg ?>;">
            <?php if ($dtMsg !== ''): ?><div style="color:#166534; font-weight:700; margin-bottom:6px; font-size:.86rem;">✅ <?= htmlspecialchars($dtMsg) ?></div><?php endif; ?>
            <?php if ($dtErr !== ''): ?><div style="color:#991b1b; font-weight:700; margin-bottom:6px; font-size:.86rem;">⚠️ <?= htmlspecialchars($dtErr) ?></div><?php endif; ?>
            <div style="display:flex; gap:16px; flex-wrap:wrap; align-items:flex-start;">
                <div>
                    <div style="font-size:0.78rem; color:#525252;">آپلود فایل خام (اسکن)</div>
                    <strong><?= $dtRawAt !== '' ? toJalaliDateTimeFormatted($dtRawAt) : '—' ?></strong>
                    <div style="font-size:0.8rem; color:#525252; margin-top:2px;">
                        مدت گذشته: <strong><?= $dtElapsedTxt ?></strong>
                    </div>
                    <?php if ($dtStart !== '' && $dtStart !== $dtRawAt): ?>
                        <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">
                            شروع محاسبه (نزدیک‌ترین بازهٔ ۷ تا ۱۶): <?= htmlspecialchars(toJalaliDateTimeFormatted($dtStart)) ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div>
                    <div style="font-size:0.78rem; color:#525252;">مهلت طراحی (<?= toPersianDigits((string) $dtHours) ?> ساعته)</div>
                    <strong style="color:<?= $dtColor ?>;"><?= $dtDeadline !== '' ? toJalaliDateTimeFormatted($dtDeadline) : '—' ?></strong>
                    <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">
                        <?= ((int) ($case['quantity'] ?? 1) > 10)
                            ? 'بیش از ۱۰ واحد'
                            : 'تا ۱۰ واحد' ?>
                        <?php if ($dtExtra > 0): ?>
                            — <?= toPersianDigits((string) $dtExtra) ?> روز تعطیل/جمعه در بازه
                        <?php endif; ?>
                    </div>
                </div>
                <div>
                    <div style="font-size:0.78rem; color:#525252;">طراحی نهایی</div>
                    <?php if ($dtDone): ?>
                        <strong style="color:<?= $dtLate ? '#9a3412' : '#166534' ?>;"><?= $dtLate ? '⏱ با تأخیر' : '✓ در مهلت' ?></strong>
                        <div style="font-size:0.8rem; color:#525252; margin-top:2px;"><?= $dtDesignAt ? htmlspecialchars(toJalaliDateTimeFormatted((string) $dtDesignAt)) : '—' ?></div>
                    <?php else: ?>
                        <strong style="color:<?= $dtStopped ? '#334155' : ($dtOverdue ? '#b91c1c' : '#b45309') ?>;"><?= $dtStopped ? '⏹ تایمر متوقف شده' : 'هنوز آپلود نشده' ?></strong>
                    <?php endif; ?>
                </div>
                <div style="flex:1; min-width:180px;">
                    <strong style="color:<?= $dtColor ?>;"><?= $dtTitle ?></strong>
                    <?php if ($dtLateSec > 0): ?>
                        <div style="font-size:0.84rem; color:#991b1b; margin-top:3px; font-weight:700;">
                            میزان تأخیر طراحی: <?= htmlspecialchars(formatDurationFa((int) $dtLateSec)) ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($dtWaived): ?>
                        <div style="font-size:0.8rem; color:#166534; margin-top:3px;">
                            ✓ تأخیر طراحی توسط مدیر صفر شده است
                            <?php if ($dtWaiveAt !== ''): ?> (<?= htmlspecialchars(toJalaliDateTimeFormatted($dtWaiveAt)) ?>)<?php endif; ?>
                            <?php if ($dtWaiveNote !== ''): ?> — <?= htmlspecialchars($dtWaiveNote) ?><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($dtStopped): ?>
                        <div style="font-size:0.8rem; color:#475569; margin-top:2px;">
                            توقف از <?= htmlspecialchars(toJalaliDateTimeFormatted((string) $case['design_timer_stopped_at'])) ?>
                            <?php if ($dtStopNote !== ''): ?> — <?= htmlspecialchars($dtStopNote) ?><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!$dtDone && !$dtStopped): ?>
                        <?php if ($dtOverdue): ?>
                            <?php
                            $dtDelaySec = max(0, time() - (int) ($designTiming['deadline_ts'] ?? 0));
                            $dtDelayH = intdiv($dtDelaySec, 3600);
                            $dtDelayTxt = ($dtDelayH >= 24)
                                ? toPersianDigits((string) intdiv($dtDelayH, 24)) . ' روز و ' . toPersianDigits((string) ($dtDelayH % 24)) . ' ساعت'
                                : toPersianDigits((string) $dtDelayH) . ' ساعت';
                            ?>
                            <div style="font-size:0.82rem; color:#991b1b; margin-top:2px;">
                                تأخیر: <strong><?= $dtDelayTxt ?></strong> از مهلت
                            </div>
                        <?php else: ?>
                            <div style="font-size:0.82rem; color:#525252; margin-top:2px;">
                                <?php $remH = (float) ($designTiming['remaining_hours'] ?? 0); ?>
                                <?= $remH >= 1
                                    ? 'مانده: ' . toPersianDigits((string) floor($remH)) . ' ساعت'
                                    : 'کمتر از یک ساعت مانده' ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($dtCoverage): ?>
                <div style="margin-top:10px; padding:6px 10px; background:#eef2ff; border:1px solid #c7d2fe; border-radius:8px; font-size:.82rem; color:#3730a3;">
                    ✅ طراحی این کیس توسط فایل طراحی <a href="view_case.php?id=<?= (int) $dtCoverage['source_case_id'] ?>#design-timing">کیس #<?= (int) $dtCoverage['source_case_id'] ?><?= !empty($dtCoverage['source_patient_name']) ? ' — ' . htmlspecialchars((string) $dtCoverage['source_patient_name']) : '' ?></a>
                    (<?= htmlspecialchars(toJalaliDateTimeFormatted((string) $dtCoverage['uploaded_at'])) ?>) پوشش داده شده است.
                </div>
            <?php endif; ?>

            <?php if ($dtCycleStart): ?>
                <div style="margin-top:8px; font-size:.8rem; color:#475569;">
                    🔄 چرخهٔ جاری تایمر از <strong><?= htmlspecialchars(toJalaliDateTimeFormatted($dtCycleStart)) ?></strong> شروع شده است
                    <?= !empty($dtResets[0]['note']) ? ' — ' . htmlspecialchars((string) $dtResets[0]['note']) : '' ?>
                </div>
            <?php endif; ?>

            <?php if ($canResetDesignTimer): ?>
            <div style="margin-top:10px; padding-top:9px; border-top:1px dashed rgba(100,116,139,.35);">
                <form method="post" action="reset_design_timer.php" style="display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                    <div class="form-group" style="margin:0; min-width:230px;">
                        <label style="font-size:.78rem;">شروع تایمر جدید از</label>
                        <select name="start_value" style="padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px; max-width:100%;">
                            <option value="now">زمان فعلی (همین حالا)</option>
                            <?php foreach ($files as $dtF):
                                $dtFType = strtolower(trim((string) ($dtF['file_type'] ?? '')));
                                if (in_array($dtFType, ['final_design', 'design_html'], true)) continue;
                                $dtFCreated = trim((string) ($dtF['created_at'] ?? ''));
                                if ($dtFCreated === '') continue;
                            ?>
                                <option value="file:<?= (int) $dtF['id'] ?>">
                                    از فایل: <?= htmlspecialchars((string) (($dtF['original_name'] ?? '') ?: ($dtF['filename'] ?? ''))) ?> — <?= htmlspecialchars(toJalaliDateTimeFormatted($dtFCreated)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:.78rem;">مهلت تایمر (ساعت)</label>
                        <input type="number" name="hours" min="1" max="1000" step="1" required value="<?= (int) $dtDefaultHours ?>"
                               style="width:105px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;"
                               title="تعداد ساعت مهلت برای این چرخهٔ تایمر؛ قابل ویرایش است">
                    </div>
                    <div class="form-group" style="margin:0; min-width:180px; flex:1;">
                        <label style="font-size:.78rem;">توضیح (اختیاری)</label>
                        <input type="text" name="note" maxlength="250" placeholder="مثلاً تست و اصلاح مجدد" style="width:100%; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                    </div>
                    <button class="btn" style="background:#6d28d9; color:#fff;" title="تایمر جدید برای مراحل/اصلاحات مجدد طراحی">🔄 تایمر جدید / شروع مجدد</button>
                </form>
                <?php if (!empty($dtResets)): ?>
                <details style="margin-top:6px;">
                    <summary style="cursor:pointer; font-size:.78rem; color:#64748b;">تاریخچهٔ ریست‌های تایمر (<?= toPersianDigits((string) count($dtResets)) ?>)</summary>
                    <div style="margin-top:4px; display:grid; gap:3px; font-size:.78rem; color:#475569;">
                        <?php foreach ($dtResets as $dstRst): ?>
                            <div>
                                شروع: <strong><?= htmlspecialchars(toJalaliDateTimeFormatted((string) $dstRst['started_at'])) ?></strong>
                                <?php if (!empty($dstRst['hours_override'])): ?> — مهلت: <strong><?= toPersianDigits((string) (int) $dstRst['hours_override']) ?> ساعت</strong><?php endif; ?>
                                <?php if (!empty($dstRst['created_by_name'])): ?> — <?= htmlspecialchars((string) $dstRst['created_by_name']) ?><?php endif; ?>
                                <?php if (!empty($dstRst['note'])): ?> — <?= htmlspecialchars((string) $dstRst['note']) ?><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php } ?>

        <?php if (!$designTiming && ($dtMsg !== '' || $dtErr !== '')): ?>
            <div style="margin:8px 0; padding:8px 12px; border-radius:8px; font-size:.86rem; font-weight:700; <?= $dtErr !== '' ? 'background:#fef2f2; color:#991b1b; border:1px solid #fecaca;' : 'background:#f0fdf4; color:#166534; border:1px solid #bbf7d0;' ?>">
                <?= $dtErr !== '' ? '⚠️ ' . htmlspecialchars($dtErr) : '✅ ' . htmlspecialchars($dtMsg) ?>
            </div>
        <?php endif; ?>

        <?php if ($dtHasFamily): ?>
        <div style="margin:0 0 12px; padding:8px 12px; background:#f5f3ff; border:1px solid #ddd6fe; border-radius:8px; font-size:.86rem;">
            <form method="post" action="save_design_family_flag.php" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                <input type="hidden" name="cover_family" value="0">
                <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; font-weight:700; color:#4c1d95; margin:0;">
                    <input type="checkbox" name="cover_family" value="1" <?= $dtFamilyFlag ? 'checked' : '' ?>
                           <?= $canResetDesignTimer ? 'onchange="this.form.submit()"' : 'disabled' ?>
                           style="width:auto; margin:0;">
                    🧩 طراحی این کیس شامل کیس اصلی/زیرمجموعه‌ها هم هست
                </label>
                <?php if ($canResetDesignTimer): ?>
                    <button type="submit" class="btn" style="background:#7c3aed; color:#fff; padding:3px 10px; font-size:.78rem;">ثبت تیک</button>
                <?php endif; ?>
                <?php if ($dtFamilyFlag): ?>
                    <span style="background:#dcfce7; color:#166534; border-radius:999px; padding:2px 9px; font-size:.78rem; font-weight:700;">فعال</span>
                <?php endif; ?>
            </form>
            <div style="margin-top:4px; color:#64748b; font-size:.76rem; line-height:1.8;">
                اگر تیک فعال باشد، فایل طراحی این کیس (یا آپلود بعدی طراحی در این کیس) به‌عنوان طراحیِ کیس اصلی/زیرمجموعه‌ها هم حساب می‌شود تا تایمرها دوباره به اشتباه عقب‌افتاده نشان داده نشوند.
            </div>
        </div>
        <?php endif; ?>

        <?php if ($dtCanStopTimer): ?>
        <div id="design-timer-stop" style="margin:0 0 12px; padding:8px 12px; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; font-size:.86rem;">
            <form method="post" action="save_design_timer_stop.php" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                <input type="hidden" name="stopped" value="0">
                <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; font-weight:700; color:#92400e; margin:0;">
                    <input type="checkbox" name="stopped" value="1" <?= $dtStopped ? 'checked' : '' ?> style="width:auto; margin:0;">
                    ⏹ توقف تایمر طراحی
                </label>
                <select name="reason" style="padding:4px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <?php foreach ($dtStopReasons as $srKey => $srRow): ?>
                        <option value="<?= htmlspecialchars($srKey, ENT_QUOTES) ?>" <?= (($dtStopReason ?: 'designed') === $srKey) ? 'selected' : '' ?>><?= htmlspecialchars($srRow['icon'] . ' ' . $srRow['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="note" maxlength="250" value="<?= htmlspecialchars($dtStopNote, ENT_QUOTES) ?>" placeholder="توضیح توقف (اختیاری)"
                       style="flex:1; min-width:150px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                <button type="submit" class="btn" style="background:#d97706; color:#fff; padding:4px 10px; font-size:.8rem;">ثبت وضعیت تایمر</button>
                <?php if ($dtStopped): ?>
                    <span style="background:#e2e8f0; color:#334155; border-radius:999px; padding:2px 9px; font-size:.78rem; font-weight:700;">متوقف: <?= htmlspecialchars(($dtStopReasonMeta['icon'] ?? '') . ' ' . ($dtStopReasonMeta['label'] ?? '')) ?></span>
                <?php endif; ?>
            </form>
            <div style="margin-top:4px; color:#64748b; font-size:.76rem; line-height:1.8;">
                با تیک زدن این گزینه، تایمر طراحی این کیس متوقف می‌شود و در فهرست «عقب‌مانده‌ها» و مجموع ساعات تأخیر حساب نمی‌شود.
                برای فعال‌شدن دوباره، تیک را بردارید و ثبت کنید.
            </div>
        </div>
        <?php endif; ?>

        <?php if (is_admin()): ?>
        <div id="design-delay-waiver" style="margin:0 0 12px; padding:8px 12px; background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; font-size:.86rem;">
            <form method="post" action="save_design_delay_waiver.php" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="case_id" value="<?= (int) $case['id'] ?>">
                <input type="hidden" name="return_to" value="view">
                <?php if ($dtWaived): ?>
                    <input type="hidden" name="waive" value="0">
                    <span style="color:#166534; font-weight:700;">✓ تأخیر طراحی این کیس صفر شده است</span>
                    <button type="submit" class="btn" style="background:#475569; color:#fff; padding:4px 10px; font-size:.8rem;">بازگرداندن تأخیر</button>
                <?php else: ?>
                    <input type="hidden" name="waive" value="1">
                    <span style="color:#334155; font-weight:700;">مدیریت تأخیر طراحی:</span>
                    <input type="text" name="note" maxlength="250" placeholder="توضیح صفر کردن تأخیر (اختیاری)" style="flex:1; min-width:160px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <button type="submit" class="btn" style="background:#0F172A; color:#fff; padding:4px 10px; font-size:.8rem;" onclick="return confirm('تأخیر طراحی این کیس صفر شود؟');">صفر کردن تأخیر طراحی</button>
                <?php endif; ?>
            </form>
        </div>
        <?php endif; ?>

        <?php if (has_role('admin') || has_permission('upload_design_files') || has_permission('upload_files') || has_permission('edit_cases') || ($isDoctor && (int) ($case['doctor_id'] ?? 0) === (int) $user['id'])): ?>
        <div id="case-upload-box" style="margin:12px 0; padding:12px; background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px;">
            <?php // ── آپلود فایل: ردیفِ فشرده + راهنمای فقط-در-صورت-نیاز ── ?>
            <style>
                /* هر آیتم یک ردیفِ فشرده */
                #case-upload-form .vc-up-item{
                    display:inline-flex; align-items:center; gap:6px; margin:0;
                    font-size:0.85rem; font-weight:600; white-space:nowrap;
                }
                #case-upload-form .vc-up-item select,
                #case-upload-form .vc-up-item input[type="text"]{
                    padding:5px 8px; border:1px solid #d1d5db; border-radius:6px;
                    font-family:inherit; font-size:0.85rem; font-weight:400;
                }
                #case-upload-form .vc-up-item input[type="checkbox"]{ width:auto; margin:0; }
                #case-upload-form .vc-up-lbl{ color:#475569; }
                /* راهنما: پنهان تا وقتی موس روی ناحیهٔ آپلود بیاید یا خطایی رخ دهد */
                #case-upload-form .vc-up-help{
                    display:block; margin-top:6px; line-height:1.9;
                    color:#64748b; font-size:0.78rem;
                    max-height:0; opacity:0; overflow:hidden; margin-top:0;
                    transition:max-height .18s ease, opacity .18s ease, margin-top .18s ease;
                }
                #case-upload-box:hover #case-upload-form .vc-up-help,
                #case-upload-form .vc-up-help.is-open,
                #case-upload-form .vc-up-help.has-error{
                    max-height:120px; opacity:1; margin-top:6px;
                }
                #case-upload-form .vc-up-help.has-error{ color:#b91c1c; }
            </style>
            <strong>آپلود فایل</strong>
            <form id="case-upload-form" method="post" enctype="multipart/form-data" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-top:8px;">
                <input type="file" id="case-upload-input" name="case_files[]" accept=".stl,.ply,.xyz,.stp,.step,.obj,.mtl,.3mf,.jpg,.jpeg,.png,.gif,.webp,.bmp,.rar,.zip,.pdf,.matrix4,.dentalProject,.iftScan,.constructionInfo,.dcm,.dicom,.txt,.xml,.json,.html,.htm" multiple hidden>
                <?php // انتخاب پوشه: مرورگر خودِ پوشه را نمی‌فرستد بلکه همهٔ فایل‌های داخلش را با مسیر نسبی می‌دهد
                // ⚠️ این input را نباید با `hidden`/display:none پنهان کرد؛ کروم در آن حالت
                // انتخابگرِ پوشه را باز نمی‌کند و به انتخابگرِ فایل برمی‌گردد. پس با استایلِ
                // «از دید پنهان ولی رندرشده» مخفی می‌شود. ?>
                <input type="file" id="case-upload-folder-input" multiple
                       style="position:absolute; width:1px; height:1px; opacity:0; overflow:hidden; clip:rect(0 0 0 0); clip-path:inset(50%); border:0; padding:0; margin:-1px;">
                <button type="button" id="case-upload-pick-files" class="btn" style="background:#e0f2fe; color:#0369a1;">🗂 انتخاب فایل</button>
                <button type="button" id="case-upload-pick-folder" class="btn" style="background:#f0fdf4; color:#15803d; border:1px solid #bbf7d0;">📁 انتخاب پوشه</button>

                <?php // ── پوشهٔ مقصد: مثل Windows Explorer / cPanel ──
                // • «📁 پوشه جدید» یک پوشه می‌سازد (در ریشه یا داخل پوشهٔ انتخاب‌شده)
                // • انتخابگرِ مسیر نشان می‌دهد فایل‌ها کجا می‌روند
                // • دکمهٔ «xx» مسیر را به ریشه برمی‌گرداند ?>
                <span class="vc-up-item" style="display:inline-flex; align-items:center; gap:6px;">
                    <span class="vc-up-lbl">مقصد:</span>
                    <span id="case-upload-dest" style="background:#eef2ff; color:#3730a3; border-radius:6px; padding:3px 9px; font-size:.8rem; font-weight:700;" title="فایل‌ها داخل این پوشه ذخیره می‌شوند">ریشهٔ کیس</span>
                    <button type="button" id="case-upload-dest-root" class="btn" style="background:#E5E7EB; color:#0F172A; padding:2px 7px; font-size:.75rem;" title="بازگشت به ریشهٔ کیس">✕ ریشه</button>
                </span>
                <button type="button" id="case-upload-new-folder" class="btn" style="background:#fef3c7; color:#92400e; border:1px solid #fde68a;" title="ساخت پوشهٔ جدید در مقصد فعلی">📁 پوشه جدید</button>

                <?php // ── یک ردیفِ فشرده: نوع فایل · ZIP · توضیحات ── ?>
                <label class="vc-up-item" title="نوع فایل‌های این ارسال">
                    <span class="vc-up-lbl">نوع:</span>
                    <select id="case-upload-type" name="file_type">
                        <?php foreach (caseFileTypeConfig()['options'] as $ftKey => $ftLabel): ?>
                            <option value="<?= $ftKey ?>" <?= $ftKey === caseFileTypeDefault($user) ? 'selected' : '' ?>><?= $ftLabel ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="vc-up-item" style="cursor:pointer;" title="فایل‌های انتخاب‌شده در یک فایل ZIP بسته‌بندی می‌شوند">
                    <input type="checkbox" id="case-upload-compress">
                    <span>🗜 ZIP کن</span>
                </label>
                <?php if (!empty($subCases) || !empty($parentCase)): ?>
                <label class="vc-up-item" id="case-upload-cover-wrap" style="cursor:pointer; display:none; background:#ede9fe; color:#4c1d95; border:1px solid #c4b5fd; border-radius:7px; padding:3px 8px;" title="اگر طراحی را در این کیس آپلود می‌کنید ولی فایل طراحیِ کیس اصلی یا زیرمجموعه‌ها هم همین‌جاست، این تیک را بزنید تا تایمر آن‌ها هم درست محاسبه شود">
                    <input type="checkbox" id="case-upload-cover-family" value="1">
                    <span>🧩 این طراحی شامل کیس اصلی/زیرمجموعه‌ها هم هست</span>
                </label>
                <?php endif; ?>
                <input type="text" id="case-upload-description" name="description" class="vc-up-item" style="flex:1 1 200px; min-width:150px;" placeholder="توضیحات (اختیاری)" title="توضیح این ارسال — مثلاً: اصلاح طراحی، نوع پرسلن">

                <button type="submit" class="btn" style="background:#06B6D4; color:#fff;">آپلود</button>
                <span id="case-upload-selection" style="display:none; font-weight:bold; color:#0369a1; background:#e0f2fe; padding:4px 10px; border-radius:6px; font-size:0.85rem;"></span>
                <div id="case-upload-folder-list" style="display:none; width:100%; margin-top:8px; max-height:170px; overflow:auto; border:1px solid #e2e8f0; border-radius:8px; padding:6px;"></div>
                <?php $uplLimits = uploadLimits(); ?>
                <?php // راهنما فقط در صورت نیاز (hover روی ناحیهٔ آپلود یا هنگام خطا) ?>

            </form>
            <div id="case-upload-msg" style="margin-top:6px; font-weight:bold;"></div>
            <div id="case-upload-progress" style="display:none; margin-top:8px;">
                <div style="background:#e5e7eb; border-radius:6px; overflow:hidden; height:16px;">
                    <div id="case-upload-bar" style="width:0%; height:100%; background:#06B6D4; transition:width .2s;"></div>
                </div>
                <div id="case-upload-percent" style="font-size:0.8rem; color:#555; margin-top:4px;"></div>
            </div>
        </div>
        <script>
        (function(){
            var form = document.getElementById('case-upload-form');
            if (!form) return;
            var csrf = '<?= htmlspecialchars($csrf_token) ?>';
            var UPLOAD_LIMITS = <?= json_encode(uploadLimits()) ?>;
            var FOLDER_MAX = <?= (int) uploadFolderMaxFiles() ?>;
            var fileInput   = document.getElementById('case-upload-input');
            var folderInput = document.getElementById('case-upload-folder-input');
            var selectionEl = document.getElementById('case-upload-selection');
            var listEl      = document.getElementById('case-upload-folder-list');
            // فایل‌های انتخاب‌شده (شامل مسیر نسبی) — چون input.files با هر انتخاب خالی می‌شود
            var picked = [];
            var ALLOWED = <?= json_encode(['stl','ply','xyz','stp','step','obj','mtl','3mf','jpg','jpeg','png','gif','webp','bmp','rar','zip','pdf','matrix4','dentalproject','iftscan','constructioninfo','dcm','dicom','txt','xml','json','html','htm']) ?>;
            // پوشه‌های موجود کیس (برای نمایش/پیشنهاد) — مقصد آپلود در
            // window.__CASE_UPLOAD_DEST__ نگه داشته می‌شود (نوار مدیریت پوشه).
            var EXISTING_FOLDERS = <?= json_encode(array_values($existingFolderRoots ?? []), JSON_UNESCAPED_UNICODE) ?>;
            // پاک‌سازی مسیر پوشه: کاراکترهای کنترلی و اسلش‌های تکراری حذف می‌شوند.
            // (نام هر سگمنت سمت سرور دوباره با sanitizeRelPath بررسی می‌شود.)
            function cleanFolderName(v) {
                return String(v || '')
                    .replace(/[\u0000-\u001f\u007f]/g, '')
                    .replace(/\/{2,}/g, '/')
                    .replace(/^\/+|\/+$/g, '')
                    .trim()
                    .slice(0, 240);
            }

            // انتخاب پوشه با webkitdirectory
            // ⚠️ `'webkitdirectory' in folderInput` روی کروم/اِج مدرن false است
            // (ویژگی روی نمونهٔ تازه‌ساخته وجود ندارد) — پس همیشه ست می‌کنیم.
            if (folderInput) {
                try { folderInput.webkitdirectory = true; } catch (e) {}
                folderInput.setAttribute('webkitdirectory', '');
                folderInput.setAttribute('directory', '');
                folderInput.setAttribute('mozdirectory', '');
            }

            function fa(n){ return String(n).replace(/\d/g, function(d){ return '۰۱۲۳۴۵۶۷۸۹'[+d]; }); }
            function fmtSize(bytes){
                if (!(bytes > 0)) return '0';
                var u = ['B','KB','MB','GB'];
                var i = Math.min(u.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
                var n = bytes / Math.pow(1024, i);
                return (i === 0 || n >= 10 ? Math.round(n) : n.toFixed(1)) + ' ' + u[i];
            }
            function cleanRel(p){
                p = String(p || '').replace(/\\/g, '/');
                var out = [];
                p.split('/').forEach(function(seg){
                    seg = seg.replace(/[\u0000-\u001F\u007F]/g, '').replace(/^[.\s]+|[.\s]+$/g, '');
                    if (seg && seg !== '.' && seg !== '..') out.push(seg);
                });
                return out.join('/');
            }
            function validExt(name){ return ALLOWED.indexOf((name.split('.').pop() || '').toLowerCase()) !== -1; }
            function isFolderFile(p){ return !!(p.rel && p.rel.indexOf('/') !== -1); }

            function addFiles(fileList){
                var bad = [], added = 0;
                for (var i = 0; i < fileList.length; i++) {
                    var f = fileList[i];
                    if (!validExt(f.name)) { bad.push(f.name); continue; }
                    var rel = cleanRel(f.webkitRelativePath || f._rel || '');
                    var dup = picked.some(function(x){ return x.file.name === f.name && x.file.size === f.size && x.rel === rel; });
                    if (dup) continue;
                    picked.push({ file: f, rel: rel });
                    added++;
                }
                if (bad.length) alert('این فرمت‌ها مجاز نیستند:\n' + bad.join('\n') + '\n\nفرمت‌های مجاز: ' + ALLOWED.join(', '));
                if (picked.length > FOLDER_MAX) alert('⚠️ تعداد فایل‌ها (' + picked.length + ') از حد مجاز (' + FOLDER_MAX + ') بیشتر است؛ پوشه را به بخش‌های کوچک‌تر تقسیم کنید.');
                if (added) render();
                return added;
            }

            function render(){
                var folderFiles = picked.filter(isFolderFile);
                if (selectionEl) {
                    if (!picked.length) selectionEl.style.display = 'none';
                    else {
                        var total = picked.reduce(function(s, p){ return s + (p.file.size || 0); }, 0);
                        var compressCb = document.getElementById('case-upload-compress');
                        var folderNote = folderFiles.length ? ' (' + fa(folderFiles.length) + ' فایل داخل پوشه)' : '';
                        var compressNote = (compressCb && compressCb.checked && picked.length > 1) ? ' — به‌صورت یک فایل ZIP' : '';
                        selectionEl.textContent = fa(picked.length) + ' فایل انتخاب شد' + folderNote + ' — مجموع ' + fmtSize(total) + compressNote;
                        selectionEl.style.display = 'inline-block';
                    }
                }
                if (!listEl) return;
                if (!picked.length) { listEl.style.display = 'none'; listEl.innerHTML = ''; return; }
                listEl.style.display = 'block';
                listEl.innerHTML = '';
                picked.forEach(function(p, idx){
                    var row = document.createElement('div');
                    row.style.cssText = 'display:flex; gap:8px; align-items:center; padding:3px 6px; border-bottom:1px solid #f1f5f9; font-size:0.78rem;';
                    var nm = document.createElement('span');
                    nm.style.cssText = 'flex:1; direction:ltr; text-align:left; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;';
                    nm.textContent = p.rel || p.file.name;
                    nm.title = p.rel || p.file.name;
                    var sz = document.createElement('span');
                    sz.style.cssText = 'color:#64748b; white-space:nowrap;';
                    sz.textContent = fmtSize(p.file.size);
                    var rm = document.createElement('button');
                    rm.type = 'button'; rm.textContent = '✕'; rm.title = 'حذف از فهرست';
                    rm.style.cssText = 'border:none; background:none; color:#dc2626; cursor:pointer; font-size:0.9rem; line-height:1;';
                    rm.addEventListener('click', function(){ picked.splice(idx, 1); render(); });
                    row.appendChild(nm); row.appendChild(sz); row.appendChild(rm);
                    listEl.appendChild(row);
                });
            }

            // بررسی حجم قبل از ارسال (خطای رایج هاست: err=3 = فایل ناقص/حجیم)
            function checkUploadSizes(files) {
                var maxFile = Number(UPLOAD_LIMITS.max_file) || 0;
                var postMax = Number(UPLOAD_LIMITS.post_max) || 0;
                var total = 0, tooBig = [];
                for (var i = 0; i < files.length; i++) {
                    total += files[i].size;
                    if (maxFile > 0 && files[i].size > maxFile) tooBig.push(files[i].name);
                }
                if (tooBig.length) return 'این فایل‌ها از حد مجاز هر فایل بزرگ‌ترند: ' + tooBig.join('، ');
                if (postMax > 0 && total > postMax) return 'مجموع حجم انتخابی از حد مجاز این ارسال بیشتر است؛ فایل‌ها را دسته‌دسته آپلود کنید.';
                return '';
            }

            // ── راهنما فقط در صورت نیاز دیده می‌شود:
            //    • با hover روی ناحیهٔ آپلود (CSS)
            //    • یا وقتی خطایی رخ دهد (این تابع)
            var helpEl = document.getElementById('case-upload-help');
            function showHelp(kind) {
                if (!helpEl) return;
                if (kind === 'error') { helpEl.classList.add('has-error'); helpEl.classList.remove('is-open'); }
                else { helpEl.classList.add('is-open'); }
            }
            function clearHelp() {
                if (!helpEl) return;
                helpEl.classList.remove('has-error', 'is-open');
            }

            var pickFilesBtn  = document.getElementById('case-upload-pick-files');
            var pickFolderBtn = document.getElementById('case-upload-pick-folder');
            if (pickFilesBtn)  pickFilesBtn.addEventListener('click', function(){ fileInput.click(); });
            if (pickFolderBtn) pickFolderBtn.addEventListener('click', function(){ folderInput.click(); });
            if (fileInput)   fileInput.addEventListener('change',   function(){ addFiles(fileInput.files);   fileInput.value = ''; });
            if (folderInput) folderInput.addEventListener('change', function(){ addFiles(folderInput.files); folderInput.value = ''; });

            // ── رهاکردن پوشه با ماوس (DataTransferItem API) ──
            function readDroppedEntry(entry, prefix, out, done){
                if (!entry) { done(); return; }
                if (entry.isFile) {
                    entry.file(function(f){
                        try { Object.defineProperty(f, '_rel', { value: cleanRel(prefix + entry.name), writable: true, configurable: true }); }
                        catch (e) { f._rel = cleanRel(prefix + entry.name); }
                        out.push(f); done();
                    }, function(){ done(); });
                } else if (entry.isDirectory) {
                    var reader = entry.createReader(), all = [];
                    (function batch(){
                        reader.readEntries(function(entries){
                            if (!entries.length) {
                                var i = 0;
                                (function next(){ if (i >= all.length) { done(); return; } readDroppedEntry(all[i++], prefix + entry.name + '/', out, next); })();
                                return;
                            }
                            for (var k = 0; k < entries.length; k++) all.push(entries[k]);
                            batch();
                        }, function(){ done(); });
                    })();
                } else { done(); }
            }
            form.addEventListener('dragover', function(e){ e.preventDefault(); });
            form.addEventListener('drop', function(e){
                e.preventDefault();
                var dt = e.dataTransfer;
                if (!dt) return;
                var entries = [];
                if (dt.items) {
                    Array.prototype.slice.call(dt.items).forEach(function(it){
                        if (it.kind !== 'file') return;
                        var en = (typeof it.webkitGetAsEntry === 'function') ? it.webkitGetAsEntry() : null;
                        if (en) entries.push(en);
                    });
                }
                if (!entries.some(function(en){ return en && en.isDirectory; })) {
                    if (dt.files && dt.files.length) addFiles(dt.files);
                    return;
                }
                var collected = [];
                var idx = 0;
                (function walk(){
                    if (idx >= entries.length) { if (collected.length) addFiles(collected); return; }
                    readDroppedEntry(entries[idx++], '', collected, walk);
                })();
            });

            // چک‌باکس ZIP → برچسب انتخاب را به‌روز کن
            var compressCbGlobal = document.getElementById('case-upload-compress');
            if (compressCbGlobal) compressCbGlobal.addEventListener('change', render);

            // تیک «پوشش کیس اصلی/زیرمجموعه» فقط وقتی نوع فایل «طراحی نهایی» باشد دیده شود
            var coverWrapEl = document.getElementById('case-upload-cover-wrap');
            var coverCbEl   = document.getElementById('case-upload-cover-family');
            function updateCoverFamilyVisibility(){
                if (!coverWrapEl) return;
                var typeSel = document.getElementById('case-upload-type');
                var isDesign = !!(typeSel && typeSel.value === 'final_design');
                coverWrapEl.style.display = isDesign ? 'inline-flex' : 'none';
                if (!isDesign && coverCbEl) coverCbEl.checked = false;
            }
            var uploadTypeSelGlobal = document.getElementById('case-upload-type');
            if (uploadTypeSelGlobal) uploadTypeSelGlobal.addEventListener('change', updateCoverFamilyVisibility);
            updateCoverFamilyVisibility();

            form.addEventListener('submit', function(e){
                e.preventDefault();
                var msgEl = document.getElementById('case-upload-msg');
                var progressWrap = document.getElementById('case-upload-progress');
                var bar = document.getElementById('case-upload-bar');
                var pct = document.getElementById('case-upload-percent');
                if (!picked.length) { if (msgEl) { msgEl.textContent = 'فایلی انتخاب نشده است.'; msgEl.style.color = '#b91c1c'; } showHelp('error'); return; }
                var sizeErr = checkUploadSizes(picked.map(function(p){ return p.file; }));
                if (sizeErr) { if (msgEl) { msgEl.textContent = '⚠️ ' + sizeErr; msgEl.style.color = '#b91c1c'; } showHelp('error'); return; }
                var fd = new FormData();
                fd.append('case_id', '<?= (int) $case['id'] ?>');
                // ── پوشهٔ مقصد (از نوار مدیریت پوشه — به سبک Windows/cPanel) ──
                // اگر کاربر روی «⬆ آپلود اینجا» یا «📁 پوشه جدید» زده باشد، مسیر در
                // window.__CASE_UPLOAD_DEST__ است و فایل‌ها داخل آن می‌روند.
                var userFolder = cleanFolderName(window.__CASE_UPLOAD_DEST__ || '');
                picked.forEach(function(p){
                    fd.append('case_files[]', p.file);
                    var rel = p.rel || '';
                    if (userFolder) {
                        rel = rel ? (userFolder + '/' + rel) : userFolder;
                    }
                    fd.append('rel_paths[]', rel);
                });
                // نام پوشهٔ ریشه (برای نام‌گذاری ZIP و گروه‌بندی در نمایش)
                var rootName = userFolder;
                if (!rootName) {
                    for (var k = 0; k < picked.length; k++) {
                        if (isFolderFile(picked[k])) { rootName = picked[k].rel.split('/')[0]; break; }
                    }
                }
                if (rootName) fd.append('folder_name', rootName);
                var compressCb = document.getElementById('case-upload-compress');
                if (compressCb && compressCb.checked) fd.append('compress', '1');
                var descEl = document.getElementById('case-upload-description');
                if (descEl && descEl.value.trim()) fd.append('description', descEl.value.trim());
                var typeEl = document.getElementById('case-upload-type');
                if (typeEl) fd.append('file_type', typeEl.value);
                var coverCb = document.getElementById('case-upload-cover-family');
                if (coverCb && coverCb.checked && typeEl && typeEl.value === 'final_design') {
                    fd.append('cover_family', '1');
                }
                var xhr = new XMLHttpRequest();
                xhr.open('POST', 'upload_case_files.php', true);
                xhr.setRequestHeader('X-CSRF-Token', csrf);
                xhr.setRequestHeader('X-Case-Id', '<?= (int) $case['id'] ?>');
                if (msgEl) { msgEl.textContent = 'در حال آپلود...'; msgEl.style.color = '#525252'; }
                clearHelp();
                if (progressWrap) progressWrap.style.display = 'block';
                if (bar) bar.style.width = '0%';
                if (pct) pct.textContent = '0%';
                xhr.upload.onprogress = function(ev){
                    if (ev.lengthComputable) {
                        var p = Math.round((ev.loaded / ev.total) * 100);
                        if (bar) bar.style.width = p + '%';
                        if (pct) pct.textContent = p + '%';
                    }
                };
                xhr.onload = function(){
                    var resp = null;
                    try { resp = JSON.parse(xhr.responseText); } catch(e){}
                    if (xhr.status === 200 && resp && resp.success) {
                        if (bar) bar.style.width = '100%';
                        if (pct) pct.textContent = '100%';
                        var okMsg = ((resp.uploaded || 0) + ' فایل با موفقیت آپلود شد.');
                        if (resp.covered) okMsg += ' — پوشش طراحی برای ' + resp.covered + ' کیس اصلی/زیرمجموعه ثبت شد.';
                        if (msgEl) { msgEl.textContent = okMsg; msgEl.style.color = '#166534'; }
                        setTimeout(function(){ location.reload(); }, 800);
                    } else if (resp && resp.partial) {
                        // بعضی فایل‌ها ذخیره شده‌اند → پیام واضح بده و لیست را به‌روز کن
                        if (progressWrap) progressWrap.style.display = 'none';
                        var pm = (resp.error_messages && resp.error_messages.length) ? resp.error_messages : ['برخی فایل‌ها آپلود نشدند.'];
                        if (msgEl) { msgEl.textContent = '⚠️ ' + (resp.uploaded || 0) + ' فایل ذخیره شد اما: ' + pm.join(' | '); msgEl.style.color = '#b45309'; }
                        showHelp('error');
                        // خطای جزئی هم مسدودکننده است تا کاربر بی‌توجه رد نشود
                        if (window.UploadError) {
                            window.UploadError.show({
                                title: 'برخی فایل‌ها ذخیره نشدند',
                                message: (resp.uploaded || 0) + ' فایل ذخیره شد، اما بقیه ناموفق بودند. لیست خطاها:',
                                details: pm
                            });
                        }
                        setTimeout(function(){ location.reload(); }, 3000);
                    } else {
                        if (progressWrap) progressWrap.style.display = 'none';
                        var list = (resp && resp.error_messages && resp.error_messages.length)
                            ? resp.error_messages
                            : ((resp && resp.errors && resp.errors.length) ? resp.errors : ['نامشخص']);
                        if (msgEl) { msgEl.textContent = 'خطا در آپلود: ' + list.join(' | '); msgEl.style.color = '#b91c1c'; }
                        showHelp('error');
                        if (window.UploadError) {
                            window.UploadError.show({
                                title: 'آپلود ناموفق بود',
                                message: 'هیچ فایلی ذخیره نشد. لطفاً علت را برطرف کنید و دوباره تلاش کنید.',
                                details: list
                            });
                        }
                    }
                };
                xhr.onerror = function(){
                    if (progressWrap) progressWrap.style.display = 'none';
                    if (msgEl) { msgEl.textContent = 'خطا در اتصال به سرور.'; msgEl.style.color = '#b91c1c'; }
                    showHelp('error');
                    if (window.UploadError) {
                        window.UploadError.show({
                            title: 'ارتباط با سرور قطع شد',
                            message: 'آپلود به پایان نرسید. اتصال اینترنت را بررسی کنید و دوباره تلاش کنید. اگر فایل‌های حجیمی دارید، آن‌ها را دسته‌دسته آپلود کنید.'
                        });
                    }
                };
                xhr.send(fd);
            });
        })();
        </script>
        <?php endif; ?>
        <?php
        // ── کامپوننت مشترکِ نمایش فایل‌ها (نمای Details / درختِ پوشه) ──
        // ⚠️ این require باید **بیرون و پیش از** شرطِ «کیس فایل دارد؟» باشد.
        // قبلاً داخلِ شاخهٔ else بود؛ ولی renderFileDetailsView() در شاخهٔ
        // «کیسِ بدون فایل» هم صدا زده می‌شود ⇒ خطای
        // «Call to undefined function renderFileDetailsView()» روی کیج‌های خالی.
        require_once __DIR__ . '/../includes/file_details_view.php';

        // ── کنترلِ «دادن/گرفتنِ دسترسیِ فایل به طراح» (فقط مدیر کل/مدیر شعبه) ──
        // فایلِ یک طراح به‌طور پیش‌فرض برای طراحانِ دیگر پنهان است؛ مدیر می‌تواند
        // از اینجا دسترسیِ صریح برای همان فایل بدهد یا بگیرد.
        $grantFileAccessHtml = function (string $kind, int $fileId) use ($designers, $user) {
            if (!is_admin() || empty($designers)) return '';
            $granted = fileAccessGrantUserIds($kind, $fileId);
            $opts = '';
            foreach ($designers as $d) {
                $did = (int) $d['id'];
                $mark = in_array($did, $granted, true) ? ' ✓' : '';
                $opts .= '<option value="' . $did . '">' . htmlspecialchars($d['full_name']) . $mark . '</option>';
            }
            return '<details class="js-file-grant" style="display:inline-block; margin:0 2px; vertical-align:middle;">'
                . '<summary style="cursor:pointer; font-size:0.78rem; color:#0369a1; list-style:none;" title="دادن/گرفتنِ دسترسیِ این فایل برای یک طراح دیگر">🔓</summary>'
                . '<form method="post" action="grant_file_access.php" style="display:flex; gap:4px; align-items:center; margin-top:4px; flex-wrap:wrap;">'
                . csrf_field()
                . '<input type="hidden" name="file_kind" value="' . htmlspecialchars($kind) . '">'
                . '<input type="hidden" name="file_id" value="' . (int) $fileId . '">'
                . '<select name="user_id" style="padding:2px 4px; font-size:0.75rem; border:1px solid #d1d5db; border-radius:4px;">' . $opts . '</select>'
                . '<button type="submit" name="action" value="grant" class="btn" style="padding:2px 6px; font-size:0.72rem; background:#dcfce7; color:#166534;">دادن</button>'
                . '<button type="submit" name="action" value="revoke" class="btn" style="padding:2px 6px; font-size:0.72rem; background:#fee2e2; color:#991b1b;">گرفتن</button>'
                . '</form></details>';
        };

        // ── آماده‌سازی: جدا کردن فایل‌های «داخل پوشه» از فایل‌های تکی ──
        // این بخش باید **قبل از** رندر نوار پوشه اجرا شود و به فایل‌ها وابسته نیست،
        // چون باید برای کیسِ بدون فایل هم کار کند (تا کاربر بتواند پوشه بسازد).
        $folderGroups = [];   // rootName => [files...]
        $flatFiles = [];
        $existingFolderRoots = [];
        if (!empty($files)) {
            $imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
            foreach ($files as $f) {
                $rp = relPathRoot($f['rel_path'] ?? null);
                // پوشه است اگر: چندبخشی باشد، یا تک‌بخشی و بدون پسوند فایل
                $isFolder = $rp && (
                    $rp['rest'] !== ''
                    || pathinfo($rp['root'], PATHINFO_EXTENSION) === ''
                );
                if ($isFolder) {
                    $folderGroups[$rp['root']][] = $f;
                } else {
                    $flatFiles[] = $f;
                }
            }
            $existingFolderRoots = array_keys($folderGroups);
            sort($existingFolderRoots, SORT_NATURAL | SORT_FLAG_CASE);
        }
        $imageExts = $imageExts ?? ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

        // ── نوار ابزار پوشه (به سبک Windows Explorer / cPanel) ──
        // ⚠️ این نوار **بیرون** از شرط «کیس فایل دارد؟» رندر می‌شود تا روی کیسِ
        // خالی هم کاربر بتواند پوشهٔ جدید بسازد و بعد فایل داخلش بریزد.
        // دسترسی: همان کسانی که اجازهٔ آپلود/ویرایش فایل دارند.
        ?>
        <?php if (has_role('admin') || has_permission('upload_files') || has_permission('upload_design_files') || has_permission('edit_cases') || is_designer_user($user)): ?>
        <div class="fl-toolbar" id="case-files-toolbar"
             data-case="<?= (int) $case['id'] ?>"
             data-action-url="case_folder_action.php"
             data-csrf="<?= htmlspecialchars($csrf_token) ?>">
            <button type="button" class="btn js-fl-new-folder"
                    style="background:#fef3c7; color:#92400e; border:1px solid #fde68a;"
                    title="ساخت پوشهٔ جدید در ریشهٔ کیس">📁 پوشه جدید</button>
            <button type="button" class="btn js-fl-expand-all" data-scope="#case-files-toolbar ~ .fl-details"
                    style="background:#f1f5f9; color:#0f172a;" title="باز کردن همهٔ پوشه‌ها">⊞ باز کردن همه</button>
            <button type="button" class="btn js-fl-collapse-all" data-scope="#case-files-toolbar ~ .fl-details"
                    style="background:#f1f5f9; color:#0f172a;" title="بستن همهٔ پوشه‌ها">⊟ بستن همه</button>
            <span class="fl-toolbar__path" id="case-files-path" title="پوشهٔ مقصد برای آپلود">
                📂 ریشهٔ کیس
            </span>
            <span id="case-folder-msg" style="font-size:.8rem; font-weight:700;"></span>
        </div>
        <?php endif; ?>

        <?php if (empty($files)): ?>
            <p>هیچ فایلی آپلود نشده است.</p>
            <?php
            // لیست فایل‌ها خالی است. نوار پوشه و اسکریپت مشترک پایین‌تر (در بلوک else)
            // رندر می‌شوند — ولی چون اینجا else اجرا نمی‌شود، اسکریپت را همین‌جا می‌آوریم.
            renderFileDetailsView([], [
                'empty'                  => 'برای این کیس فایلی آپلود نشده است. با «📁 پوشه جدید» شروع کنید یا فایل آپلود کنید.',
                'folder_actions'         => '',
                'folder_download_action' => '',
                'folder_new'             => true,
                'folder_upload'          => true,
            ]);
            ?>
            <?php require __DIR__ . '/partials/case_folder_js.php'; ?>
        <?php else: ?>
            <?php
            /**
             * ساختِ HTML دکمه‌های عملیاتِ یک فایل — برای «نمای Details».
             * همهٔ دکمه‌ها از کلاس‌های موجود (file-load / file-image / file-action-*) استفاده
             * می‌کنند تا هندلرهای JS قبلی بدون تغییر کار کنند.
             * دکمه‌ها فقط وقتی ساخته می‌شوند که کاربر مجاز باشد؛ چون ستونِ عملیات
             * با flex و justify-content:flex-end چیده شده، نبودِ دکمه‌ها چیدمان را به‌هم نمی‌زند.
             */
            $fileActionsHtml = function (array $f, ?string $subPath = null) use (
                $imageExts, $user, $case, $canAppendNote
            ) {
                $out = '';

                // ── «باز کردن»: تصویر / PDF / مدل سه‌بعدی / وب‌ویو exocad ──
                // پسوند از «نامِ اصلی» گرفته می‌شود (نه از filename تصادفی) تا اگر نام
                // تغییر کرد، نوع فایل همچنان درست تشخیص داده شود.
                $ext = strtolower(pathinfo((string) ($f['original_name'] ?: $f['filename']), PATHINFO_EXTENSION));
                $isImage = in_array($ext, $imageExts, true);
                $isModel = in_array($ext, ['stl', 'ply'], true);
                $isWebView = in_array($ext, ['html', 'htm', 'xhtml'], true);
                $fileUrl = 'serve_case_file.php?id=' . $f['id'] . '&n=' . rawurlencode($f['original_name']);
                $fileDesc = trim((string) ($f['description'] ?? ''));

                if ($isImage) {
                    $out .= '<button class="btn file-image" data-file="' . htmlspecialchars($fileUrl) . '"'
                          . ' style="background:#e0f2fe; color:#0369a1;" title="' . htmlspecialchars($fileDesc !== '' ? $fileDesc : 'نمایش تصویر') . '">🖼 نمایش</button>';
                } elseif ($ext === 'pdf') {
                    $out .= '<a class="btn" href="' . htmlspecialchars($fileUrl) . '" target="_blank" rel="noopener"'
                          . ' style="background:#fee2e2; color:#991b1b; text-decoration:none;"'
                          . ' title="' . htmlspecialchars($fileDesc !== '' ? $fileDesc : 'باز کردن PDF') . '">📄 PDF</a>';
                } elseif ($isWebView) {
                    // خروجی exocad (FRAME/طراحی) — داخل iframe سندباکس رندر می‌شود
                    $out .= '<button class="btn file-webview" data-file="' . htmlspecialchars($fileUrl) . '"'
                          . ' data-name="' . htmlspecialchars($f['original_name']) . '"'
                          . ' style="background:#ede9fe; color:#5b21b6;" title="' . htmlspecialchars($fileDesc !== '' ? $fileDesc : 'نمایش سه‌بعدی exocad') . '">🧊 نمایش سه‌بعدی</button>';
                } elseif ($isModel) {
                    $out .= '<button class="btn file-load" data-file="' . htmlspecialchars($fileUrl) . '"'
                          . ' style="background:#e0f2fe; color:#0369a1;" title="' . htmlspecialchars($fileDesc !== '' ? $fileDesc : 'باز کردن مدل سه‌بعدی') . '">باز کردن</button>';
                } else {
                    // سایر فرمت‌ها (اسکنر/بایگانی/متنی) — دکمهٔ «باز کردن» همان دانلود است
                    $out .= '<a class="btn" href="' . htmlspecialchars($fileUrl) . '" target="_blank" rel="noopener"'
                          . ' style="background:#e0f2fe; color:#0369a1; text-decoration:none;"'
                          . ' title="' . htmlspecialchars($fileDesc !== '' ? $fileDesc : 'باز کردن') . '">باز کردن</a>';
                }

                // ── دانلود (پزشک/کلینیک دکمهٔ دانلود ندارند) ──
                if (!in_array($user['role'] ?? '', ['doctor', 'clinic'], true)) {
                    $out .= '<a class="btn" href="download_case_file.php?id=' . (int) $f['id'] . '"'
                          . ' style="background:#E5E7EB; color:#0F172A; text-decoration:none;" title="دانلود">⬇ دانلود</a>';
                }

                // ── محتوای بایگانی ──
                if (in_array($ext, ['zip', 'rar'], true)) {
                    $out .= '<button class="btn file-action-archive" style="background:#fef3c7; color:#92400e;"'
                          . ' data-id="' . (int) $f['id'] . '" data-name="' . htmlspecialchars($f['original_name']) . '"'
                          . ' title="مشاهدهٔ محتوای بایگانی">🗜 محتوا</button>';
                }

                // ── تغییر نام / حذف ──
                if (has_permission('edit_cases') || has_permission('upload_files')) {
                    $out .= '<button class="btn file-action-rename" style="background:#F3F4F6; color:#111;"'
                          . ' data-id="' . (int) $f['id'] . '" data-name="' . htmlspecialchars($f['original_name']) . '"'
                          . ' data-desc="' . htmlspecialchars($fileDesc) . '" title="تغییر نام / توضیحات">✏ نام</button>';
                    $out .= '<button class="btn file-action-delete" style="background:#fee2e2; color:#a00;"'
                          . ' data-id="' . (int) $f['id'] . '" data-name="' . htmlspecialchars($f['original_name']) . '"'
                          . ' title="حذف فایل">🗑 حذف</button>';
                }

                // ── افزودن توضیحات به یادداشت پزشک ──
                if ($canAppendNote && $fileDesc !== '') {
                    $out .= '<button class="btn js-append-note" data-text="' . htmlspecialchars($fileDesc) . '"'
                          . ' style="background:#eef2ff; color:#3730a3;" title="افزودن این توضیح به یادداشت پزشک">📝 یادداشت</button>';
                }
                return $out;
            };

            /**
             * اطلاعاتِ متادیتای یک فایل (آپلودکننده / نوع / توضیح / اتصال‌ها) — برای زیرِ نامِ ردیف.
             */
            $fileMetaHtml = function (array $f) use ($isExternalViewer, $user, $case) {
                $ext = strtolower(pathinfo($f['filename'], PATHINFO_EXTENSION));
                $typeBadge = caseFileBadge($f['file_type'] ?? null, $ext);
                $fileDesc = trim((string) ($f['description'] ?? ''));

                // نام آپلودکننده: برای کاربران بیرونی، نام طراح/لابراتوار ماسک می‌شود
                $upName = (string) ($f['uploader_name'] ?? '');
                if ($isExternalViewer && $upName !== '') {
                    $upRole = (string) ($f['uploader_role'] ?? '');
                    $upId   = (int) ($f['uploader_uid'] ?? 0);
                    if ($upId === (int) $user['id']) {
                        $upName = 'شما';
                    } elseif ($upRole === 'designer' || $upId === (int) ($case['designer_id'] ?? 0)) {
                        $upName = 'طراح کیس';
                    } elseif (in_array($upRole, ['lab', 'outsource_lab', 'customer_lab', 'partner_lab'], true)
                              || $upId === (int) ($case['lab_id'] ?? 0) || $upId === (int) ($case['outsourced_lab_id'] ?? 0)) {
                        $upName = 'لابراتوار';
                    } elseif (in_array($upRole, ['admin', 'branch_admin', 'staff', 'secretary', 'technician', 'operator', 'powder', 'courier', 'finance'], true)) {
                        $upName = 'کارشناس لابراتوار';
                    }
                }

                $parts = [];
                if ($upName !== '') $parts[] = '👤 ' . htmlspecialchars($upName);
                if (!empty($f['created_at'])) {
                    $parts[] = '📅 ' . toJalaliDateTimeFormatted($f['created_at']) . ' — ' . htmlspecialchars(formatElapsedTime($f['created_at']));
                }
                $parts[] = $typeBadge;

                $html = '<div style="font-size:0.72rem; color:#6b7280; display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-top:2px;">'
                      . implode('', array_map(fn($p) => '<span>' . $p . '</span>', $parts)) . '</div>';

                if ($fileDesc !== '') {
                    $html .= '<div class="file-desc" style="font-size:0.78rem; color:#374151; background:#f3f4f6; border-radius:6px; padding:4px 6px; margin-top:3px; white-space:pre-wrap; line-height:1.6;">'
                           . htmlspecialchars($fileDesc) . '</div>';
                }

                $chipLinks = caseFileLinkTargets((int) $f['id']);
                if (!empty($chipLinks)) {
                    $html .= '<div class="file-links" style="font-size:0.72rem; color:#5b21b6; display:flex; gap:6px; flex-wrap:wrap; align-items:center; margin-top:3px;">🔗 ';
                    foreach ($chipLinks as $lt) {
                        $html .= '<span style="background:#ede9fe; border-radius:999px; padding:2px 8px; display:inline-flex; gap:4px; align-items:center;">'
                               . '<a href="view_case.php?id=' . (int) $lt['case_id'] . '" style="color:#5b21b6; text-decoration:none;" title="' . htmlspecialchars($lt['patient_name'] ?? '') . '">کیس #' . (int) $lt['case_id'] . '</a>';
                        if ($canLinkFiles) {
                            $html .= '<button type="button" class="btn js-vc-unlink-file" data-file="' . (int) $f['id'] . '" data-case="' . (int) $lt['case_id'] . '"'
                                   . ' style="background:transparent; color:#991b1b; padding:0 3px; font-size:0.75rem; line-height:1;" title="حذف اتصال این فایل از کیس #' . (int) $lt['case_id'] . '">✕</button>';
                        }
                        $html .= '</span>';
                    }
                    $html .= '</div>';
                }
                return $html;
            };

            // ── ساختِ ردیف‌های «نمای Details» ──
            // هر فایل به یک ردیف با ستون‌های هم‌تراز تبدیل می‌شود: نام | حجم | نوع | تاریخ | عملیات.
            // (require یک‌بار در بالای همین بلوک انجام شده است.)
            $fileRows = [];
            foreach ($files as $f) {
                $ext = strtolower(pathinfo($f['filename'], PATHINFO_EXTENSION));
                $rp = relPathRoot($f['rel_path'] ?? null);
                $fileRows[] = [
                    'id'       => (int) $f['id'],
                    'name'     => (string) $f['original_name'],
                    'rel_path' => $f['rel_path'] ?? null,
                    'size'     => $f['size'] ?? null,
                    'date'     => $f['created_at'] ?? null,
                    'ext'      => $ext,
                    // نوع فایل — برای استنتاج «نوع پوشه» در سرصفحهٔ پوشه استفاده می‌شود.
                    'file_type' => $f['file_type'] ?? null,
                    'mime'     => $f['mime'] ?? null,
                    // ستونِ «نوع» در کامپوننت از ext پر می‌شود؛ متادیتای تفصیلی را
                    // در ستونِ نام (زیرِ نام فایل) تزریق می‌کنیم.
                    'actions'  => $fileActionsHtml($f, $rp ? $rp['rest'] : null) . $grantFileAccessHtml('case_file', (int) $f['id']),
                    'name_extra' => $fileMetaHtml($f),
                ];
            }

            // مدیر (شامل مدیر شعبه) یا دارندهٔ مجوز فایل → هر پوشه را تغییر نام/حذف می‌کند.
            // «خود آپلودکننده» هم دکمه‌ها را می‌بیند؛ کنترل نهاییِ مالکیت در سرور انجام می‌شود.
            $userUploadedAnyInCase = false;
            foreach ($files as $fRowChk) {
                if ((int) ($fRowChk['uploader_id'] ?? 0) === (int) $user['id']) { $userUploadedAnyInCase = true; break; }
            }
            $canManageFolders = is_admin()
                || has_permission('edit_cases')
                || has_permission('upload_files')
                || has_permission('upload_design_files')
                || $userUploadedAnyInCase;

            $folderActionsHtml = '';
            if ($canManageFolders) {
                $folderActionsHtml .=
                    '<button type="button" class="btn js-vc-del-folder" style="background:#fee2e2; color:#991b1b;"'
                  . ' data-case="' . (int) $case['id'] . '" data-folder="__FOLDER__" data-count="__COUNT__"'
                  . ' title="حذف کل این پوشه و همهٔ فایل‌های داخلش">🗑 حذف</button>';
            }

            // ── نوار ابزار پوشه قبلاً (بیرون از این شرط) رندر شده است تا روی کیسِ
            //    خالی هم کار کند. پس اینجا فقط لیست را می‌سازیم. ──
            renderFileDetailsView($fileRows, [
                'empty'                  => 'برای این کیس فایلی آپلود نشده است. با «📁 پوشه جدید» شروع کنید یا فایل آپلود کنید.',
                'folder_actions'         => $folderActionsHtml,
                'folder_rename'          => $canManageFolders ? ['action' => 'case_folder_action.php', 'all' => 0] : [],
                'folder_download_action' => 'download_case_folder.php?case=' . (int) $case['id'] . '&folder=__FOLDER__',
                'folder_new'             => true,   // دکمهٔ «＋ زیرپوشه» روی هر پوشه
                'folder_upload'          => true,   // دکمهٔ «⬆ آپلود اینجا» روی هر پوشه
            ]);
            ?>


            <!-- Image Viewer (hidden by default) -->
            <div id="image-viewer-container" style="display:none; width:100%; margin-bottom:16px;">
                <img id="image-viewer" src="" alt="preview" style="max-width:100%; max-height:600px; border-radius:8px; box-shadow:0 4px 12px rgba(0,0,0,0.1); display:block; margin:0 auto;">
                <div style="text-align:center; margin-top:8px;">
                    <button id="close-image-viewer" class="btn" style="background:#E5E7EB; color:#0F172A;">بستن تصویر</button>
                </div>
            </div>

            <!-- 3D Viewer (hidden until a 3D file is selected) -->
            <div id="viewer" style="display:none; width:100%; height:520px; background:linear-gradient(135deg, #f3f4f6 0%, #e5e7eb 100%); border:1px solid #d1d5db; border-radius:12px; position:relative; overflow:hidden;">
                <div id="viewer-overlay" style="position:absolute; right:8px; top:8px; background:rgba(255,255,255,0.95); border-radius:10px; padding:8px; box-shadow:0 4px 16px rgba(0,0,0,0.1); z-index:1000; font-size:13px; backdrop-filter:blur(4px);">
                    <div style="display:flex; gap:4px; margin-bottom:6px;">
                        <button id="rot-left" class="btn" style="padding:4px 8px; font-size:1rem;" title="چرخش به چپ">⟲</button>
                        <button id="rot-right" class="btn" style="padding:4px 8px; font-size:1rem;" title="چرخش به راست">⟳</button>
                        <button id="rot-up" class="btn" style="padding:4px 8px; font-size:1rem;" title="چرخش به بالا">↑</button>
                        <button id="rot-down" class="btn" style="padding:4px 8px; font-size:1rem;" title="چرخش به پایین">↓</button>
                    </div>
                    <div style="display:flex; gap:4px; margin-bottom:4px;">
                        <button id="zoom-in" class="btn" style="padding:4px 8px; font-size:1rem;">＋</button>
                        <button id="zoom-out" class="btn" style="padding:4px 8px; font-size:1rem;">−</button>
                        <button id="reset-view" class="btn" style="padding:4px 8px; font-size:0.8rem;">⟲ reset</button>
                    </div>
                    <div style="display:flex; gap:4px;">
                        <button id="view-top" class="btn" style="padding:4px 8px; font-size:0.8rem;">نمای بالا</button>
                        <button id="view-front" class="btn" style="padding:4px 8px; font-size:0.8rem;">نمای جلو</button>
                        <button id="view-side" class="btn" style="padding:4px 8px; font-size:0.8rem;">نمای کنار</button>
                    </div>
                    <div style="font-size:10px; color:#666; margin-top:5px; text-align:center; line-height:1.7;">
                        <b>کلیک راست + درگ</b> = چرخش<br>
                        <b>هر دو کلیک با هم + درگ</b> = جابه‌جایی صحنه<br>
                        <b>اسکرول</b> = زوم (روی محل نشانگر)<br>
                        <b>کلیک وسط</b> = آن نقطه مرکز چرخش شود<br>
                        <b>کلیدهای ↑↓←→</b> = جابه‌جایی صحنه<br>
                        <span style="color:#94a3b8;">همان کنترل exocad 3.2</span>
                    </div>
                </div>
                <div id="viewer-placeholder" style="position:absolute; inset:0; display:flex; align-items:center; justify-content:center; color:#9ca3af; font-size:1.1rem; pointer-events:none;">
                    روی فایل کلیک کنید تا نمایش داده شود
                </div>
                <?php // وضعیت بارگذاری/خطا — پایین نمایشگر، تا در صورت خالی ماندن معلوم باشد چرا ?>
                <div id="viewer-status" style="display:none; position:absolute; right:8px; bottom:8px; background:rgba(255,255,255,0.95); border-radius:8px; padding:5px 10px; font-size:12px; z-index:1001;"></div>
            </div>
            <?php // بستن نمایشگر سه‌بعدی — مثل دکمهٔ «بستن تصویر» برای عکس‌ها ?>
            <div id="viewer-close-wrap" style="display:none; text-align:center; margin:8px 0 16px;">
                <button id="close-3d-viewer" class="btn" style="background:#E5E7EB; color:#0F172A;">بستن مدل سه‌بعدی</button>
            </div>

            <?php // ── نمایشگر وب‌ویو exocad (خروجی FRAME/طراحی) ──
            // این فایل‌ها HTML هستند و خودشان مدل را با JavaScript رندر می‌کنند.
            // داخل iframe با sandbox رندر می‌شوند تا اسکریپتشان اجرا شود ولی به
            // کوکی/دامنهٔ سایت دسترسی نداشته باشد. ?>
            <div id="webview-wrap" style="display:none; margin-bottom:16px;">
                <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:8px;">
                    <div id="webview-title" style="font-weight:700; font-size:.9rem; color:#5b21b6;"></div>
                    <div style="display:flex; gap:8px; align-items:center;">
                        <a id="webview-open-tab" class="btn" href="#" target="_blank" rel="noopener"
                           style="background:#ede9fe; color:#5b21b6; text-decoration:none;">↗ باز کردن در تب جدید</a>
                        <button id="webview-close" class="btn" style="background:#E5E7EB; color:#0F172A;">بستن نمایش سه‌بعدی</button>
                    </div>
                </div>
                <iframe id="webview-frame" title="نمایش سه‌بعدی exocad" sandbox="allow-scripts"
                        style="width:100%; height:620px; border:1px solid #c4b5fd; border-radius:12px; background:#fff;"
                        referrerpolicy="no-referrer"></iframe>
                <div style="font-size:11px; color:#6b7280; margin-top:6px;">
                    این فایل خروجی نرم‌افزار exocad است و مدل داخل خودش رندر می‌شود (اجرای اسکریپت در حالت سندباکس، بدون دسترسی به حساب شما).
                </div>
            </div>
            <!-- Rename modal -->
            <style>
                /* Modals must be fixed/centered overlays (view_case has no style block) */
                .modal { position: fixed; inset: 0; display: none; align-items: center; justify-content: center; background: rgba(0,0,0,0.45); z-index: 9999; }
                .modal .modal-content { max-height: 90vh; overflow: auto; box-shadow: 0 8px 24px rgba(0,0,0,0.2); background: #fff; border-radius: 4px; }
            </style>
            <div id="rename-modal" class="modal" style="display:none;">
                <div class="modal-content form-card" style="max-width:460px; margin:auto;">
                    <h3>ویرایش فایل</h3>
                    <form id="rename-form" method="post">
                        <input type="hidden" id="rename-file-id" name="id">
                        <div class="form-group">
                            <label for="rename-file-name">نام فایل</label>
                            <input type="text" id="rename-file-name" name="name" style="width:100%; margin-top:8px;">
                        </div>
                        <div class="form-group" style="margin-top:10px;">
                            <label for="rename-file-desc">توضیحات</label>
                            <textarea id="rename-file-desc" name="description" rows="3" style="width:100%; margin-top:8px;" placeholder="توضیحات این فایل..."></textarea>
                        </div>
                        <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:12px;">
                            <button type="button" id="rename-cancel" class="btn">انصراف</button>
                            <button type="submit" class="btn" style="background:#06B6D4;">ذخیره</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Delete modal for files -->
            <div id="delete-modal-file" class="modal" style="display:none;">
                <div class="modal-content form-card" style="max-width:420px; margin:auto;">
                    <h3>حذف فایل</h3>
                    <p>آیا از حذف فایل <strong id="delete-file-name"></strong> مطمئن هستید؟</p>
                    <form id="delete-form" method="post">
                        <input type="hidden" id="delete-file-id" name="id">
                        <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:12px;">
                            <button type="button" id="delete-cancel-file" class="btn">انصراف</button>
                            <button type="submit" class="btn" style="background:#f87171; color:#fff;">حذف</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Archive contents modal -->
            <div id="archive-modal" class="modal" style="display:none;">
                <div class="modal-content form-card" style="max-width:560px; margin:auto;">
                    <h3>محتویات آرشیو: <span id="archive-file-name" style="font-size:0.9rem;"></span></h3>
                    <div id="archive-loading" style="padding:16px; color:#525252;">در حال بارگذاری...</div>
                    <div id="archive-content" style="max-height:380px; overflow:auto; margin-top:8px;"></div>
                    <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:12px;">
                        <button type="button" id="archive-cancel" class="btn">بستن</button>
                    </div>
                </div>
            </div>
            <script>window.CSRF_TOKEN = '<?= htmlspecialchars($csrf_token) ?>';</script>

            <!-- Image viewer script -->
            <script>
            (function() {
                var imgContainer = document.getElementById('image-viewer-container');
                var imgEl = document.getElementById('image-viewer');
                var closeBtn = document.getElementById('close-image-viewer');

                document.querySelectorAll('.file-image').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        var url = btn.getAttribute('data-file');
                        imgEl.src = url;
                        imgContainer.style.display = 'block';
                        // Hide the 3D viewer while showing an image
                        var v3d = document.getElementById('viewer');
                        if (v3d) v3d.style.display = 'none';
                        var v3dClose = document.getElementById('viewer-close-wrap');
                        if (v3dClose) v3dClose.style.display = 'none';
                        // Scroll to image
                        imgContainer.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    });
                });

                if (closeBtn) {
                    closeBtn.addEventListener('click', function() {
                        imgContainer.style.display = 'none';
                        imgEl.src = '';
                    });
                }
            })();
            </script>

            <script type="module">
                import * as THREE from '../assets/js/three/three.module.js';
                import { STLLoader } from '../assets/js/three/STLLoader.module.js';
                import { PLYLoader } from '../assets/js/three/PLYLoader.module.js';
                import { OrbitControls } from '../assets/js/three/OrbitControls.module.js';

                const container = document.getElementById('viewer');
                const placeholder = document.getElementById('viewer-placeholder');
                const scene = new THREE.Scene();
                scene.background = new THREE.Color(0xf0f2f5);

                // ⚠️ کانتینر در ابتدا display:none است ⇒ clientWidth/clientHeight هر دو ۰
                // می‌شوند. اگر دوربین با aspect = 0/0 = NaN ساخته شود، ماتریس تصویر برای
                // همیشه خراب می‌ماند و **هیچ مدلی دیده نمی‌شود** (حتی بعد از نمایش کانتینر).
                // پس اندازه‌ها با یک fallback امن گرفته می‌شوند و هنگام نمایش بازمحاسبه.
                function viewerSize() {
                    const w = container.clientWidth || container.offsetWidth || 900;
                    const h = container.clientHeight || 520;
                    return { w: w, h: Math.max(h, 1) };
                }
                const initSize = viewerSize();

                const camera = new THREE.PerspectiveCamera(40, initSize.w / initSize.h, 0.1, 1000);
                const renderer = new THREE.WebGLRenderer({ antialias: true });
                renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
                renderer.setSize(initSize.w, initSize.h);
                renderer.shadowMap.enabled = true;
                container.appendChild(renderer.domElement);

                // اندازهٔ واقعی را وقتی کانتینر نمایان شد بگیر (بار اول بی‌خطر است)
                function resizeRenderer() {
                    const s = viewerSize();
                    camera.aspect = s.w / s.h;
                    camera.updateProjectionMatrix();
                    renderer.setSize(s.w, s.h);
                }

                // Lighting
                const ambientLight = new THREE.AmbientLight(0x404060);
                scene.add(ambientLight);

                const keyLight = new THREE.DirectionalLight(0xffffff, 1.2);
                keyLight.position.set(2, 3, 4);
                scene.add(keyLight);

                const fillLight = new THREE.DirectionalLight(0x8888ff, 0.5);
                fillLight.position.set(-2, 1, -3);
                scene.add(fillLight);

                const rimLight = new THREE.DirectionalLight(0xffffff, 0.4);
                rimLight.position.set(0, -2, 2);
                scene.add(rimLight);

                // Ground grid حذف شد — کاربر نیازی به خطوط کمکی ندارد و فضای دید را
                // شلوغ می‌کرد. (اگر بعداً لازم شد، با GridHelper برگردانید.)

                camera.position.set(100, 50, 100);
                camera.lookAt(0, 0, 0);

                let currentMesh = null;
                let currentScale = 1;
                const controls = new OrbitControls(camera, renderer.domElement);
                controls.enableDamping = true;
                controls.dampingFactor = 0.12;

                // ── کنترل ماوس، عیناً مطابق exocad 3.2 ──
                // منبع: wiki رسمی exocad («DentalCAD — overview» → Navigating in 3D Space):
                //   • کلیک راست + درگ  ⇒ چرخش دور مرکز چرخش (پیش‌فرض: مرکز اشیای صحنه)
                //   • اسکرول چرخ ماوس  ⇒ زوم (مرکز زوم = محل نشانگر ماوس)
                //   • هر دو کلیک با هم + درگ ⇒ جابه‌جایی آزاد صحنه (pan)
                //   • کلیک وسط (چرخ)   ⇒ آن نقطه مرکز چرخش جدید شود
                //   • میان‌بر کلیدهای جهت‌دار ⇒ جابه‌جایی صحنه
                controls.rotateSpeed = 0.8;
                controls.zoomSpeed = 0.8;
                controls.panSpeed = 0.8;
                controls.enablePan = true;
                controls.enableZoom = true;
                controls.screenSpacePanning = true;
                // چرخش فقط با کلیک راست؛ pan با هر دو کلیک (LEFT+PAN یعنی pan با درگ
                // کلیک چپ هم فعال می‌شود، پس LEFT را ROTATE نگه می‌داریم و pan را
                // جداگانه با کلیک چپ+راست هندل می‌کنیم — پایین‌تر).
                controls.mouseButtons = {
                    LEFT: null,                // کلیک چپ تنها کاری نمی‌کند (در exocad هم همین‌طور است)
                    MIDDLE: null,              // کلیک وسط = تنظیم مرکز چرخش (دستی، پایین‌تر)
                    RIGHT: THREE.MOUSE.ROTATE  // درگ با کلیک راست = چرخش
                };
                // لمس (تبلت/موبایل): یک انگشت = چرخش، دو انگشت = pan + زوم
                controls.touches = { ONE: THREE.TOUCH.ROTATE, TWO: THREE.TOUCH.DOLLY_PAN };
                controls.minDistance = 5;
                controls.maxDistance = 500;
                controls.target.set(0, 0, 0);
                controls.update();

                function isGeometryValid(geometry) {
                    if (!geometry || !geometry.attributes || !geometry.attributes.position) return false;
                    const arr = geometry.attributes.position.array;
                    for (let i = 0; i < arr.length; i++) if (!isFinite(arr[i])) return false;
                    return true;
                }

                // نمایش وضعیت روی خودِ نمایشگر — تا وقتی چیزی دیده نمی‌شود، بدانیم کجای
                // زنجیره ایستاده است (بارگذاری / خطا / آماده). قبلاً شکست‌ها بی‌صدا بود.
                function setStatus(msg, isError) {
                    var el = document.getElementById('viewer-status');
                    if (!el) return;
                    el.textContent = msg || '';
                    el.style.display = msg ? 'block' : 'none';
                    el.style.color = isError ? '#b91c1c' : '#0369a1';
                }

                function centerMesh(mesh) {
                    mesh.geometry.computeBoundingBox();
                    const bbox = mesh.geometry.boundingBox;
                    const center = new THREE.Vector3();
                    bbox.getCenter(center);
                    // مرکز مدل را به مبدأ منتقل کن (مدل‌های اسکنر مختصات بزرگ/دور دارند)
                    mesh.position.sub(center);
                    const size = new THREE.Vector3();
                    bbox.getSize(size);
                    const max = Math.max(size.x, size.y, size.z) || 1;
                    // یک اندازهٔ استاندارد برای همهٔ مدل‌ها تا دوربین همیشه درست قاب بگیرد
                    const TARGET_SIZE = 80;
                    currentScale = TARGET_SIZE / max;
                    mesh.scale.set(currentScale, currentScale, currentScale);

                    // ⚠️ دوربین باید بر اساس اندازهٔ «اسکیل‌شده» (TARGET_SIZE) محاسبه شود،
                    // نه اندازهٔ خام مدل. قبلاً dist از maxِ خام حساب می‌شد و چون mesh
                    // بعداً در مقیاس ۸۰ واحد بزرگ می‌شد، مدل کاملاً بیرون از قاب دوربین
                    // می‌افتاد و صفحه خالی می‌ماند.
                    const fovY = THREE.MathUtils.degToRad(camera.fov);
                    // فاصله‌ای که مدل با حاشیهٔ ۳۰٪ کامل در قاب جا شود
                    const margin = 1.3;
                    const fitDist = (TARGET_SIZE * margin) / (2 * Math.tan(fovY / 2));
                    const dist = Math.max(fitDist, TARGET_SIZE);

                    // نسبت تصویر را هم دوباره تأیید کن (اگر کانتینر تازه نمایان شده)
                    const s = viewerSize();
                    if (!isFinite(camera.aspect) || camera.aspect <= 0 || Math.abs(camera.aspect - s.w / s.h) > 0.01) {
                        camera.aspect = s.w / s.h;
                        camera.updateProjectionMatrix();
                    }

                    camera.position.set(dist * 0.7, dist * 0.4, dist);
                    camera.near = Math.max(0.1, dist / 100);
                    camera.far = dist * 100;
                    camera.updateProjectionMatrix();
                    controls.target.set(0, 0, 0);
                    controls.minDistance = TARGET_SIZE * 0.2;
                    controls.maxDistance = dist * 6;
                    controls.update();
                }

                function loadFile(url) {
                    // Show the 3D viewer only when a model is actually selected
                    container.style.display = 'block';
                    // ⚠️ مهم: حالا که کانتینر نمایان شده، اندازه‌اش واقعی است. اگر این کار
                    // انجام نشود، دوربین با aspect=NaN و رندرر با ۰×۰ می‌ماند و مدل دیده
                    // نمی‌شود. باید قبل از محاسبهٔ دوربین اجرا شود.
                    resizeRenderer();
                    setStatus('در حال بارگذاری…');
                    // دکمهٔ بستن هم همراه نمایشگر ظاهر می‌شود
                    var closeWrap = document.getElementById('viewer-close-wrap');
                    if (closeWrap) closeWrap.style.display = 'block';
                    var imgCont = document.getElementById('image-viewer-container');
                    if (imgCont) imgCont.style.display = 'none';
                    if (placeholder) placeholder.style.display = 'none';
                    if (currentMesh) {
                        scene.remove(currentMesh);
                        currentMesh.geometry.dispose();
                        currentMesh.material.dispose();
                        currentMesh = null;
                    }

                    const ext = url.split('.').pop().toLowerCase();

                    function onGeometry(geometry, useVertexColors) {
                        if (!isGeometryValid(geometry)) {
                            setStatus('✗ هندسهٔ فایل نامعتبر است', true);
                            return;
                        }
                        geometry.computeVertexNormals();
                        const material = new THREE.MeshStandardMaterial({
                            color: useVertexColors ? 0xffffff : 0x88aacc,
                            vertexColors: useVertexColors,
                            roughness: 0.4,
                            metalness: 0.1,
                            side: THREE.DoubleSide
                        });
                        const mesh = new THREE.Mesh(geometry, material);
                        mesh.castShadow = true;
                        mesh.receiveShadow = true;
                        centerMesh(mesh);
                        currentMesh = mesh;
                        scene.add(mesh);
                        setStatus('✓ مدل بارگذاری شد (' + (geometry.attributes.position.count / 3).toLocaleString('en-US') + ' مثلث)');
                    }

                    function onLoadError(err) {
                        // قبلاً خطا بی‌صدا بلعیده می‌شد و کاربر فقط صفحهٔ خالی می‌دید.
                        console.error('3D load failed:', url, err);
                        if (placeholder) {
                            placeholder.style.display = 'flex';
                            placeholder.textContent = 'بارگذاری مدل ناموفق بود — ' + (ext || 'ناشناخته');
                        }
                        setStatus('✗ بارگذاری ناموفق: ' + (typeof err === 'string' ? err : (err && err.message) || 'خطای شبکه'), true);
                    }

                    if (ext === 'stl') {
                        const loader = new STLLoader();
                        loader.load(url, function(geometry) {
                            const hasColors = geometry.attributes.color !== undefined;
                            onGeometry(geometry, hasColors);
                        }, undefined, onLoadError);
                    } else if (ext === 'ply') {
                        const loader = new PLYLoader();
                        loader.load(url, function(geometry) {
                            const hasColors = geometry.attributes.color !== undefined;
                            onGeometry(geometry, hasColors);
                        }, undefined, onLoadError);
                    } else {
                        onLoadError('پسوند پشتیبانی نمی‌شود: ' + ext);
                    }
                }

                // Animation loop
                function animate() {
                    requestAnimationFrame(animate);
                    controls.update();
                    renderer.render(scene, camera);
                }
                animate();

                // Handle resize
                window.addEventListener('resize', function() {
                    resizeRenderer();
                });

                // Wire 3D file buttons
                document.querySelectorAll('.file-load').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        loadFile(btn.getAttribute('data-file'));
                    });
                });

                // ── رفتارهای اختصاصی exocad 3.2 ──
                // این چهار رفتار در OrbitControls وجود ندارد و باید دستی پیاده شود:
                //  ۱) چرخش با کلیک راست  ← با mouseButtons.RIGHT = ROTATE
                //  ۲) «هر دو کلیک با هم» + درگ = جابه‌جایی آزاد
                //  ۳) کلیک وسط = آن نقطه مرکز چرخش شود
                //  ۴) کلیدهای جهت‌دار = جابه‌جایی صحنه
                // ⚠️ مهم: OrbitControls با رویداد `pointerdown` کار می‌کند (نه mousedown).
                // `pointerdown` **قبل از** `mousedown` صدا زده می‌شود، پس اگر بخواهیم
                // mouseButtons را قبل از پردازش OrbitControls عوض کنیم، باید از فاز
                // «capture» استفاده کنیم: addEventListener(..., true)
                (function setupExocadMouse() {
                    const el = renderer.domElement;
                    let leftDown = false, rightDown = false;

                    el.addEventListener('pointerdown', function (e) {
                        if (e.button === 0) leftDown = true;
                        if (e.button === 2) rightDown = true;

                        if (leftDown && rightDown) {
                            // «هر دو کلیک با هم» ⇒ pan آزاد (مثل exocad)
                            // آخرین pointerdown که به OrbitControls می‌رسد، RIGHT است ⇒
                            // پس RIGHT را PAN می‌کنیم تا state = PAN شود.
                            controls.mouseButtons.RIGHT = THREE.MOUSE.PAN;
                            controls.mouseButtons.LEFT = null;
                        } else if (e.button === 1) {
                            // کلیک وسط ⇒ آن نقطه مرکز چرخش جدید شود (به‌جای dolly پیش‌فرض)
                            e.preventDefault();
                            controls.mouseButtons.MIDDLE = null;
                            setRotationCenterFromPointer(e);
                        }
                    }, true);

                    el.addEventListener('pointerup', function (e) {
                        if (e.button === 0) leftDown = false;
                        if (e.button === 2) rightDown = false;
                        if (!leftDown && !rightDown) {
                            // بازگرداندن حالت عادی exocad (هم‌راستا با مقدار اولیهٔ بالا)
                            controls.mouseButtons.RIGHT = THREE.MOUSE.ROTATE;
                            controls.mouseButtons.LEFT = null;
                            controls.mouseButtons.MIDDLE = null;
                        }
                    }, true);

                    // منوی مرورگر روی کلیک راست باز نشود (چون کلیک راست = چرخش)
                    el.addEventListener('contextmenu', function (e) { e.preventDefault(); });

                    // دکمهٔ وسط در مرورگر باعث اسکرول خودکار می‌شود — جلویش را بگیر
                    el.addEventListener('auxclick', function (e) {
                        if (e.button === 1) e.preventDefault();
                    });

                    // تبدیل مختصات نشانگر به نقطهٔ سه‌بعدی روی مدل و ست‌کردن آن به‌عنوان
                    // «مرکز چرخش» — دقیقاً کار کلیک وسط در exocad.
                    function setRotationCenterFromPointer(e) {
                        if (!currentMesh) return;
                        const rect = el.getBoundingClientRect();
                        const ndc = new THREE.Vector2(
                            ((e.clientX - rect.left) / rect.width) * 2 - 1,
                            -((e.clientY - rect.top) / rect.height) * 2 + 1
                        );
                        const ray = new THREE.Raycaster();
                        ray.setFromCamera(ndc, camera);
                        const hit = ray.intersectObject(currentMesh, false);
                        if (hit && hit.length) {
                            controls.target.copy(hit[0].point);
                            controls.update();
                            setStatus('مرکز چرخش روی نقطهٔ کلیک‌شده تنظیم شد');
                        } else {
                            setStatus('روی مدل کلیک کنید تا مرکز چرخش تنظیم شود');
                        }
                    }

                    // میان‌بر کلیدهای جهت‌دار برای جابه‌جایی صحنه (مثل exocad)
                    window.addEventListener('keydown', function (e) {
                        if (container.style.display === 'none') return;
                        const tag = (e.target && e.target.tagName) || '';
                        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
                        const step = controls.target.distanceTo(camera.position) * 0.05;
                        const right = new THREE.Vector3().setFromMatrixColumn(camera.matrix, 0);
                        const up = new THREE.Vector3().setFromMatrixColumn(camera.matrix, 1);
                        let moved = true;
                        switch (e.key) {
                            case 'ArrowLeft':  controls.target.addScaledVector(right, -step); break;
                            case 'ArrowRight': controls.target.addScaledVector(right,  step); break;
                            case 'ArrowUp':    controls.target.addScaledVector(up,     step); break;
                            case 'ArrowDown':  controls.target.addScaledVector(up,    -step); break;
                            default: moved = false;
                        }
                        if (moved) { e.preventDefault(); controls.update(); }
                    });
                })();

                // ── نمایشگر وب‌ویو exocad (خروجی FRAME/طراحی) ──
                // فایل HTML را داخل iframe سندباکس می‌گذارد. sandbox="allow-scripts"
                // اسکریپت رندر exocad را اجرا می‌کند ولی دسترسی به کوکی/دامنهٔ سایت نمی‌دهد.
                function showWebView(url, name) {
                    var wrap   = document.getElementById('webview-wrap');
                    var frame  = document.getElementById('webview-frame');
                    var title  = document.getElementById('webview-title');
                    var tabLink = document.getElementById('webview-open-tab');
                    if (!wrap || !frame) return;
                    // لودِ مجدد اجباری: اگر همین آدرس قبلاً بارگذاری شده بود، دوباره رندر شود
                    frame.src = 'about:blank';
                    frame.src = url;
                    if (title) title.textContent = '🧊 ' + (name || 'نمایش سه‌بعدی');
                    if (tabLink) tabLink.href = url;
                    wrap.style.display = 'block';
                    // بقیهٔ نمایشگرها بسته شوند تا فقط یک نمای فعال باشد
                    container.style.display = 'none';
                    var cw = document.getElementById('viewer-close-wrap');
                    if (cw) cw.style.display = 'none';
                    var ic = document.getElementById('image-viewer-container');
                    if (ic) ic.style.display = 'none';
                    try { wrap.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) {}
                }
                function closeWebView() {
                    var wrap  = document.getElementById('webview-wrap');
                    var frame = document.getElementById('webview-frame');
                    if (wrap) wrap.style.display = 'none';
                    if (frame) frame.src = 'about:blank';
                }
                document.querySelectorAll('.file-webview').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        showWebView(btn.getAttribute('data-file'), btn.getAttribute('data-name'));
                    });
                });
                document.getElementById('webview-close')?.addEventListener('click', closeWebView);

                // ── دکمهٔ بستن مدل سه‌بعدی (مثل «بستن تصویر» برای عکس‌ها) ──
                function close3DViewer() {
                    container.style.display = 'none';
                    var closeWrap = document.getElementById('viewer-close-wrap');
                    if (closeWrap) closeWrap.style.display = 'none';
                    if (placeholder) placeholder.style.display = 'flex';
                    // مدل فعلی را پاک کن (حافظه آزاد شود)
                    if (currentMesh) {
                        scene.remove(currentMesh);
                        if (currentMesh.geometry) currentMesh.geometry.dispose();
                        if (currentMesh.material) currentMesh.material.dispose();
                        currentMesh = null;
                    }
                }
                var close3dBtn = document.getElementById('close-3d-viewer');
                if (close3dBtn) close3dBtn.addEventListener('click', close3DViewer);

                // Overlay controls
                document.getElementById('zoom-in')?.addEventListener('click', function() {
                    zoomBy(0.85);
                });
                document.getElementById('zoom-out')?.addEventListener('click', function() {
                    zoomBy(1.15);
                });
                function zoomBy(factor) {
                    const dir = camera.position.clone().sub(controls.target).multiplyScalar(factor);
                    camera.position.copy(controls.target.clone().add(dir));
                    controls.update();
                }
                function resetView() {
                    // چرخش شیء + دوربین را به حالت اولیه برگردان
                    if (currentMesh) currentMesh.quaternion.identity();
                    const TARGET_SIZE = 80;
                    const fovY = THREE.MathUtils.degToRad(camera.fov);
                    const fitDist = (TARGET_SIZE * 1.3) / (2 * Math.tan(fovY / 2));
                    const dist = Math.max(fitDist, TARGET_SIZE);
                    camera.position.set(dist * 0.7, dist * 0.4, dist);
                    controls.target.set(0, 0, 0);
                    controls.update();
                }
                document.getElementById('reset-view')?.addEventListener('click', resetView);
                document.getElementById('view-top')?.addEventListener('click', function() {
                    const dist = camera.position.length();
                    camera.position.set(0, dist, 0.01);
                    controls.target.set(0, 0, 0);
                    controls.update();
                });
                document.getElementById('view-front')?.addEventListener('click', function() {
                    const dist = camera.position.length();
                    camera.position.set(0, 0, dist);
                    controls.target.set(0, 0, 0);
                    controls.update();
                });
                document.getElementById('view-side')?.addEventListener('click', function() {
                    const dist = camera.position.length();
                    camera.position.set(dist, 0, 0.01);
                    controls.target.set(0, 0, 0);
                    controls.update();
                });

                // ── کنترل‌های روی نمایشگر ──
                // ⚠️ نکتهٔ مهم: OrbitControls دوربین را «دور» هدف می‌چرخاند (orbit)، ولی
                // نمی‌تواند شیء را حول محور خودش بچرخاند. قبلاً همین باعث می‌شد چرخش
                // حول محور شیء به‌سختی/غیرقابل‌انجام باشد. حالا دکمه‌ها خودِ مش را
                // می‌چرخانند (روش درست برای بررسی یک مدل دندانی).
                function rotateModel(axis, deg) {
                    if (!currentMesh) return;
                    const rad = THREE.MathUtils.degToRad(deg);
                    const q = new THREE.Quaternion().setFromAxisAngle(axis, rad);
                    // ضرب از سمت راست ⇒ چرخش حول محور «محلیِ» خودِ شیء
                    currentMesh.quaternion.multiply(q);
                    currentMesh.updateMatrixWorld();
                }
                const ROT_STEP = 15;
                document.getElementById('rot-left')?.addEventListener('click', function() {
                    rotateModel(new THREE.Vector3(0, 1, 0), -ROT_STEP);
                });
                document.getElementById('rot-right')?.addEventListener('click', function() {
                    rotateModel(new THREE.Vector3(0, 1, 0), ROT_STEP);
                });
                document.getElementById('rot-up')?.addEventListener('click', function() {
                    rotateModel(new THREE.Vector3(1, 0, 0), -ROT_STEP);
                });
                document.getElementById('rot-down')?.addEventListener('click', function() {
                    rotateModel(new THREE.Vector3(1, 0, 0), ROT_STEP);
                });
                // دکمه‌های «چرخش صفحه‌ای» (حول محور عمود بر صفحه — مثل چرخاندن کاغذ)
                function setupExtraRot() {
                    const host = document.getElementById('viewer-overlay');
                    if (!host || document.getElementById('rot-roll-cw')) return;
                    const row = document.createElement('div');
                    row.style.cssText = 'display:flex; gap:4px; margin-bottom:4px;';
                    row.innerHTML =
                        '<button id="rot-roll-cw" class="btn" style="padding:4px 8px; font-size:1rem;" title="چرخش صفحه‌ای (نزدیک‌شدن به دید)">⟳ صفحه</button>' +
                        '<button id="rot-roll-ccw" class="btn" style="padding:4px 8px; font-size:1rem;" title="چرخش صفحه‌ای (برعکس)">⟲ صفحه</button>';
                    host.insertBefore(row, host.children[1] || null);
                    document.getElementById('rot-roll-cw').addEventListener('click', function() {
                        rotateModel(new THREE.Vector3(0, 0, 1), -ROT_STEP);
                    });
                    document.getElementById('rot-roll-ccw').addEventListener('click', function() {
                        rotateModel(new THREE.Vector3(0, 0, 1), ROT_STEP);
                    });
                }
                setupExtraRot();

                document.querySelectorAll('.file-action-rename').forEach(function(btn){
                    btn.addEventListener('click', function(){
                        const id = btn.dataset.id; const name = btn.dataset.name;
                        document.getElementById('rename-file-id').value = id;
                        document.getElementById('rename-file-name').value = name;
                        document.getElementById('rename-file-desc').value = (btn.dataset.desc || '');
                        document.getElementById('rename-modal').style.display = 'flex';
                    });
                });

                document.querySelectorAll('.file-action-delete').forEach(function(btn){
                    btn.addEventListener('click', function(){
                        const id = btn.dataset.id; const name = btn.dataset.name;
                        document.getElementById('delete-file-id').value = id;
                        document.getElementById('delete-file-name').textContent = name;
                        document.getElementById('delete-modal-file').style.display = 'flex';
                    });
                });

                document.getElementById('rename-cancel').addEventListener('click', function(){ document.getElementById('rename-modal').style.display='none'; });
                document.getElementById('delete-cancel-file').addEventListener('click', function(){ document.getElementById('delete-modal-file').style.display='none'; });
                document.getElementById('archive-cancel').addEventListener('click', function(){ document.getElementById('archive-modal').style.display='none'; });

                function formatSize(bytes){
                    if (bytes === 0) return '0';
                    var units = ['B','KB','MB','GB'];
                    var i = Math.floor(Math.log(bytes) / Math.log(1024));
                    return (bytes / Math.pow(1024, i)).toFixed(1) + ' ' + units[i];
                }
                function escapeHtml(str){
                    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
                }
                document.querySelectorAll('.file-action-archive').forEach(function(btn){
                    btn.addEventListener('click', function(){
                        var id = btn.dataset.id;
                        var name = btn.dataset.name;
                        document.getElementById('archive-file-name').textContent = name;
                        document.getElementById('archive-loading').style.display = 'block';
                        document.getElementById('archive-content').innerHTML = '';
                        document.getElementById('archive-modal').style.display = 'flex';
                        fetch('view_archive.php?id=' + id, { cache: 'no-store' }).then(function(r){ return r.json(); }).then(function(data){
                            document.getElementById('archive-loading').style.display = 'none';
                            var box = document.getElementById('archive-content');
                            if (!data || !data.success) {
                                box.innerHTML = '<p style="color:#b91c1c;">' + escapeHtml(data && data.message ? data.message : 'خطا در خواندن آرشیو') + '</p>';
                                return;
                            }
                            if (!data.entries || data.entries.length === 0) {
                                box.innerHTML = '<p>این آرشیو خالی است.</p>';
                                return;
                            }
                            var html = '<table style="width:100%; border-collapse:collapse; font-size:0.85rem;"><thead><tr>' +
                                '<th style="border-bottom:1px solid #e5e7eb; padding:6px; text-align:right;">نام</th>' +
                                '<th style="border-bottom:1px solid #e5e7eb; padding:6px; text-align:right;">حجم</th>' +
                                '</tr></thead><tbody>';
                            data.entries.forEach(function(en){
                                var icon = en.is_dir ? '📁' : '📄';
                                var size = en.is_dir ? '—' : formatSize(en.size || 0);
                                html += '<tr><td style="border-bottom:1px solid #f3f4f6; padding:5px 6px; direction:ltr; text-align:left;">' + icon + ' ' + escapeHtml(en.name) + '</td>' +
                                    '<td style="border-bottom:1px solid #f3f4f6; padding:5px 6px; text-align:right;">' + size + '</td></tr>';
                            });
                            html += '</tbody></table>';
                            box.innerHTML = html;
                        }).catch(function(){ document.getElementById('archive-loading').style.display = 'none'; document.getElementById('archive-content').innerHTML = '<p style="color:#b91c1c;">خطا در ارتباط با سرور</p>'; });
                    });
                });

                document.getElementById('rename-form').addEventListener('submit', function(e){
                    e.preventDefault();
                    var id = document.getElementById('rename-file-id').value;
                    var name = document.getElementById('rename-file-name').value.trim();
                    var desc = document.getElementById('rename-file-desc').value.trim();
                    if (!name) return alert('نام نباید خالی باشد');
                    var body = new URLSearchParams({ id: id, name: name, description: desc, _csrf_token: window.CSRF_TOKEN });
                    fetch('rename_case_file.php', { method: 'POST', headers: {'Accept':'application/json', 'X-CSRF-Token': window.CSRF_TOKEN }, body: body }).then(r=>r.json()).then(function(data){
                        if (data && data.success) {
                            document.querySelectorAll('.file-action-rename, .file-action-delete, .file-load').forEach(function(el){
                                if (el.dataset.id == id) el.dataset.name = name;
                            });
                            document.querySelectorAll('.file-action-rename').forEach(function(el){
                                if (el.dataset.id == id) el.dataset.desc = desc;
                            });
                            document.querySelectorAll('.file-load').forEach(function(b){ if (b.dataset.file && b.nextElementSibling && b.nextElementSibling.dataset && b.nextElementSibling.dataset.id == id) { b.textContent = name; } });
                            // Update the visible description block for this file
                            document.querySelectorAll('.file-action-rename').forEach(function(el){
                                if (el.dataset.id == id) {
                                    var chip = el.closest('.file-chip');
                                    if (chip) {
                                        var oldDesc = chip.querySelector('.file-desc');
                                        if (oldDesc) oldDesc.remove();
                                        if (desc) {
                                            var d = document.createElement('div');
                                            d.className = 'file-desc';
                                            d.style.cssText = 'font-size:0.8rem; color:#374151; background:#f3f4f6; border-radius:6px; padding:4px 6px; white-space:pre-wrap; line-height:1.6;';
                                            d.textContent = desc;
                                            chip.appendChild(d);
                                        }
                                    }
                                }
                            });
                            document.getElementById('rename-modal').style.display='none';
                        } else {
                            alert('خطا در تغییر فایل');
                        }
                    }).catch(function(){ alert('خطا در درخواست'); });
                });

                document.getElementById('delete-form').addEventListener('submit', function(e){
                    e.preventDefault();
                    var id = document.getElementById('delete-file-id').value;
                    fetch('delete_case_file.php', { method: 'POST', headers: {'Accept':'application/json', 'X-CSRF-Token': window.CSRF_TOKEN }, body: new URLSearchParams({ id: id, _csrf_token: window.CSRF_TOKEN }) }).then(r=>r.json()).then(function(data){
                        if (data && data.success) {
                            // فقط «چیپِ» همان فایل حذف شود (نه کلِ پوشه یا کانتینر) و
                            // اگر پوشه خالی شد، کلِ کارتِ پوشه هم پاک شود.
                            document.querySelectorAll('.file-action-rename, .file-action-delete, .file-load, .file-image').forEach(function(el){
                                if (el.dataset.id != id) return;
                                var chip = el.closest('.file-chip');
                                if (!chip) return;
                                var folder = chip.closest('details.file-folder');
                                chip.remove();
                                if (folder) {
                                    var left = folder.querySelectorAll('.file-chip');
                                    if (!left.length) {
                                        var badge = folder.querySelector('summary span[style*="border-radius:999px"]');
                                        if (badge) badge.textContent = '۰ فایل';
                                    }
                                }
                            });
                            document.getElementById('delete-modal-file').style.display='none';
                        } else {
                            alert('خطا در حذف فایل');
                        }
                    }).catch(function(){ alert('خطا در درخواست'); });
                });

                // ── پوشه‌های آپلودشده: چرخش فلشِ باز/بسته و گیومه‌زدن به summary ──
                document.querySelectorAll('details.file-folder').forEach(function (d) {
                    var caret = d.querySelector('.file-folder-caret');
                    function sync() { if (caret) caret.style.transform = d.open ? 'rotate(90deg)' : ''; }
                    d.addEventListener('toggle', sync);
                    sync();
                });
                // حذف پیش‌فرض فلشِ <summary> در برخی مرورگرها
                var __ffStyle = document.createElement('style');
                __ffStyle.textContent = 'details.file-folder > summary::-webkit-details-marker{display:none;} details.file-folder > summary{list-style:none;}';
                document.head.appendChild(__ffStyle);

                // ── حذف کل «پوشه» (همهٔ فایل‌های داخلش) ──
                document.querySelectorAll('.js-vc-del-folder').forEach(function (btn) {
                    btn.addEventListener('click', function (e) {
                        e.preventDefault();
                        e.stopPropagation();
                        var folder = btn.getAttribute('data-folder') || '';
                        var count  = btn.getAttribute('data-count') || '?';
                        var cid    = btn.getAttribute('data-case') || '';
                        if (!confirm('پوشهٔ «' + folder + '» و همهٔ ' + count + ' فایل داخلش حذف شود؟\nاین عملیات برگشت‌ناپذیر است.')) return;
                        var fd = new FormData();
                        fd.append('case_id', cid);
                        fd.append('folder', folder);
                        fd.append('_csrf_token', window.CSRF_TOKEN || '');
                        btn.disabled = true;
                        btn.textContent = 'در حال حذف...';
                        fetch('delete_case_folder.php', {
                            method: 'POST',
                            headers: { 'Accept': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
                            body: fd
                        })
                            .then(function (r) { return r.json().catch(function () { return { success: false }; }); })
                            .then(function (res) {
                                if (res && res.success) { location.reload(); return; }
                                btn.disabled = false;
                                btn.textContent = '🗑 حذف پوشه';
                                alert((res && res.message) || 'حذف پوشه انجام نشد.');
                            })
                            .catch(function () {
                                btn.disabled = false;
                                btn.textContent = '🗑 حذف پوشه';
                                alert('خطا در ارتباط با سرور.');
                            });
                    });
                });

                // ═══ مدیریت پوشه ═══
                // اسکریپت مشترک از فایل جدا می‌آید تا روی «کیس خالی» هم کار کند
                // (قبلاً اینجا داخل بلوک else بود و روی کیسِ بدون فایل اجرا نمی‌شد).
            </script>
            <?php require __DIR__ . '/partials/case_folder_js.php'; ?>
        <?php endif; ?>

        <?php
        // ── فایل‌های مرتبط: فایل‌هایی از کیس‌های دیگر که به این کیس وصل شده‌اند ──
        // فایل اصلی در کیسِ خودش می‌ماند و این‌جا فقط «نمایش داده» می‌شود.
        $caseLinkedFiles = getLinkedCaseFilesForCase((int) $case['id']);
        // همان قاعدهٔ حریم خصوصیِ فایل (فایلِ کیسِ دیگر که توسط طراحِ دیگری آپلود شده)
        $caseLinkedFiles = array_values(array_filter($caseLinkedFiles, static function ($lf) use ($user) {
            return canSeeDesignerFile('case_file', (int) ($lf['id'] ?? 0), (int) ($lf['uploader_id'] ?? 0), $user);
        }));
        ?>
        <?php // ── «فایل‌های مرتبط» و «فایل‌های مشترک (کتابخانه)» کنار هم، هر کدام یک ستون ── ?>
        <style>
            .vc-side-cols{ display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-top:20px; align-items:start; }
            @media (max-width:1100px){ .vc-side-cols{ grid-template-columns:1fr; } }
            .vc-side-cols > .form-card{ margin-top:0 !important; min-width:0; overflow:hidden; }
            /* جدول‌های داخل این دو کارت در عرض کم اسکرول افقی می‌شوند (نه اینکه بشکنند) */
            .vc-side-cols > .form-card .vc-scroll-x{ overflow-x:auto; }
        </style>
        <div class="vc-side-cols">
        <div class="form-card">
            <h4 style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin:0 0 6px;">
                <span>🔗 فایل‌های مرتبط از کیس‌های دیگر</span>
                <span style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                    <?php if (count($caseLinkedFiles)): ?>
                        <span class="badge" style="background:#ede9fe; color:#5b21b6;"><?= toPersianDigits((string) count($caseLinkedFiles)) ?> فایل</span>
                    <?php endif; ?>
                    <?php if ($canLinkFiles): ?>
                        <button type="button" id="vc-link-open" class="btn" style="background:#0F172A; color:#fff; padding:5px 12px;">➕ افزودن فایل از کیس دیگر</button>
                    <?php endif; ?>
                </span>
            </h4>
            <p style="margin:0 0 8px; color:#525252; font-size:0.85rem;">
                فایل‌های کیس‌های دیگر (اسکن/طراحی/…) که به این کیس هم وصل شده‌اند. فایل روی کیسِ اصلی خودش باقی می‌ماند.
            </p>
            <?php if (empty($caseLinkedFiles)): ?>
                <p class="empty" style="margin:0;">فایل مرتبطی به این کیس وصل نشده است.</p>
            <?php else: ?>
                <table class="datatable display" style="width:100%; font-size:0.9rem;">
                    <thead>
                    <tr>
                        <th>فایل</th>
                        <th>کیس مبدأ</th>
                        <th>بیمار</th>
                        <th>نوع</th>
                        <th>اندازه</th>
                        <th>زمان اتصال</th>
                        <th>عملیات</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($caseLinkedFiles as $lf):
                        $lfExt = strtolower(pathinfo((string) $lf['original_name'], PATHINFO_EXTENSION));
                        $lfDesc = trim((string) ($lf['description'] ?? ''));
                        // فقط سازندهٔ اتصال، آپلودکنندهٔ فایل یا مدیر می‌تواند اتصال را بردارد
                        $canUnlinkThis = $canLinkFiles && (is_admin() || has_permission('edit_cases')
                            || (int) ($lf['link_created_by'] ?? 0) === (int) $user['id']
                            || (int) ($lf['uploader_id'] ?? 0) === (int) $user['id']);
                    ?>
                        <tr>
                            <td>
                                <a href="serve_case_file.php?id=<?= (int) $lf['id'] ?>&n=<?= rawurlencode((string) $lf['original_name']) ?>" target="_blank"><?= htmlspecialchars($lf['original_name']) ?></a>
                                <?php if ($lfDesc !== ''): ?>
                                    <div style="font-size:0.78rem; color:#6b7280; white-space:pre-wrap;"><?= htmlspecialchars($lfDesc) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><a href="view_case.php?id=<?= (int) $lf['src_case_id'] ?>">#<?= (int) $lf['src_case_id'] ?></a></td>
                            <td><?= htmlspecialchars($lf['src_patient_name'] ?? '—') ?></td>
                            <td><?= caseFileBadge($lf['file_type'] ?? null, $lfExt) ?></td>
                            <td><?= !empty($lf['size']) ? formatFileSize($lf['size']) : '—' ?></td>
                            <td style="font-size:0.78rem; color:#6b7280;">
                                <?= !empty($lf['linked_at']) ? toJalaliDateTimeFormatted($lf['linked_at']) : '—' ?>
                                <?= !empty($lf['linker_name']) ? '<br>' . htmlspecialchars($lf['linker_name']) : '' ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <a class="btn" href="serve_case_file.php?id=<?= (int) $lf['id'] ?>" target="_blank" style="background:#e0f2fe; color:#0369a1; padding:3px 8px; text-decoration:none;" title="باز کردن / پیش‌نمایش">باز کردن</a>
                                <?php if (!in_array($user['role'] ?? '', ['doctor', 'clinic'], true)): ?>
                                    <a class="btn" href="download_case_file.php?id=<?= (int) $lf['id'] ?>" style="background:#E5E7EB; color:#0F172A; padding:3px 8px; text-decoration:none;">دانلود</a>
                                <?php endif; ?>
                                <?php if ($canUnlinkThis): ?>
                                    <button type="button" class="btn js-vc-unlink-file" data-file="<?= (int) $lf['id'] ?>" style="background:#fee2e2; color:#991b1b; padding:3px 8px;" title="حذف اتصال این فایل از این کیس">✕</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <?php if ($canLinkFiles): ?>
        <style>
            .vc-modal{ position:fixed; inset:0; display:none; align-items:center; justify-content:center; background:rgba(0,0,0,0.45); z-index:9999; }
            .vc-modal .vc-modal-box{ background:#fff; border-radius:10px; max-height:92vh; overflow:auto; width:920px; max-width:96%; padding:18px; box-shadow:0 10px 30px rgba(0,0,0,0.25); }
            #vc-link-results tr.vc-hit{ cursor:pointer; }
            #vc-link-results tr.vc-hit:hover{ background:#f1f5f9; }
        </style>
        <div id="vc-link-modal" class="vc-modal">
            <div class="vc-modal-box">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px;">
                    <h4 style="margin:0;">➕ افزودن فایل از کیس‌های دیگر</h4>
                    <button type="button" id="vc-link-close" class="btn" style="background:#E5E7EB; color:#0F172A; padding:4px 12px;">✕</button>
                </div>
                <div style="display:flex; gap:8px; margin:12px 0; flex-wrap:wrap; align-items:center;">
                    <input type="text" id="vc-link-search" placeholder="جست‌وجو: نام فایل، نام بیمار یا شمارهٔ کیس…" style="flex:1; min-width:220px; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px;">
                    <button type="button" id="vc-link-search-btn" class="btn" style="background:#0F172A; color:#fff;">جست‌وجو</button>
                    <button type="button" id="vc-link-attach-btn" class="btn" style="background:#16A34A; color:#fff;">اتصال انتخاب‌شده‌ها</button>
                </div>
                <div id="vc-link-msg" style="font-weight:bold; margin-bottom:6px;"></div>
                <div style="max-height:52vh; overflow:auto; border:1px solid #e5e7eb; border-radius:8px;">
                    <table style="width:100%; font-size:0.88rem; border-collapse:collapse;">
                        <thead>
                        <tr style="background:#f8fafc;">
                            <th style="padding:6px; width:34px;"><input type="checkbox" id="vc-link-all"></th>
                            <th style="padding:6px; text-align:right;">فایل</th>
                            <th style="padding:6px; text-align:right;">کیس</th>
                            <th style="padding:6px; text-align:right;">بیمار</th>
                            <th style="padding:6px; text-align:right;">نوع</th>
                            <th style="padding:6px; text-align:right;">اندازه</th>
                            <th style="padding:6px; text-align:right;">تاریخ</th>
                        </tr>
                        </thead>
                        <tbody id="vc-link-results">
                        <tr><td colspan="7" style="padding:12px; color:#6b7280;">برای دیدن فایل‌ها، حداقل ۲ حرف از نام فایل/بیمار یا شمارهٔ کیس را بنویسید.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <script>
        (function(){
            var csrf = '<?= htmlspecialchars($csrf_token) ?>';
            var caseId = '<?= (int) $case['id'] ?>';
            var modal = document.getElementById('vc-link-modal');
            var input = document.getElementById('vc-link-search');
            var results = document.getElementById('vc-link-results');
            var msgEl = document.getElementById('vc-link-msg');
            function setMsg(text, color){ if (msgEl){ msgEl.textContent = text || ''; msgEl.style.color = color || '#334155'; } }
            function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }

            function openModal(){ if (!modal) return; modal.style.display = 'flex'; setMsg(''); input.focus(); }
            function closeModal(){ if (modal) modal.style.display = 'none'; }
            var openBtn = document.getElementById('vc-link-open');
            if (openBtn) openBtn.addEventListener('click', openModal);
            var closeBtn = document.getElementById('vc-link-close');
            if (closeBtn) closeBtn.addEventListener('click', closeModal);
            if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });
            document.addEventListener('keydown', function(e){ if ((e.key === 'Escape' || e.key === 'Esc') && modal && modal.style.display === 'flex') closeModal(); });

            function render(rows){
                if (!results) return;
                if (!rows.length){
                    results.innerHTML = '<tr><td colspan="7" style="padding:12px; color:#6b7280;">فایلی یافت نشد (یا قبلاً به این کیس وصل شده است).</td></tr>';
                    return;
                }
                var html = '';
                rows.forEach(function(r){
                    html += '<tr class="vc-hit">' +
                        '<td style="padding:6px;"><input type="checkbox" class="vc-link-cb" value="' + r.file_id + '"></td>' +
                        '<td style="padding:6px;">' + esc(r.name) + (r.description ? '<div style="color:#6b7280; font-size:0.78rem; white-space:pre-wrap;">' + esc(r.description) + '</div>' : '') + '</td>' +
                        '<td style="padding:6px;"><a href="view_case.php?id=' + r.case_id + '" target="_blank">#' + r.case_id + '</a></td>' +
                        '<td style="padding:6px;">' + esc(r.patient_name || '—') + '</td>' +
                        '<td style="padding:6px;">' + esc(r.type_label || '') + '</td>' +
                        '<td style="padding:6px;">' + esc(r.size || '') + '</td>' +
                        '<td style="padding:6px; font-size:0.78rem; color:#6b7280;">' + esc(r.created || '') + '</td>' +
                    '</tr>';
                });
                results.innerHTML = html;
            }

            function doSearch(){
                var q = (input && input.value ? input.value : '').trim();
                if (q.length < 2){ setMsg('حداقل ۲ حرف وارد کنید.', '#b45309'); return; }
                setMsg('در حال جست‌وجو...', '#334155');
                fetch('search_case_files.php?q=' + encodeURIComponent(q) + '&exclude_case_id=' + encodeURIComponent(caseId), { headers: { 'Accept': 'application/json' } })
                    .then(function(r){ return r.json(); })
                    .then(function(res){
                        if (!res || !res.success){ setMsg((res && res.message) || 'خطا در جست‌وجو.', '#b91c1c'); return; }
                        setMsg((res.count || 0) + ' فایل پیدا شد.', '#334155');
                        render(res.results || []);
                    })
                    .catch(function(){ setMsg('خطا در ارتباط با سرور.', '#b91c1c'); });
            }
            var searchBtn = document.getElementById('vc-link-search-btn');
            if (searchBtn) searchBtn.addEventListener('click', doSearch);
            if (input) input.addEventListener('keydown', function(e){ if (e.key === 'Enter'){ e.preventDefault(); doSearch(); } });

            var allCb = document.getElementById('vc-link-all');
            if (allCb) allCb.addEventListener('change', function(){
                document.querySelectorAll('.vc-link-cb').forEach(function(cb){ cb.checked = allCb.checked; });
            });
            // کلیک روی ردیف = تیک/برداشتن تیک
            if (results) results.addEventListener('click', function(e){
                if (e.target && e.target.classList && e.target.classList.contains('vc-link-cb')) return;
                var tr = e.target.closest ? e.target.closest('tr.vc-hit') : null;
                if (!tr) return;
                var cb = tr.querySelector('.vc-link-cb');
                if (cb) cb.checked = !cb.checked;
            });

            var attachBtn = document.getElementById('vc-link-attach-btn');
            if (attachBtn) attachBtn.addEventListener('click', function(){
                var ids = [];
                document.querySelectorAll('.vc-link-cb:checked').forEach(function(cb){ ids.push(cb.value); });
                if (!ids.length){ setMsg('هیچ فایلی انتخاب نشده است.', '#b45309'); return; }
                var fd = new FormData();
                fd.append('case_id', caseId);
                ids.forEach(function(id){ fd.append('file_ids[]', id); });
                fd.append('_csrf_token', csrf);
                setMsg('در حال اتصال...', '#334155');
                fetch('link_case_file_to_case.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: fd })
                    .then(function(r){ return r.json().catch(function(){ return { success:false, message:'پاسخ نامعتبر سرور' }; }); })
                    .then(function(res){
                        if (res && res.success){
                            setMsg('✅ ' + (res.linked || 0) + ' فایل وصل شد. در حال بازنشانی...', '#166534');
                            setTimeout(function(){ location.reload(); }, 700);
                        } else {
                            var extra = (res && res.errors && res.errors.length) ? ' — ' + res.errors.join('؛ ') : '';
                            setMsg('❌ ' + ((res && res.message) || 'اتصال انجام نشد.') + extra, '#b91c1c');
                        }
                    })
                    .catch(function(){ setMsg('خطا در ارتباط با سرور.', '#b91c1c'); });
            });

            // حذف اتصال فایل از این کیس
            document.addEventListener('click', function(e){
                var btn = e.target.closest && e.target.closest('.js-vc-unlink-file');
                if (!btn) return;
                e.preventDefault();
                if (!confirm('اتصال این فایل از این کیس حذف شود؟ (فایل در کیسِ اصلی خودش می‌ماند)')) return;
                var fd = new FormData();
                fd.append('case_id', btn.getAttribute('data-case') || caseId);
                fd.append('file_id', btn.getAttribute('data-file'));
                fd.append('_csrf_token', csrf);
                fetch('unlink_case_file_from_case.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: fd })
                    .then(function(r){ return r.json().catch(function(){ return { success:false }; }); })
                    .then(function(res){
                        if (res && res.success) location.reload();
                        else alert((res && res.message) || 'حذف اتصال انجام نشد.');
                    })
                    .catch(function(){ alert('خطا در ارتباط با سرور.'); });
            });
        })();
        </script>
        <?php endif; ?>

        <?php
        // ── فایل‌های مشترک/کتابخانه: فایل‌هایی که در «آپلود فایل» گذاشته شده و به این کیس
        //    وصل شده‌اند (هر فایل می‌تواند به چند کیس وصل باشد و در همه دیده شود).
        $caseSharedFiles = getUserUploadsForCase((int) $case['id']);
        // قاعدهٔ حریم خصوصی: فایل‌های کتابخانه‌ای که طراحِ دیگری آپلود کرده پنهان می‌شوند
        $caseSharedFiles = array_values(array_filter($caseSharedFiles, static function ($sf) use ($user) {
            return canSeeDesignerFile('user_upload', (int) ($sf['id'] ?? 0), (int) ($sf['user_id'] ?? 0), $user);
        }));
        // استخرِ فایل‌های کتابخانه برای اتصال: مدیر همهٔ فایل‌ها، کاربران دیگر فقط فایل‌های خودشان
        $attachPool = [];
        $pool = [];
        if (is_admin()) {
            $pool = db()->query('SELECT u.id, u.original_name, u.created_at, u.user_id, uu.full_name AS uploader_name FROM user_uploads u LEFT JOIN users uu ON uu.id = u.user_id ORDER BY u.created_at DESC')->fetchAll();
        } elseif ($canLinkFiles) {
            $stPool = db()->prepare('SELECT u.id, u.original_name, u.created_at, u.user_id, uu.full_name AS uploader_name FROM user_uploads u LEFT JOIN users uu ON uu.id = u.user_id WHERE u.user_id = ? ORDER BY u.created_at DESC');
            $stPool->execute([(int) $user['id']]);
            $pool = $stPool->fetchAll();
        }
        if (!empty($pool)) {
            $linkedIds = array_map('intval', array_column($caseSharedFiles, 'id'));
            $attachPool = array_values(array_filter($pool, fn($f) => !in_array((int) $f['id'], $linkedIds, true)));
        }
        if (!empty($caseSharedFiles) || !empty($attachPool)):
        ?>
        <div class="form-card">
            <h4 style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; margin:0 0 8px;">
                <span>📎 فایل‌های مشترک این کیس (کتابخانه)</span>
                <?php if (count($caseSharedFiles)): ?>
                    <span class="badge" style="background:#ede9fe; color:#5b21b6;"><?= count($caseSharedFiles) ?> فایل</span>
                <?php endif; ?>
            </h4>
            <?php if (!empty($attachPool)): ?>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; background:#f5f3ff; border:1px dashed #c4b5fd; border-radius:8px; padding:8px 10px; margin-bottom:10px;">
                    <span style="font-weight:600; font-size:0.9rem;">اتصال فایل از کتابخانه به این کیس:</span>
                    <select id="vc-attach-pool" style="flex:1; min-width:220px; padding:6px 8px; border:1px solid #d1d5db; border-radius:6px;">
                        <option value="">انتخاب فایل…</option>
                        <?php foreach ($attachPool as $f): ?>
                            <option value="<?= (int) $f['id'] ?>"><?= htmlspecialchars($f['original_name']) ?><?= !empty($f['uploader_name']) ? ' — ' . htmlspecialchars($f['uploader_name']) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" id="vc-attach-btn" class="btn" style="background:#0F172A; color:#fff;">اتصال</button>
                    <span id="vc-attach-msg" style="font-weight:bold;"></span>
                </div>
            <?php endif; ?>
            <?php if (empty($caseSharedFiles)): ?>
                <p class="empty">فایل مشترکی به این کیس وصل نشده است.</p>
            <?php else: ?>
                <table class="datatable display" style="width:100%; font-size:0.9rem;">
                    <thead>
                    <tr>
                        <th style="text-align:right;">فایل</th>
                        <th style="text-align:right;">فرستنده</th>
                        <th style="text-align:right;">توضیحات</th>
                        <th style="text-align:right;">اندازه</th>
                        <th style="text-align:right;">تاریخ</th>
                        <th style="text-align:right;">عملیات</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($caseSharedFiles as $sf): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($sf['original_name']) ?>
                                <?php if (!empty($sf['rel_path'])): ?>
                                    <div style="font-size:0.75rem; color:#0e7490; direction:ltr; text-align:left;">📂 <?= htmlspecialchars((string) $sf['rel_path']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($sf['uploader_name'] ?? '—') ?></td>
                            <td style="white-space:pre-wrap; max-width:260px;"><?= htmlspecialchars($sf['description'] ?? '') ?: '—' ?></td>
                            <td><?= !empty($sf['size']) ? toPersianDigits(round((int) $sf['size'] / 1024)) . ' KB' : '—' ?></td>
                            <td data-order="<?= !empty($sf['created_at']) ? htmlspecialchars((string) $sf['created_at']) : '' ?>"><?= toJalaliDateTimeFormatted($sf['created_at']) ?></td>
                            <td class="actions" style="white-space:nowrap;">
                                <a class="btn" href="serve_user_upload.php?id=<?= (int) $sf['id'] ?>" target="_blank" style="background:#e0f2fe; color:#0369a1; padding:3px 8px; text-decoration:none;" title="باز کردن / پیش‌نمایش">باز کردن</a>
                                <a class="btn" href="download_user_upload.php?id=<?= (int) $sf['id'] ?>" style="background:#E5E7EB; color:#0F172A; padding:3px 8px; text-decoration:none;">دانلود</a>
                                <?php if (is_admin() || (int) ($sf['user_id'] ?? 0) === (int) $user['id']): ?>
                                    <button type="button" class="btn js-vc-unlink" data-upload="<?= (int) $sf['id'] ?>" style="background:#fee2e2; color:#991b1b; padding:3px 8px;" title="حذف اتصال این فایل از این کیس">✕</button>
                                <?php endif; ?>
                                <?= $grantFileAccessHtml('user_upload', (int) $sf['id']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <script>
        (function(){
            var csrf = '<?= htmlspecialchars($csrf_token) ?>';
            function vcPost(url, data, cb){
                var fd = new FormData();
                for (var k in data) fd.append(k, data[k]);
                fd.append('_csrf_token', csrf);
                fetch(url, { method:'POST', headers:{ 'X-CSRF-Token': csrf }, body: fd })
                    .then(function(r){ return r.json().catch(function(){ return {success:false}; }); })
                    .then(cb)
                    .catch(function(){ cb({success:false}); });
            }
            var attBtn = document.getElementById('vc-attach-btn');
            if (attBtn) attBtn.addEventListener('click', function(){
                var sel = document.getElementById('vc-attach-pool');
                var msg = document.getElementById('vc-attach-msg');
                if (!sel || !sel.value) return;
                vcPost('link_user_upload_to_case.php', { upload_id: sel.value, case_id: '<?= (int) $case['id'] ?>' }, function(r){
                    if (msg) { msg.textContent = r && r.success ? '✅ وصل شد' : '❌ خطا'; msg.style.color = r && r.success ? '#166534' : '#b91c1c'; }
                    if (r && r.success) setTimeout(function(){ location.reload(); }, 600);
                });
            });
            document.addEventListener('click', function(e){
                var unl = e.target.closest && e.target.closest('.js-vc-unlink');
                if (!unl) return;
                e.preventDefault();
                if (!confirm('اتصال این فایل از این کیس حذف شود؟ (فایل در کتابخانه می‌ماند)')) return;
                vcPost('unlink_user_upload_from_case.php', { upload_id: unl.getAttribute('data-upload'), case_id: '<?= (int) $case['id'] ?>' }, function(){ location.reload(); });
            });
        })();
        </script>
        <?php endif; ?>
        </div><!-- /.vc-side-cols -->
    <?php endif; ?>
</div>

<?php if ($canEditCase): ?>
<link rel="stylesheet" href="../assets/css/persian-datepicker.min.css">
<script src="../assets/js/persian-date.min.js"></script>
<script src="../assets/js/persian-datepicker.min.js"></script>

<link rel="stylesheet" href="../assets/css/case-teeth-picker.css">
<script src="../assets/js/case-teeth-picker.js"></script>
<script src="../assets/js/shade-picker.js"></script>
<?php
// ── فرمِ مشترکِ کیس (includes/case_form.php) ──
// مارک‌آپ از منبعِ واحد می‌آید؛ نگاشتِ شناسه‌ها (id_map) برای سازگاری با JS همین صفحه
// است که با شناسه‌های ec-* کار می‌کند. در فاز بعدی JS هم مشترک می‌شود و id_map حذف.
require_once __DIR__ . '/../includes/case_form.php';
$editCaseFormCtx = caseFormContextForCurrentUser([
    'mode'              => 'edit',
    'csrf_token'        => $csrf_token,
    'values'            => caseFormValuesFromCase($case),
    'showFiles'         => false,
    'showSubcaseButton' => false,
    'form_id'           => 'edit-case-form',
    'id_map'            => [
        'case-type'              => 'ec-case-type',
        'case-doctor-id'         => 'ec-doctor-id',
        'case-designer-id'       => 'ec-designer-id',
        'case-design-note'       => 'ec-design-note',
        'case-clinic-id'         => 'ec-clinic-id',
        'lab-group'              => 'ec-lab-group',
        'lab-label'              => 'ec-lab-label',
        'case-lab-id'            => 'ec-lab-id',
        'case-lab-fee-group'     => 'ec-lab-fee-group',
        'case-lab-fee-label'     => 'ec-lab-fee-label',
        'case-lab-fee-note'      => 'ec-lab-fee-note',
        'case-scan-body-group'   => 'ec-scan-body-group',
        'case-scan-body-type'    => 'ec-scan-body-type',
        'case-connection-group'  => 'ec-connection-group',
        'case-connection-type'   => 'ec-connection-type',
        'case-fixture-group'     => 'ec-fixture-group',
        'case-fixture-type'      => 'ec-fixture-type',
        'case-shade'             => 'ec-shade',
        'case-design-fee-note'   => 'ec-design-fee-note',
        'case-design-fee'        => 'ec-design-fee',
        'case-received-date'     => 'ec-received-date',
        'case-outsourced-rate'   => 'ec-outsourced-rate',
        'side-outsource-toggle'  => 'ec-side-outsource-toggle',
        'side-outsource-body'    => 'ec-side-outsource-body',
        'side-outsource-caret'   => 'ec-side-caret',
        'case-cancel'            => 'edit-case-cancel',
        'case-save'              => 'edit-case-save',
    ],
]);
?>
<?php /* ⚠️ بلوک قدیمیِ فرم — غیرفعال. منبع رسمی: includes/case_form.php */ ?>
<?php if (false): ?>
<div id="edit-case-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="width:1000px; max-width:95%; padding:20px; box-sizing:border-box;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 style="margin:0;">✏️ ویرایش کیس #<?= (int) $case['id'] ?> - <?= htmlspecialchars($case['patient_name']) ?></h3>
            <button type="button" id="edit-case-close" class="btn" style="background:#E5E7EB; color:#0F172A; padding:4px 12px;">✕</button>
        </div>
        <form id="edit-case-form" method="post">
            <input type="hidden" name="id" value="<?= (int) $case['id'] ?>">
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:12px;">
                <?php // ── بخش ۱: اطلاعات کیس و بیمار ── ?>
                <div class="form-section-title"><?= field_icon('user') ?> اطلاعات کیس و بیمار</div>
                <div class="form-group">
                    <label><?= field_icon('tags') ?> نوع کیس</label>
                    <select name="case_type" id="ec-case-type">
                        <option value="doctor" <?= ($case['case_type'] ?? 'doctor') === 'doctor' ? 'selected' : '' ?>>کیس دکتر</option>
                        <option value="lab_in" <?= ($case['case_type'] ?? '') === 'lab_in' ? 'selected' : '' ?>>کار از لابراتوار (ورودی)</option>
                        <option value="lab_out" <?= ($case['case_type'] ?? '') === 'lab_out' ? 'selected' : '' ?>>برون‌سپاری به لابراتوار</option>
                    </select>
                </div>
                <div class="form-group">
                    <label><?= field_icon('user-doctor') ?> پزشک</label>
                    <select name="doctor_id">
                        <option value="">— انتخاب —</option>
                        <?php foreach ($doctors as $doctor): ?>
                            <option value="<?= (int) $doctor['id'] ?>" <?= (int) ($case['doctor_id'] ?? 0) === (int) $doctor['id'] ? 'selected' : '' ?>><?= htmlspecialchars($doctor['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" id="ec-lab-group">
                    <label id="ec-lab-label">لابراتوار</label>
                    <select name="lab_id">
                        <option value="">— انتخاب —</option>
                        <?php foreach ($editLabs as $lab): ?>
                            <option value="<?= (int) $lab['id'] ?>" <?= (int) ($case['lab_id'] ?? 0) === (int) $lab['id'] ? 'selected' : '' ?>><?= htmlspecialchars($lab['full_name']) ?> (<?= htmlspecialchars($lab['role']) ?><?= !empty($lab['branch_name']) ? ' — ' . htmlspecialchars($lab['branch_name']) : '' ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label><?= field_icon('compass-drafting') ?> طراح</label>
                    <select name="designer_id" id="ec-designer-id">
                        <option value="">بدون طراح</option>
                        <?php foreach ($designers as $des): ?>
                            <option value="<?= (int) $des['id'] ?>" <?= (int) ($case['designer_id'] ?? 0) === (int) $des['id'] ? 'selected' : '' ?>><?= htmlspecialchars($des['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small id="ec-design-note" style="display:none; color:#0369a1; background:#e0f2fe; border-radius:6px; padding:4px 8px; margin-top:6px;"></small>
                </div>
                <?php
                // کلینیکِ کیس (قابل انتخاب): یکی از کلینیک‌های فعال + نوعِ فعلی کیس اگر غیرفعال شده باشد.
                $editClinics = getAllClinics();
                $caseClinicId = (int) ($case['clinic_id'] ?? 0);
                if ($caseClinicId > 0) {
                    $found = false;
                    foreach ($editClinics as $ec) { if ((int) $ec['id'] === $caseClinicId) { $found = true; break; } }
                    if (!$found) {
                        $ecSt = db()->prepare('SELECT id, full_name FROM users WHERE id = ? LIMIT 1');
                        $ecSt->execute([$caseClinicId]);
                        if ($ecRow = $ecSt->fetch()) array_unshift($editClinics, $ecRow);
                    }
                }
                ?>
                <div class="form-group">
                    <label><?= field_icon('hospital') ?> کلینیک</label>
                    <select name="clinic_id" id="ec-clinic-id">
                        <option value="">بدون کلینیک</option>
                        <?php foreach ($editClinics as $cl): ?>
                            <option value="<?= (int) $cl['id'] ?>"<?= (int) $cl['id'] === $caseClinicId ? ' selected' : '' ?>><?= htmlspecialchars($cl['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                
                </div>
                <div class="form-group">
                    <label><?= field_icon('user') ?> نام بیمار *</label>
                    <input type="text" name="patient_name" value="<?= htmlspecialchars($case['patient_name'] ?? '') ?>" required>
                </div>
                <div class="form-group">
                    <label><?= field_icon('receipt') ?> شماره قبض</label>
                    <input type="text" name="receipt_number" value="<?= htmlspecialchars($case['receipt_number'] ?? '') ?>">
                </div>
                <?php // ── بخش ۲: خدمت و مشخصات فنی ── ?>
                <div class="form-section-title"><?= field_icon('tooth') ?> خدمت و مشخصات فنی</div>
                <div class="form-group">
                    <label><?= field_icon('tooth') ?> خدمت</label>
                    <select name="service_id">
                        <option value="">— انتخاب —</option>
                        <?php foreach ($prices as $price): ?>
                            <option value="<?= (int) $price['id'] ?>" <?= (int) ($case['service_id'] ?? 0) === (int) $price['id'] ? 'selected' : '' ?>><?= htmlspecialchars($price['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (!empty($scanBodyTypesForCase)): ?>
                <div class="form-group" id="ec-scan-body-group" style="display:none;">
                    <label for="ec-scan-body-type">🧩 نوع اسکن‌بادی</label>
                    <select id="ec-scan-body-type" name="scan_body_type_id">
                        <option value="">انتخاب...</option>
                        <?php foreach ($scanBodyTypesForCase as $bt): ?>
                            <option value="<?= (int) $bt['id'] ?>" <?= (int) ($case['scan_body_type_id'] ?? 0) === (int) $bt['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $bt['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small style="display:block; color:#525252; margin-top:4px;">
                        برای خدمات اباتمنت/فیکسچر ایمپلنت.
                        <a href="scan_body_types.php" target="_blank">کتابخانهٔ اسکن‌بادی</a>
                    </small>
                </div>
                <div class="form-group" id="ec-connection-group" style="display:none;">
                    <label for="ec-connection-type">🔩 نوع اتصال</label>
                    <select id="ec-connection-type" name="connection_type">
                        <option value="">انتخاب...</option>
                        <?php foreach (connectionTypes() as $ck => $ct): ?>
                            <option value="<?= htmlspecialchars($ck) ?>" <?= (string) ($case['connection_type'] ?? '') === $ck ? 'selected' : '' ?>><?= htmlspecialchars($ct['fa']) ?> (<?= htmlspecialchars($ct['en']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <small style="display:block; color:#525252; margin-top:4px;">
                        نحوهٔ نگهداشتِ ترمیم روی اباتمنت: پیچ‌شونده، سیمانی‌شونده، یا ترکیبی.
                    </small>
                </div>
                <?php if (!empty($fixtureTypesForCase)): ?>
                <div class="form-group" id="ec-fixture-group" style="display:none;">
                    <label for="ec-fixture-type">🔧 نوع فیکسچر</label>
                    <select id="ec-fixture-type" name="fixture_type_id">
                        <option value="">انتخاب...</option>
                        <?php foreach ($fixtureTypesForCase as $ft): ?>
                            <option value="<?= (int) $ft['id'] ?>" <?= (int) ($case['fixture_type_id'] ?? 0) === (int) $ft['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $ft['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small style="display:block; color:#525252; margin-top:4px;">
                        برای کیس‌های کاستوم اباتمنت کره‌ای/اروپایی.
                        <a href="fixture_types.php" target="_blank">مدیریت انواع فیکسچر</a>
                    </small>
                </div>
                <?php endif; ?>
                <?php endif; ?>
                <div class="form-group">
                    <label><?= field_icon('map-location') ?> مکان</label>
                    <select name="location_type">
                        <option value="">— انتخاب —</option>
                        <option value="upper" <?= ($case['location_type'] ?? '') === 'upper' ? 'selected' : '' ?>>فک بالا</option>
                        <option value="lower" <?= ($case['location_type'] ?? '') === 'lower' ? 'selected' : '' ?>>فک پایین</option>
                        <option value="both" <?= ($case['location_type'] ?? '') === 'both' ? 'selected' : '' ?>>هر دو فک</option>
                        <option value="teeth" <?= ($case['location_type'] ?? '') === 'teeth' ? 'selected' : '' ?>>دندان</option>
                    </select>
                </div>
                <div class="form-group" style="grid-column:1/-1;">
                    <label><?= field_icon('palette') ?> سایه (رنگ استاندارد)</label>
                    <div class="shade-picker" data-target="#ec-shade">
                        <input type="hidden" id="ec-shade" name="shade" value="<?= htmlspecialchars($case['shade'] ?? '') ?>">
                        <div class="shade-groups">
                            <?php foreach (caseShadeGroups() as $shGroup => $shRow): ?>
                                <div class="shade-group" aria-label="<?= htmlspecialchars($shGroup) ?>">
                                    <?php foreach ($shRow as $shCode => $shHex): ?>
                                        <button type="button" class="shade-swatch" data-shade="<?= htmlspecialchars($shCode) ?>" style="--sw:<?= $shHex ?>" title="<?= htmlspecialchars($shCode) ?>"><span class="shade-code"><?= htmlspecialchars($shCode) ?></span></button>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="shade-group">
                                <button type="button" class="shade-swatch shade-clear" data-shade="" title="بدون سایه"><span class="shade-code">—</span></button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="form-group" style="grid-column:1 / -1;">
                    <label><?= field_icon('tooth') ?> دندان</label>
                    <div id="case-teeth-picker" class="case-teeth-picker" aria-label="انتخاب دندان‌ها"></div>
                    <input type="hidden" id="case-teeth" name="teeth" value="<?= htmlspecialchars($case['teeth'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label style="display:flex; align-items:center; gap:6px;"><?= field_icon('hashtag') ?> تعداد <small style="color:#64748b; font-weight:400;">(خودکار)</small></label>
                    <input type="number" name="quantity" min="1" value="<?= (int) ($case['quantity'] ?? 1) ?>" readonly style="background:#f3f4f6; cursor:not-allowed;">
                </div>
                <?php // ── بخش ۳: قیمت‌گذاری و تاریخ ── ?>
                <div class="form-section-title"><?= field_icon('money') ?> قیمت‌گذاری و تاریخ</div>
                <div class="form-group">
                    <label><?= field_icon('money') ?> فی واحد (تومان)</label>
                    <input type="number" name="unit_price" min="0" step="1" value="<?= (int) ($case['unit_price'] ?? 0) ?>">
                </div>
                <div class="form-group">
                    <label><?= field_icon('pen-ruler') ?> فی طراحی (تومان)</label>
                    <input type="number" name="design_fee" id="ec-design-fee" min="0" step="1" value="<?= (int) ($case['design_fee'] ?? 0) ?>">
                    <small id="ec-design-fee-note" style="display:none; color:#b45309; background:#fffbeb; border-radius:6px; padding:4px 8px; margin-top:6px;"></small>
                </div>
                <div class="form-group">
                    <label><?= field_icon('calendar-days') ?> تاریخ دریافت</label>
                    <input type="text" id="ec-received-date" name="received_date" value="<?= htmlspecialchars(toJalaliDateFormatted($case['received_date'] ?? date('Y-m-d'))) ?>" style="cursor:pointer;">
                </div>
                <div class="form-group">
                    <label><?= field_icon('circle-info') ?> وضعیت</label>
                    <select name="status_id">
                        <?php foreach ($statuses as $st): ?>
                            <option value="<?= (int) $st['id'] ?>" <?= (int) ($case['status_id'] ?? 0) === (int) $st['id'] ? 'selected' : '' ?>><?= htmlspecialchars(visibleStatusName($st['name'], $user)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="grid-column:1 / -1; border:1px solid #bbf7d0; border-radius:8px; overflow:hidden; padding:0; margin-bottom:0;">
                    <button type="button" id="ec-side-outsource-toggle" class="btn" style="width:100%; background:#f0fdf4; color:#15803d; border:none; border-radius:0; text-align:right; display:flex; justify-content:space-between; align-items:center; padding:11px 14px; font-weight:700; cursor:pointer;">
                        <span>🔄 برون‌سپاری جانبی (بدهی به لابراتوار)</span>
                        <span class="ec-side-caret" style="font-size:0.8rem;">▾</span>
                    </button>
                    <div id="ec-side-outsource-body" style="display:none; background:#f0fdf4; padding:12px;">
                        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
                            <div style="flex:1; min-width:160px;">
                                <label><?= field_icon('flask') ?> برون‌سپاری جانبی: لابراتوار</label>
                                <select name="outsourced_lab_id">
                                    <option value="">ندارد</option>
                                    <?php foreach ($editOutLabs as $lab): ?>
                                        <option value="<?= (int) $lab['id'] ?>" <?= (int) ($case['outsourced_lab_id'] ?? 0) === (int) $lab['id'] ? 'selected' : '' ?>><?= htmlspecialchars($lab['full_name']) ?><?= !empty($lab['branch_name']) ? ' (' . htmlspecialchars($lab['branch_name']) . ')' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div style="flex:1; min-width:160px;">
                                <label><?= field_icon('tooth') ?> برون‌سپاری جانبی: خدمت</label>
                                <select name="outsourced_service_id">
                                    <option value="">— انتخاب —</option>
                                    <?php foreach ($prices as $price): ?>
                                        <option value="<?= (int) $price['id'] ?>" <?= (int) ($case['outsourced_service_id'] ?? 0) === (int) $price['id'] ? 'selected' : '' ?>><?= htmlspecialchars($price['title']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div style="width:110px;">
                                <label><?= field_icon('hashtag') ?> تعداد برون‌سپاری</label>
                                <input type="number" name="outsourced_qty" min="0" value="<?= (int) ($case['outsourced_qty'] ?? 0) ?>">
                            </div>
                            <div style="width:140px;">
                                <label><?= field_icon('money') ?> نرخ برون‌سپاری (تومان)</label>
                                <input type="number" id="ec-outsourced-rate" name="outsourced_rate" min="0" step="1" value="<?= isset($case['outsourced_rate']) && $case['outsourced_rate'] !== null ? (float) $case['outsourced_rate'] : '' ?>" placeholder="خودکار از نرخ‌ها">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="form-group" style="grid-column:1 / -1;">
                    <label><?= field_icon('comment-dots') ?> توضیحات</label>
                    <textarea name="description" rows="3" style="width:100%;"><?= htmlspecialchars($case['description'] ?? '') ?></textarea>
                </div>
                <?php // ── درخواست کست از طراح (قابل ویرایش در همین فرم) ── ?>
                <?php if (!$isExternalViewer || $isDoctor): ?>
                <div class="form-group" style="grid-column:1 / -1; border:1px solid #ddd6fe; border-radius:8px; background:#faf5ff; padding:10px 12px;">
                    <input type="hidden" name="case_cast_requested" value="0">
                    <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer; font-weight:700; color:#5b21b6; margin:0;">
                        <input type="checkbox" name="case_cast_requested" value="1" style="width:auto; margin-top:3px;" <?= caseHasCastRequest($case) ? 'checked' : '' ?>>
                        <span>
                            🦷 درخواست کست از طراح
                            <small style="display:block; font-weight:400; color:#6b7280; margin-top:2px;">
                                با تیک زدن، طراحِ کیس نشان «کست» را در لیست کیس‌ها می‌بیند و اعلان دریافت می‌کند.
                            </small>
                        </span>
                    </label>
                </div>
                <?php endif; ?>
                <?php // ── فوری (اولویتِ طراحی) — قابل تغییر در همین فرم ── ?>
                <?php if (!$isExternalViewer || $isDoctor): ?>
                <div class="form-group" style="grid-column:1 / -1; border:1px solid #fecaca; border-radius:8px; background:#fff1f2; padding:10px 12px;">
                    <input type="hidden" name="is_urgent" value="0">
                    <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer; font-weight:700; color:#b91c1c; margin:0;">
                        <input type="checkbox" name="is_urgent" value="1" style="width:auto; margin-top:3px;" <?= caseIsUrgent($case) ? 'checked' : '' ?>>
                        <span>
                            🔥 فوری
                            <small style="display:block; font-weight:400; color:#6b7280; margin-top:2px;">
                                با تیک زدن، این کیس در اولویتِ طراحی قرار می‌گیرد و طراح نشانِ «فوری» را در لیست کیس‌ها می‌بیند.
                            </small>
                        </span>
                    </label>
                </div>
                <?php endif; ?>
            </div>
            <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:16px;">
                <button type="button" id="edit-case-cancel" class="btn" style="background:#E5E7EB; color:#0F172A;">انصراف</button>
                <button type="submit" id="edit-case-save" class="btn" style="background:#06B6D4; color:#fff;">💾 ذخیره تغییرات</button>
            </div>
            <div id="edit-case-msg" style="margin-top:10px; font-weight:bold;"></div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- مودال ویرایش (فرم مشترک: includes/case_form.php) -->
<div id="edit-case-modal" class="modal" style="display:none;">
    <div class="modal-content form-card" style="width:1000px; max-width:95%; padding:20px; box-sizing:border-box;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 style="margin:0;">✏️ ویرایش کیس #<?= (int) $case['id'] ?> - <?= htmlspecialchars($case['patient_name']) ?></h3>
            <button type="button" id="edit-case-close" class="btn" style="background:#E5E7EB; color:#0F172A; padding:4px 12px;">✕</button>
        </div>
        <?= renderCaseForm($editCaseFormCtx) ?>
        <div id="edit-case-msg" style="margin-top:10px; font-weight:bold;"></div>
    </div>
</div>

<script>
(function(){
    var modal = document.getElementById('edit-case-modal');
    var openBtn = document.getElementById('edit-case-btn');
    var closeBtn = document.getElementById('edit-case-close');
    var cancelBtn = document.getElementById('edit-case-cancel');
    var form = document.getElementById('edit-case-form');
    var msgEl = document.getElementById('edit-case-msg');
    var csrf = window.CSRF_TOKEN || '<?= htmlspecialchars($csrf_token) ?>';
    var dp = null;
    var originalTeeth = <?= json_encode($case['teeth'] ?? '') ?>;
    var originalShade = <?= json_encode((string) ($case['shade'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
    var shadeInput = document.getElementById('ec-shade');

    // سایه را به مقدار اولیهٔ کیس برگردان (و رنگِ فعالِ سواچ‌ها را هم به‌روز کن)
    function ecRestoreShade(){
        if (shadeInput) shadeInput.value = originalShade;
        if (window.ShadePickerSync) window.ShadePickerSync();
    }

    // ── پیش‌فرضِ طراح و هزینهٔ طراحی بر اساس خدمت ──
    // خدمات بدون طراحی (design_required = 0) مثل پست NPG / پرینت کست / الاینر شفاف:
    // کیس به‌صورت پیش‌فرض بدون طراح و با هزینهٔ طراحیِ ۰ ثبت می‌شود.
    var SVC_DESIGN_REQUIRED = <?= json_encode(
        array_map(function ($p) { return (int) ($p['design_required'] ?? 1); }, array_column($prices, null, 'id')),
        JSON_UNESCAPED_UNICODE
    ) ?>;
    // «طراح پیش‌فرضِ خدمت» — 0 = هیچ‌کس، >0 = همان طراح، غایب = زنجیرهٔ عادی
    var SVC_DEFAULT_DESIGNER = <?= json_encode(getServiceDefaultDesignerMap(), JSON_UNESCAPED_UNICODE) ?>;
    // خدماتی که فیلدِ «نوع اسکن‌بادی» لازم دارند (اباتمنت کره‌ای/اروپایی، فیکسچر ایمپلنت).
    var SVC_REQUIRES_SCAN_BODY = <?= json_encode(
        array_map(function ($p) { return (int) (!empty($p['requires_scan_body'])); }, array_column($prices, null, 'id')),
        JSON_UNESCAPED_UNICODE
    ) ?>;
    // خدماتی که فیلدِ «نوع اتصال» لازم دارند (پرچم مستقلِ requires_connection_type).
    var SVC_REQUIRES_CONNECTION = <?= json_encode(serviceConnectionTypeMap(), JSON_UNESCAPED_UNICODE) ?>;
    // خدماتی که فیلدِ «نوع فیکسچر» لازم دارند (کاستوم اباتمنت کره‌ای/اروپایی).
    // (نقطهٔ واحدِ قاعده: serviceFixtureTypeMap — شامل خدماتِ «کاستوم اباتمنت» حتی
    //  وقتی تیکِ requires_fixture_type در دیتابیس خورده نباشد.)
    var SVC_REQUIRES_FIXTURE = <?= json_encode(serviceFixtureTypeMap(), JSON_UNESCAPED_UNICODE) ?>;
    var DEFAULT_CONNECTION_TYPE = 'cement-retained';   // «چسب‌شونده»
    // فی طراحی پیش‌فرض هر خدمت (site_prices.default_design_fee) — فالبکِ نرخ اختصاصی.
    var SVC_DEFAULT_DESIGN_FEE = <?= json_encode(getServiceDefaultDesignFeeMap(), JSON_UNESCAPED_UNICODE) ?>;
    // خدماتی که «تعداد ثابت ۱» دارند (مثل طرح درمان الاینر: یک فک یا دو فک، مبلغ یکسان)
    var SVC_FIXED_QTY = <?= json_encode(
        array_map(function ($p) { return (int) ($p['fixed_qty'] ?? 0); }, array_column($prices, null, 'id')),
        JSON_UNESCAPED_UNICODE
    ) ?>;
    var DEFAULT_DESIGNER_ID = <?= (int) $defaultDesignerId ?>;
    // طراح پیش‌فرضِ اختصاصیِ پزشک/شعبه (برای انتخاب خودکار در فرمِ ویرایش)
    var DOC_DEFAULT_DESIGNER = <?= json_encode(getDoctorDefaultDesignerMap(), JSON_UNESCAPED_UNICODE) ?>;
    var BRANCH_DEFAULT_DESIGNER = <?= json_encode(getBranchDefaultDesignerMap(), JSON_UNESCAPED_UNICODE) ?>;
    var MY_BRANCH_ID = <?= (int) (currentBranchId() ?? 1) ?>;
    var ecDesignerEl = document.getElementById('ec-designer-id');
    var ecDesignFeeEl = document.getElementById('ec-design-fee');
    var ecDesignNoteEl = document.getElementById('ec-design-note');
    var ecDesignFeeNoteEl = document.getElementById('ec-design-fee-note');

    function ecServiceEl(){ return document.querySelector('#edit-case-form [name="service_id"]'); }
    function ecServiceRequiresDesign(){
        var el = ecServiceEl();
        var v = el ? el.value : '';
        if (!v) return true;
        return (SVC_DESIGN_REQUIRED[v] === undefined) ? true : !!SVC_DESIGN_REQUIRED[v];
    }
    // «تعداد ثابت» — قیمت مستقل از فک/دندان (طرح درمان الاینر شفاف)
    function ecServiceFixedQty(){
        var el = ecServiceEl();
        var v = el ? String(el.value || '') : '';
        return v !== '' && !!SVC_FIXED_QTY[v];
    }

    // ── فیلد «نوع اسکن‌بادی»، «نوع اتصال» و «نوع فیکسچر»: فقط برای خدماتی که پرچمِ مربوط را دارند ──
    function ecToggleScanBodyField(){
        var wrap = document.getElementById('ec-scan-body-group');
        var connWrap = document.getElementById('ec-connection-group');
        var fixWrap = document.getElementById('ec-fixture-group');
        var el = ecServiceEl();
        var v = el ? String(el.value || '') : '';
        var on = v !== '' && !!SVC_REQUIRES_SCAN_BODY[v];
        var onConn = v !== '' && !!SVC_REQUIRES_CONNECTION[v];
        var onFix = v !== '' && !!SVC_REQUIRES_FIXTURE[v];
        // هر فیلد فقط با پرچمِ مربوط به خودش نمایش داده می‌شود.
        if (wrap) wrap.style.display = on ? 'block' : 'none';
        if (connWrap) connWrap.style.display = onConn ? 'block' : 'none';
        if (fixWrap) fixWrap.style.display = onFix ? 'block' : 'none';
        if (!on) {
            var sel = document.getElementById('ec-scan-body-type');
            if (sel) sel.value = '';
        }
        if (!onConn) {
            var connSel = document.getElementById('ec-connection-type');
            if (connSel) connSel.value = '';
        } else {
            // پیش‌فرضِ «چسب‌شونده» — فقط اگر هنوز مقداری انتخاب نشده
            var cs = document.getElementById('ec-connection-type');
            if (cs && !cs.value) cs.value = DEFAULT_CONNECTION_TYPE;
        }
        if (!onFix) {
            var ftSel = document.getElementById('ec-fixture-type');
            if (ftSel) ftSel.value = '';
        }
    }
    ecToggleScanBodyField();
    // ⚠️ حالت فرعی «ecToggle» پیش‌فرضِ «چسب‌شونده» را روی نوع اتصال می‌گذارد؛ روی فرمِ
    // ویرایش باید مقدارِ ذخیره‌شدهٔ کیس حفظ شود — پس مقدارِ اولیه دوباره اعمال می‌شود.
    (function(){
        var svcInit = ecServiceEl();
        var svcId = svcInit ? String(svcInit.value || '') : '';
        if (svcId && SVC_REQUIRES_CONNECTION[svcId]) {
            var connInit = document.getElementById('ec-connection-type');
            var savedConn = <?= json_encode((string) ($case['connection_type'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
            if (connInit) connInit.value = savedConn;
        }
        if (svcId && SVC_REQUIRES_FIXTURE[svcId]) {
            var fixInit = document.getElementById('ec-fixture-type');
            var savedFix = <?= json_encode((string) (int) ($case['fixture_type_id'] ?? 0)) ?>;
            if (fixInit) fixInit.value = savedFix;
        }
    })();
    if (ecServiceEl()) ecServiceEl().addEventListener('change', ecToggleScanBodyField);
    function ecSetNote(el, text){
        if (!el) return;
        el.textContent = text || '';
        el.style.display = text ? 'block' : 'none';
    }
    function ecApplyServiceDesignDefault(serviceChanged){
        if (!ecServiceRequiresDesign()) {
            // خدمت بدون نیاز به طراحی → طراح همیشه «بدون طراح» شود و از ادامهٔ قاعدهٔ پیش‌فرض برنگردد
            if (ecDesignerEl) {
                if (!ecDesignerEl.querySelector('option[value=""]')) {
                    ecDesignerEl.insertBefore(new Option('بدون طراح', ''), ecDesignerEl.firstChild);
                }
                ecDesignerEl.value = '';
            }
            ecSetNote(ecDesignNoteEl, 'برای این خدمت طراحی لازم نیست؛ کیس به‌صورت پیش‌فرض بدون طراح و با هزینهٔ طراحیِ ۰ ثبت می‌شود.');
            return;
        }

        // قاعدهٔ «طراح پیش‌فرضِ خدمت» (price_form.php): 0 = هیچ‌کس، >0 = همان طراح
        var rule = ecServiceDefaultDesignerRule();
        if (rule === 0) {
            if (serviceChanged && ecDesignerEl) {
                if (!ecDesignerEl.querySelector('option[value=""]')) {
                    ecDesignerEl.insertBefore(new Option('بدون طراح', ''), ecDesignerEl.firstChild);
                }
                ecDesignerEl.value = '';
            }
            ecSetNote(ecDesignNoteEl, 'برای این خدمت طراح پیش‌فرض تعیین نشده است؛ در صورت نیاز طراح را دستی انتخاب کنید.');
            return;
        }
        if (rule && rule > 0) {
            if (ecDesignerEl && (serviceChanged || !ecDesignerEl.value)) {
                if (!ecDesignerEl.querySelector('option[value="' + rule + '"]')) {
                    ecDesignerEl.appendChild(new Option('طراح #' + rule, String(rule)));
                }
                ecDesignerEl.value = String(rule);
            }
            ecSetNote(ecDesignNoteEl, '');
            return;
        }

        ecSetNote(ecDesignNoteEl, '');
        // اگر خدمت طراحی لازم دارد ولی طرحری انتخاب نشده، پیش‌فرضِ پزشک/شعبه/سراسری
        if (serviceChanged && ecDesignerEl && !ecDesignerEl.value) {
            var defId = ecDoctorBranchDefaultDesigner();
            if (defId) ecDesignerEl.value = String(defId);
        }
    }

    // قاعدهٔ «طراح پیش‌فرض خدمت»: null = تنظیم نشده، 0 = هیچ‌کس، >0 = همان طراح
    function ecServiceDefaultDesignerRule(){
        var el = ecServiceEl();
        var v = el ? String(el.value || '') : '';
        if (!v) return null;
        return (SVC_DEFAULT_DESIGNER[v] === undefined) ? null : Number(SVC_DEFAULT_DESIGNER[v]);
    }

    /**
     * طراحِ پیش‌فرضِ مؤثر: پزشکِ کیس → شعبهٔ کیس → پیش‌فرضِ سراسری.
     * (mirror of getDefaultDesignerFor() در PHP)
     */
    function ecDoctorBranchDefaultDesigner(){
        var docEl = document.querySelector('#edit-case-form [name="doctor_id"], #ec-doctor-id');
        var docId = docEl ? String(docEl.value || '') : '';
        if (!docId) docId = String(<?= (int) ($case['doctor_id'] ?? 0) ?>);
        var caseBranch = <?= (int) ($case['branch_id'] ?? 0) ?>;
        return Number(DOC_DEFAULT_DESIGNER[docId] || BRANCH_DEFAULT_DESIGNER[caseBranch] || DEFAULT_DESIGNER_ID || 0) || 0;
    }
    function ecServiceDefaultDesignFee(){
        var svcEl = ecServiceEl();
        var sid = svcEl ? String(svcEl.value || '') : '';
        if (!sid) return null;
        return (SVC_DEFAULT_DESIGN_FEE[sid] === undefined) ? null : parseFloat(SVC_DEFAULT_DESIGN_FEE[sid]);
    }
    function ecReloadDesignFee(){
        if (!ecDesignFeeEl) return;
        if (!ecServiceRequiresDesign()) { ecDesignFeeEl.value = 0; ecSetNote(ecDesignFeeNoteEl, ''); return; }
        var designerId = ecDesignerEl ? ecDesignerEl.value : '';
        var svcEl = ecServiceEl();
        var serviceId = svcEl ? svcEl.value : '';
        if (!serviceId) { ecSetNote(ecDesignFeeNoteEl, ''); return; }
        // طراح انتخاب نشده → فقط پیش‌فرضِ خدمت قابل استفاده است.
        if (!designerId) {
            var def0 = ecServiceDefaultDesignFee();
            if (def0 !== null) { ecDesignFeeEl.value = Math.round(def0); ecSetNote(ecDesignFeeNoteEl, 'از «فی طراحی پیش‌فرضِ خدمت» استفاده شد (طراحی انتخاب نشده است).'); }
            else { ecDesignFeeEl.value = 0; ecSetNote(ecDesignFeeNoteEl, ''); }
            return;
        }
        fetch('get_price.php?doctor_id=' + encodeURIComponent(designerId) + '&service_id=' + encodeURIComponent(serviceId) + '&price_type=design_fee', { headers: { 'Accept': 'application/json' } })
            .then(function(r){ return r.json(); })
            .then(function(resp){
                var fee = (resp && resp.price !== null && resp.price !== undefined) ? parseFloat(resp.price) : null;
                // فالبک: در نبودِ نرخ اختصاصی، پیش‌فرضِ خدمت
                if (isNaN(fee) || fee === null) fee = ecServiceDefaultDesignFee();
                if (fee === null) {
                    ecSetNote(ecDesignFeeNoteEl, '⚠️ برای این طراح و خدمت نرخی ثبت نشده است؛ فی طراحی ۰ می‌ماند. مبلغ درست را دستی وارد کنید، یا «فی طراحی پیش‌فرض» این خدمت را در قیمت‌ها تعیین کنید.');
                    return;
                }
                ecDesignFeeEl.value = Math.round(fee);
                ecSetNote(ecDesignFeeNoteEl, '');
            })
            .catch(function(){});
    }
    var ecServiceField = ecServiceEl();
    if (ecServiceField) ecServiceField.addEventListener('change', function(){ ecApplyServiceDesignDefault(true); ecReloadDesignFee(); ecUpdateQuantity(); });
    if (ecDesignerEl) ecDesignerEl.addEventListener('change', ecReloadDesignFee);
    ecApplyServiceDesignDefault(false);

    // ── Teeth ↔ location ↔ quantity auto logic (edit modal) ──
    function ecCountTeeth(v){
        if (!v) return 0;
        var n = 0;
        String(v).split(',').forEach(function(g){ g.split('_').forEach(function(t){ if (String(t).trim()) n++; }); });
        return n;
    }
    function ecUpdateTeethForLocation(){
        var loc = document.querySelector('#edit-case-form [name="location_type"]');
        var picker = document.getElementById('case-teeth-picker');
        if (!picker) return;
        var lv = loc ? loc.value : '';
        if (lv === 'upper' || lv === 'lower' || lv === 'both') {
            // A whole jaw → no individual teeth selectable
            picker.classList.add('is-disabled');
            if (window.CaseTeethPicker) { CaseTeethPicker.reset(); }
        } else {
            picker.classList.remove('is-disabled');
        }
    }
    function ecUpdateQuantity(){
        var loc = document.querySelector('#edit-case-form [name="location_type"]');
        var qty = document.querySelector('#edit-case-form [name="quantity"]');
        if (!qty) return;
        // خدمتِ «تعداد ثابت» (طرح درمان الاینر): همیشه ۱، مستقل از فک/دندان
        if (ecServiceFixedQty()) {
            qty.value = 1;
            qty.readOnly = true;
            qty.style.background = '#f3f4f6';
            return;
        }
        qty.readOnly = false;
        qty.style.background = '';
        var lv = loc ? loc.value : '';
        if (lv === 'both') { qty.value = 2; }
        else if (lv === 'upper' || lv === 'lower') { qty.value = 1; }
        else {
            var v = (window.CaseTeethPicker ? CaseTeethPicker.getValue() : '') || '';
            var n = ecCountTeeth(v);
            qty.value = n > 0 ? n : 1;
        }
    }
    document.addEventListener('change', function(e){
        if (e.target && e.target.name === 'location_type') {
            ecUpdateTeethForLocation();
            ecUpdateQuantity();
        }
    });
    document.addEventListener('click', function(e){
        if (e.target.closest && e.target.closest('#case-teeth-picker .case-tooth-button, #case-teeth-picker .case-bridge-key, #case-teeth-picker .case-teeth-picker__clear')) {
            setTimeout(ecUpdateQuantity, 10);
        }
    });

    // ─── «فی برونسپاری با لابراتوار همکار» در فرم ویرایش (lab_in / lab_out / برونسپاری جانبی) ───
    function ecLabFeeEls(){
        var svcEl = document.querySelector('#edit-case-form [name="service_id"]');
        return {
            group: document.getElementById('ec-lab-fee-group'),
            label: document.getElementById('ec-lab-fee-label'),
            note:  document.getElementById('ec-lab-fee-note'),
            input: document.getElementById('ec-outsourced-rate'),
            type:  String((document.getElementById('ec-case-type') || {}).value || 'doctor'),
            lab:   String((document.getElementById('ec-lab-id') || {}).value || ''),
            svc:   String((svcEl || {}).value || ''),
            sideLab: String((document.querySelector('#edit-case-form [name="outsourced_lab_id"]') || {}).value || ''),
            sideSvc: String((document.querySelector('#edit-case-form [name="outsourced_service_id"]') || {}).value || '')
        };
    }
    function ecUnitPriceEl(){ return document.querySelector('#edit-case-form [name="unit_price"]'); }
    function ecFetchLabOutsourceRate(){
        var e = ecLabFeeEls();
        if (!e.input || e.type !== 'lab_out' || !e.lab || !e.svc) return;
        var xhr = new XMLHttpRequest();
        xhr.open('GET', 'get_outsource_rate.php?lab_id=' + encodeURIComponent(e.lab) + '&service_id=' + encodeURIComponent(e.svc), true);
        xhr.setRequestHeader('X-CSRF-Token', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.onload = function(){
            var resp = null;
            try { resp = JSON.parse(xhr.responseText); } catch(err){}
            if (resp && resp.rate != null) e.input.value = Math.round(Number(resp.rate));
        };
        xhr.send();
    }
    function ecSyncLabFee(opts){
        opts = opts || {};
        var e = ecLabFeeEls();
        if (!e.group || !e.input) return;
        var isLabType = (e.type === 'lab_in' || e.type === 'lab_out');
        var hasSide = !!e.sideLab;
        if (!isLabType && !hasSide) { e.group.style.display = 'none'; return; }
        e.group.style.display = 'block';
        if (isLabType && e.type === 'lab_in') {
            if (e.label) e.label.textContent = 'فی لابراتوار همکار (تومان)';
            if (e.note) e.note.textContent = 'ما از لابراتوار همکار می‌گیریم.';
            var up = ecUnitPriceEl();
            if (up && String(up.value || '') !== '' && !opts.fromFee) e.input.value = up.value;
        } else if (isLabType && e.type === 'lab_out') {
            if (e.label) e.label.textContent = 'فی برونسپاری به لابراتوار (تومان)';
            if (e.note) e.note.textContent = 'ما به لابراتوار همکار می‌پردازیم.';
            if (opts.fetch) ecFetchLabOutsourceRate();
        } else {
            if (e.label) e.label.textContent = 'نرخ برونسپاری جانبی (تومان)';
            if (e.note) e.note.textContent = 'ما به لابراتوار جانبی می‌پردازیم.';
            if (opts.fetch && e.sideLab && e.sideSvc) ecFetchOutsourceRate();
        }
    }
    function toggleLabGroup(fetchRate){
        var typeSel = document.getElementById('ec-case-type');
        var labLabel = document.getElementById('ec-lab-label');
        var labGroup = document.getElementById('ec-lab-group');
        if (!labGroup) return;
        // For doctor-type cases the lab field is not needed.
        if (typeSel && typeSel.value === 'doctor') labGroup.style.display = 'none';
        else labGroup.style.display = '';
        if (labLabel && typeSel){
            if (typeSel.value === 'lab_in') labLabel.textContent = 'لابراتوار همکار (پرداخت‌کننده)';
            else if (typeSel.value === 'lab_out') labLabel.textContent = 'لابراتوار برون‌سپاری (گیرنده کار)';
            else labLabel.textContent = 'لابراتوار';
        }
        ecSyncLabFee({ fetch: !!fetchRate });
    }
    document.addEventListener('change', function(e){
        if (e.target && e.target.id === 'ec-case-type') toggleLabGroup(true);
        if (e.target && (e.target.id === 'ec-lab-id' || e.target.name === 'service_id')) ecSyncLabFee({ fetch: true });
    });
    // هم‌گام‌سازی دوطرفهٔ «فی برونسپاری» و «فی خدمت» برای کیس lab_in
    document.addEventListener('input', function(e){
        if (!e.target) return;
        var typeSel = document.getElementById('ec-case-type');
        var type = typeSel ? typeSel.value : 'doctor';
        if (type !== 'lab_in') return;
        if (e.target.id === 'ec-outsourced-rate') {
            var up = ecUnitPriceEl();
            if (up) up.value = e.target.value;
        } else if (e.target.name === 'unit_price') {
            var f = document.getElementById('ec-outsourced-rate');
            if (f) f.value = e.target.value;
        }
    });

    // Auto-fill the side-outsourcing rate from outsource_rates when lab+service are chosen.
    var ecOsLab = null, ecOsSvc = null;
    function ecFetchOutsourceRate(){
        ecOsLab = document.querySelector('[name="outsourced_lab_id"]');
        ecOsSvc = document.querySelector('[name="outsourced_service_id"]');
        var rateInput = document.getElementById('ec-outsourced-rate');
        if (!ecOsLab || !ecOsSvc || !rateInput) return;
        var lab = ecOsLab.value, svc = ecOsSvc.value;
        if (!lab || !svc) return;
        var xhr = new XMLHttpRequest();
        xhr.open('GET', 'get_outsource_rate.php?lab_id=' + encodeURIComponent(lab) + '&service_id=' + encodeURIComponent(svc), true);
        xhr.setRequestHeader('X-CSRF-Token', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.onload = function(){
            var resp = null;
            try { resp = JSON.parse(xhr.responseText); } catch(e){}
            if (resp && resp.rate != null) {
                rateInput.value = resp.rate;
            } else if (rateInput.value === '' || rateInput.value == null) {
                // No dedicated rate and nothing saved → default to 0 (manually editable).
                rateInput.value = 0;
            }
        };
        xhr.send();
    }
    document.addEventListener('change', function(e){
        if (e.target && (e.target.name === 'outsourced_lab_id' || e.target.name === 'outsourced_service_id')) {
            ecSyncLabFee();
            ecFetchOutsourceRate();
        }
    });

    function openModal(){
        if (!modal) return;
        modal.style.display = 'flex';
        if (msgEl) msgEl.textContent = '';
        if (window.CaseTeethPicker) { CaseTeethPicker.setValue(originalTeeth); }
        toggleLabGroup();
        ecSyncLabFee({});
        ecRestoreShade();
        // «نوع اتصال» و «نوع فیکسچر» به مقدارِ ذخیره‌شدهٔ کیس برگردند (اگر کاربر
        // بدون ذخیره تغییرشان داده بود، نباید روی حالتِ جدید باقی بمانند)
        (function(){
            var svc = ecServiceEl();
            var svcId = svc ? String(svc.value || '') : '';
            if (svcId && SVC_REQUIRES_CONNECTION[svcId]) {
                var c = document.getElementById('ec-connection-type');
                if (c) c.value = <?= json_encode((string) ($case['connection_type'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
            }
            if (svcId && SVC_REQUIRES_FIXTURE[svcId]) {
                var f = document.getElementById('ec-fixture-type');
                if (f) f.value = <?= json_encode((string) (int) ($case['fixture_type_id'] ?? 0)) ?>;
            }
        })();
        ecUpdateTeethForLocation();
        ecUpdateQuantity();
        if (typeof $.fn !== 'undefined' && $.fn.persianDatepicker) {
            try {
                var $rec = $('#ec-received-date');
                // مقدار معتبر «تاریخ دریافت» از سرور (دیتابیس). هنگام هر بار باز شدنِ مودال
                // دوباره اعمال می‌شود تا پلاگین تقویم نتواند آن را به «امروز» تغییر دهد.
                var recOrig = '<?= htmlspecialchars(toJalaliDateFormatted($case['received_date'] ?? ''), ENT_QUOTES) ?>';
                if (!dp) {
                    dp = $rec.persianDatepicker({
                        format: 'YYYY/MM/DD',
                        calendarType: 'persian',
                        initialValue: false,
                        persianDigit: true,
                        autoClose: true
                    });
                }
                if (recOrig) {
                    $rec.val(recOrig);
                }
            } catch(e) {}
        }
    }
    function closeModal(){
        if (modal) modal.style.display = 'none';
        if (window.CaseTeethPicker) { CaseTeethPicker.setValue(originalTeeth); }
        // با بستن فرم، سایهٔ انتخاب‌شده (که ذخیره نشده) باید به مقدار اصلیِ کیس برگردد
        ecRestoreShade();
    }

    if (openBtn) openBtn.addEventListener('click', function(e){ e.preventDefault(); openModal(); });
    // باز کردنِ خودکارِ مودال ویرایش با ?edit=1  (از لیست‌هایی مثل «کیس‌های الاینر»)
    if (openBtn && /[?&]edit=1(?:&|$)/.test(window.location.search)) {
        setTimeout(function(){ try { openBtn.click(); } catch(e) {} }, 150);
    }
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });

    // Toggle the collapsible side-outsourcing section (robust open/close)
    (function(){
        var ecSoOpen = false;
        var ecSoBtn = document.getElementById('ec-side-outsource-toggle');
        var ecSoBody = document.getElementById('ec-side-outsource-body');
        var ecSoCaret = document.querySelector('.ec-side-caret');
        if (ecSoBtn && ecSoBody) ecSoBtn.addEventListener('click', function(e){
            e.preventDefault();
            e.stopPropagation();
            ecSoOpen = !ecSoOpen;
            ecSoBody.style.display = ecSoOpen ? 'block' : 'none';
            if (ecSoCaret) ecSoCaret.textContent = ecSoOpen ? '▴' : '▾';
        });
    })();

    if (form) form.addEventListener('submit', function(e){
        e.preventDefault();
        if (msgEl) { msgEl.textContent = 'در حال ذخیره...'; msgEl.style.color = '#0F172A'; }
        var saveBtn = document.getElementById('edit-case-save');
        if (saveBtn) saveBtn.disabled = true;
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'save_case.php', true);
        xhr.setRequestHeader('X-CSRF-Token', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.onload = function(){
            var resp = null;
            try { resp = JSON.parse(xhr.responseText); } catch(e){}
            if (xhr.status === 200 && resp && resp.success) {
                if (msgEl) { msgEl.textContent = '✅ ذخیره شد. در حال بازنشانی صفحه...'; msgEl.style.color = '#166534'; }
                setTimeout(function(){ location.reload(); }, 500);
            } else {
                var errMsg = 'خطا در ذخیره تغییرات.';
                if (resp && resp.message) errMsg = resp.message;
                else if (resp && resp.error) errMsg = 'خطا: ' + resp.error;
                if (resp && Array.isArray(resp.errors) && resp.errors.length) errMsg += ' — ' + resp.errors.join('؛ ');
                if (resp && Array.isArray(resp.upload_errors) && resp.upload_errors.length) errMsg += ' — ' + resp.upload_errors.join('؛ ');
                if (msgEl) {
                    msgEl.innerHTML = '❌ ' + String(errMsg).replace(/[&<>"']/g, function(c){ return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; });
                    msgEl.style.color = '#b91c1c';
                }
                if (saveBtn) saveBtn.disabled = false;
            }
        };
        xhr.onerror = function(){
            if (msgEl) { msgEl.textContent = 'ارتباط با سرور قطع شد. اتصال اینترنت را بررسی و دوباره «ذخیره» بزنید (این فرم ویرایش است و کیس تکراری نمی‌سازد).'; msgEl.style.color = '#b91c1c'; }
            if (saveBtn) saveBtn.disabled = false;
        };
        var fd = new FormData(form);
        xhr.send(fd);
    });
})();
</script>
<?php endif; ?>

<?php panel_layout_end(); ?>
