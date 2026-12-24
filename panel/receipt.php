<?php
require_once __DIR__ . '/inc/config.php';
require_auth('owner');
session_write_close();
header('Cache-Control: no-store, private');
header('Cross-Origin-Resource-Policy: same-origin');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$p = $id ? cardReceipt($pdo,$id) : null;
if (!$p || empty($p['receipt_file_id'])) {
    http_response_code(404);
    exit;
}

// Keep the bot token server-side. Never follow redirects or serve arbitrary files.
function receiptFetch(string $url, int $limit): string
{
    $ch = curl_init($url);
    $bytes = '';
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>12, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$bytes,$limit) {
            if (strlen($bytes)+strlen($part)>$limit) return 0;
            $bytes .= $part;
            return strlen($part);
        },
    ]);
    if (!curl_exec($ch) || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) return '';
    return $bytes;
}
$meta = json_decode(receiptFetch('https://api.telegram.org/bot' . $APIKEY . '/getFile?file_id='
    . rawurlencode($p['receipt_file_id']),65536),true);
$path = $meta['result']['file_path'] ?? '';
if (!preg_match('~^photos/[A-Za-z0-9_-]+\.jpe?g$~iD',$path)) {
    http_response_code(502);
    exit;
}
$data = receiptFetch('https://api.telegram.org/file/bot' . $APIKEY . '/' . $path, 10000000);
if (!str_starts_with($data, "\xff\xd8\xff")) {
    http_response_code(502);
    exit;
}
header('Content-Type: image/jpeg');
echo $data;
