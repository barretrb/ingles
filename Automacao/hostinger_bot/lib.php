<?php
require_once __DIR__ . '/config.php';
date_default_timezone_set(TIMEZONE);

define('DATA_DIR', __DIR__ . '/data');
define('STATE_FILE', DATA_DIR . '/state.json');

function ensure_data_dir(): void {
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0750, true);
    }
    $htaccess = DATA_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n");
    }
}

function default_state(): array {
    return [
        'chat_id' => null,
        'xp' => 0,
        'streak' => 0,
        'best_streak' => 0,
        'last_answered_date' => null,
        'streak_freezes' => 1,
        'last_freeze_week' => date('o-W'),
        'total_answered' => 0,
        'total_correct' => 0,
        'pending_quiz' => null,
        'last_pill_context' => null,
        'items' => []
    ];
}

function load_state(): array {
    ensure_data_dir();
    if (!file_exists(STATE_FILE)) {
        return default_state();
    }
    $raw = file_get_contents(STATE_FILE);
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return default_state();
    }
    return array_merge(default_state(), $data);
}

function save_state(array $state): bool {
    ensure_data_dir();
    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $fp = fopen(STATE_FILE, 'c+');
    if (!$fp) {
        return false;
    }
    if (flock($fp, LOCK_EX)) {
        ftruncate($fp, 0);
        fwrite($fp, $json);
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return true;
}

function get_level_info(int $xp): array {
    $tiers = [
        [0,    1, 'C1 Challenger'],
        [100,  2, 'Sharp Communicator'],
        [250,  3, 'C1 Strategist'],
        [500,  4, 'C2 Wordsmith'],
        [1000, 5, 'Native-Like Mastery'],
    ];
    $current = $tiers[0];
    $next_xp = 100;
    foreach ($tiers as $idx => $tier) {
        if ($xp >= $tier[0]) {
            $current = $tier;
            $next_xp = $tiers[$idx + 1][0] ?? null;
        }
    }
    return [
        'level' => $current[1],
        'title' => $current[2],
        'next_xp' => $next_xp
    ];
}

function update_streak(array &$state): int {
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $current_week = date('o-W');

    if (($state['last_freeze_week'] ?? '') !== $current_week) {
        $state['streak_freezes'] = 1;
        $state['last_freeze_week'] = $current_week;
    }

    $last = $state['last_answered_date'] ?? null;
    if ($last === $today) {
        return 0; // Already counted today
    }

    if ($last === $yesterday) {
        $state['streak'] = ($state['streak'] ?? 0) + 1;
    } elseif ($last !== null && ($state['streak_freezes'] ?? 0) > 0 && $last === date('Y-m-d', strtotime('-2 days'))) {
        $state['streak_freezes'] -= 1;
        $state['streak'] = ($state['streak'] ?? 0) + 1;
    } else {
        $state['streak'] = 1;
    }

    if ($state['streak'] > ($state['best_streak'] ?? 0)) {
        $state['best_streak'] = $state['streak'];
    }
    $state['last_answered_date'] = $today;
    return $state['streak'] >= 3 ? 5 : 0; // +5 XP streak bonus from day 3+
}

function tg_request(string $method, array $params): array {
    $url = 'https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/' . $method;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($params),
        CURLOPT_TIMEOUT => 15,
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) {
        return ['ok' => false, 'error' => $err];
    }
    return json_decode($res, true) ?: ['ok' => false, 'raw' => $res];
}

function tg_send(int $chat_id, string $text, ?array $reply_markup = null): array {
    $payload = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($reply_markup !== null) {
        $payload['reply_markup'] = $reply_markup;
    }
    return tg_request('sendMessage', $payload);
}

function call_groq(string $system_prompt, string $user_prompt, bool $json_mode = false): ?string {
    $payload = [
        'model' => GROQ_MODEL,
        'messages' => [
            ['role' => 'system', 'content' => $system_prompt],
            ['role' => 'user', 'content' => $user_prompt],
        ],
        'temperature' => 0.4,
    ];
    if ($json_mode) {
        $payload['response_format'] = ['type' => 'json_object'];
    }

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . GROQ_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 25,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($res === false || $code !== 200) {
        return null;
    }
    $data = json_decode($res, true);
    return $data['choices'][0]['message']['content'] ?? null;
}

