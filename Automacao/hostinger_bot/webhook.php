<?php
require_once __DIR__ . '/lib.php';

// Verify Telegram secret token if configured
$header_secret = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
if (!hash_equals(SYNC_SECRET, $header_secret)) {
    http_response_code(403);
    exit('Forbidden');
}

$raw = file_get_contents('php://input');
$update = json_decode($raw, true);
if (!is_array($update)) {
    http_response_code(200);
    exit('OK');
}

$state = load_state();

// 1. Handle Inline Keyboard Quiz Answer
if (isset($update['callback_query'])) {
    $cb = $update['callback_query'];
    $cb_id = $cb['id'];
    $chat_id = (int)$cb['message']['chat']['id'];
    $message_id = (int)$cb['message']['message_id'];
    $data = $cb['data'] ?? '';

    if (empty($state['chat_id'])) {
        $state['chat_id'] = $chat_id;
    }

    if (strpos($data, 'quiz:') === 0) {
        $parts = explode(':', $data);
        $quiz_id = $parts[1] ?? '';
        $chosen = (int)($parts[2] ?? -1);
        $pending = $state['pending_quiz'] ?? null;

        if (!$pending || ($pending['quiz_id'] ?? '') !== $quiz_id) {
            tg_request('answerCallbackQuery', [
                'callback_query_id' => $cb_id,
                'text' => 'This quiz has expired. Send /quiz for a new one!',
                'show_alert' => false
            ]);
            exit('OK');
        }

        if (!empty($pending['answered'])) {
            tg_request('answerCallbackQuery', [
                'callback_query_id' => $cb_id,
                'text' => 'Already answered! Send /quiz for another one.',
                'show_alert' => false
            ]);
            exit('OK');
        }

        $letters = ['A', 'B', 'C', 'D'];
        $correct_idx = (int)$pending['correct_index'];
        $is_correct = ($chosen === $correct_idx);

        $state['pending_quiz']['answered'] = true;
        $state['total_answered'] = ($state['total_answered'] ?? 0) + 1;
        if ($is_correct) {
            $state['total_correct'] = ($state['total_correct'] ?? 0) + 1;
        }

        $streak_bonus = update_streak($state);
        $earned_xp = ($is_correct ? 10 : 3) + $streak_bonus;
        $state['xp'] = ($state['xp'] ?? 0) + $earned_xp;

        $updated_item = apply_srs_result($state, $pending['item_id'] ?? null, $is_correct);
        $board_ev = advance_board_and_chest($state, 'quiz');
        save_state($state);

        // Remove buttons from the quiz message
        tg_request('editMessageReplyMarkup', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'reply_markup' => ['inline_keyboard' => []]
        ]);

        tg_request('answerCallbackQuery', [
            'callback_query_id' => $cb_id,
            'text' => $is_correct ? "✅ Spot on! +{$earned_xp} XP" : "❌ Not quite! +{$earned_xp} XP for trying"
        ]);

        $lvl = get_level_info((int)$state['xp']);
        $status_line = $is_correct
            ? "✅ <b>Spot on!</b> (+{$earned_xp} XP)"
            : "❌ <b>Not quite!</b> Option <b>{$letters[$correct_idx]}</b> is the natural choice. (+{$earned_xp} XP for trying)";

        $mastery_note = '';
        if ($updated_item) {
            if (!empty($updated_item['mastered'])) {
                $mastery_note = "\nMastery: <b>3/3 (Mastered!)</b>";
            } else {
                $review_dm = date('d/m', strtotime($updated_item['next_review']));
                $mastery_note = "\nNext review: <b>{$review_dm}</b> · Mastery {$updated_item['reps']}/3";
            }
        }

        $clean_exp = preg_replace('/^Correct:\s*[A-D]\s*[–—:-]?\s*/i', '', trim((string)$pending['explanation']));
        $clean_exp = str_replace(["\u{202F}", "\u{2011}"], [' ', '-'], $clean_exp);
        $clean_exp = preg_replace_callback('/\bOption\s*([0-3])\b/i', function ($m) {
            $map = ['A', 'B', 'C', 'D'];
            return 'Option ' . $map[(int)$m[1]];
        }, $clean_exp);
        $clean_exp = preg_replace('/[\s\\\\]*•\s*/u', "\n• ", $clean_exp);

        $reply = "{$status_line}\n\n"
               . $clean_exp
               . "\n"
               . $mastery_note
               . "\nStreak: <b>{$state['streak']}d</b> · <b>{$state['xp']} XP</b> (Lv.{$lvl['level']} {$lvl['title']})";

        tg_send($chat_id, $reply);

        $challenge_text = !empty($pending['practice_prompt'])
            ? htmlspecialchars($pending['practice_prompt'], ENT_QUOTES, 'UTF-8')
            : "Share 1 sentence about a real situation from your work using this.";
        $challenge_text = preg_replace('/^Write a sentence\b/i', 'Share a sentence', $challenge_text);

        $bubble2 = "🎙️ <b>Your turn</b> · +15 text | +25 voice XP\n\n"
                 . $challenge_text;
        tg_send($chat_id, $bubble2);

        if ($board_ev['chest_opened'] || $board_ev['checkpoint'] || $board_ev['season_cleared']) {
            $cap = $board_ev['chest_opened']
                ? "🎁 <b>Daily Chest Opened!</b> (+{$board_ev['bonus_xp']} XP & +{$board_ev['tiles_gained']} tiles)"
                : "🏁 <b>Checkpoint Reached!</b> Tile {$state['board_pos']}/30";
            tg_send_board_card($chat_id, $state, $cap);
        }
    }
    exit('OK');
}

