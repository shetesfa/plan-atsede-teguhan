<?php
// ============================================================
// የዐጸደ ትጉሃን Telegram relay (Server-side Telegram relay)
// 2026-11-28: the app must NEVER need a bot token. The app calls
// this endpoint with the user's own login token, and THIS server
// forwards the message to the bot proxy with the server-side
// BOT_PROXY_SECRET. The target chat is server-side only — the
// client can never choose where the message goes.
// ============================================================

require_once __DIR__ . '/config.php';

// Bot service base URL — override with BOT_SERVICE_URL in Render;
// the default is the live bot service.
function notifyBotBase(): string {
    $base = trim((string)(getenv('BOT_SERVICE_URL') ?: ''));
    if ($base === '') {
        $base = 'https://plan-atsede-teguhan-new.onrender.com';
    }
    return rtrim($base, '/');
}

function notifyProxySecret(): string {
    return (string)(getenv('BOT_PROXY_SECRET') ?: '');
}

// The office chat, server-side only:
//   1) TELEGRAM_CHAT_ID (or CHAT_ID) env on this service;
//   2) for the overdue alert only, the sender's own linked chat
//      (the sender IS the office, so their chat is an office chat);
//   3) null — the bot proxy itself defaults to its own office
//      CHAT_ID when chat_id is omitted, so the caller omits it.
// A report notice NEVER falls back to the sender's chat: it must
// reach the office, not come back to the sender.
function notifyOfficeChatId(array $auth, PDO $pdo, bool $allowSenderFallback): ?string {
    $env = trim((string)(getenv('TELEGRAM_CHAT_ID') ?: getenv('CHAT_ID') ?: ''));
    if ($env !== '') {
        return $env;
    }
    if ($allowSenderFallback) {
        $stmt = $pdo->prepare("SELECT telegram_chat_id FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$auth['user_id']]);
        $chatId = $stmt->fetchColumn();
        if ($chatId !== false && $chatId !== null && trim((string)$chatId) !== '') {
            return trim((string)$chatId);
        }
    }
    return null;
}

// መልእክትን በ "\n" ድንበር መከፋፈል — እያንዳንዱ ክፍል ከ $limit
// ፊደላት አይበልጥም (Telegram 4096 ገደብ)። አንድ ነጠላ መስመር
// ራሱ ከገደቡ ቢበልጥ በ $limit ተቆርጦ ይከፈላል — mb_substr
// በየደረጃው $limit ፊደል ስለሚወስድ infinite loop አይሆንም።
function notifySplitMessage(string $message, int $limit): array {
    if ($limit < 1) {
        $limit = 4000;
    }
    if (mb_strlen($message) <= $limit) {
        return [$message];
    }
    $chunks = [];
    $current = '';
    $lines = explode("\n", $message);
    foreach ($lines as $line) {
        // ነጠላ መስመር ከገደቡ ሲበልጥ መጀመሪያ ቆርጦ ከፍል።
        while (mb_strlen($line) > $limit) {
            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }
            $chunks[] = mb_substr($line, 0, $limit);
            $line = mb_substr($line, $limit);
        }
        $candidate = $current === '' ? $line : $current . "\n" . $line;
        if (mb_strlen($candidate) > $limit) {
            $chunks[] = $current;
            $current = $line;
        } else {
            $current = $candidate;
        }
    }
    if ($current !== '') {
        $chunks[] = $current;
    }
    return $chunks === [] ? [$message] : $chunks;
}

// POST JSON to the bot proxy. Returns ['transport_error' => bool,
// 'status' => int, 'body' => array|null]. No curl extension is
// installed in the Docker image, so this uses a stream context.
function notifyPostJson(string $url, array $payload, string $secret): array {
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Bot-Proxy-Secret: {$secret}\r\n",
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'timeout' => 15,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $context);
    if ($raw === false) {
        return ['transport_error' => true];
    }
    $status = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $status = (int)$m[1];
            }
        }
    }
    $decoded = json_decode($raw, true);
    return [
        'transport_error' => false,
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : null,
    ];
}

