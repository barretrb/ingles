<?php
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
$secret = $_SERVER['HTTP_X_SYNC_SECRET'] ?? '';
if (!hash_equals(SYNC_SECRET, $secret)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload) || !isset($payload['items']) || !is_array($payload['items'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON payload. Expected {"items": [...]}']);
    exit;
}

$state = load_state();
$existing_ids = [];
foreach ($state['items'] as $it) {
    $existing_ids[$it['id']] = true;
}

$today = date('Y-m-d');
$added = 0;
foreach ($payload['items'] as $item) {
    $type = ($item['type'] ?? 'gap') === 'vocab' ? 'vocab' : 'gap';
    $prompt_wrong = trim((string)($item['prompt_wrong'] ?? ''));
    $target_correct = trim((string)($item['target_correct'] ?? ''));
    $note = trim((string)($item['note'] ?? ''));
    $source_date = trim((string)($item['source_date'] ?? $today));

    if ($prompt_wrong === '' || $target_correct === '') {
        continue;
    }

    $id = substr(md5($type . '|' . strtolower($prompt_wrong) . '|' . strtolower($target_correct)), 0, 12);
    if (isset($existing_ids[$id])) {
        continue;
    }

    $state['items'][] = [
        'id' => $id,
        'type' => $type,
        'prompt_wrong' => $prompt_wrong,
        'target_correct' => $target_correct,
        'note' => $note,
        'source_date' => $source_date,
        'reps' => 0,
        'interval_days' => 1,
        'next_review' => $today,
        'mastered' => false
    ];
    $existing_ids[$id] = true;
    $added++;
}

save_state($state);

echo json_encode([
    'ok' => true,
    'added' => $added,
    'total_items' => count($state['items'])
]);