// 2. Handle Text Messages & Commands
if (isset($update['message']['text'])) {
    $chat_id = (int)$update['message']['chat']['id'];
    $text = trim($update['message']['text']);

    if (empty($state['chat_id'])) {
        $state['chat_id'] = $chat_id;
        save_state($state);
    }

    if ($text === '/start') {
        $lvl = get_level_info((int)$state['xp']);
        $count = count($state['items'] ?? []);
        $welcome = "👋 <b>Welcome to your C1/C2 English Coach!</b>\n\n"
                 . "Every morning before 09:00, I'll send you a 60-second knowledge pill & quiz based on your real class gaps.\n\n"
                 . "📦 Synced items: <b>{$count}</b>\n"
                 . "⚡ Current level: <b>Lv.{$lvl['level']} {$lvl['title']}</b> ({$state['xp']} XP)\n\n"
                 . "<b>Commands:</b>\n"
                 . "/quiz — Get a pill & quiz right now\n"
                 . "/stats — View your XP, streak & mastery\n"
                 . "/help — Show commands\n\n"
                 . "Let's kick off with your first pill right now 👇";
        tg_send($chat_id, $welcome);
        send_daily_pill($state, $chat_id);
        exit('OK');
    }

    if ($text === '/quiz') {
        send_daily_pill($state, $chat_id);
        exit('OK');
    }

    if ($text === '/warmup') {
        send_warmup_brief($state, $chat_id);
        exit('OK');
    }

    if ($text === '/board') {
        $pos = (int)($state['board_pos'] ?? 0);
        tg_send_board_card($chat_id, $state, "🗺️ <b>Season {$state['season']} · Tile {$pos}/30</b>");
        exit('OK');
    }

    if ($text === '/stats') {
        $lvl = get_level_info((int)$state['xp']);
        $items = $state['items'] ?? [];
        $total_items = count($items);
        $mastered = 0;
        $due = 0;
        $book_cnt = 0;
        $deck_cnt = 0;
        $class_cnt = 0;
        $today = date('Y-m-d');
        foreach ($items as $it) {
            $src = (string)($it['source_date'] ?? '');
            if ($src === 'EF-DECK') {
                $deck_cnt++;
            } elseif (strpos($src, 'EF-') === 0) {
                $book_cnt++;
            } else {
                $class_cnt++;
            }
            if (!empty($it['mastered'])) {
                $mastered++;
            } elseif (($it['next_review'] ?? $today) <= $today) {
                $due++;
            }
        }
        $ans = (int)($state['total_answered'] ?? 0);
        $cor = (int)($state['total_correct'] ?? 0);
        $acc = $ans > 0 ? round(($cor / $ans) * 100) : 0;
        $xp_target = $lvl['next_xp'] ? "{$state['xp']} / {$lvl['next_xp']}" : "{$state['xp']} (MAX)";
        $pos = (int)($state['board_pos'] ?? 0);
        $cta = $due > 0 ? "\n\n👉 Send /quiz to start now." : '';

        $stats = "📊 <b>Your English Mastery Stats</b>\n\n"
               . "<b>Lv.{$lvl['level']} · {$lvl['title']}</b>\n"
               . "• XP: <b>{$xp_target}</b> · Board: <b>{$pos}/30</b>\n"
               . "• Streak: <b>{$state['streak']}d</b> (Best: {$state['best_streak']}d) · Freezes: <b>{$state['streak_freezes']}</b>\n"
               . "• Quiz Accuracy: <b>{$acc}%</b> ({$cor}/{$ans})\n\n"
               . "📚 <b>Study Bank: {$total_items} items</b>\n"
               . "• Book: <b>{$book_cnt}</b> · Deck: <b>{$deck_cnt}</b> · Class: <b>{$class_cnt}</b>\n"
               . "• Mastered: <b>{$mastered}</b> · Due today: <b>{$due}</b>"
               . $cta;
        tg_send($chat_id, $stats);
        exit('OK');
    }

    if ($text === '/help') {
        $help = "🤖 <b>Available Commands</b>\n\n"
              . "/quiz — Start a fresh pill & quiz\n"
              . "/warmup — 60s pre-class warm-up (last 3 gaps + speaking prompt)\n"
              . "/board — View your 30-day board & Daily Chest progress\n"
              . "/stats — Check your XP, streak & mastery\n"
              . "/help — Show this message\n\n"
              . "💡 <i>Tip:</i> Send a text (+15 XP) or 🎙️ <b>voice note</b> (+25 XP) anytime in English for instant C1/C2 feedback!";
        tg_send($chat_id, $help);
        exit('OK');
    }

    // Any other non-command text: treat as active sentence practice!
    $eval = evaluate_practice_sentence($text, $state['last_pill_context'] ?? null);
    $score = (int)($eval['score'] ?? 8);
    $passed = $score >= 7;
    $bonus_xp = $passed ? ($score >= 9 ? 20 : 15) : 5;
    $streak_bonus = $passed ? update_streak($state) : 0;
    $total_gain = $bonus_xp + $streak_bonus;
    $state['xp'] = ($state['xp'] ?? 0) + $total_gain;
    save_state($state);

    $lvl = get_level_info((int)$state['xp']);
    $xp_label = $passed ? "+{$total_gain} XP" : "+{$total_gain} XP effort";
    $header_icon = $passed ? '✅' : '❌';
    $retry_line = $passed ? '' : "\n\nSay or type the Corrected sentence to score 7+/10.";
    $reply = "{$header_icon} <b>Sentence Review</b> · {$score}/10 ({$xp_label})\n\n"
           . "<b>Corrected:</b>\n<i>\"" . htmlspecialchars($eval['corrected'], ENT_QUOTES, 'UTF-8') . "\"</i>\n\n"
           . "<b>Why:</b>\n" . htmlspecialchars($eval['why'], ENT_QUOTES, 'UTF-8')
           . $retry_line . "\n\n"
           . "Streak: <b>{$state['streak']}d</b> · <b>{$state['xp']} XP</b> (Lv.{$lvl['level']})";
    tg_send($chat_id, $reply);
    exit('OK');
}

