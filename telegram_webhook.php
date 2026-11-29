<?php

function telegramWebhookRequestAllowed(string $headerSecret, string $legacySecret, array $server, array $query): bool
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
        return false;
    }
    if (array_key_exists('HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN', $server)) {
        $received = $server['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'];
        return $headerSecret !== '' && is_string($received) && hash_equals($headerSecret, $received);
    }
    $received = $query['secret'] ?? null;
    return $legacySecret !== '' && is_string($received) && hash_equals($legacySecret, $received);
}

function ensureMainWebhookHeaderSecret(PDO $pdo): string
{
    $key = $pdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', 'webhook_header_secret', ?)
        ON DUPLICATE KEY UPDATE value = IF(value IS NULL OR value = '', VALUES(value), value)");
    $key->execute([bin2hex(random_bytes(24))]);
    return (string) $pdo->query("SELECT value FROM config WHERE scope = 'setting' AND name = 'webhook_header_secret'")->fetchColumn();
}

function clearMainLegacyWebhookSecret(PDO $pdo): void
{
    $pdo->exec("UPDATE config SET value = '' WHERE scope = 'setting' AND name = 'webhook_secret' AND value <> ''");
}

function registerMainTelegramWebhook(): bool
{
    global $pdo, $domainhosts;
    $secret = ensureMainWebhookHeaderSecret($pdo);
    if ($secret === '') {
        return false;
    }
    $result = telegram('setWebhook', [
        'url' => "https://$domainhosts/index.php",
        'secret_token' => $secret,
    ]);
    if (empty($result['ok'])) {
        return false;
    }
    clearMainLegacyWebhookSecret($pdo);
    return true;
}

function setAgentWebhook(string $token, string $idUser, string $username, string $secret): array
{
    global $domainhosts;
    return telegram('setWebhook', [
        'url' => "https://$domainhosts/vpnbot/$idUser$username/index.php",
        'secret_token' => $secret,
    ], $token);
}

function registerStoredAgentWebhook(array $bot): bool
{
    global $pdo;
    $id = (string) $bot['id_user'];
    $name = (string) $bot['username'];
    if (!ctype_digit($id) || !preg_match('/\A[A-Za-z0-9_]+\z/', $name)) {
        return false;
    }
    $endpoint = __DIR__ . "/vpnbot/$id$name/index.php";
    if (!is_file($endpoint) || !str_contains((string) file_get_contents($endpoint), 'telegramWebhookRequestAllowed(')) {
        return false;
    }
    $target = $bot['bot_token'];
    $secret = (string) ($bot['webhook_header_secret'] ?? '');
    if ($secret === '') {
        $statement = $pdo->prepare("UPDATE botsaz SET webhook_header_secret = ? WHERE bot_token = ? AND webhook_header_secret = ''");
        $statement->execute([bin2hex(random_bytes(24)), $target]);
        $statement = $pdo->prepare('SELECT webhook_header_secret FROM botsaz WHERE bot_token = ?');
        $statement->execute([$target]);
        $secret = (string) $statement->fetchColumn();
    }
    if ($secret === '' || empty(setAgentWebhook($target, $id, $name, $secret)['ok'])) {
        return false;
    }
    $statement = $pdo->prepare("UPDATE botsaz SET webhook_secret = '' WHERE bot_token = ? AND webhook_header_secret = ?");
    $statement->execute([$target, $secret]);
    clearSelectCache('botsaz');
    return true;
}

// Compatibility for reseller endpoints deployed before header authentication.
function ensureAgentWebhookSecret($bot): array
{
    $secret = (string) ($bot['webhook_secret'] ?? '');
    return ['secret' => $secret !== '' ? $secret : bin2hex(random_bytes(24)), 'created' => false];
}

function webhookSecretMatches($secret): bool
{
    return telegramWebhookRequestAllowed('', (string) $secret, $_SERVER, $_GET);
}
