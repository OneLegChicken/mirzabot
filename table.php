<?php

require_once __DIR__ . '/db/bootstrap.php';

foreach (['Marzban.php', 'marzneshin.php', 'hiddify.php', 'ibsng.php', 'mikrotik.php', 'mirza_agent.php', 'nexora.php', 'Rebecca.php', 'WGDashboard.php', 'wg_mate.php', 'x-ui_single.php', 'alireza_single.php', 's_ui.php'] as $oldPanelFile) {
    if (is_file(__DIR__ . '/' . $oldPanelFile)) {
        @unlink(__DIR__ . '/' . $oldPanelFile);
    }
}

$setting = config_all('setting');
if (intval($setting['Channel_Report'] ?? 0) != 0) {
    syncReportTopics($setting['Channel_Report'], languagechange());
}

if (!registerMainTelegramWebhook()) {
    http_response_code(502);
    error_log('Telegram rejected webhook registration.');
    exit(1);
}
if (PHP_SAPI === 'cli' && in_array('--agent-webhooks', $argv, true)) {
    $failed = 0;
    foreach (select('botsaz', '*', null, null, 'fetchAll') ?: [] as $bot) {
        if (!registerStoredAgentWebhook($bot)) {
            $failed++;
        }
    }
    if ($failed > 0) {
        fwrite(STDERR, "$failed agent webhook(s) could not be migrated.\n");
        exit(1);
    }
}
