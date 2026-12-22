<?php
if (PHP_SAPI !== 'cli') {
    exit;
}
error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
chdir(dirname(__DIR__, 2));

// Isolate the bot's configuration, Telegram and order lookup from live services.
class ManagePanel {}
function getPaySettingValue($key, $default) { return $GLOBALS['settings'][$key] ?? $default; }
function config_get($scope, $key, $default) { return getPaySettingValue($key, $default); }
function paymentOrder($id) { return ['invoice' => true, 'service' => false]; }
function clearSelectCache($table) {}
function convertPersianNumbersToEnglish($text) {
    return strtr($text, array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), str_split('0123456789')));
}

require 'panels/Api/nodex.php';
require 'panels/BasePanelDriver.php';
require 'panels/PanelRegistry.php';
require 'payment_checkout.php';
require 'admin_digipay.php';

$count = 0;
function check(bool $ok, string $case): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException("Failed: $case");
    }
    ++$count;
}

$manager = new ManagePanel();
$domainhosts = 'example.test';
foreach (['nodex', 'guard', 'solidlayer'] as $type) {
    check(PanelRegistry::driver($type, $manager) instanceof NodeXPanelDriver, "$type driver");
    check(PanelRegistry::supportsExtraVolume($type, $manager), "$type extra volume");
    $token = newNodeXSubscriptionToken(['type' => $type]);
    check(is_string($token) && preg_match('/^[a-f0-9]{32}$/', $token), "$type subscription token");
    check(nodeXSubscriptionUrl(['subscription_token' => $token]) === "https://example.test/sub/nx_$token", "$type link");
}
check(nodeXSubscriptionUrl(['id_invoice' => 42]) === 'https://example.test/sub/42', 'legacy link');
check(newNodeXSubscriptionToken(['type' => 'ovira']) === null, 'Ovira isolation');
check(nodex_service_ids(['inbounds' => '[4,4,0,9]'], []) === [4,9], 'service filtering');
check(nodex_service_ids([], ['proxies' => '{"service_id":5}']) === [5], 'panel fallback');
foreach ([
    'disabled' => ['enabled' => false],
    'active' => [],
    'expired' => ['limit_expire' => 1],
    'limited' => ['limit_usage' => 10, 'total_usage' => 10],
    'on_hold' => ['activated' => false],
] as $status => $data) {
    check(status_nodex($data + ['enabled' => true]) === $status, "NodeX $status");
}
echo "NodeX passed\n";

$settings = [];
check(!digipayCheckoutEnabled(), 'disabled by default');
$settings['digipaycredit_status'] = 'on';
check(!digipayCheckoutEnabled(), 'QR required');
$settings['digipaycredit_qr_file_id'] = 'photo';
check(digipayCheckoutEnabled(), 'enabled with QR');
foreach ([19999, 20000, 1000000, 1000001] as $base) {
    check(digipayCheckoutQuote($base)['eligible'] === in_array($base, [20000, 1000000]), "limit $base");
}
$settings['digipaycredit_fee_percent'] = '2.5';
$quote = digipayCheckoutQuote(20001);
check($quote['fee'] === 501 && $quote['gross'] === 20502, 'fee rounds up');
check(!digipayCheckoutQuote(999999)['eligible'], 'limit includes fee');
check(recordedPaymentAmount(20001, 501, null) === 20502.0, 'legacy receipt amount');
check(normalizedDigiPayReference(' AB-۱۲٣ ') === 'AB-123', 'merchant reference');
check(normalizedDigiPayReference('A B') === null, 'invalid reference');
foreach (['fa', 'en', 'ru', 'zh'] as $lang) {
    $labels = require "lang/$lang.php";
    $strings = $labels['users']['checkout'];
    [$text, $keyboard] = digipayTermsView(['price' => 20001, 'fee_amount' => 501,
        'gross_amount' => 20502, 'id_order' => 'abc'], $strings);
    check(str_contains($text, '20,502'), "$lang gross amount");
    check(str_contains($keyboard, 'digipayaccept_abc') && str_contains($keyboard, 'digipaycancel_abc'), "$lang terms buttons");
}

// SQLite is single-process here. Adapt MySQL syntax without simulating row locks.
class TestDatabase extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace([' FOR UPDATE', 'UNIX_TIMESTAMP()'], ['', '123456'], $query), $options);
    }
}
$db = new TestDatabase('sqlite::memory:');
$db->exec("CREATE TABLE payment_report (id INTEGER PRIMARY KEY, id_order TEXT, Payment_Method TEXT,
    payment_Status TEXT, fulfillment_status TEXT, delivery_updated_at INTEGER, receipt_file_id TEXT,
    receipt_file_unique_id TEXT, price INTEGER, gross_amount INTEGER)");
$db->exec('CREATE TABLE digipay_verified_transaction (merchant_reference TEXT UNIQUE, payment_id INTEGER UNIQUE,
    verified_by TEXT, verified_at INTEGER)');
$db->exec("INSERT INTO payment_report VALUES (1,'abc','DigiPay credit','waiting',NULL,NULL,'a','b',20001,20502)");
$receipt = digiPayReceiptVersion($db->query('SELECT * FROM payment_report')->fetch(PDO::FETCH_ASSOC));
function claim(string $version): string
{
    global $db;
    return claimVerifiedDigiPayPayment($db, 1, $version, 'AB-123', 'reviewer')['status'];
}
$db->exec('UPDATE payment_report SET gross_amount = 30000');
check(claim($receipt) === 'referenceStale' && !$db->inTransaction(), 'changed amount rolls back');
$db->exec("UPDATE payment_report SET gross_amount = 20502, Payment_Method = 'cart to cart'");
check(claim($receipt) === 'referenceStale', 'wrong gateway');
$db->exec("UPDATE payment_report SET Payment_Method = 'DigiPay credit'");
check(claim($receipt) === 'approved', 'valid receipt');
check($db->query("SELECT COUNT(*) FROM payment_report WHERE payment_Status='paid' AND fulfillment_status='queued'")->fetchColumn() == 1, 'queues delivery');
check(claim($receipt) === 'referenceStale', 'repeat approval refused');
check($db->query('SELECT merchant_reference FROM digipay_verified_transaction')->fetchColumn() === 'AB-123', 'reference saved');
echo "DigiPay passed\n$count checks passed\n";