// 3. Handle Voice Notes & Audio Messages (Active Speaking Practice!)
if (isset($update['message']['voice']) || isset($update['message']['audio'])) {
    $chat_id = (int)$update['message']['chat']['id'];
    $media = $update['message']['voice'] ?? $update['message']['audio'];
    $file_id = $media['file_id'] ?? '';

    if (empty($state['chat_id'])) {
        $state['chat_id'] = $chat_id;
    }

    tg_request('sendChatAction', ['chat_id' => $chat_id, 'action' => 'typing']);
    $transcript = $file_id !== '' ? transcribe_telegram_voice($file_id) : null;

    if (!$transcript) {
        tg_send($chat_id, "🎙️ I couldn't hear that clearly. Please try sending a short voice note again (up to 60s)!");
        exit('OK');
    }

    $eval = evaluate_voice_note($transcript, $state['last_pill_context'] ?? null);
    $score = (int)($eval['score'] ?? 8);
    $passed = $score >= 7;

    if ($passed) {
        $bonus_xp = $score >= 9 ? 30 : 25;
        $streak_bonus = update_streak($state);
        $total_gain = $bonus_xp + $streak_bonus;
        $state['xp'] = ($state['xp'] ?? 0) + $total_gain;
        $board_ev = advance_board_and_chest($state, 'voice');
    } else {
        $total_gain = 5;
        $state['xp'] = ($state['xp'] ?? 0) + $total_gain;
        $board_ev = ['chest_opened' => false, 'boss_cleared' => null, 'checkpoint' => false, 'season_cleared' => false];
    }
    save_state($state);

    $lvl = get_level_info((int)$state['xp']);
    $xp_label = $passed ? "+{$total_gain} XP" : "+{$total_gain} XP effort";
    $header_icon = $passed ? '✅' : '❌';

    $extra_notes = '';
    if ($board_ev['chest_opened']) {
        $extra_notes .= "\n\n🎁 <b>Daily Chest Opened!</b> (+20 XP & +1 extra tile)";
    }
    if ($board_ev['boss_cleared']) {
        $extra_notes .= "\n⚔️ <b>Boss Tile {$board_ev['boss_cleared']} Cleared!</b> (+30 XP & +1 Streak Freeze)";
    }
    if (!$passed) {
        $extra_notes .= "\n\nRepeat the Corrected sentence in a quick voice note (7+/10) to unlock +25 XP.";
    }

    $reply = "{$header_icon} <b>Speaking Review</b> · {$score}/10 ({$xp_label})\n\n"
           . "<b>You said:</b>\n<i>\"" . htmlspecialchars($transcript, ENT_QUOTES, 'UTF-8') . "\"</i>\n\n"
           . "<b>Corrected:</b>\n<i>\"" . htmlspecialchars($eval['corrected'], ENT_QUOTES, 'UTF-8') . "\"</i>\n\n"
           . "<b>Why:</b>\n" . htmlspecialchars($eval['why'], ENT_QUOTES, 'UTF-8')
           . $extra_notes
           . "\n\nStreak: <b>{$state['streak']}d</b> · <b>{$state['xp']} XP</b> (Lv.{$lvl['level']}) · Tile {$state['board_pos']}/30";
    tg_send($chat_id, $reply);

    if ($passed && ($board_ev['chest_opened'] || $board_ev['boss_cleared'] || $board_ev['checkpoint'] || $board_ev['season_cleared'])) {
        $cap = $board_ev['season_cleared']
            ? "🏆 <b>Season Cleared!</b> +100 XP Bonus — Welcome to Season {$state['season']}!"
            : ($board_ev['chest_opened'] ? "🎁 <b>Daily Chest Opened!</b>" : "🗺️ <b>Board Update · Tile {$state['board_pos']}/30</b>");
        tg_send_board_card($chat_id, $state, $cap);
    }
    exit('OK');
}

http_response_code(200);
echo 'OK';
