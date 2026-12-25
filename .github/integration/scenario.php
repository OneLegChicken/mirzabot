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

// Timed card approvals share the production payment, review and delivery transactions.
require_once 'backend/card_telegram.php';
$pdo->exec("INSERT INTO user (id,username) VALUES (303,'newbuyer')");
$policy = ['mode'=>'returning','minutes'=>15,'daily'=>2,'pending'=>1,'minimum'=>1,'maximum'=>1000,'wallet'=>1,'similarity'=>0,'burst'=>10];
verify(!cardSavePolicy($pdo,['regular'=>1]+$policy,'test') && !cardSavePolicy($pdo,['wallet'=>2]+$policy,'test'), 'invalid thresholds and toggles rejected');
verify(!cardSavePolicy($pdo,['daily'=>0]+$policy,'test') && cardSavePolicy($pdo,$policy,'test'), 'validate review settings');
function submitCard($id,$unique) {
    global $pdo;
    cardQuery($pdo,"INSERT INTO payment_report (id,id_user,id_order,price,Payment_Method,payment_Status,order_type)
        VALUES (?,303,?,1000,'cart to cart','Unpaid','topup')",[$id,'card'.$id]);
    verify(saveCustomerPaymentReceipt($pdo,payment($id),'303',null,'photo'.$id,$unique),'save card receipt '.$id);
}
submitCard(50,'first-card');
$now = time()+905;
verify(payment(50)['receipt_origin']==='hold' && !cardAutoClaim($pdo,50,$now,'timer'), 'first purchase held');
$pdo->exec("UPDATE payment_report SET payment_Status='paid', receipt_origin='manual', fulfillment_status='fulfilled' WHERE id=50");
verify(cardVerifiedCount($pdo,'303')===0, 'topup cannot establish trust');
$pdo->exec("UPDATE payment_report SET order_type='buy',delivery_order_amount=1000 WHERE id=50");
verify(cardVerifiedCount($pdo,'303')===1, 'fulfilled manual purchase establishes trust');
submitCard(51,'first-card');
verify(cardDuplicate($pdo,payment(51)), 'same unique photo blocked');
submitCard(52,'second-card');
submitCard(53,'third-card');
submitCard(54,'fourth-card');
$check = payment(52);
foreach (['wallet'=>[0,'category'],'burst'=>[3,'surge'],'basic_cap'=>[999,'tier_cap'],
    'day_amount'=>[999,'day_amount'],'exposure'=>[999,'exposure'],'similarity'=>[1,'unreadable']] as $key=>[$value,$reason]) {
    verify(cardRiskReason($pdo,$check,[$key=>$value]+cardPolicy(),$now)===$reason,'held by '.$key);
}
verify(!cardAutoClaim($pdo,52,time(),'timer'), 'wait for delay');
$pdo->exec('UPDATE payment_report SET fee_amount=1 WHERE id=52');
verify(cardRiskReason($pdo,payment(52),cardPolicy(),$now)==='maximum', 'amount limit includes fee');
$pdo->exec('UPDATE payment_report SET fee_amount=0 WHERE id=52');
verify(cardAutoClaim($pdo,52,$now,'timer') && !cardAutoClaim($pdo,52,$now,'timer'), 'single timed approval');
verify(cardRiskReason($pdo,payment(53),['day_amount'=>1999]+cardPolicy(),$now)==='day_amount', 'daily gross across orders');
verify(cardRiskReason($pdo,payment(53),['exposure'=>1999]+cardPolicy(),$now)==='exposure', 'pending gross across orders');
verify(!cardAutoClaim($pdo,53,$now,'timer') && count(cardQueue($pdo,'pending',0))===1, 'pending cap');
verify(cardReview($pdo,52,'verify','test') && !cardReview($pdo,52,'fraud','test'), 'review is final');
verify(cardRiskReason($pdo,payment(53),['exposure'=>1000]+cardPolicy(),$now)===null, 'verification frees outstanding allowance');
verify(cardAutoClaim($pdo,53,$now,'timer'), 'next approval after review');
preparePaymentDelivery($pdo,53,$textbotlang);
verify((int)payment(53)['receipt_credit']===1000 && in_array('fraud',cardActions(payment(53)),true), 'track actual wallet credit');
verify(cardSavePolicy($pdo,['pending'=>2]+$policy,'test') && cardRiskReason($pdo,payment(54),cardPolicy(),$now)==='daily', 'rolling daily cap');
verify(cardReview($pdo,53,'fraud','test') && cardReview($pdo,53,'reverse','test')
    && !cardReview($pdo,53,'reverse','test') && (int)row('SELECT Balance FROM user WHERE id=303')['Balance']===0, 'reverse only once');
verify(cardSavePolicy($pdo,['mode'=>'all','daily'=>3]+$policy,'test') && !cardAutoClaim($pdo,54,$now,'timer'), 'fraud excludes all modes');
verify(cardReview($pdo,53,'block','test') && row('SELECT User_Status FROM user WHERE id=303')['User_Status']==='block', 'block customer');
verify(row("SELECT COUNT(*) AS n FROM panel_audit WHERE event_name='receipt.reverse'")['n']==1, 'single reversal audit');

verify(cardRestricted($pdo,'303') && count(cardRestrictedList($pdo,0))===1, 'fraud restriction list');
verify(cardSavePolicy($pdo,['mode'=>'all','wallet'=>0,'similarity'=>1,'ocr'=>1]+$policy,'test'), 'separate wallet policy');
$pdo->exec("INSERT INTO user (id,username) VALUES (404,'buyer2')");
function submitScan($id,$kind) {
    global $pdo;
    cardQuery($pdo,"INSERT INTO payment_report (id,id_user,id_order,price,Payment_Method,payment_Status,order_type)
        VALUES (?,404,?,1000,'cart to cart','Unpaid',?)",[$id,'card'.$id,$kind]);
    verify(saveCustomerPaymentReceipt($pdo,payment($id),'404',null,'photo'.$id,'unique'.$id),'save scan '.$id);
}
submitScan(60,'topup');
verify(payment(60)['receipt_origin']==='hold','wallet manual even in Everyone mode');
submitScan(61,'buy');
submitScan(62,'extend_user');
$scan = ['hash'=>'aaaaaaaaaaaaaaaa','ref'=>hash('sha256','bank:123456'),'amount'=>1000,'date'=>date('Y-m-d',$now),'last4'=>'3456'];
verify(!cardStoreScan($pdo,['receipt_file_id'=>'replaced']+payment(61),$scan),'ignore stale scan');
verify(cardStoreScan($pdo,payment(61),$scan),'store current scan');
verify(cardScanReason($pdo,payment(61),cardPolicy(),$now)===null,'valid OCR evidence');
verify(cardScanReason($pdo,['price'=>2000]+payment(61),cardPolicy(),$now)==='mismatch','amount mismatch');
verify(cardStoreScan($pdo,payment(62),['hash'=>'aaaaaaaaaaaaaaab']+$scan),'store second scan');
verify(cardSimilarPhoto($pdo,payment(62),1) && !cardSimilarPhoto($pdo,payment(62),0),'inclusive similarity threshold');
verify(!cardSimilarPhoto($pdo,['receipt_hash'=>'5555555555555555']+payment(62),12),'different receipt not flagged');
verify(cardScanReason($pdo,['receipt_ref'=>null]+payment(62),cardPolicy(),$now)==='similar','near duplicate image');
verify(!cardAutoClaim($pdo,62,$now,'timer',$notice) && $notice==='reference','duplicate reference alerts owner');
verify(!cardAutoClaim($pdo,62,$now,'timer',$secondNotice) && $secondNotice===null,'hold is idempotent');
verify(count(cardQueue($pdo,'flagged',0))===1 && cardRestricted($pdo,'404'),'flagged queue and temporary restriction');
verify(cardActions(payment(62))===[] && !cardReview($pdo,62,'verify','test'),'hold cannot bypass manual approval');
verify(!cardAutoClaim($pdo,61,$now,'timer'),'suspicion prevents another pending approval');
verify(str_contains(cardSummary($pdo,payment(62),cardLabels(false)),'Repeated reference'),'explain alert');

// Exercise row-level promotion locks against MySQL, using two independent sessions.
$pdo->exec("ALTER TABLE invoice ADD time_sell BIGINT DEFAULT 1;
    ALTER TABLE service_other ADD type VARCHAR(32), ADD status VARCHAR(20), ADD price INT, ADD time VARCHAR(30), ADD username TEXT;
    CREATE TABLE cancel_service(id_user INT,username TEXT,status VARCHAR(32))");
$campaign=promoChange($pdo,'202','create',['title'=>'Test','kind'=>'all','percent'=>10,'budget'=>100]);
promoChange($pdo,'202','enable',['campaign'=>$campaign]);
$buyer=['id'=>'101'];
$item=['price_product'=>1000,'code_product'=>'fixture'];
$server=['code_panel'=>'local'];
$quote=promoQuote($pdo,$buyer,$item,$server,'buy');
verify($quote['net']===900,'MySQL promotion preview');
$other=new PDO('mysql:host=127.0.0.1;dbname=mirza_fixture;charset=utf8mb4','fixture','fixture_only');
$other->exec('SET SESSION innodb_lock_wait_timeout=1');
$pdo->beginTransaction();
promoRules($pdo,true);
$blocked=false;
try {
    promoQuote($other,$buyer,$item,$server,'buy',null,'buy:blocked',$quote['token']);
} catch (PDOException $e) {
    $blocked=($e->errorInfo[1]??0)===1205;
} finally {
    $pdo->rollBack();
}
verify($blocked && !$other->inTransaction(),'concurrent budget check serialized');
promoQuote($other,$buyer,$item,$server,'buy',null,'buy:test',$quote['token']);
verify(promoQuote($pdo,$buyer,$item,$server,'buy')['net']===1000,'reserved budget unavailable');
promoFinish($pdo,'buy:test',false);
verify(promoQuote($pdo,$buyer,$item,$server,'buy')['net']===900,'cancelled order restores budget');
