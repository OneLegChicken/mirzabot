<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') !== 'recipient') {
    exit(1);
}

chdir(__DIR__);
require_once __DIR__ . '/function.php';
require_once __DIR__ . '/backup_support.php';

try {
    echo configuredBackupRecipient();
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException ? $error->getMessage() . PHP_EOL : "Mirza backup setup failed.\n");
    exit(1);
}