function pick_due_item(array $state): ?array {
    $today = date('Y-m-d');
    $items = $state['items'] ?? [];
    $due = [];
    $upcoming = [];

    foreach ($items as $item) {
        if (!empty($item['mastered'])) {
            continue;
        }
        if (($item['next_review'] ?? $today) <= $today) {
            $due[] = $item;
        } else {
            $upcoming[] = $item;
        }
    }

    $pool = !empty($due) ? $due : $upcoming;
    if (empty($pool)) {
        return null;
    }

    usort($pool, function ($a, $b) {
        $cmp = strcmp($a['next_review'] ?? '', $b['next_review'] ?? '');
        if ($cmp !== 0) return $cmp;
        return ($a['reps'] ?? 0) <=> ($b['reps'] ?? 0);
    });

    return $pool[0];
}

function generate_pill_and_quiz(?array $item): array {
    $sys = "You are an executive C2 English coach. Everything you write MUST be 100% in natural, crisp English (never use Portuguese). Return ONLY valid JSON with keys: pill_title, pill_body, question, options (array of exactly 4 concise strings), correct_index (0-3), explanation, practice_prompt.";

    if ($item !== null) {
        $type = $item['type'] === 'vocab' ? 'Advanced C1/C2 Vocabulary' : 'Grammar / Natural Phrasing Upgrade';
        $usr = "Create a 60-second daily English pill and a 4-option multiple-choice quiz based on this real item from the student's class:\n"
             . "Type: {$type}\n"
             . "Original / Prompt: {$item['prompt_wrong']}\n"
             . "Target C1/C2 form: {$item['target_correct']}\n"
             . "Note: {$item['note']}\n"
             . "Make the pill sharp and practical (2-3 sentences), and make the 4 quiz options plausible so the student has to think.";
    } else {
        $usr = "The student has mastered all queued class items! Create a fresh, high-impact C1/C2 Business or Everyday Idiom/Collocation daily pill and a 4-option multiple-choice quiz.";
    }

    $raw = call_groq($sys, $usr, true);
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (
            is_array($parsed)
            && !empty($parsed['pill_title'])
            && !empty($parsed['pill_body'])
            && !empty($parsed['question'])
            && isset($parsed['options']) && is_array($parsed['options']) && count($parsed['options']) === 4
            && isset($parsed['correct_index'])
        ) {
            $parsed['correct_index'] = max(0, min(3, (int)$parsed['correct_index']));
            return $parsed;
        }
    }

    // Deterministic fallback if Groq is temporarily unavailable
    if ($item !== null) {
        $target = htmlspecialchars($item['target_correct'], ENT_QUOTES, 'UTF-8');
        if (($item['type'] ?? 'gap') === 'vocab') {
            return [
                'pill_title' => 'C1/C2 Vocabulary Upgrade',
                'pill_body' => "Focus on using <b>{$target}</b> naturally in executive or everyday conversation.",
                'question' => "Which phrase best demonstrates natural C1/C2 usage?",
                'options' => [
                    $item['target_correct'],
                    "It is more better like this",
                    "I did a big mistake about it",
                    "Why do you don't tell me"
                ],
                'correct_index' => 0,
                'explanation' => "<b>{$target}</b> is the accurate C1/C2 expression.",
                'practice_prompt' => "Reply with a text or voice note using: {$item['target_correct']}"
            ];
        }
        $wrong = htmlspecialchars($item['prompt_wrong'], ENT_QUOTES, 'UTF-8');
        return [
            'pill_title' => 'C1/C2 Upgrade Review',
            'pill_body' => "Instead of saying <i>{$wrong}</i>, native speakers naturally say <b>{$target}</b>.",
            'question' => "Which option sounds most natural in C1/C2 English?",
            'options' => [
                $item['target_correct'],
                $item['prompt_wrong'],
                "It is more better like this",
                "I did a big mistake about it"
            ],
            'correct_index' => 0,
            'explanation' => "<b>{$target}</b> is the idiomatic, accurate C1/C2 phrasing.",
            'practice_prompt' => "Reply with one original sentence (text or voice note) using: {$item['target_correct']}"
        ];
    }

    return [
        'pill_title' => 'Executive Phrasing: "At the forefront of"',
        'pill_body' => 'Use <b>at the forefront of [something]</b> to describe leading innovation or being in the most advanced position in a field.',
        'question' => 'Complete the sentence: "Small agile teams are often ___ AI adoption."',
        'options' => [
            'at the forefront of',
            'in the front line to',
            'on the head of',
            'at the top front in'
        ],
        'correct_index' => 0,
        'explanation' => '<b>At the forefront of</b> is the standard C1/C2 collocation.',
        'practice_prompt' => 'Reply with one sentence about your work using "at the forefront of".'
    ];
}

