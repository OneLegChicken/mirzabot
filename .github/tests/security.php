<?php
if (PHP_SAPI !== 'cli') exit;
chdir(dirname(__DIR__, 2));
require 'telegram_webhook.php';
require 'panel/inc/auth.php';
require 'install/checks.php';

function expectControl(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
// RFC 6238 Appendix B, SHA-1 at 59 seconds, truncated to six digits.
expectControl(panelOtp('12345678901234567890', 1) === '287082', 'Authenticator compatibility');
session_start();
expectControl(!csrf_check_value(''), 'A session token is required');
$token = csrf_token();
expectControl(strlen($token) === 64 && csrf_check_value($token), 'Valid CSRF token');
foreach ([null, [], false, '', 'wrong'] as $value) {
    expectControl(!csrf_check_value($value), 'Reject invalid CSRF input');
}
$_POST['_csrf'] = $token;
csrf_check_post();
session_destroy();

$post = ['REQUEST_METHOD' => 'POST'];
$key = 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN';
$header = bin2hex(random_bytes(16));
$legacy = bin2hex(random_bytes(16));
expectControl(telegramWebhookRequestAllowed($header, '', $post + [$key => $header], []), 'Current webhook');
expectControl(telegramWebhookRequestAllowed($header, $legacy, $post, ['secret' => $legacy]), 'Legacy migration');
expectControl(!telegramWebhookRequestAllowed($header, '', $post, ['secret' => $legacy]), 'Retired secret');
expectControl(!telegramWebhookRequestAllowed($header, $legacy, [$key => $header], []), 'Require POST');
expectControl(!telegramWebhookRequestAllowed('', '', $post, []), 'Require a configured credential');
foreach (['', 'wrong', []] as $value) {
    expectControl(!telegramWebhookRequestAllowed($header, $legacy, $post + [$key => $value], ['secret' => $legacy]),
        'Explicit header takes precedence');
}
foreach (mirza_install_config_values() as $name => $value) {
    if (in_array($name, ['APIKEY', 'passworddb', 'usernamedb', 'dbname', 'adminnumber'], true)) {
        expectControl(mirza_install_is_placeholder($value), "Expected an unconfigured template for $name");
    }
}
foreach (['.htaccess', 'panel/inc/.htaccess', 'install/state/.htaccess', 'storage/.htaccess'] as $file) {
    expectControl(str_contains(file_get_contents($file), 'Require all denied'), "Missing access controls in $file");
}
echo "Session, webhook and deployment checks passed\n";
