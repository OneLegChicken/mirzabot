<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$panelNonce = base64_encode(random_bytes(18));
$panelHandlers = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'login.php' ? "'none'" : "'unsafe-inline'";
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; "
    . "script-src 'self' 'nonce-$panelNonce'; script-src-attr $panelHandlers; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' data: https://fonts.gstatic.com; img-src 'self' data: blob: https:");
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
header('Cache-Control: no-store, private');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000');
}

if (session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
    ini_set('session.gc_maxlifetime', '1800');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

require __DIR__ . '/../../config.php';
require __DIR__ . '/../../function.php';

date_default_timezone_set('Asia/Tehran');

$panelLanguages = ['fa' => 'فارسی', 'en' => 'English', 'ru' => 'Русский', 'zh' => '中文'];
$panelLang = $_GET['lang'] ?? $_COOKIE['panel_lang'] ?? 'fa';
if (!is_string($panelLang) || !isset($panelLanguages[$panelLang])) {
    $panelLang = 'fa';
}
if (isset($_GET['lang'])) {
    setcookie('panel_lang', $panelLang, ['expires' => time() + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
}
$textbotlang = languagechange(null, $panelLang);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';

require_once __DIR__ . '/security_labels.php';
require_once __DIR__ . '/access_labels.php';
