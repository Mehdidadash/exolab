<?php
// panel\price_form.php

require_once __DIR__ . '/auth.php';
require_admin();
$price = null;
$editing = false;

if (!empty($_GET['id'])) {
    $price = getPrice((int) $_GET['id']);
    if ($price) {
        $editing = true;
    }
}

panel_layout_start($editing ? 'ویرایش قیمت' : 'افزودن قیمت جدید');
?>
<div class="form-card">
    <style>
        .price-form-grid{ display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:14px 18px; align-items:start; }
        .price-form-grid > .form-group{ margin-bottom:0; }
        @media (max-width:720px){ .price-form-grid{ grid-template-columns:1fr; } }
    </style>
    <form method="post" action="save_price.php">
        <?= csrf_field() ?>
        <?php if ($editing): ?>
            <input type="hidden" name="id" value="<?= $price['id'] ?>">
        <?php endif; ?>
        <div class="price-form-grid">
        <div class="form-group">
            <label for="title">عنوان</label>
            <input type="text" id="title" name="title" value="<?= htmlspecialchars($price['title'] ?? '') ?>" required>
        </div>
        <div class="form-group">
            <label for="short_name">نام اختصاری (اختیاری)</label>
            <input type="text" id="short_name" name="short_name" value="<?= htmlspecialchars((string) ($price['short_name'] ?? '')) ?>" maxlength="24" placeholder="ML" style="max-width:180px; font-family:monospace; direction:ltr; text-align:center; font-weight:bold;">
            <small style="display:block; color:#525252; margin-top:4px;">در جدول کیس‌ها و چاپ برچسب به‌جای عنوان کامل استفاده می‌شود (خالی = عنوان کامل). مثال: ML، IM_ML، Ni_Gu</small>
        </div>
        <div class="form-group" style="grid-column:1/-1;">
            <label for="description">توضیحات</label>
            <textarea id="description" name="description" rows="5" required><?= htmlspecialchars($price['description'] ?? '') ?></textarea>
        </div>
        <div class="form-group">
            <label>قواعد قیمت‌گذاری</label>
            <div style="display:flex; gap:14px; flex-wrap:wrap; align-items:center;">
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;">
                    <input type="hidden" name="qty_manual" value="0">
                    <input type="checkbox" name="qty_manual" value="1" style="width:auto;" <?= !empty($price['qty_manual']) ? 'checked' : '' ?>>
                    تعداد دستی (مثل الاینر)
                </label>
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;">
                    واحد پایه
                    <input type="number" name="base_units" min="1" step="1" style="width:80px;" value="<?= max(1, (int) ($price['base_units'] ?? 1)) ?>">
                </label>
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;">
                    هر واحد اضافه
                    <input type="number" name="extra_unit_price" min="0" step="1" style="width:150px;" placeholder="= فی" value="<?= ($price['extra_unit_price'] ?? null) === null ? '' : htmlspecialchars(formatTomanInput($price['extra_unit_price'])) ?>">
                </label>
            </div>
            <small style="display:block; color:#525252; margin-top:6px;">
                قیمت پله‌ای: مبلغ کل = قیمت پایه + (تعداد − واحد پایه) × «هر واحد اضافه» — مثلاً سرجیکال گاید: قیمت ۳٬۵۰۰٬۰۰۰ برای یک دندان + ۲۵۰٬۰۰۰ برای هر دندان اضافه.
            </small>
        </div>
        <div class="form-group">
            <label for="price">قیمت</label>
            <input type="text" id="price" name="price" value="<?= htmlspecialchars(formatTomanInput($price['price'] ?? '')) ?>" required>
        </div>
        <div class="form-group">
            <label for="default_design_fee">فی طراحی پیش‌فرض (تومان)</label>
            <input type="number" id="default_design_fee" name="default_design_fee" min="0" step="1" style="max-width:220px;"
                   value="<?= ($price['default_design_fee'] ?? null) === null || ($price['default_design_fee'] ?? null) === '' ? '' : (int) $price['default_design_fee'] ?>"
                   placeholder="خالی = بدون پیش‌فرض">
            <small style="display:block; color:#525252; margin-top:4px; line-height:1.9;">
                نرخ <b>هر واحد</b> طراحی برای این خدمت (فی، نه جمع کل). اگر برای طراحِ انتخابی
                «نرخ طراحی اختصاصی» ثبت نشده باشد، فی طراحی از این عدد می‌آید.
                خالی بگذارید تا رفتار قبلی حفظ شود (نرخ نامشخص و طراحی ۰).
            </small>
        </div>
        <div class="form-group" style="order:9;">
            <label for="default_designer_id">طراح پیش‌فرض این خدمت</label>
            <select id="default_designer_id" name="default_designer_id">
                <?php $curDefDesigner = ($price['default_designer_id'] ?? null); ?>
                <option value="" <?= ($curDefDesigner === null || $curDefDesigner === '') ? 'selected' : '' ?>>زنجیرهٔ عادی (پزشک → شعبه → پیش‌فرض سراسری)</option>
                <option value="0" <?= ($curDefDesigner !== null && $curDefDesigner !== '' && (int) $curDefDesigner === 0) ? 'selected' : '' ?>>بدون طراح (پیش‌فرض انتخاب نشود)</option>
                <?php foreach (getAllDesigners() as $dOpt): ?>
                    <option value="<?= (int) $dOpt['id'] ?>" <?= ($curDefDesigner !== null && (int) $curDefDesigner === (int) $dOpt['id']) ? 'selected' : '' ?>><?= htmlspecialchars((string) $dOpt['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
            <small style="display:block; color:#525252; margin-top:4px; line-height:1.9;">
                با انتخاب یک طراح، هر کیسِ این خدمت به‌صورت پیش‌فرض به او سپرده می‌شود (حتی اگر پزشک/شعبه طراح پیش‌فرض دیگری داشته باشد).
                با «بدون طراح»، کیس بدون طراحی باز می‌شود تا در صورت نیاز دستی انتخاب شود.
            </small>
        </div>
        <div class="form-group" style="order:7;">
            <label for="category">دسته</label>
            <?php $currentCategory = normalizeServiceCategory($price['category'] ?? ''); ?>
            <select id="category" name="category">
                <?php foreach (serviceCategories() as $catOpt): ?>
                    <option value="<?= htmlspecialchars($catOpt) ?>" <?= $catOpt === $currentCategory ? 'selected' : '' ?>><?= htmlspecialchars($catOpt) ?></option>
                <?php endforeach; ?>
            </select>
            <small style="display:block; color:#525252; margin-top:4px;">
                «دندانپزشکان» برای مطب/کلینیک، «همکاری» برای کارِ لابراتوارهای همکار،
                «مشترک» برای خدماتِ مشترکِ هر دو، «عمومی» برای بقیه.
            </small>
        </div>
        <div class="form-group" style="order:10;">
            <label for="active">فعال</label>
            <select id="active" name="active">
                <option value="1" <?= empty($price['active']) || $price['active'] ? 'selected' : '' ?>>بله</option>
                <option value="0" <?= isset($price['active']) && !$price['active'] ? 'selected' : '' ?>>خیر</option>
            </select>
        </div>
        <div class="form-group" style="order:12;">
            <label for="display_order">ترتیب نمایش (عدد کوچکتر یعنی جلوتر)</label>
            <input type="number" id="display_order" name="display_order" value="<?= isset($price['display_order']) ? (int)$price['display_order'] : 0 ?>">
        </div>
        <div class="form-group" style="order:11;">
            <label for="hide_on_site">نمایش در سایت اصلی (لیست قیمت)</label>
            <select id="hide_on_site" name="hide_on_site">
                <option value="0" <?= empty($price['hide_on_site']) ? 'selected' : '' ?>>نمایش داده شود</option>
                <option value="1" <?= !empty($price['hide_on_site']) ? 'selected' : '' ?>>نمایش داده نشود (فقط داخلی)</option>
            </select>
        </div>
        <div class="form-group" style="order:8;">
            <label>ویژگی‌های خدمت</label>
            <div style="display:flex; gap:16px; flex-wrap:wrap; align-items:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px;">
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;" title="اگر تیک را بردارید، کیسِ این خدمت به‌صورت پیش‌فرض بدون طراح ثبت می‌شود">
                    <input type="hidden" name="design_required" value="0">
                    <input type="checkbox" name="design_required" value="1" style="width:auto;" <?= !isset($price['design_required']) || !empty($price['design_required']) ? 'checked' : '' ?>>
                    نیازمند طراحی
                </label>
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;" title="مثل اباتمنت کره‌ای/اروپایی و فیکسچر ایمپلنت">
                    <input type="hidden" name="requires_scan_body" value="0">
                    <input type="checkbox" name="requires_scan_body" value="1" style="width:auto;" <?= !empty($price['requires_scan_body']) ? 'checked' : '' ?>>
                    🧩 نیازمند انتخاب «نوع اسکن‌بادی»
                </label>
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;" title="فیلد «نوع اتصال» (پیچ‌شونده/چسب‌شونده) در فرم کیس نمایش داده شود">
                    <input type="hidden" name="requires_connection_type" value="0">
                    <input type="checkbox" name="requires_connection_type" value="1" style="width:auto;" <?= !empty($price['requires_connection_type']) ? 'checked' : '' ?>>
                    🔗 نیازمند انتخاب «نحوهٔ اتصال»
                </label>
                <label style="display:flex; align-items:center; gap:6px; font-weight:400;" title="مثل کاستوم اباتمنت کره‌ای و اروپایی">
                    <input type="hidden" name="requires_fixture_type" value="0">
                    <input type="checkbox" name="requires_fixture_type" value="1" style="width:auto;" <?= !empty($price['requires_fixture_type']) ? 'checked' : '' ?>>
                    🔩 نیازمند انتخاب «نوع فیکسچر»
                </label>
            </div>
            <small style="display:block; color:#525252; margin-top:6px; line-height:1.9;">
                با تیکِ «نیازمند انتخاب نحوهٔ اتصال»، فیلد «نوع اتصال» در فرم ثبت و ویرایش کیس نمایش داده می‌شود.
                با تیکِ «نیازمند انتخاب نوع اسکن‌بادی»، در فرم ثبت و ویرایش کیس یک فیلد اضافه باز می‌شود که از بین
                انواع تعریف‌شده در <a href="scan_body_types.php">انواع و کتابخانه اسکن‌بادی</a> یکی انتخاب می‌شود.
                با تیکِ «نیازمند انتخاب نوع فیکسچر» هم فیلدِ «نوع فیکسچر» باز می‌شود
                (<a href="fixture_types.php">انواع فیکسچر</a>). برای خدماتِ دیگری هم که در آینده نیاز داشتند، همین تیک‌ها را بزنید.
                <?php if (isCustomAbutmentService($price ?? null)): ?>
                    <br><b>توجه:</b> چون عنوانِ این خدمت «کاستوم اباتمنت» است، فیلدِ «نوع فیکسچر» در فرم کیس
                    حتی بدونِ این تیک هم نمایش داده می‌شود (قاعدهٔ خودکار برای کاستوم اباتمنت کره‌ای/اروپایی).
                <?php endif; ?>
            </small>
        </div>
        <button type="submit" style="order:13; align-self:end; justify-self:start; margin-top:0;"><?= $editing ? 'بروزرسانی' : 'ذخیره' ?></button>
        </div><!-- /.price-form-grid -->
    </form>
</div>
<?php panel_layout_end();
