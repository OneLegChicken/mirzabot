<?php
if (PHP_SAPI !== 'cli-server') exit;
function reply($data, $code = 200): never
{
    header('Content-Type: application/json');
    http_response_code($code);
    echo json_encode($data);
    exit;
}
if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'fake-key') reply([], 401);
$route = $_SERVER['REQUEST_METHOD'].' '.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input'), true);
$state = '/tmp/subscription.json';
$user = is_file($state) ? json_decode(file_get_contents($state), true) : null;
switch ($route) {
    case 'POST /api/subscriptions':
        file_put_contents('/tmp/creates', 'x', FILE_APPEND);
        if ($user) reply([], 409);
        if ($body['username'] !== 'demo' || $body['services'] !== [7, 9] ||
            $body['telegram_id'] !== '101' || $body['limit_usage'] !== 2147483648 ||
            abs($body['limit_expire'] - time() - 86400) > 60) reply([], 422);
        $user = $body + ['enabled' => true];
        file_put_contents($state, json_encode($user));
        reply([$user], 201);
    case 'GET /api/subscriptions':
        reply(['items' => $user && $_GET['usernames'] === 'demo' ? [$user] : []]);
    case 'GET /api/subscriptions/demo/links':
        if (!$user) reply([], 404);
        reply(['links' => [['link' => 'fixture://one'], ['link' => 'fixture://two']]]);
    case 'POST /api/subscriptions/revoke':
        if (!$user || $body['usernames'] !== ['demo']) reply([], 400);
        if (is_file('/tmp/revoke-failure')) reply(['message' => 'fixture failure'], 503);
        reply(['ok' => true]);
    case 'DELETE /api/subscriptions':
        if (!$user || $body['usernames'] !== ['demo']) reply([], 400);
        unlink($state);
        reply(['ok' => true]);
    default:
        reply([], 404);
}
