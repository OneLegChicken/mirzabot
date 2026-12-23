<?php
chdir(__DIR__);
require_once '../config.php';
require_once '../function.php';
require_once __DIR__ . '/../backup_support.php';
require_once __DIR__ . '/../backend/backup_artifacts.php';
$textbotlang = languagechange();
require_once '../botapi.php';

$reportbackup = config_get('topic', "backupfile");
$setting = config_all('setting');
if (isTelegramChatIdEmpty($setting['Channel_Report'] ?? '')) {
    recordBackupDelivery('missingChat');
    return;
}

$backupRecipient = backupEncryptionRecipient();
if ($backupRecipient === []) {
    recordBackupDelivery('missingKey');
    throw new RuntimeException('Mirza backup: save a recovery recipient in the web panel under Settings → Backups.');
}
$delivery = 'failed';
register_shutdown_function(static function () use (&$delivery) {
    recordBackupDelivery($delivery);
});
$backupWorkDir = backupPrivateWorkDir();

$backupTarget = ['chat_id' => $setting['Channel_Report'], 'message_thread_id' => $reportbackup];
$backupStamp = date('Y-m-d_H-i-s');
$backupFailed = false;
try {
    $ageBinary = backupAgeExecutable($backupWorkDir);
    $botlist = select("botsaz", "*", null, null, "fetchAll");
    foreach ($botlist ?: [] as $bot) {
        $botFolder = dirname(__DIR__) . '/vpnbot/' . $bot['id_user'] . $bot['username'];
        $archive = backupCreateArchive([
            $botFolder . '/data',
            $botFolder . '/product.json',
            $botFolder . '/product_name.json',
        ], $backupWorkDir . '/agent_' . $bot['username'] . '_' . $backupStamp);
        if ($archive === null) {
            continue;
        }
        try {
            if (!backupSendEncrypted($archive, $backupRecipient, $backupTarget + ['caption' => "Encrypted agent backup for @{$bot['username']}"], $ageBinary)) {
                $backupFailed = true;
            }
        } finally {
            unlink($archive);
        }
    }

    $backupFile = $backupWorkDir . '/mirza_backup_' . $backupStamp . '.sql';
    exec('command -v mariadb-dump 2>/dev/null', $backupMariaDumpPath, $backupMariaDumpStatus);
    $dumpClient = $backupMariaDumpStatus === 0 ? 'mariadb-dump' : 'mysqldump';
    $command = $dumpClient . ' -h ' . escapeshellarg($dbhost ?: 'localhost')
        . ' -u ' . escapeshellarg($usernamedb)
        . ' -p' . escapeshellarg($passworddb)
        . ' --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 --hex-blob ' . escapeshellarg($dbname)
        . ' > ' . escapeshellarg($backupFile) . ' 2>/dev/null';
    $output = [];
    exec($command, $output, $backupDumpStatus);
    $isDumped = $backupDumpStatus === 0 && is_file($backupFile) && filesize($backupFile) > 0;
    if (!$isDumped) {
        $isDumped = backupDumpDatabaseWithPdo($pdo, $backupFile);
    }

    if (!$isDumped || !backupSendEncrypted($backupFile, $backupRecipient, $backupTarget + ['caption' => $textbotlang['Admin']['report']['backupCaption']], $ageBinary)) {
        $backupFailed = true;
    } else {
        $delivery = $backupFailed ? 'partial' : 'delivered';
    }
} finally {
    foreach (glob($backupWorkDir . '/*') ?: [] as $backupArtifact) {
        unlink($backupArtifact);
    }
    rmdir($backupWorkDir);
}

if ($backupFailed) {
    telegram('sendmessage', $backupTarget + ['text' => $textbotlang['keyboard']['backupError']]);
    throw new RuntimeException('Mirza backup: one or more encrypted backups could not be created or delivered.');
}
