<?php

function backupCollectFiles($source, $localName, &$map)
{
    if (is_file($source)) {
        $map[$localName] = $source;
        return;
    }
    if (!is_dir($source)) {
        return;
    }
    foreach (scandir($source) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        backupCollectFiles($source . '/' . $item, $localName . '/' . $item, $map);
    }
}

function backupCreateArchive(array $sources, $archiveBasePath)
{
    $map = [];
    foreach ($sources as $source) {
        if (file_exists($source)) {
            backupCollectFiles($source, basename($source), $map);
        }
    }
    if (!$map) {
        return null;
    }

    if (class_exists('ZipArchive')) {
        $zipPath = $archiveBasePath . '.zip';
        @unlink($zipPath);
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach ($map as $localName => $filePath) {
                $zip->addFile($filePath, $localName);
            }
            $zip->close();
            if (is_file($zipPath) && filesize($zipPath) > 0) {
                return $zipPath;
            }
            @unlink($zipPath);
        }
    }

    if (isShellExecAvailable()) {
        $zipPath = $archiveBasePath . '.zip';
        @unlink($zipPath);
        $arguments = '';
        foreach ($sources as $source) {
            if (file_exists($source)) {
                $arguments .= ' ' . escapeshellarg($source);
            }
        }
        runShellCommand('zip -r ' . escapeshellarg($zipPath) . $arguments . ' 2>&1');
        if (is_file($zipPath) && filesize($zipPath) > 0) {
            return $zipPath;
        }
        @unlink($zipPath);
    }

    if (class_exists('PharData')) {
        $tarPath = $archiveBasePath . '.tar';
        $gzPath = $tarPath . '.gz';
        @unlink($tarPath);
        @unlink($gzPath);
        try {
            $phar = new PharData($tarPath);
            $phar->buildFromIterator(new ArrayIterator($map));
            $phar->compress(Phar::GZ);
            unset($phar);
            @unlink($tarPath);
            if (is_file($gzPath) && filesize($gzPath) > 0) {
                return $gzPath;
            }
        } catch (Exception $e) {
            error_log('PharData backup failed: ' . $e->getMessage());
            @unlink($tarPath);
            @unlink($gzPath);
        }
    }

    return null;
}

function backupDumpDatabaseWithPdo(PDO $pdo, $targetFile)
{
    $handle = @fopen($targetFile, 'w');
    if (!$handle) {
        error_log('Unable to open backup file for writing: ' . $targetFile);
        return false;
    }

    $write = static function (string $sql) use ($handle): void {
        if (fwrite($handle, $sql) !== strlen($sql)) {
            throw new RuntimeException('Incomplete SQL backup write.');
        }
    };
    $snapshotStarted = false;
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $snapshotStarted = $pdo->beginTransaction();
        if (!$snapshotStarted) {
            throw new RuntimeException('Could not open a consistent backup snapshot.');
        }
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $table) {
            $name = '`' . str_replace('`', '``', $table[0]) . '`';
            $isView = isset($table[1]) && strtoupper($table[1]) === 'VIEW';
            $create = $pdo->query('SHOW CREATE TABLE ' . $name)->fetch(PDO::FETCH_NUM);
            $write('DROP ' . ($isView ? 'VIEW' : 'TABLE') . ' IF EXISTS ' . $name . ";\n" . $create[1] . ";\n\n");
            if ($isView) {
                continue;
            }

            $bufferedQuery = \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY;
            $previousBuffering = $pdo->getAttribute($bufferedQuery);
            $pdo->setAttribute($bufferedQuery, false);
            $rows = null;
            try {
                $rows = $pdo->query('SELECT * FROM ' . $name);
                $columns = [];
                $values = [];
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    if ($columns === []) {
                        foreach (array_keys($row) as $column) {
                            $columns[] = '`' . str_replace('`', '``', $column) . '`';
                        }
                        $insert = 'INSERT INTO ' . $name . ' (' . implode(',', $columns) . ") VALUES\n";
                    }
                    $cells = array_map(static fn($cell) => $cell === null ? 'NULL' : $pdo->quote((string) $cell), $row);
                    if (in_array(false, $cells, true)) {
                        throw new RuntimeException('Could not encode a database backup value.');
                    }
                    $values[] = '(' . implode(',', $cells) . ')';
                    if (count($values) === 100) {
                        $write($insert . implode(",\n", $values) . ";\n");
                        $values = [];
                    }
                }
                if ($values !== []) {
                    $write($insert . implode(",\n", $values) . ";\n");
                }
            } finally {
                $rows?->closeCursor();
                $pdo->setAttribute($bufferedQuery, $previousBuffering);
            }
            $write("\n");
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        if (!fflush($handle)) {
            throw new RuntimeException('Could not flush the SQL backup.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($snapshotStarted && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('PDO database backup failed.');
        fclose($handle);
        @unlink($targetFile);
        return false;
    }

    fclose($handle);

    return is_file($targetFile) && filesize($targetFile) > 0;
}

function backupSendEncrypted(string $source, array $recipient, array $message, string $ageBinary): bool
{
    $encrypted = $source . '.age';
    try {
        $command = escapeshellarg($ageBinary) . ' --encrypt ' . implode(' ', array_map('escapeshellarg', $recipient))
            . ' --output ' . escapeshellarg($encrypted)
            . ' -- ' . escapeshellarg($source) . ' 2>&1';
        exec($command, $output, $exitCode);
        if ($exitCode !== 0 || !is_file($encrypted) || !(filesize($encrypted) > 0)) {
            error_log('Mirza backup: age encryption failed; no document was sent.');
            return false;
        }

        $message['document'] = new CURLFile($encrypted, 'application/octet-stream', basename($encrypted));
        $result = telegram('sendDocument', $message);
        return !empty($result['ok']);
    } finally {
        if (is_file($encrypted)) {
            unlink($encrypted);
        }
    }
}
