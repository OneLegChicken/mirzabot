<?php
if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || glob('/sys/class/net/*') !== ['/sys/class/net/lo']) {
    exit(2);
}
error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
require 'function.php';
require 'panels.php';
require 'admin_digipay.php';
ini_set('error_log', '/dev/stderr');
$pdo = new PDO('mysql:host=127.0.0.1;dbname=mirza_fixture;charset=utf8mb4', 'fixture', 'fixture_only');
$pdo->exec(file_get_contents('schema.sql'));
$textbotlang = require 'lang/en.php';
$setting = config_all('setting');
$domainhosts = 'fixture.invalid';
$ManagePanel = new ManagePanel();
$messages = [];
function isTelegramChatIdEmpty($id) { return empty($id); }
function jdate($format) { return date($format); }
function sendmessage($id, $text, ...$args) {
    global $messages;
    $messages[$id][] = $text;
    return ['result' => ['message_id' => 999]];
}
function verify($ok, $case) {
    if (!$ok) throw new RuntimeException("Failed: $case");
    echo "PASS $case\n";
}
function row($sql) {
    global $pdo;
    return $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
}
function payment($id) {
    return row('SELECT * FROM payment_report WHERE id = '.(int)$id);
}
function review($id) {
    global $pdo, $textbotlang;
    beginDigiPayReview($pdo, payment($id), '202', $textbotlang['Admin']['receiptQueue']);
    $context = row('SELECT Processing_value FROM user WHERE id=202')['Processing_value'];
    $review = json_decode($context, true, flags: JSON_THROW_ON_ERROR);
    verify($review['prompt'] === 999 && $review['payment_id'] === $id, "review context $id");
    clearDigiPayReview($pdo, '202', $context);
    return $review['receipt'];
}

$quote = digipayCheckoutQuote(20001);
verify(digipayCheckoutEnabled() && $quote['eligible'] && $quote['gross'] === 20502, 'QR checkout and fee');
$panel = row('SELECT * FROM marzban_panel');
for ($i = 1; $i <= 3; $i++) {
    $order = bin2hex(random_bytes(10));
    $pdo->prepare("INSERT INTO payment_report (id,id_user,id_order,price,fee_amount,gross_amount,Payment_Method,payment_Status)
        VALUES (?,101,?,20001,?,?,'DigiPay credit','Unpaid')")->execute([$i,$order,$quote['fee'],$quote['gross']]);
    $pdo->prepare("INSERT INTO invoice VALUES (?,NULL,101,'unpaid','demo','local','Sample',20001,NULL,2,1,?)")
        ->execute([$i,newNodeXSubscriptionToken($panel)]);
    verify(linkPaymentToOrder($order, ['id' => 101, 'step' => 'get_step_payment_buy',
        'Processing_value_one' => $i]), "checkout linked to invoice $i");
}
$p = payment(1);
[$terms, $buttons] = digipayTermsView($p, $textbotlang['users']['checkout']);
verify(str_contains($terms, '20,502') && str_contains($buttons, 'digipayaccept_'.$p['id_order']), 'checkout terms');
verify(!claimPaymentPaid($p['id_order']), 'generic approval blocked');
verify(cancelDigiPayCheckout($pdo, 3, '202') === null, 'non-owner cancellation blocked');
verify(cancelDigiPayCheckout($pdo, 3, '101')['step'] === 'get_step_payment_buy'
    && payment(3)['payment_Status'] === 'expire' && row('SELECT id_payment FROM invoice WHERE id_invoice=3')['id_payment'] === null,
    'cancellation unlinks invoice');
verify(!saveCustomerPaymentReceipt($pdo,$p,'202',null,'fake','pic'), 'wrong receipt owner blocked');
verify(saveCustomerPaymentReceipt($pdo,$p,'101',null,'first','pic1'), 'receipt submitted');
$old = review(1);
verify(saveCustomerPaymentReceipt($pdo,$p,'101',null,'replacement','pic2'), 'receipt replaced');
verify(claimVerifiedDigiPayPayment($pdo,1,$old,'TEST-1','202')['status'] === 'referenceStale', 'stale approval rolled back');
$version = review(1);
verify(str_contains($messages[202][0], '20,502'), 'reviewer sees gross amount');
verify(claimVerifiedDigiPayPayment($pdo,1,$version,'TEST-1','202')['status'] === 'approved', 'approved');
verify(payment(1)['fulfillment_status'] === 'queued' && !file_exists('/tmp/creates'), 'queued before provisioning');
verify(saveCustomerPaymentReceipt($pdo,payment(2),'101',null,'different','pic2') && repeatedDigiPayReceipt($pdo,2), 'reused photo detected');
verify(claimVerifiedDigiPayPayment($pdo,2,review(2),'TEST-1','202')['status'] === 'duplicateReference'
    && payment(2)['payment_Status'] === 'waiting' && !$pdo->inTransaction(), 'duplicate reference rolled back');

verify(DirectPayment($p['id_order']), 'production delivery');
$invoice = row('SELECT * FROM invoice WHERE id_invoice=1');
verify($invoice['Status'] === 'active' && payment(1)['fulfillment_status'] === 'fulfilled', 'active invoice');
$url = nodeXSubscriptionUrl($invoice);
verify(str_contains($messages[101][0], $url) && str_contains($messages[101][0], 'fixture://one'), 'buyer receives link and configs');
verify(!DirectPayment($p['id_order'], retry:true) && file_get_contents('/tmp/creates') === 'x'
    && (int)row('SELECT Balance FROM user WHERE id=101')['Balance'] === 0, 'exactly one subscription and no wallet credit');
// The second order requests an existing username. The panel returns HTTP 409.
verify(saveCustomerPaymentReceipt($pdo,payment(2),'101',null,'new','pic3'), 'fresh receipt after duplicate');
verify(claimVerifiedDigiPayPayment($pdo,2,review(2),'TEST-2','202')['status'] === 'approved', 'second order approved');
$second = payment(2)['id_order'];
verify(!DirectPayment($second) && payment(2)['fulfillment_status'] === 'review'
    && payment(2)['delivery_reason'] === 'panel_outcome', 'conflicting creation goes to review');
verify(!DirectPayment($second, retry:true) && file_get_contents('/tmp/creates') === 'xx'
    && row('SELECT Status FROM invoice WHERE id_invoice=2')['Status'] !== 'active', 'no automatic duplicate provisioning');
$service = $ManagePanel->DataUser('local','demo',$invoice);
verify($service['status'] === 'active' && $service['subscription_url'] === $url && $service['data_limit'] === 2147483648, 'read subscription');
touch('/tmp/revoke-failure');
verify($ManagePanel->Revoke_sub('local','demo',$invoice)['status'] === 'Unsuccessful'
    && nodeXSubscriptionUrl(row('SELECT * FROM invoice WHERE id_invoice=1')) === $url, '503 rolls back token');
unlink('/tmp/revoke-failure');
$changed = $ManagePanel->Revoke_sub('local','demo',$invoice);
verify($changed['status'] === 'successful' && $changed['subscription_url'] !== $url
    && $changed['subscription_url'] === nodeXSubscriptionUrl(row('SELECT * FROM invoice WHERE id_invoice=1')), 'rotate token');
verify($ManagePanel->RemoveUser('local','demo')['status'] === 'successful'
    && $ManagePanel->DataUser('local','demo',$invoice)['status'] === 'Unsuccessful', 'remove subscription');
