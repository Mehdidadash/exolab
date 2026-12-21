<?php
/**
 * database/fix_payment_allocations.php — اصلاحِ تخصیصِ پرداخت‌ها به فاکتورها
 *
 * 🐞 باگ: در `savePayment()` برای **هر فاکتورِ انتخاب‌شده** کلِ مبلغِ پرداخت در
 * `doctor_payment_invoices.amount_applied` نوشته می‌شد. نتیجه: پرداختِ ۹۵٬۵۰۰٬۰۰۰
 * روی دو فاکتورِ ۸۶ و ۹٬۵ میلیونی، در گزارش‌ها «۱۹۱ میلیون پرداخت‌شده» و بدهیِ
 * ۹۵٬۵۰۰٬۰۰۰ کم‌شده نشان می‌داد (مثال: کلینیک رویال).
 *
 * این اسکریپت برای هر پرداخت، اگر مجموعِ `amount_applied` با مبلغِ خودِ پرداخت
 * نخواند، تخصیص را با همان قاعدهٔ درست بازمحاسبه می‌کند:
 *   فاکتورها به ترتیبِ تاریخ (قدیمی‌تر اول) تا سقفِ مانده سهم می‌گیرند و باقی‌مانده
 *   روی فاکتورِ آخر می‌نشیند (بیش‌پرداخت) — پس جمعِ تخصیص = مبلغِ پرداخت.
 * سپس وضعیتِ پرداختِ فاکتورهای متأثر (paid/unpaid) دوباره محاسبه می‌شود.
 *
 * اجرا:
 *   CLI :  php database/fix_payment_allocations.php            (اصلاح)
 *          php database/fix_payment_allocations.php --dry      (فقط گزارش)
 *   Web :  https://your-host/…/database/fix_payment_allocations.php?key=MIGRATE_KEY
 *
 * ⚠️ تکرارپذیر (idempotent) است؛ اجرای دوباره چیزی را خراب نمی‌کند.
 */
require_once __DIR__ . '/../panel/config.php';
require_once __DIR__ . '/../panel/db.php';

$isCli = (PHP_SAPI === 'cli');
$dry   = $isCli ? in_array('--dry', $argv ?? [], true) : isset($_GET['dry']);

if (!$isCli) {
    $key = (string) (MIGRATE_KEY ?? '');
    if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="fa"><meta charset="utf-8"><body style="font-family:Tahoma;padding:40px;text-align:center;">'
           . '<h3>دسترسی غیرمجاز</h3><p>کلیدِ MIGRATE_KEY را در آدرس بدهید.</p></body></html>';
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="fa"><head><meta charset="utf-8"><title>اصلاح تخصیص پرداخت‌ها</title></head>'
       . '<body style="font-family:monospace;direction:ltr;padding:20px;max-width:900px;margin:auto;">';
}

function fix_out(string $m): void {
    echo $m . (PHP_SAPI === 'cli' ? "\n" : "<br>\n");
}

$sql = "SELECT p.id, p.party_type, p.doctor_id, p.doctor_name, p.amount,
               COALESCE(SUM(dpi.amount_applied), 0) AS applied,
               COUNT(dpi.payment_id) AS n_lines,
               GROUP_CONCAT(dpi.invoice_id ORDER BY dpi.invoice_id) AS invoice_ids
          FROM doctor_payments p
          LEFT JOIN doctor_payment_invoices dpi ON dpi.payment_id = p.id
         GROUP BY p.id, p.party_type, p.doctor_id, p.doctor_name, p.amount
        HAVING ABS(p.amount - applied) > 0.01
         ORDER BY p.id";

$rows = db()->query($sql)->fetchAll();
fix_out('== پرداخت‌هایی که جمعِ تخصیص با مبلغِ پرداخت نمی‌خواند: ' . count($rows) . ' ==');

$fixed = 0;
$affectedInvoices = [];
foreach ($rows as $r) {
    $ids = array_values(array_filter(array_map('intval', explode(',', (string) $r['invoice_ids']))));
    fix_out(sprintf(
        '#%-5s %-7s %-24s مبلغ=%-14s تخصیص=%-14s خطوط=%s%s',
        $r['id'], $r['party_type'], (string) $r['doctor_name'],
        number_format((float) $r['amount']), number_format((float) $r['applied']),
        $r['n_lines'], $ids ? '  [inv ' . implode(',', $ids) . ']' : ''
    ));
    if ($dry) {
        continue;
    }
    // اگر فاکتوری ثبت نشده باشد (پرداختِ بدونِ فاکتور) کاری لازم نیست
    if (empty($ids)) {
        continue;
    }
    allocatePaymentToInvoices((int) $r['id'], (float) $r['amount'], $ids, null);
    foreach ($ids as $iid) {
        $affectedInvoices[$iid] = true;
    }
    $fixed++;
}

if (!$dry && !empty($affectedInvoices)) {
    refreshInvoicePaymentStatuses(array_keys($affectedInvoices));
    fix_out('');
    fix_out('== وضعیتِ فاکتورهای متأثر: ' . count($affectedInvoices) . ' فاکتور بازمحاسبه شد ==');
}

// ── بازمحاسبهٔ وضعیتِ پرداختِ همهٔ فاکتورهای دارای پرداخت ──
// (گاهی وضعیت با مبلغِ تخصیص‌یافته هم‌خوان نیست؛ مثلاً فاکتورِ #۲۸ کاملاً پوشش داده شده
//  ولی status آن «unpaid» مانده بود و در «درآمد تحقق‌یافته» شمرده نمی‌شد.)
if (!$dry) {
    $allIds = db()->query('SELECT DISTINCT invoice_id FROM doctor_payment_invoices')->fetchAll(PDO::FETCH_COLUMN);
    $allIds = array_values(array_filter(array_map('intval', $allIds)));
    if (!empty($allIds)) {
        foreach (array_chunk($allIds, 500) as $chunk) {
            refreshInvoicePaymentStatuses($chunk);
        }
        fix_out('== وضعیتِ پرداختِ ' . count($allIds) . ' فاکتور بازمحاسبه شد ==');
    }
}

fix_out('');
fix_out($dry ? 'DRY-RUN: چیزی تغییر نکرد.' : ('✔ اصلاح شد: ' . $fixed . ' پرداخت.'));
if (!$isCli) {
    echo '</body></html>';
}