function send_daily_pill(array &$state, int $chat_id): array {
    $item = pick_due_item($state);
    $quiz = generate_pill_and_quiz($item);
    $quiz_id = substr(md5(uniqid((string)mt_rand(), true)), 0, 8);

    $state['pending_quiz'] = [
        'quiz_id' => $quiz_id,
        'item_id' => $item['id'] ?? null,
        'correct_index' => $quiz['correct_index'],
        'explanation' => $quiz['explanation'] ?? '',
        'practice_prompt' => $quiz['practice_prompt'] ?? '',
        'answered' => false,
    ];
    $state['last_pill_context'] = $quiz['pill_title'] . ' — ' . $quiz['pill_body'];
    save_state($state);

    $letters = ['A', 'B', 'C', 'D'];
    $options_text = '';
    $buttons = [];
    foreach ($quiz['options'] as $idx => $opt) {
        $letter = $letters[$idx];
        $options_text .= "<b>{$letter})</b> " . htmlspecialchars($opt, ENT_QUOTES, 'UTF-8') . "\n";
        $buttons[] = [
            'text' => $letter,
            'callback_data' => "quiz:{$quiz_id}:{$idx}"
        ];
    }

    $lvl = get_level_info((int)($state['xp'] ?? 0));
    $streak = (int)($state['streak'] ?? 0);

    $msg = "🧠 <b>Daily English Pill</b> · 🔥 {$streak}d · ⚡ {$state['xp']} XP (Lv.{$lvl['level']})\n\n"
         . "📌 <b>" . htmlspecialchars($quiz['pill_title'], ENT_QUOTES, 'UTF-8') . "</b>\n"
         . $quiz['pill_body'] . "\n\n"
         . "❓ <b>Quick Quiz:</b>\n"
         . htmlspecialchars($quiz['question'], ENT_QUOTES, 'UTF-8') . "\n\n"
         . $options_text;

    $keyboard = ['inline_keyboard' => [$buttons]];
    return tg_send($chat_id, $msg, $keyboard);
}

function evaluate_practice_sentence(string $sentence, ?string $context): array {
    $sys = "You are a concise, encouraging C2 English coach. Reply 100% in English. Evaluate the student's sentence for grammar, naturalness, and C1/C2 register. Return ONLY valid JSON with keys: score (integer 1-10), feedback (max 2 short sentences), polished (a natural C2 version of their sentence).";
    $ctx = $context ?: 'General C1/C2 English practice';
    $usr = "Context: {$ctx}\nStudent's sentence: \"{$sentence}\"";

    $raw = call_groq($sys, $usr, true);
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed) && isset($parsed['score'], $parsed['feedback'], $parsed['polished'])) {
            return $parsed;
        }
    }
    return [
        'score' => 8,
        'feedback' => 'Nice effort! Keep practicing active sentence production.',
        'polished' => $sentence
    ];
}

function transcribe_telegram_voice(string $file_id): ?string {
    $info = tg_request('getFile', ['file_id' => $file_id]);
    if (empty($info['ok']) || empty($info['result']['file_path'])) {
        return null;
    }

    $file_url = 'https://api.telegram.org/file/bot' . TELEGRAM_BOT_TOKEN . '/' . $info['result']['file_path'];
    $ch = curl_init($file_url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $audio_bytes = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($audio_bytes === false || $code !== 200 || strlen($audio_bytes) < 100) {
        return null;
    }

    $tmp = sys_get_temp_dir() . '/tg_voice_' . uniqid('', true) . '.ogg';
    file_put_contents($tmp, $audio_bytes);

    try {
        $ch2 = curl_init('https://api.groq.com/openai/v1/audio/transcriptions');
        $post = [
            'file' => new CURLFile($tmp, 'audio/ogg', 'voice.ogg'),
            'model' => 'whisper-large-v3-turbo',
            'language' => 'en',
            'response_format' => 'json',
        ];
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . GROQ_API_KEY],
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_TIMEOUT => 30,
        ]);
        $res = curl_exec($ch2);
        $w_code = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        curl_close($ch2);

        if ($res === false || $w_code !== 200) {
            return null;
        }
        $data = json_decode($res, true);
        $text = trim((string)($data['text'] ?? ''));
        return $text !== '' ? $text : null;
    } finally {
        if (file_exists($tmp)) {
            @unlink($tmp);
        }
    }
}