try {
    $auth = requireAuth();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonError('POST ብቻ ይፈቀዳል', 405);
    }

    $input = getJsonInput();
    $action = (string)($input['action'] ?? '');
    $message = trim((string)($input['message'] ?? ''));
    if ($message === '') {
        jsonError('መልእክቱ ባዶ ነው', 400);
    }
    // Telegram allows 4096 characters per message.
    // 2026-12-04 (PR #52): overdue_alert ብቻ ከ 4000 በላይ
    // ሲሆን ተከፍሎ ይላካል (notifySplitMessage) — ሌሎች
    // actions ይህን ገደብ ይጠብቃሉ።
    if ($action !== 'overdue_alert' && mb_strlen($message) > 4000) {
        jsonError('መልእክቱ በጣም ረጅም ነው (ከ 4000 ፊደላት በላይ)', 400);
    }

    // Same pattern as api/bot.php: without the server-side secret
    // the relay cannot authenticate to the bot proxy.
    $secret = notifyProxySecret();
    if ($secret === '') {
        jsonError('የ Telegram relay በአገልጋዩ ላይ አልተዋቀረም', 503);
    }

    $base = notifyBotBase();
    $url = '';
    $proxyPayload = [];

    if ($action === 'overdue_alert') {
        // ያዘገዩ እቅዶች ማስጠንቀቂያ — የጽ/ቤት (Super Admin) ብቻ።
        // 2026-12-04 (PR #52): 53 ያዘገዩ እቅዶች ዝርዝር ከ 4000
        // ፊደላት ይበልጣል — መልእክቱ በ "\n" ድንበር ተከፍሎ
        // በበርካታ መልእክቶች ይላካል (notifySplitMessage)።
        // target: ከአፑ የተላከው የተዋቀረው የግሩፕ chat_id
        // ሲሰጥ ወደ ግሩፕ ይላካል (ክፍሎች እንዲያዩት)፤
        // ካልተሰጠ ወደ ጽ/ቤት chat ይመለሳል።
        // This branch answers for itself and never reaches the
        // shared single-recipient send below (jsonResponse exits).
        requireSuperAdmin($auth);
        $requestedChatId = trim((string)($input['chat_id'] ?? ''));
        $chatId = $requestedChatId !== '' ? $requestedChatId : notifyOfficeChatId($auth, $pdo, true);
        $chunks = notifySplitMessage($message, 4000);
        $lastId = null;
        $failedChunk = 0;
        foreach ($chunks as $i => $chunk) {
            $payload = ['text' => $chunk, 'parse_mode' => 'HTML'];
            if ($chatId !== null) {
                $payload['chat_id'] = $chatId;
            }
            $result = notifyPostJson($base . '/api/telegram/sendMessage', $payload, $secret);
            $body = is_array($result['body']) ? $result['body'] : [];
            if (empty($result['transport_error']) && ($body['ok'] ?? false) === true) {
                $lastId = $body['result']['message_id'] ?? $lastId;
            } else {
                $failedChunk = $i + 1;
                break;
            }
        }
        if ($failedChunk > 0) {
            logAudit($pdo, 'telegram_relay', 'notifications', 'overdue_alert', (int)$auth['user_id'], $auth['department_id'], ['action' => 'overdue_alert', 'ok' => false, 'failed_chunk' => $failedChunk, 'chunks' => count($chunks)]);
            jsonResponse(['ok' => false, 'error' => 'ማስጠንቀቂያ መላክ አልተቻለም (ክፍል ' . $failedChunk . '/' . count($chunks) . ')']);
        }
        logAudit($pdo, 'telegram_relay', 'notifications', 'overdue_alert', (int)$auth['user_id'], $auth['department_id'], ['action' => 'overdue_alert', 'ok' => true, 'chunks' => count($chunks)]);
        jsonResponse(['ok' => true, 'telegram_message_id' => $lastId, 'chunks' => count($chunks)]);
    } elseif ($action === 'group_chat_message') {
        // የውይይት (Chat) መልእክት — ማንኛውም የገባ ተጠቃሚ።
        // 2026-12-03 (PR #51): የ Chat tab መልእክት ከዚህ በፊት
        // በቀጥታ / proxy መንገድ ይላክ ነበር — የቆየ token
        // (2026-11-25 bot ተቀይሯል) ስለሆነ ሁልጊዜ ይወድቅ
        // ነበር። አሁን በሰርቨር relay በኩል ይላካል፤ target chat
        // ከአፑ የተላከው chat_id ነው (የተዋቀረው የግሩፕ chat)።
        $chatId = trim((string)($input['chat_id'] ?? ''));
        if ($chatId === '') {
            jsonError('Chat ID አልተሰጠም', 400);
        }
        $proxyPayload = ['chat_id' => $chatId, 'text' => $message, 'parse_mode' => 'HTML'];
        $url = $base . '/api/telegram/sendMessage';
    } elseif ($action === 'report_notice') {
        // የእቅድ ክንውን ሪፖርት ማሳወቂያ — ማንኛውም የገባ ተጠቃሚ፣
        // ግን ሪፖርቱ ሲሰጥ የራሱ ክፍል ሪፖርት መሆን አለበት።
        // 2026-11-28: ቁጥጥር ማየት ብቻ ነው — የሌላ ክፍል ሪፖርት
        // ማሳወቂያ መላክ አይችልም (የጽ/ቤት ወይም የራሱ ክፍል ብቻ)።
        $reportId = trim((string)($input['report_id'] ?? ''));
        if ($reportId !== '') {
            $stmt = $pdo->prepare("SELECT department_id FROM reports WHERE id = ? LIMIT 1");
            $stmt->execute([$reportId]);
            $repDept = $stmt->fetchColumn();
            if ($repDept === false) {
                jsonError('ሪፖርቱ አልተገኘም', 404);
            }
            if (empty($auth['is_super_admin']) && $auth['department_id'] !== $repDept) {
                jsonError('የሌላ ክፍል ሪፖርት ማሳወቂያ መላክ አይፈቀድም (Forbidden).', 403);
            }
        }
        // Target is ALWAYS the office chat — never the sender's own chat.
        $chatId = notifyOfficeChatId($auth, $pdo, false);
        $proxyPayload = ['message' => $message];
        if ($chatId !== null) {
            $proxyPayload['chat_id'] = $chatId;
        }
        if ($reportId !== '') {
            $proxyPayload['report_id'] = $reportId;
        }
        // send_notice attaches the office approve/reject buttons
        // when report_id is present.
        $url = $base . '/api/send_notice';
    } elseif ($action === 'direct_message') {
        // ለአንድ ክፍል ቀጥታ መልእክት — የጽ/ቤት (Super Admin) ብቻ።
        // 2026-11-28 (PR #50): ቦቱ ለእያንዳንዱ የተገናኘ ተጠቃሚ
        // በተናጠል ይልካል — ግሩፕ fallback አይደለም። ተቀባዮቹ
        // ከሰርቨር በኩል ብቻ ነው የሚወሰኑት፤ ደንበኛው ክፍልን
        // መምረጥ ብቻ ነው የሚችለው፣ chat id መምረጥ አይችልም።
        // This branch answers for itself and never reaches the
        // shared single-recipient send below (jsonResponse exits).
        requireSuperAdmin($auth);
        $deptId = trim((string)($input['department_id'] ?? ''));
        if ($deptId === '') {
            jsonError('ክፍል አልተመረጠም', 400);
        }
        $deptStmt = $pdo->prepare("SELECT id, name FROM departments WHERE id = ? LIMIT 1");
        $deptStmt->execute([$deptId]);
        $dept = $deptStmt->fetch();
        if (!$dept) {
            jsonError('ክፍሉ አልተገኘም', 400);
        }

        // Active users of that department with a linked Telegram.
        $recStmt = $pdo->prepare("SELECT username, telegram_chat_id FROM users WHERE department_id = ? AND status = 'active' AND telegram_chat_id IS NOT NULL AND TRIM(telegram_chat_id) <> ''");
        $recStmt->execute([$deptId]);
        $recipients = $recStmt->fetchAll();

        // App bell (PR #49): the message also lands in the app, so
        // the department sees it even without Telegram. Best effort —
        // a failed insert never fails the Telegram send.
        // NOTE: notifications.type is an ENUM with no 'direct_message'
        // value and this PR adds no migration, so the row uses
        // 'announcement' — the bell already renders it (campaign icon).
        try {
            $notifId = 'notif_' . uniqid();
            $notifStmt = $pdo->prepare("INSERT INTO notifications (id, department_id, title, message, type) VALUES (?, ?, ?, ?, 'announcement')");
            $notifStmt->execute([$notifId, $deptId, 'ከፅ/ቤት መልእክት', $message]);
        } catch (Throwable $e) {
            error_log('notify.php direct_message: bell insert failed: ' . $e->getMessage());
        }

        if (empty($recipients)) {
            // No linked user is an expected state, not an error —
            // the app bell above is that department's channel.
            logAudit($pdo, 'telegram_relay', 'notifications', 'direct_message', (int)$auth['user_id'], $auth['department_id'], ['action' => 'direct_message', 'department_id' => $deptId, 'not_linked' => true]);
            jsonResponse([
                'ok' => true,
                'sent' => [],
                'failed' => [],
                'not_linked' => true,
                'message' => 'ይህ ክፍል ገና Telegram አላገናኘም — መጀመሪያ Telegram ማገናኘት አለበት',
            ]);
        }

        // The office text is user input — escape it for the HTML
        // parse mode so a stray "<" cannot break the send.
        $telegramText = "🏛 <b>ከፅ/ቤት መልእክት፦</b>\n\n" . htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $sent = [];
        $failed = [];
        foreach ($recipients as $r) {
            $chatId = trim((string)$r['telegram_chat_id']);
            $result = notifyPostJson($base . '/api/telegram/sendMessage', ['chat_id' => $chatId, 'text' => $telegramText, 'parse_mode' => 'HTML'], $secret);
            $body = is_array($result['body']) ? $result['body'] : [];
            if (empty($result['transport_error']) && ($body['ok'] ?? false) === true) {
                $sent[] = (string)$r['username'];
            } else {
                $failed[] = (string)$r['username'];
            }
        }
        logAudit($pdo, 'telegram_relay', 'notifications', 'direct_message', (int)$auth['user_id'], $auth['department_id'], ['action' => 'direct_message', 'department_id' => $deptId, 'sent' => $sent, 'failed' => $failed]);
        jsonResponse([
            'ok' => true,
            'sent' => $sent,
            'failed' => $failed,
            'not_linked' => false,
            'message' => count($sent) > 0
                ? 'ተልኳል — ' . count($sent) . ' ሰዎች'
                : 'መልእክት መላክ አልተቻለም',
        ]);
    } else {
        jsonError('ያልታወቀ ተግባር', 400);
    }

    $result = notifyPostJson($url, $proxyPayload, $secret);
    if (!empty($result['transport_error'])) {
        error_log('notify.php: bot proxy unreachable for action ' . $action);
        jsonError('የ Telegram አገልግሎት በአሁኑ ጊዜ አልተገኘም — እባክዎ ቆይተው እንደገና ይሞክሩ', 502);
    }

    $body = is_array($result['body']) ? $result['body'] : [];
    if (($body['ok'] ?? false) === true) {
        $telegramId = $body['result']['message_id'] ?? null;
        logAudit($pdo, 'telegram_relay', 'notifications', $action, (int)$auth['user_id'], $auth['department_id'], ['action' => $action, 'ok' => true]);
        jsonResponse(['ok' => true, 'telegram_message_id' => $telegramId]);
    }

    // Honest failure — Telegram's own error text, never DB internals.
    $error = (string)($body['description'] ?? $body['error'] ?? 'Telegram መልእክት መላክ አልተቻለም');
    logAudit($pdo, 'telegram_relay', 'notifications', $action, (int)$auth['user_id'], $auth['department_id'], ['action' => $action, 'ok' => false]);
    jsonResponse(['ok' => false, 'error' => $error]);
} catch (Throwable $e) {
    // M5: never leak internals (paths, SQL) in a 500 — log it here.
    error_log('notify.php error: ' . $e->getMessage());
    jsonError('የአገልጋይ ስህተት — እባክዎ ቆይተው እንደገና ይሞክሩ', 500);
}
