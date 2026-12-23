<?php

function backupRecipientIsValid(string $recipient): bool
{
    $alphabet = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    if (!preg_match('/\Aage1[' . $alphabet . ']{58}\z/', $recipient)) {
        return false;
    }
    // A native age recipient uses Bech32 with 32 bytes and a zero-padded last word.
    $words = array_map(static fn(string $char): int => strpos($alphabet, $char), str_split(substr($recipient, 4)));
    if (($words[51] & 15) !== 0) {
        return false;
    }
    $checksum = 1;
    $generators = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
    foreach (array_merge([3, 3, 3, 0, 1, 7, 5], $words) as $word) {
        $head = $checksum >> 25;
        $checksum = (($checksum & 0x1ffffff) << 5) ^ $word;
        foreach ($generators as $bit => $generator) {
            if (($head >> $bit) & 1) {
                $checksum ^= $generator;
            }
        }
    }
    return $checksum === 1;
}

function configuredBackupRecipient(): string
{
    $recipient = (string) config_get('backup', 'age_recipient', '');
    return backupRecipientIsValid($recipient) ? $recipient : '';
}

function backupEncryptionRecipient(): array
{
    $recipient = configuredBackupRecipient();
    if ($recipient !== '') {
        return ['--recipient', $recipient];
    }
    $file = defined('MIRZA_BACKUP_RECIPIENT_FILE')
        ? MIRZA_BACKUP_RECIPIENT_FILE
        : (getenv('MIRZA_BACKUP_RECIPIENT_FILE') ?: '/etc/mirzabot/backup-recipients.txt');
    return is_file($file) && is_readable($file) ? ['--recipients-file', $file] : [];
}

// Status is advisory. A failure to persist it must never block the backup.
function recordBackupDelivery(string $state): void
{
    try {
        config_set('backup', 'delivery', ['state' => $state, 'time' => time()]);
    } catch (Throwable $e) {
        error_log('Mirza backup: could not record delivery status.');
    }
}

function backupOutsideWebRoot(string $path): bool
{
    foreach ([__DIR__, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
        $realRoot = $root === '' ? false : realpath($root);
        if ($realRoot !== false && str_starts_with($path . DIRECTORY_SEPARATOR, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return false;
        }
    }
    return true;
}

function backupPrivateWorkDir(): string
{
    $root = realpath(sys_get_temp_dir());
    if ($root === false || !backupOutsideWebRoot($root)) {
        throw new RuntimeException('Mirza backup: a private temporary directory outside the web root is required.');
    }
    $dir = $root . DIRECTORY_SEPARATOR . 'mirza-backup-' . bin2hex(random_bytes(12));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('Mirza backup: could not create a private temporary directory.');
    }
    return $dir;
}

function backupDownloadAge(string $url, string $path, string $sha256): void
{
    $output = fopen($path, 'wb');
    if ($output === false) {
        throw new RuntimeException('Mirza backup: could not open the age download file.');
    }
    try {
        $curl = curl_init($url);
        $protocols = defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'https', CURLOPT_REDIR_PROTOCOLS_STR => 'https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS];
        curl_setopt_array($curl, $protocols + [
            CURLOPT_FILE => $output,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_MAXFILESIZE => 20 * 1024 * 1024,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_FAILONERROR => true,
        ]);
        $success = curl_exec($curl) === true;
    } finally {
        fclose($output);
    }
    if (!$success || !hash_equals($sha256, (string) hash_file('sha256', $path))) {
        throw new RuntimeException('Mirza backup: could not download and verify age.');
    }
}

function backupAgeExecutable(string $workDir): string
{
    if (!isExecAvailable()) {
        throw new RuntimeException('Mirza backup: this host must allow PHP to run the encryption program.');
    }
    exec('command -v age 2>/dev/null', $installed, $status);
    if ($status === 0 && is_file($installed[0] ?? '') && is_executable($installed[0])) {
        return $installed[0];
    }
    $platform = PHP_OS_FAMILY === 'Linux' ? strtolower(php_uname('m')) : '';
    [$arch, $archiveHash, $binaryHash] = match ($platform) {
        'x86_64' => ['amd64', 'cbe24006683f8eb669266162894b9a522a1af52f2665fbc63a4bb032ed26ac10',
            'eb7dd1b518f0a307c99cd97782623c5321da049154b04acd2d98d21aa7bc9b2c'],
        'aarch64', 'arm64' => ['arm64', '6b8dc4333c53a5a57c9e5834e3a48f92605d7154014cd07269ff3327db5d37f4',
            '41b072352f4561018949623c674d16ef704019b9108a9bbdbd21292efec94f'],
        default => throw new RuntimeException('Mirza backup: automatic age setup requires Linux x86-64 or ARM64.'),
    };
    $owner = fileowner($workDir);
    $home = realpath(getenv('HOME') ?: '');
    $root = $home !== false && backupOutsideWebRoot($home) && is_writable($home) ? $home : dirname($workDir);
    $cache = $root . '/.mirza-age-' . substr(hash('sha256', __DIR__ . ':' . $owner), 0, 20);
    if (!is_dir($cache)) {
        @mkdir($cache, 0700);
    }
    if ($owner === false || is_link($cache) || !is_dir($cache) || fileowner($cache) !== $owner || (fileperms($cache) & 0077) !== 0) {
        throw new RuntimeException('Mirza backup: the age cache is not private.');
    }
    $binary = "$cache/age-$arch";
    if (!is_link($binary) && is_file($binary) && is_executable($binary)
        && hash_equals($binaryHash, (string) hash_file('sha256', $binary))) {
        return $binary;
    }

    $version = 'v1.3.2';
    $archiveFile = "$workDir/age-release.tar.gz";
    $candidate = tempnam($cache, '.stage-');
    if ($candidate === false) {
        throw new RuntimeException('Mirza backup: could not prepare the age runtime.');
    }
    try {
        backupDownloadAge("https://github.com/FiloSottile/age/releases/download/$version/age-$version-linux-$arch.tar.gz", $archiveFile, $archiveHash);
        $archive = new PharData($archiveFile);
        $contents = $archive['age/age']->getContent();
        if (file_put_contents($candidate, $contents) !== strlen($contents)) {
            throw new RuntimeException('Mirza backup: could not extract the verified age program.');
        }
        if (!hash_equals($binaryHash, (string) hash_file('sha256', $candidate))
            || !chmod($candidate, 0700) || !rename($candidate, $binary)) {
            throw new RuntimeException('Mirza backup: could not verify and install the age program.');
        }
        return $binary;
    } finally {
        if (is_file($candidate)) {
            unlink($candidate);
        }
        if (is_file($archiveFile)) {
            unlink($archiveFile);
        }
    }
}
