<?php
// default, minimum, maximum, Persian label, English label
function cardRiskFields(): array
{
    $max = 2147483647;
    return [
        'buy'=>[1,0,1,'خرید جدید','New purchases'],
        'renew'=>[1,0,1,'تمدید و افزایش حجم یا زمان','Renewals and add-ons'],
        'wallet'=>[0,0,1,'شارژ کیف پول','Wallet deposits'],
        'regular'=>[3,2,10000,'حداقل خرید سطح عادی','Regular from'],
        'trusted'=>[10,3,100000,'حداقل خرید سطح مطمئن','Trusted from'],
        'new_cap'=>[50000,0,$max,'سقف کاربر جدید در حالت همه','New customer cap in Everyone mode'],
        'basic_cap'=>[100000,0,$max,'سقف سطح پایه','Basic cap'],
        'regular_cap'=>[300000,0,$max,'سقف سطح عادی','Regular cap'],
        'trusted_cap'=>[500000,0,$max,'سقف سطح مطمئن','Trusted cap'],
        'day_amount'=>[500000,0,$max,'سقف مبلغ در ۲۴ ساعت','Rolling 24-hour amount'],
        'exposure'=>[300000,0,$max,'سقف مبلغ بررسی‌نشده','Outstanding amount'],
        'burst'=>[5,2,100,'تعداد رسید مشکوک در یک ساعت','Submissions in one hour triggering review'],
        'similarity'=>[1,0,1,'تشخیص تصاویر مشابه','Check similar photos'],
        'distance'=>[4,0,12,'حداکثر تفاوت اثر انگشت تصویر','Image difference in bits'],
        'ocr'=>[0,0,1,'الزام خواندن رسید با OCR محلی','Require local OCR'],
    ];
}

function cardTier(int $count, array $policy): string
{
    if ($count < $policy['minimum']) return 'new';
    if ($count < $policy['regular']) return 'basic';
    return $count < $policy['trusted'] ? 'regular' : 'trusted';
}

function cardKind(array $payment): ?string
{
    return match ($payment['order_type'] ?? '') {
        'buy'=>'buy',
        'extend_user','extra_time_user','extra_user'=>'renew',
        'topup'=>'wallet',
        default=>null,
    };
}

// The buyer row is locked by cardAutoClaim. Include the whole payment, even
// when delivery is still queued and no wallet movement has been recorded.
function cardRiskReason(PDO $db, array $p, array $policy, int $now): ?string
{
    $uid = (string)$p['id_user'];
    $amount = cardAmount($p);
    $kind = cardKind($p);
    if (empty($p['receipt_file_id']) || empty($p['receipt_file_unique_id'])) return 'unreadable';
    if (cardDuplicate($db,$p)) return 'duplicate';
    if ($reason = cardScanReason($db,$p,$policy,$now)) return $reason;
    $submitted = strtotime((string)$p['at_updated']) ?: $now;
    $cutoff = date('Y-m-d H:i:s',$submitted-3600);
    $volume = cardQuery($db,"SELECT COUNT(*) FROM payment_report WHERE id_user=? AND Payment_Method='cart to cart'
        AND receipt_file_id IS NOT NULL AND REPLACE(at_updated,'/','-') BETWEEN ? AND ?",[$uid,$cutoff,date('Y-m-d H:i:s',$submitted)])->fetchColumn();
    if ($volume >= $policy['burst']) return 'surge';
    if (!$kind || !$policy[$kind]) return 'category';
    if ($policy['maximum'] && $amount > $policy['maximum']) return 'maximum';
    $tier = cardTier(cardVerifiedCount($db,$uid),$policy);
    if ($amount > $policy[$tier . '_cap']) return 'tier_cap';
    $history = cardQuery($db,"SELECT price,fee_amount,gross_amount,receipt_auto_at,receipt_review
        FROM payment_report WHERE id_user=? AND receipt_origin='auto'
        AND (receipt_auto_at>? OR receipt_review='pending')",[$uid,$now-86400]);
    $daily = $pending = $spent = $open = 0;
    foreach ($history as $row) {
        if ($row['receipt_auto_at'] > $now-86400) {
            ++$daily;
            $spent += cardAmount($row);
        }
        if ($row['receipt_review'] === 'pending') {
            ++$pending;
            $open += cardAmount($row);
        }
    }
    if ($daily >= $policy['daily']) return 'daily';
    if ($spent + $amount > $policy['day_amount']) return 'day_amount';
    if ($open + $amount > $policy['exposure']) return 'exposure';
    // A previous review can finish during the existing timer grace period.
    return $pending >= $policy['pending'] ? 'pending' : null;
}

function cardRiskLabels(bool $fa): array
{
    $labels = [
        'new'=>['جدید','New'], 'basic'=>['پایه','Basic'], 'regular_tier'=>['عادی','Regular'],
        'trusted_tier'=>['مطمئن','Trusted'], 'restricted'=>['محدود','Restricted'],
        'tier'=>['سطح اعتماد','Trust level'], 'tier_cap'=>['بیش از سقف سطح','Above tier cap'],
        'duplicate'=>['تصویر تکراری','Reused photo'], 'similar'=>['تصویر مشابه','Similar photo'],
        'reference'=>['کد پیگیری تکراری','Repeated reference'], 'mismatch'=>['مبلغ یا تاریخ نامعتبر','Amount or date mismatch'],
        'unreadable'=>['بررسی تصویر ناقص','Image check incomplete'], 'category'=>['نوع سفارش دستی','Manual order type'],
        'surge'=>['ارسال غیرعادی رسید','Unusual receipt volume'],
        'held'=>['بررسی دستی','Manual review'], 'flagged'=>['رسیدهای هشدار‌دار','Flagged receipts'],
        'report'=>['گزارش امنیت پرداخت','Payment security report'],
        'limits'=>['سطوح و سقف‌ها','Trust and limits'], 'on'=>['روشن','On'],
        'checks'=>['کنترل‌های رسید','Receipt controls'],
        'manual_hint'=>['پس از تطبیق بانکی از پیام اصلی رسید در تلگرام تصمیم بگیرید.','Check the bank statement and decide from the original Telegram receipt.'],
        'units'=>['سقف‌ها به تومان و برای هر کاربر است. صفر در سقف سطح، روزانه یا بررسی‌نشده یعنی فقط دستی.','Caps are in tomans per customer. Zero for tier, daily amount or outstanding amount requires manual review.'],
        'switch_hint'=>['۰ خاموش، ۱ روشن. حداقل خرید باید از سطح عادی و سطح عادی از مطمئن کمتر باشد.','0 off, 1 on. Minimum purchases must be below Regular, and Regular below Trusted.'],
        'ocr_note'=>['OCR محلی نیاز به Tesseract دارد. در صورت خطا بررسی دستی الزامی است.','Local OCR needs Tesseract. Missing required checks force manual review.'],
    ];
    $result = array_map(fn($v)=>$v[$fa ? 0 : 1],$labels);
    foreach (cardRiskFields() as $key=>$field) $result[$key] = $field[$fa ? 3 : 4];
    return $result;
}
