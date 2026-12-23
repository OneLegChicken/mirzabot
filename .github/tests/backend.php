<?php
if (PHP_SAPI !== 'cli') {
    exit;
}

// Load definitions without starting the bot, reading host credentials or running cron.
foreach (['database', 'configuration', 'payment_settings', 'subscriptions', 'backup_artifacts'] as $module) {
    require_once dirname(__DIR__, 2) . "/backend/$module.php";
}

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
echo "Backend module checks passed\n";
