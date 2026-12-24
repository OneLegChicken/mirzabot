<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../jdf.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
if ($setting['Bot_Status'] == "botstatusoff")
    return;
$autoconfirm = config_get('pay', "autoconfirmcart");
if ($autoconfirm != "onauto" && cardPolicy()['mode'] === 'off')
    return;
$paymentreports = config_get('topic', "paymentreport");
$textbotlang = languagechange();
require_once dirname(__DIR__) . '/backend/card_telegram.php';
$timecheck = max(1, (int)($setting['timeauto_not_verify'] ?? 15)) * 60;
$policy = cardPolicy();
if ($policy['mode'] !== 'off' && ($policy['similarity'] || $policy['ocr'])) {
    cardScanBatch($pdo,$policy);
}
$stmt = $pdo->prepare("SELECT * FROM payment_report WHERE payment_Status = 'waiting' AND (Payment_Method = 'cart to cart' OR Payment_Method = 'arze digital offline') AND bottype IS NULL");
$stmt->execute();
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if ($row['Payment_Method'] === 'cart to cart') {
        if ($row['receipt_origin'] !== null) continue;
        $alert = null;
        $claimed = cardAutoClaim($pdo, (int)$row['id'], time(), $textbotlang['common']['labels']['autoConfirmedByBot'],$alert);
        if ($alert !== null && $alert !== 'category') cardNotify($pdo,(int)$row['id'],(string)$adminnumber,'',null);
        if (!$claimed) continue;
        try {
            DirectPayment($claimed['id_order'], '../images.jpg');
        } finally {
            cardNotify($pdo, (int)$claimed['id'], (string)$adminnumber, $setting['Channel_Report'] ?? '', $paymentreports);
        }
        continue;
    }
    if ($autoconfirm !== 'onauto' || $row['at_updated'] == null)
        continue;
    $since_start = time() - strtotime($row['at_updated']);
    if ($since_start >= $timecheck + 3600)
        continue;
    if ($since_start <= $timecheck)
        continue;
    $Payment_report = $row;
    if (!card_autoconfirm_allowed($Payment_report['id_user']))
        continue;
    if ($Payment_report['payment_Status'] == "paid") {
        continue;
    }
    $stmtPaid = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid', fulfillment_status = 'queued',
        delivery_updated_at = UNIX_TIMESTAMP(), dec_not_confirmed = ? WHERE id = ? AND payment_Status = 'waiting'
        AND Payment_Method = 'arze digital offline'");
    $stmtPaid->execute([$textbotlang['common']['labels']['autoConfirmedByBot'], $Payment_report['id']]);
    clearSelectCache('payment_report');
    if ($stmtPaid->rowCount() === 0)
        continue;
    if (!DirectPayment($Payment_report['id_order'], "../images.jpg")) {
        continue;
    }
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentAutoConfirm'], $Balance_id['id'], $Payment_report['price'], $Payment_report['Payment_Method']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_reportpayment,
            'parse_mode' => "HTML"
        ]);
    }
}
