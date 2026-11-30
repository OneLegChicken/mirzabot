<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(__DIR__);
require_once __DIR__ . '/function.php';
require_once __DIR__ . '/backup_support.php';

try {
    if (($argv[1] ?? '') === 'recipient') {
        $recipient = backupEncryptionRecipient();
        if ($recipient !== []) {
            echo implode("\n", $recipient) . "\n";
        }
    } elseif (($argv[1] ?? '') === 'runtime') {
        $work = backupPrivateWorkDir();
        try {
            echo backupAgeExecutable($work) . PHP_EOL;
        } finally {
            rmdir($work);
        }
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException ? $error->getMessage() . PHP_EOL : "Mirza backup setup failed.\n");
    exit(1);
}
