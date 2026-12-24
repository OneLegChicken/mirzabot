<?php
if (PHP_SAPI !== 'cli') {
    exit;
}

// Load definitions without starting the bot, reading host credentials or running cron.
$root = dirname(__DIR__, 2);
require_once "$root/install/checks.php";
$required = mirza_install_required_files();
foreach (glob("$root/backend/*.php") as $file) {
    if (!isset($required['backend/' . basename($file)])) {
        throw new RuntimeException("Installer missing $file");
    }
    require_once $file;
}
require_once "$root/panels/PanelAccounts.php";
require_once "$root/panels/PanelRenewals.php";
require_once "$root/cronbot/jobs.php";

function expectBackend($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected backend result: ' . var_export($actual, true));
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE config (scope TEXT, name TEXT, value TEXT)');
$insert = $pdo->prepare("INSERT INTO config VALUES ('pay', ?, ?)");
$insert->execute(['autoconfirm_mode', 'whitelist']);
$insert->execute(['Whitelist_auto_cart', '[10,11]']);
$insert->execute(['Exception_auto_cart', '[11]']);
expectBackend(config_get('other', 'autoconfirm_mode', 'unset'), 'unset');
expectBackend(card_autoconfirm_allowed('10'), true);
expectBackend(card_autoconfirm_allowed(11), false);
expectBackend(card_autoconfirm_allowed(12), false);
$pdo->exec("UPDATE config SET value='blacklist' WHERE name='autoconfirm_mode'");
expectBackend(card_autoconfirm_mode(), 'whitelist');
config_all('pay', true);
expectBackend(card_autoconfirm_allowed(12), true);
expectBackend(card_autoconfirm_allowed(11), false);

$pdo->exec('CREATE TABLE invoice (Status TEXT, panel_status TEXT)');
$pdo->exec("INSERT INTO invoice VALUES ('active', NULL), ('active','expired'), ('archivedbyuser','active')");
foreach (['active' => 1, 'renewal' => 1, 'archived' => 1, 'all' => 2] as $filter => $count) {
    $where = customerServiceFilterCondition($filter);
    expectBackend((int) $pdo->query("SELECT COUNT(*) FROM invoice WHERE $where")->fetchColumn(), $count);
}
expectBackend(invoicePanelStatus(['Status' => 'end_of_volume']), 'limited');
expectBackend(invoicePanelStatus(['Status' => 'active', 'panel_status' => 'expired']), 'expired');

$files = [];
backupCollectFiles(__FILE__, 'sample.php', $files);
backupCollectFiles(__DIR__ . '/missing-file', 'absent', $files);
expectBackend($files, ['sample.php' => __FILE__]);
// Only the first ordinary payment claim may queue delivery.
$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn() => 100);
$pdo->exec('CREATE TABLE payment_report (id_order INTEGER, payment_Status TEXT,
    fulfillment_status TEXT, delivery_updated_at INTEGER, Payment_Method TEXT)');
