<?php

function sendGatewayTutorial($chat_id, $settingName)
{
    $data = json_decode((string) config_get('pay', $settingName), true);
    if (!is_array($data)) {
        return;
    }
    if ($data['type'] == "text") {
        sendmessage($chat_id, $data['text'], null, 'HTML');
    } elseif ($data['type'] == "photo") {
        sendphoto($chat_id, $data['photoid'], $data['text']);
    } elseif ($data['type'] == "video") {
        sendvideo($chat_id, $data['videoid'], $data['text']);
    }
}
function pay_user_list(string $name): array
{
    $list = config_get('pay', $name);
    $list = is_string($list) ? json_decode($list, true) : [];
    return is_array($list) ? array_values(array_map('strval', $list)) : [];
}
function pay_user_list_save(string $name, array $list): void
{
    config_set('pay', $name, json_encode(array_values(array_unique(array_map('strval', $list)))));
}
function pay_user_lists_locked(callable $fn): ?bool
{
    global $pdo;
    $got = (int) $pdo->query("SELECT GET_LOCK(CONCAT('mirza_pay_lists_', MD5(DATABASE())), 5)")->fetchColumn();
    if ($got !== 1) {
        return null;
    }
    try {
        config_all('pay', true);
        return $fn();
    } finally {
        $pdo->query("SELECT RELEASE_LOCK(CONCAT('mirza_pay_lists_', MD5(DATABASE())))");
    }
}
function card_autoconfirm_mode(): string
{
    return config_get('pay', 'autoconfirm_mode') === 'whitelist' ? 'whitelist' : 'blacklist';
}
function card_autoconfirm_allowed($userId): bool
{
    $id = (string) $userId;
    if (in_array($id, pay_user_list('Exception_auto_cart'), true)) {
        return false;
    }
    if (card_autoconfirm_mode() === 'whitelist') {
        return in_array($id, pay_user_list('Whitelist_auto_cart'), true);
    }
    return true;
}

function getPaySettingValue($name, $default = null)
{
    foreach (config_all('pay') as $payName => $payValue) {
        if (strcasecmp(trim((string) $payName), trim((string) $name)) === 0) {
            return $payValue;
        }
    }

    return $default;
}
