<?php
require_once __DIR__ . '/inc/config.php';
require_auth('owner');
session_write_close();
header('Cache-Control: no-store, private');
header('Cross-Origin-Resource-Policy: same-origin');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$p = $id ? cardViewReceipt($pdo,$id) : null;
if (!$p || empty($p['receipt_file_id'])) {
    http_response_code(404);
    exit;
}

$data = cardPhoto($p['receipt_file_id']);
if ($data === '') {
    http_response_code(502);
    exit;
}
header('Content-Type: image/jpeg');
echo $data;
