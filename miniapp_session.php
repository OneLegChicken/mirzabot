<?php

const MINIAPP_SESSION_SECONDS = 6 * 3600;

function miniAppSessionExpiration(int $authDate, int $now): int
{
    if ($authDate <= 0 || $authDate > $now + 60 || $authDate + MINIAPP_SESSION_SECONDS <= $now) {
        throw new RuntimeException('Telegram init data has expired or has an invalid date');
    }
    return min($now, $authDate) + MINIAPP_SESSION_SECONDS;
}

function issueMiniAppSession(PDO $pdo, string $userId, int $expiresAt): string
{
    $token = bin2hex(random_bytes(20));
    $statement = $pdo->prepare('UPDATE user SET token = ?, miniapp_token_expires_at = ? WHERE id = ?');
    $statement->execute([hash('sha256', $token), $expiresAt, $userId]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Mini App user is unavailable');
    }
    return $token;
}

function getMiniAppSessionUser(PDO $pdo, string $authorization, int $now): ?array
{
    if (!preg_match('/\ABearer ([a-f0-9]{40})\z/i', trim($authorization), $match)) {
        return null;
    }
    $hash = hash('sha256', $match[1]);
    $statement = $pdo->prepare('SELECT * FROM user WHERE token = ? AND miniapp_token_expires_at > ? LIMIT 1');
    $statement->execute([$hash, $now]);
    $user = $statement->fetch(PDO::FETCH_ASSOC);
    return $user && hash_equals((string) $user['token'], $hash) ? $user : null;
}
