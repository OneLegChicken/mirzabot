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
require_once 'panel/inc/db.php';
$pdo = new PDO('sqlite::memory:');
$adminnumber = '1';
$pdo->exec('CREATE TABLE admin (id_admin TEXT PRIMARY KEY)');
$pdo->exec("INSERT INTO admin VALUES ('1'), ('2')");
expectControl(!panelRemoveAdmin($pdo, '1', '2'), 'Owner protected');
expectControl(panelRemoveAdmin($pdo, '2', '1'), 'Removal before panel initialization');
panelSchema($pdo);
panelAccessSchema($pdo);
$pdo->exec("INSERT INTO admin VALUES ('2')");
$pdo->exec("INSERT INTO panel_permissions VALUES ('2','records,credit')");
$pdo->exec("INSERT INTO panel_sessions VALUES ('fixture','2',1,1,'')");
$pdo->exec("INSERT INTO panel_factors VALUES ('2','fixture','fixture',1)");
expectControl(panelRemoveAdmin($pdo, '2', '1'), 'Remove delegated administrator');
$pdo->exec("INSERT INTO admin VALUES ('2')");
expectControl(!panelGrants('2') && !panelFactor($pdo, '2'), 'No stale access after re-adding admin');
expectControl(db_count($pdo, 'SELECT COUNT(*) FROM panel_sessions') === 0, 'No stale sessions');
expectControl(db_count($pdo, "SELECT COUNT(*) FROM panel_audit WHERE event_name='admin.remove'") === 1,
    'Preserve removal audit event');
echo "Session, webhook and deployment checks passed\n";
