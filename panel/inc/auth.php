<?php
require_once __DIR__ . '/security.php';

require_once __DIR__ . '/access.php';

function require_auth(string $permission = 'owner'): void
{
    global $pdo;
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['admin_user']) || !isset($_SESSION['panel_owner'])) panelEnd();
    $owner = $_SESSION['panel_owner'];
    $admin = db_fetch($pdo, 'SELECT id_admin, password, rule FROM admin WHERE username=? AND id_admin=?',
        [$_SESSION['admin_user'], $owner]);
    if (!$admin || $admin['rule'] !== 'administrator') panelEnd();
    $now = time();
    $session = db_fetch($pdo, 'SELECT issued, seen FROM panel_sessions WHERE sid=? AND owner_id=?',
        [panelSid(), $owner]);
    if (!$session || $session['seen'] <= $now - PANEL_IDLE || $session['issued'] <= $now - PANEL_LIFETIME
        || !hash_equals(panelCredential($admin, panelFactor($pdo, $owner)), $_SESSION['panel_credential'] ?? '')) {
        panelEnd();
    }
    panelAccessSchema($pdo);
    panelRequire($permission);
    db_query($pdo, 'UPDATE panel_sessions SET seen=? WHERE sid=? AND owner_id=?', [$now, panelSid(), $owner]);
}

function csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check_value(mixed $token): bool
{
    $expected = $_SESSION['csrf'] ?? null;
    return is_string($expected) && $expected !== '' && is_string($token)
        && hash_equals($expected, $token);
}

function csrf_check_post(): void
{
    global $textbotlang;
    $token = $_POST['_csrf'] ?? '';
    if (!csrf_check_value($token)) {
        if (isset($_SESSION['panel_owner'])) panelAudit('csrf.post', 'denied');
        http_response_code(403);
        die($textbotlang['panel']['configInvalidRequest']);
    }
}

function csrf_check_get(): void
{
    global $textbotlang;
    $token = $_GET['_csrf'] ?? '';
    if (!csrf_check_value($token)) {
        if (isset($_SESSION['panel_owner'])) panelAudit('csrf.get', 'denied');
        http_response_code(403);
        die($textbotlang['panel']['configInvalidRequest']);
    }
}

function check_login_rate(string $ip): bool
{
    $file = sys_get_temp_dir() . '/panel_login_' . md5($ip);
    $data = @json_decode(@file_get_contents($file) ?: '{}', true) ?: [];
    $now = time();
    $data = array_filter($data, fn($t) => ($now - $t) < 900);
    if (count($data) >= 10)
        return false;
    $data[] = $now;
    @file_put_contents($file, json_encode(array_values($data)), LOCK_EX);
    return true;
}

function clear_login_rate(string $ip): void
{
    @unlink(sys_get_temp_dir() . '/panel_login_' . md5($ip));
}
