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
        'board_pos' => 0,
        'season' => 1,
        'boss_cleared' => [],
        'daily_chest' => [
            'date' => date('Y-m-d'),
            'quiz_done' => false,
            'voice_done' => false,
            'opened' => false
        ],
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

function call_groq(string $system_prompt, string $user_prompt, bool $json_mode = false, ?string $model_override = null): ?string {
    $payload = [
        'model' => $model_override ?: GROQ_MODEL,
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
    $err = curl_error($ch);
    curl_close($ch);

    if ($res === false || $code !== 200) {
        ensure_data_dir();
        @file_put_contents(
            DATA_DIR . '/groq_error.log',
            date('c') . " HTTP {$code}: " . ($res ?: $err) . "\n",
            FILE_APPEND
        );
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
    $sys = "You are an executive C2 English coach for a Brazilian tech professional. Everything you write MUST be 100% in natural, crisp English (ZERO Portuguese). Return ONLY valid JSON with keys: pill_title, pill_body, question, options (array of exactly 4 concise strings), correct_index (0-3), explanation, practice_prompt.\n\n"
         . "USE ONE OF THESE TWO SPOILER-FREE QUIZ FORMATS:\n"
         . "• FOR GRAMMAR / GAP ITEMS: `pill_title` is the workplace/life scenario ONLY. `pill_body` (max 25 words) MUST ONLY set the 1-line scene (e.g. 'You are debriefing a tough call with your VP. Pick the phrasing a native speaker would actually use.'). NEVER mention the grammar rule, prepositions, endings (-er/-ing), or target words in `pill_title` or `pill_body`—save the teaching rule for `explanation` AFTER they answer! If the source item has two separate fixes (e.g. 'A / B'), pick ONLY ONE fix to test cleanly (never combine both in one sentence). Then `question` asks: 'Which sentence sounds most natural?' and `options` are 4 COMPLETE, realistic sentences (only 1 is natural C1/C2; 3 have subtle Brazilian-English interference errors).\n"
         . "• FOR VOCABULARY ITEMS: `pill_title` names the broad theme ONLY (never the target word or a synonym of the winning sentence). `pill_body` (max 35 words) teaches the word's exact meaning and 1 short example. Then `question` asks: 'Which sentence uses \"[word]\" naturally and accurately?' and `options` are 4 COMPLETE, realistic sentences where ONLY ONE uses the word with the right meaning and collocation. For the 3 wrong sentences, make the word clearly clash in meaning or grammar (e.g. wrong preposition, opposite meaning, or physical object where an abstract plan is needed)—NEVER write a second plausible collocation like 'devise a marketing campaign' alongside 'devise a protocol'.\n\n"
         . "STRICT QA RULES:\n"
         . "1. ZERO JARGON & ZERO COMMA SPLICES: Never use academic terms ('direct object', 'gerund', 'past-tense', 'auxiliary', 'plural noun', 'collocates').\n"
         . "2. ONLY 1 VALID OPTION: Check all 4 complete sentences carefully—ONLY ONE option may be both grammatically AND semantically natural. NEVER mark a valid past-tense sentence (like 'products sprang up overnight') as wrong when the question doesn't specify tense—distractors must fail on clear meaning, preposition, or grammar agreement.\n"
         . "3. REAL ENGLISH ONLY: Never invent fake words. Vary `correct_index` across 0, 1, 2, 3.\n"
         . "4. CONTRASTIVE EXPLANATION (MAX 45 WORDS): Do NOT start with 'Correct: X' (the header already states the letter). Start directly with 1 short line explaining why the answer works, followed by 3 bullet lines separated by \\n (using `•` at the start of each line, max 7 words each) showing why each of the other 3 letters fails.\n"
         . "5. CHANNEL-NEUTRAL CHALLENGE: `practice_prompt` MUST NEVER contain `___` and MUST NEVER say 'Write a sentence' (the user can reply by text OR voice). Start with 'Tell me in 1 sentence...', 'Share a sentence...', or 'Describe...' in a tech/work scenario.";

    if ($item !== null) {
        $type = $item['type'] === 'vocab' ? 'Advanced C1/C2 Vocabulary' : 'Grammar / Natural Phrasing Upgrade';
        $usr = "Create a 45-second mobile English pill and a sharp C1/C2 quiz based on this class item (convert any Portuguese note into an English-only concept):\n"
             . "Type: {$type}\n"
             . "Original / Cue: {$item['prompt_wrong']}\n"
             . "Target C1/C2 form: {$item['target_correct']}\n"
             . "Note: {$item['note']}";
    } else {
        $usr = "The student has mastered all queued class items! Create a fresh, high-impact C1/C2 tech/business collocation pill (under 35 words) and a 4-complete-sentence accuracy quiz.";
    }

    $raw = call_groq($sys, $usr, true);
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed) && !empty($parsed['question'])) {
            // Built-in Red Team QA Gatekeeper pass using fast 20B model
            $qa_sys = "You are a ruthless Red Team English Professor QA. Audit this quiz JSON and FIX any flaw before returning the final JSON with the exact same keys (pill_title, pill_body, question, options, correct_index, explanation, practice_prompt).\n"
                    . "Check and FIX if needed:\n"
                    . "1. PIN-TO-QUIZ CONNECTION & SPOILER CHECK: For VOCABULARY items, `pill_body` MUST explicitly teach and use the exact target word/phrase (NEVER swap it for a synonym like 'popping up' when quizzing 'spring up'). For GRAMMAR items, `pill_body` MUST set the exact same scenario as the 4 options while stripping ALL grammar hints/rules.\n"
                    . "2. UNIQUE WINNER: Are all 4 `options` realistic sentences where ONLY ONE is valid? NEVER reject a valid past-tense sentence (e.g. 'sprang up overnight') when no tense is specified—fix any valid distractor so it clearly fails on meaning, collocation, or agreement.\n"
                    . "3. ZERO JARGON & FORMAT: Remove any grammar jargon and comma splices. Keep pill_body <= 35 words. In `explanation` (max 45 words), do NOT repeat 'Correct: X'; start with 1 short line for the answer + 3 `•` lines separated by \\n for the 3 wrong letters.\n"
                    . "4. NEUTRAL CHALLENGE: Ensure `practice_prompt` has NO `___` and says 'Share 1 sentence...' or 'Tell me...' (never 'Write a sentence').";
            $qa_raw = call_groq($qa_sys, json_encode($parsed, JSON_UNESCAPED_UNICODE), true);
            if ($qa_raw) {
                $qa_parsed = json_decode($qa_raw, true);
                if (
                    is_array($qa_parsed)
                    && !empty($qa_parsed['pill_title'])
                    && !empty($qa_parsed['pill_body'])
                    && !empty($qa_parsed['question'])
                    && isset($qa_parsed['options']) && is_array($qa_parsed['options']) && count($qa_parsed['options']) === 4
                    && isset($qa_parsed['correct_index'])
                ) {
                    $parsed = $qa_parsed;
                }
            }
        }

        $valid_question = !empty($parsed['question'])
            && !(stripos($parsed['question'], 'complete') !== false && strpos($parsed['question'], '___') === false);
        if (
            is_array($parsed)
            && !empty($parsed['pill_title'])
            && !empty($parsed['pill_body'])
            && $valid_question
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
    $sys = "You are a ruthless yet encouraging C2 English coach for a Brazilian tech professional. Reply 100% in plain, natural English (ZERO Portuguese, ZERO grammar jargon like 'intransitive', 'past participle', 'direct object', 'preposition').\n"
         . "Score strictly (1-10): 9-10 = natural C1/C2; 7-8 = clear & mostly accurate (minor polish); 1-6 = grammar/collocation errors or target word misused.\n"
         . "Return ONLY valid JSON with keys:\n"
         . "- score (integer 1-10)\n"
         . "- corrected (the exact natural C2 version of what the student meant)\n"
         . "- why (1-2 crisp plain-English sentences explaining what was wrong and, if they misused the target word from context, 1 short example showing how to use that target word naturally).";
    $ctx = $context ?: 'General C1/C2 English practice';
    $usr = "Context / Target: {$ctx}\nStudent's sentence: \"{$sentence}\"";

    $raw = call_groq($sys, $usr, true);
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed) && isset($parsed['score'], $parsed['corrected'], $parsed['why'])) {
            return $parsed;
        }
    }
    return [
        'score' => 8,
        'corrected' => $sentence,
        'why' => 'Solid effort! Keep practicing natural phrasing.'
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
    $sys = "You are a strict C2 English speaking coach for a Brazilian tech professional. Reply 100% in plain, natural English (ZERO Portuguese, ZERO grammar jargon like 'intransitive', 'past participle', 'transitivity', 'auxiliary'). Ignore minor transcription punctuation.\n"
         . "Score strictly (1-10): 9-10 = natural C1/C2; 7-8 = clear & mostly accurate; 1-6 = broken verb tense, wrong preposition, or target expression misused.\n"
         . "Return ONLY valid JSON with keys:\n"
         . "- score (integer 1-10)\n"
         . "- corrected (the natural C2 spoken version of what the student meant)\n"
         . "- why (1-2 crisp plain-English sentences explaining what to fix; if they misused the target word from context—e.g. using 'spring up' with an object—explain plainly that 'you can't spring up an app, use launched' AND give 1 short natural example with the target word).";
    $ctx = $context ?: 'Spontaneous C1/C2 speaking practice';
    $usr = "Context / Target: {$ctx}\nSpoken transcript: \"{$transcript}\"";

    $raw = call_groq($sys, $usr, true);
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed) && isset($parsed['score'], $parsed['corrected'], $parsed['why'])) {
            return $parsed;
        }
    }
    return [
        'score' => 8,
        'corrected' => $transcript,
        'why' => 'Solid speaking practice! Keep pushing for spontaneous output.'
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

function advance_board_and_chest(array &$state, string $action): array {
    $today = date('Y-m-d');
    if (($state['daily_chest']['date'] ?? '') !== $today) {
        $state['daily_chest'] = [
            'date' => $today,
            'quiz_done' => false,
            'voice_done' => false,
            'opened' => false
        ];
    }

    $events = [
        'tiles_gained' => 0,
        'chest_opened' => false,
        'boss_cleared' => null,
        'checkpoint' => false,
        'season_cleared' => false,
        'bonus_xp' => 0,
    ];

    $old_pos = (int)($state['board_pos'] ?? 0);

    if ($action === 'quiz' && empty($state['daily_chest']['quiz_done'])) {
        $state['daily_chest']['quiz_done'] = true;
        $events['tiles_gained'] += 1;
    } elseif ($action === 'voice' && empty($state['daily_chest']['voice_done'])) {
        $state['daily_chest']['voice_done'] = true;
        $events['tiles_gained'] += 1;
    }

    if (
        !empty($state['daily_chest']['quiz_done'])
        && !empty($state['daily_chest']['voice_done'])
        && empty($state['daily_chest']['opened'])
    ) {
        $state['daily_chest']['opened'] = true;
        $events['chest_opened'] = true;
        $events['tiles_gained'] += 1;
        $events['bonus_xp'] += 20;
    }

    $new_pos = min(30, $old_pos + $events['tiles_gained']);
    $state['board_pos'] = $new_pos;

    // Check Boss tiles (7, 14, 21, 28) on voice action
    $boss_tiles = [7, 14, 21, 28];
    $cleared = $state['boss_cleared'] ?? [];
    if ($action === 'voice') {
        foreach ($boss_tiles as $bt) {
            if ($new_pos >= $bt && !in_array($bt, $cleared, true)) {
                $cleared[] = $bt;
                $state['boss_cleared'] = $cleared;
                $state['streak_freezes'] = ($state['streak_freezes'] ?? 0) + 1;
                $events['boss_cleared'] = $bt;
                $events['bonus_xp'] += 30;
                break;
            }
        }
    }

    // Check 5-tile checkpoints (5, 10, 15, 20, 25, 30)
    foreach ([5, 10, 15, 20, 25, 30] as $cp) {
        if ($old_pos < $cp && $new_pos >= $cp) {
            $events['checkpoint'] = true;
            break;
        }
    }

    if ($new_pos >= 30 && $old_pos < 30) {
        $events['season_cleared'] = true;
        $events['bonus_xp'] += 100;
        $state['season'] = ($state['season'] ?? 1) + 1;
        $state['board_pos'] = 0;
        $state['boss_cleared'] = [];
    }

    if ($events['bonus_xp'] > 0) {
        $state['xp'] = ($state['xp'] ?? 0) + $events['bonus_xp'];
    }

    return $events;
}

function render_board_png(array $state): ?string {
    if (!extension_loaded('gd')) {
        return null;
    }

    $w = 764;
    $h = 478;
    $im = imagecreatetruecolor($w, $h);
    imageantialias($im, true);

    $bg        = imagecolorallocate($im, 15, 23, 42);    // #0F172A
    $panel     = imagecolorallocate($im, 30, 41, 59);    // #1E293B
    $border    = imagecolorallocate($im, 51, 65, 85);    // #334155
    $white     = imagecolorallocate($im, 248, 250, 252);
    $muted     = imagecolorallocate($im, 148, 163, 184);
    $cyan      = imagecolorallocate($im, 56, 189, 248);  // #38BDF8
    $emerald   = imagecolorallocate($im, 16, 185, 129);  // #10B981
    $emeraldDk = imagecolorallocate($im, 6, 78, 59);
    $gold      = imagecolorallocate($im, 245, 158, 11);  // #F59E0B
    $goldLt    = imagecolorallocate($im, 253, 224, 71);  // #FDE047
    $goldDk    = imagecolorallocate($im, 120, 53, 15);
    $coral     = imagecolorallocate($im, 244, 63, 94);   // #F43F5E
    $coralDk   = imagecolorallocate($im, 136, 19, 55);
    $indigo    = imagecolorallocate($im, 99, 102, 241);  // #6366F1

    imagefilledrectangle($im, 0, 0, $w, $h, $bg);

    // Header bar
    imagefilledrectangle($im, 16, 14, $w - 16, 72, $panel);
    imagerectangle($im, 16, 14, $w - 16, 72, $border);

    $season = (int)($state['season'] ?? 1);
    $xp = (int)($state['xp'] ?? 0);
    $streak = (int)($state['streak'] ?? 0);
    $lvl = get_level_info($xp);
    $pos = (int)($state['board_pos'] ?? 0);

    imagestring($im, 5, 30, 22, "ENGLISH MASTERY - 30-DAY BOARD (SEASON {$season})", $cyan);
    imagestring($im, 3, 30, 46, "Lv.{$lvl['level']} {$lvl['title']}  |  {$xp} XP  |  Streak: {$streak}d  |  Tile: {$pos}/30", $white);

    // 5 rows x 6 cols snake board
    $cols = 6;
    $rows = 5;
    $tileW = 104;
    $tileH = 56;
    $gapX = 16;
    $gapY = 12;
    $startX = 30;
    $startY = 86;

    $boss_tiles = [7, 14, 21, 28];
    $checkpoints = [5, 10, 15, 20, 25, 30];
    $centers = [];

    for ($n = 1; $n <= 30; $n++) {
        $idx = $n - 1;
        $r = intdiv($idx, $cols);
        $c = $idx % $cols;
        if ($r % 2 === 1) {
            $c = ($cols - 1) - $c; // Snake direction
        }
        $x = $startX + $c * ($tileW + $gapX);
        $y = $startY + $r * ($tileH + $gapY);
        $centers[$n] = [$x + intdiv($tileW, 2), $y + intdiv($tileH, 2)];
    }

    // Draw path connectors
    imagesetthickness($im, 4);
    for ($n = 1; $n < 30; $n++) {
        $lineColor = ($n < $pos) ? $emerald : $border;
        imageline($im, $centers[$n][0], $centers[$n][1], $centers[$n + 1][0], $centers[$n + 1][1], $lineColor);
    }
    imagesetthickness($im, 1);

    // Draw tiles
    for ($n = 1; $n <= 30; $n++) {
        $idx = $n - 1;
        $r = intdiv($idx, $cols);
        $c = $idx % $cols;
        if ($r % 2 === 1) {
            $c = ($cols - 1) - $c;
        }
        $x = $startX + $c * ($tileW + $gapX);
        $y = $startY + $r * ($tileH + $gapY);

        $is_done = ($n <= $pos);
        $is_curr = ($n === $pos);
        $is_boss = in_array($n, $boss_tiles, true);
        $is_cp   = in_array($n, $checkpoints, true);

        $fill = $panel;
        $stroke = $border;
        if ($is_done) {
            $fill = $emeraldDk;
            $stroke = $emerald;
        } elseif ($is_boss) {
            $fill = $coralDk;
            $stroke = $coral;
        } elseif ($is_cp) {
            $fill = $goldDk;
            $stroke = $gold;
        }
        if ($is_curr) {
            $fill = $indigo;
            $stroke = $goldLt;
        }

        imagefilledrectangle($im, $x, $y, $x + $tileW, $y + $tileH, $fill);
        imagesetthickness($im, $is_curr ? 3 : 2);
        imagerectangle($im, $x, $y, $x + $tileW, $y + $tileH, $stroke);
        imagesetthickness($im, 1);

        $label = (string)$n;
        $tag = '';
        if ($is_curr) {
            $tag = 'YOU';
        } elseif ($is_boss) {
            $tag = 'BOSS';
        } elseif ($n === 30) {
            $tag = 'GOAL';
        } elseif ($is_cp) {
            $tag = 'CHEST';
        } elseif ($is_done) {
            $tag = 'OK';
        }

        imagestring($im, 4, $x + 8, $y + 7, $label, $white);
        if ($tag !== '') {
            $tagColor = $is_curr ? $goldLt : ($is_done ? $emerald : ($is_boss ? $coral : $muted));
            imagestring($im, 2, $x + 8, $y + 34, $tag, $tagColor);
        }

        // Draw cheering character with raised hand on current tile
        if ($is_curr) {
            $cx = $x + 74;
            $cy = $y + 30;
            // Head
            imagefilledellipse($im, $cx, $cy - 13, 12, 12, $goldLt);
            // Eyes
            imagesetpixel($im, $cx - 2, $cy - 14, $bg);
            imagesetpixel($im, $cx + 2, $cy - 14, $bg);
            // Torso
            imagefilledrectangle($im, $cx - 4, $cy - 6, $cx + 4, $cy + 7, $cyan);
            // Arms (left down, right raised up!)
            imagesetthickness($im, 3);
            imageline($im, $cx - 4, $cy - 4, $cx - 10, $cy + 4, $goldLt);
            imageline($im, $cx + 4, $cy - 4, $cx + 12, $cy - 18, $goldLt);
            imagefilledellipse($im, $cx + 12, $cy - 19, 5, 5, $goldLt);
            // Legs
            imageline($im, $cx - 2, $cy + 7, $cx - 6, $cy + 17, $white);
            imageline($im, $cx + 2, $cy + 7, $cx + 6, $cy + 17, $white);
            imagesetthickness($im, 1);
        }
    }

    // Footer bar: Daily Chest status
    $today = date('Y-m-d');
    $chest = $state['daily_chest'] ?? [];
    $sameDay = (($chest['date'] ?? '') === $today);
    $qDone = $sameDay && !empty($chest['quiz_done']);
    $vDone = $sameDay && !empty($chest['voice_done']);
    $opened = $sameDay && !empty($chest['opened']);

    imagefilledrectangle($im, 16, 424, $w - 16, 464, $panel);
    imagerectangle($im, 16, 424, $w - 16, 464, $opened ? $gold : $border);

    $qTxt = $qDone ? '[DONE]' : '[TODO]';
    $vTxt = $vDone ? '[DONE]' : '[TODO]';
    $chestTxt = $opened
        ? 'DAILY CHEST OPENED! (+20 XP & +1 Tile)'
        : "DAILY CHEST: Quiz {$qTxt} + Voice {$vTxt} -> +20 XP Bonus";
    imagestring($im, 4, 30, 436, $chestTxt, $opened ? $goldLt : $white);

    $tmp = sys_get_temp_dir() . '/board_' . uniqid('', true) . '.png';
    imagepng($im, $tmp);
    imagedestroy($im);
    return $tmp;
}

function tg_send_board_card(int $chat_id, array $state, string $caption = ''): void {
    $png = render_board_png($state);
    if ($png && file_exists($png)) {
        try {
            $url = 'https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendPhoto';
            $ch = curl_init($url);
            $post = [
                'chat_id' => $chat_id,
                'photo' => new CURLFile($png, 'image/png', 'board.png'),
                'caption' => $caption,
                'parse_mode' => 'HTML'
            ];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $post,
                CURLOPT_TIMEOUT => 20,
            ]);
            curl_exec($ch);
            curl_close($ch);
        } finally {
            @unlink($png);
        }
        return;
    }

    // Text fallback if GD unavailable
    $pos = (int)($state['board_pos'] ?? 0);
    $bar = str_repeat('🟩', min(15, intdiv($pos, 2))) . str_repeat('⬜', max(0, 15 - intdiv($pos, 2)));
    tg_send($chat_id, ($caption ? $caption . "\n\n" : '') . "🗺️ <b>Board Progress: {$pos}/30</b>\n{$bar}");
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