function evaluate_voice_note(string $transcript, ?string $context): array {
    $sys = "You are an executive C2 English speaking coach. Reply 100% in English. Evaluate the student's spoken transcript for grammar, natural collocations, and C1/C2 fluency. Ignore minor punctuation artifacts from transcription. Return ONLY valid JSON with keys: score (integer 1-10), feedback (max 2 crisp sentences), key_upgrade (1 short 'instead of X -> say Y' tip, or 'Great phrasing!' if none), polished (a natural C2 spoken version of what they said).";
    $ctx = $context ?: 'Spontaneous C1/C2 speaking practice';
    $usr = "Context: {$ctx}\nSpoken transcript: \"{$transcript}\"";

    $raw = call_groq($sys, $usr, true);
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed) && isset($parsed['score'], $parsed['feedback'], $parsed['polished'])) {
            return $parsed;
        }
    }
    return [
        'score' => 8,
        'feedback' => 'Solid speaking practice! Keep pushing for spontaneous output.',
        'key_upgrade' => 'Keep focusing on natural collocations.',
        'polished' => $transcript
    ];
}

function send_warmup_brief(array $state, int $chat_id): array {
    $items = array_values(array_filter($state['items'] ?? [], function ($it) {
        return empty($it['mastered']);
    }));
    usort($items, function ($a, $b) {
        return strcmp($b['source_date'] ?? '', $a['source_date'] ?? '');
    });
    $top = array_slice($items, 0, 3);

    $lines = "";
    if (!empty($top)) {
        $sys = "You are a C2 English coach. Rewrite these learning items 100% in natural English (NO Portuguese allowed at all). Return ONLY valid JSON with key 'items' (array of objects with 'wrong_or_cue' and 'target', concise strings).";
        $raw = call_groq($sys, json_encode($top, JSON_UNESCAPED_UNICODE), true);
        $parsed = $raw ? json_decode($raw, true) : null;

        if (is_array($parsed) && !empty($parsed['items']) && is_array($parsed['items'])) {
            foreach ($parsed['items'] as $idx => $it) {
                $n = $idx + 1;
                $cue = htmlspecialchars((string)($it['wrong_or_cue'] ?? ''), ENT_QUOTES, 'UTF-8');
                $tgt = htmlspecialchars((string)($it['target'] ?? ''), ENT_QUOTES, 'UTF-8');
                if ($cue !== '' && $tgt !== '') {
                    $lines .= "{$n}. ❌ <i>{$cue}</i> → ✅ <b>{$tgt}</b>\n";
                }
            }
        }

        if ($lines === "") {
            foreach ($top as $idx => $it) {
                $n = $idx + 1;
                $right = htmlspecialchars($it['target_correct'], ENT_QUOTES, 'UTF-8');
                $lines .= "{$n}. ✅ <b>{$right}</b>\n";
            }
        }
    }
    if ($lines === "") {
        $lines = "All queued gaps are mastered! Focus on using natural C1/C2 connectors today.\n";
    }

    $msg = "🔥 <b>Pre-Class 60s Warm-Up</b>\n\n"
         . "<b>3 recent upgrades to keep top-of-mind today:</b>\n"
         . $lines . "\n"
         . "🎙️ <b>Speaking Warm-Up (+25 XP):</b>\n"
         . "Send me a 30–45s voice note summarizing your week or using one of the targets above!";
    return tg_send($chat_id, $msg);
}

function apply_srs_result(array &$state, ?string $item_id, bool $is_correct): ?array {
    if (!$item_id) return null;
    $intervals = [1, 3, 7, 14];
    foreach ($state['items'] as &$item) {
        if (($item['id'] ?? '') === $item_id) {
            if ($is_correct) {
                $item['reps'] = ($item['reps'] ?? 0) + 1;
                $idx = min(count($intervals) - 1, $item['reps'] - 1);
                $days = $intervals[$idx];
                $item['interval_days'] = $days;
                $item['next_review'] = date('Y-m-d', strtotime("+{$days} days"));
                if ($item['reps'] >= 3) {
                    $item['mastered'] = true;
                }
            } else {
                $item['reps'] = 0;
                $item['interval_days'] = 1;
                $item['next_review'] = date('Y-m-d', strtotime('+1 day'));
            }
            return $item;
        }
    }
    return null;
}