$pdo->exec("INSERT INTO payment_report VALUES (1,'waiting',NULL,NULL,NULL),
    (2,'waiting',NULL,NULL,'DigiPay credit')");
$pdo->exec('ALTER TABLE payment_report ADD receipt_origin TEXT');
expectBackend(claimPaymentPaid(1), true);
expectBackend(claimPaymentPaid(1), false);
expectBackend(claimPaymentPaid(2), false);
expectBackend($pdo->query("SELECT fulfillment_status FROM payment_report WHERE id_order=1")->fetchColumn(), 'queued');
expectBackend(cubepayApplyFee(101, 5), 107);
expectBackend(cubepayApplyFee(1000, 150), 1150);

// Capture the actual wrapper calls without contacting Telegram.
$messages = [];
function isTelegramChatIdEmpty($id) { return empty($id); }
function telegram($method, $data, $token = null) {
    $GLOBALS['messages'][] = [$method, $data];
    return ['ok' => true];
}
expectBackend(sendmessage('', 'ignored', null, 'HTML'), ['ok' => false]);
$text = str_repeat('a', 4095) . '🌍';
expectBackend(sendmessage(10, $text, 'keyboard', 'HTML'), ['ok' => true]);
expectBackend(count($messages), 2);
expectBackend($messages[0][1]['reply_markup'], null);
expectBackend($messages[1][1]['reply_markup'], 'keyboard');
expectBackend($messages[1][1]['text'], '🌍');
expectBackend($messages[0][1]['text'] . $messages[1][1]['text'], $text);

$panel = new class {
    use PanelAccounts;
    use PanelRenewals;
};
$result = $panel->splitWireguardLinks(['type' => 'x-ui_single'], [
    'configs' => ['wireguard://demo', 'other'], 'links' => ['wireguard://demo'],
]);
expectBackend($result['wireguard'], ['wireguard://demo']);
expectBackend($result['configs'], ['other']);
expectBackend($result['links'], []);
expectBackend(absoluteSubscriptionUrl('/sub', 'https://example.invalid/'), 'https://example.invalid/sub');
expectBackend(method_exists($panel, 'extend'), true);

$jobs = array_column(mirza_cron_jobs(), 'schedule', 'job');
$now = new DateTimeImmutable('2026-12-24 05:00:00', new DateTimeZone('Asia/Tehran'));
expectBackend(mirza_cron_is_due($jobs['backupbot'], $now), true);
expectBackend(mirza_cron_is_due($jobs['backupbot'], $now->modify('+1 minute')), false);
expectBackend(mirza_cron_is_due('0 1-7/2 * * 2,4', $now), true);
expectBackend(mirza_cron_is_due('invalid', $now), false);
$slot = tmpfile();
expectBackend(flock($slot, LOCK_EX | LOCK_NB), true);
mirza_cron_release_host_slot($slot);
expectBackend(is_resource($slot), false);

$messages = [];
$user = ['lang'=>'fa'];
cardTelegramMenu('202');
$keys = json_decode($messages[0][1]['reply_markup'],true)['inline_keyboard'];
expectBackend($keys[2][0]['callback_data'],'cr:mode:returning');
expectBackend(str_contains($keys[2][0]['text'],'برای همه به جز خرید اول'),true);
expectBackend($keys[8][0]['callback_data'],'cr:limits');
expectBackend($keys[9][1]['callback_data'],'cr:list:flagged:0');
$policy = cardPolicy();
expectBackend($policy['wallet'],0);
expectBackend(array_map(fn($n)=>cardTier($n,$policy),[0,1,2,3,9,10]),['new','basic','basic','regular','regular','trusted']);
expectBackend(cardKind(['order_type'=>'extend_user']),'renew');
expectBackend(cardKind(['order_type'=>'topup']),'wallet');
expectBackend(cardKind(['order_type'=>'trial']),null);
$parsed = cardParseText("مبلغ: ۱٬۲۳۰٬۰۰۰ ریال\nکد پیگیری: ۱۲۳۴۵۶۷۸\n۱۴۰۵/۰۱/۰۲");
expectBackend($parsed,['amount'=>123000,'date'=>'1405-01-02','last4'=>'5678','ref'=>hash('sha256','bank:12345678')]);
expectBackend(cardParseText('Amount 500 toman 2026-03-04 Ref 123456')['amount'],500);
expectBackend(cardParseText('1234567890123456')['ref'],null);
expectBackend(cardAnalyze('not an image',false),[]);
if (getenv('CHECK_RECEIPT_OCR')==='1') {
    $fixture = imagecreatetruecolor(1200,480);
    imagefill($fixture,0,0,imagecolorallocate($fixture,255,255,255));
    foreach (['Amount 125000 toman','Reference 85642379','2026-12-24'] as $i=>$line) {
        imagettftext($fixture,38,0,60,100+120*$i,0,'/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',$line);
    }
    $ocr = cardParseText(cardLocalText($fixture));
    expectBackend($ocr['amount'],125000);
    expectBackend($ocr['date'],'2026-12-24');
    expectBackend($ocr['last4'],'2379');
    echo "Local receipt OCR passed\n";
}
expectBackend(cardPhotoDistance('aaaaaaaaaaaaaaaa','aaaaaaaaaaaaaaab'),1);
expectBackend(cardPhotoDistance('ffffffffffffffff','ffffffffffffffff'),0);
expectBackend(cardPhotoDistance('0000000000000000','ffffffffffffffff'),64);
expectBackend(cardPhotoDistance('f000000000000000','0000000000000000'),4);
$image = imagecreatetruecolor(180,160);
imagefilledrectangle($image,0,0,85,159,imagecolorallocate($image,255,255,255));
ob_start();
imagejpeg($image);
$sample = ob_get_clean();
expectBackend(strlen(cardAnalyze($sample,false)['hash']),16);
expectBackend(cardAnalyze($sample,false)['hash']===str_repeat('0',16),false);

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE payment_report (id INTEGER, id_user INTEGER, receipt_origin TEXT, receipt_review TEXT,
    Payment_Method TEXT,payment_Status TEXT, receipt_credit INT,receipt_suspended INT,receipt_blocked INT,
    receipt_reversed INT, delivery_invoice_id INT, fulfillment_status TEXT);
    INSERT INTO payment_report VALUES (7,303,'auto','fraud','cart to cart','paid',50,NULL,NULL,NULL,12,'fulfilled');
    CREATE TABLE user (id INTEGER,Balance INTEGER);
    INSERT INTO user VALUES (303,40);
    CREATE TABLE invoice (id_invoice INT,id_user INT,Status TEXT);
    INSERT INTO invoice VALUES (12,303,'active')");
expectBackend(cardReview($pdo,7,'reverse','test'),false);
expectBackend(cardReview($pdo,7,'suspend','test',fn($invoice)=>false),false);
expectBackend(cardReview($pdo,7,'suspend','test',fn($invoice)=>$invoice['id_invoice']===12),true);
expectBackend(cardReview($pdo,7,'suspend','test',fn($invoice)=>true),false);
expectBackend($pdo->query('SELECT Status FROM invoice')->fetchColumn(),'disablebyadmin');

echo "Backend module checks passed\n";
