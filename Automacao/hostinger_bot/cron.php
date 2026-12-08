<?php
require_once __DIR__ . '/lib.php';

$key = $_GET['key'] ?? '';
if (!hash_equals(CRON_KEY, $key)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
$state = load_state();
$chat_id = $state['chat_id'] ?? null;

if (!$chat_id) {
    echo json_encode([
        'ok' => false,
        'error' => 'No chat_id registered yet. Send /start to the bot on Telegram first.'
    ]);
    exit;
}

$res = send_daily_pill($state, (int)$chat_id);
echo json_encode([
    'ok' => !empty($res['ok']),
    'chat_id' => $chat_id,
    'telegram_response' => $res
]);
