<?php

const MANAGEMENT_API_PRIVATE_SETTINGS = [
    'api_token', 'api_read_credential_hash', 'api_write_credential_hash',
    'webhook_secret', 'webhook_header_secret',
];

function managementApiCredentialMatches(array $settings, $provided, string $method, string $botToken): bool
{
    if (!is_string($provided) || !in_array($method, ['GET', 'POST'], true)) {
        return false;
    }
    $provided = trim($provided);
    if ($provided === '' || strlen($provided) > 256 || hash_equals($botToken, $provided)) {
        return false;
    }
    $hash = hash('sha256', $provided);
    $write = (string) ($settings['api_write_credential_hash'] ?? '');
    $read = (string) ($settings['api_read_credential_hash'] ?? '');
    $legacy = (string) ($settings['api_token'] ?? '');
    return ($write !== '' && hash_equals($write, $hash))
        || ($method === 'GET' && $read !== '' && hash_equals($read, $hash))
        || ($legacy !== '' && hash_equals($legacy, $provided));
}

function rotateManagementApiCredential(PDO $pdo, string $scope): string
{
    $setting = match ($scope) {
        'read' => 'api_read_credential_hash',
        'write' => 'api_write_credential_hash',
    };
    $token = 'mirza_' . $scope . '_' . bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        config_set('setting', $setting, hash('sha256', $token));
        if ($scope === 'write') {
            config_set('setting', 'api_token', '');
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    return $token;
}

function redactApiLogData($data)
{
    if (!is_array($data)) {
        return $data;
    }
    $private = array_flip(array_merge(MANAGEMENT_API_PRIVATE_SETTINGS, [
        'password_panel', 'secret_code', 'token', 'bot_token', 'password', 'authorization',
        'subscription_token', 'subscription_url', 'checkout_url',
    ]));
    $result = [];
    foreach ($data as $key => $value) {
        if (is_string($key) && isset($private[strtolower($key)])) {
            continue;
        }
        $result[$key] = redactApiLogData($value);
    }
    return $result;
}
