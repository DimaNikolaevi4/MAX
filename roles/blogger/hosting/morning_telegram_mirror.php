<?php
/**
 * Зеркало утреннего поста ainow в Telegram (односторонне).
 * Берёт уже опубликованный выпуск из очереди, адаптирует текст под профиль
 * telegram, проходит те же safety-гейты и отправляет через tg-relay.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/na100_validator.php';
require_once __DIR__ . '/morning_translate.php';

function mtm_html(string $text): string
{
    $t = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '<a href="$2">$1</a>', $t) ?? $t;
    $t = preg_replace('/\*\*([^*]+)\*\*/u', '<b>$1</b>', $t) ?? $t;
    return $t;
}

/** Переписать пост под telegram-профиль через gpt-oss; провал → исходный текст. */
function mtm_adapt_with_model(string $text, array $cfg, array &$report): string
{
    $prompt = "Перепиши пост для Telegram-канала. Правила: первая строка — жирный заголовок "
        . "с эмодзи до 60 знаков без точки; весь текст до 1000 знаков; ровно одна ссылка "
        . "https://max.ru/channel_ainow; только факты из исходного поста, не выдумывай; "
        . "не пиши слово «Telegram» и «телеграм»; верни только готовый текст.\n\n"
        . "ИСХОДНЫЙ ПОСТ:\n" . $text;
    [$res, $tokens, $neurons] = mt_api((string) $cfg['cloudflare_model'], [
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => 1400,
    ], $cfg);
    if (isset($res['_error'])) {
        $report[] = 'AI_ADAPT=0 ERROR=' . $res['_error'];
        return $text;
    }
    $choices = $res['choices'] ?? [];
    $out = trim((string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? '')));
    if ($out === '') {
        $report[] = 'AI_ADAPT=0 EMPTY';
        return $text;
    }
    $report[] = 'AI_ADAPT=1 TOKENS=' . $tokens . ' NEURONS=' . round((float) $neurons, 3);
    return $out;
}

$dry = in_array('--dry', $argv ?? [], true);
$cfg = na100_config();
$date = date('Y-m-d');
$queueFile = $cfg['queue_dir'] . '/' . $date . '.json';
$stateFile = $cfg['queue_dir'] . '/telegram-mirror-state.json';
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : [];
if (!is_array($state)) {
    $state = [];
}
if (isset($state[$date])) {
    echo 'SKIP: уже зеркалировано ' . $date . ' mid=' . (string) ($state[$date]['mid'] ?? '') . "\n";
    exit(0);
}
if (!is_file($queueFile)) {
    echo "SKIP: нет очереди на $date\n";
    exit(2);
}
$q = json_decode((string) file_get_contents($queueFile), true);
if (!is_array($q) || ($q['status'] ?? '') !== 'published') {
    echo "SKIP: выпуск не опубликован\n";
    exit(2);
}

// Адаптация: убираем markdown-разметку, режем до ~900 знаков по границе предложения.
$plain = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/u', '$1', (string) ($q['text'] ?? '')) ?? '';
$plain = str_replace('**', '', $plain);
$plain = preg_replace('/\R{2,}/u', "\n\n", trim($plain)) ?? $plain;
if (mb_strlen($plain, 'UTF-8') > 900) {
    $cut = mb_substr($plain, 0, 900, 'UTF-8');
    $pos = mb_strrpos($cut, '.');
    if ($pos !== false && $pos > 200) {
        $cut = mb_substr($cut, 0, $pos + 1, 'UTF-8');
    }
    $plain = rtrim($cut) . '…';
}
$lines = preg_split('/\R/u', $plain) ?: [];
if ($lines && !preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $lines[0])) {
    $lines[0] = '🎬 ' . $lines[0];
}
$body = implode("\n", $lines);

$report = [];
$body = mtm_adapt_with_model($body, $cfg, $report);
// После модели всё равно ограничиваем длину и проверяем эмодзи в заголовке.
$body = preg_replace('/\R{2,}/u', "\n\n", trim($body)) ?? $body;
if (mb_strlen($body, 'UTF-8') > 1000) {
    $cut = mb_substr($body, 0, 1000, 'UTF-8');
    $pos = mb_strrpos($cut, '.');
    if ($pos !== false && $pos > 200) {
        $cut = mb_substr($cut, 0, $pos + 1, 'UTF-8');
    }
    $body = rtrim($cut) . '…';
}
$lines = preg_split('/\R/u', $body) ?: [];
if ($lines && !preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $lines[0])) {
    $lines[0] = '🎬 ' . $lines[0];
}
$body = implode("\n", $lines);

// Safety-гейт: для Telegram-канала слово «Telegram» разрешено, остальное — как в MAX.
try {
    $patternsData = na100_load_patterns($cfg);
} catch (RuntimeException $e) {
    echo 'FAIL: ' . $e->getMessage() . "\n";
    exit(2);
}
$pats = array_values(array_filter(
    na100_pattern_list($patternsData, 'patterns'),
    static function ($p) {
        return !preg_match('/telegram|телеграм/i', (string) $p);
    }));
$hit = na100_match_patterns(mb_strtolower($body, 'UTF-8'), $pats);
if ($hit !== '') {
    echo 'FAIL FORBIDDEN: ' . $hit . "\n";
    exit(3);
}
preg_match_all('/https?:\/\/[^\s<]+/u', $body, $links);
foreach (($links[0] ?? []) as $url) {
    if (!in_array($url, [$cfg['ainow_url'], $cfg['cta_url']], true)) {
        echo 'FAIL LINK: ' . $url . "\n";
        exit(3);
    }
}

if ($dry) {
    echo 'DRY OK: BODY_LEN=' . mb_strlen($body, 'UTF-8')
       . ' FIRST=' . mb_substr($lines[0] ?? '', 0, 70)
       . ' REPORT=' . implode(' | ', $report) . "\n";
    exit(0);
}
$secretFile = $cfg['data_dir'] . '/tg-relay-secret.txt';
if (!is_file($secretFile)) {
    echo "FAIL: нет tg-relay-secret.txt\n";
    exit(2);
}
$fields = [
    'secret' => trim((string) file_get_contents($secretFile)),
    'chat_id' => '@Neuro_Animation_Studio',
    'text' => mtm_html($body),
    'button_url' => $cfg['ainow_url'],
    'button_text' => 'Перейти в AI',
];
$cover = $cfg['media_dir'] . '/' . $date . '/' . (string) ($q['cover_file'] ?? '');
if (is_file($cover)) {
    $fields['photo_file'] = new CURLFile($cover, mime_content_type($cover) ?: 'image/png', 'cover.png');
}
$ch = curl_init('https://0s3.ru/tg-relay/tg-relay.php');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $fields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_CAINFO => $cfg['data_dir'] . '/russian_ca_bundle.pem',
]);
$raw = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$resp = json_decode((string) $raw, true);
if ($raw === false || $code < 200 || $code >= 300 || !is_array($resp) || empty($resp['ok'])) {
    echo 'FAIL TG: HTTP ' . $code . ' BODY=' . substr((string) $raw, 0, 300) . "\n";
    exit(4);
}
$mid = (string) ($resp['result']['message_id'] ?? '');
$state[$date] = [
    'mid' => $mid,
    'at' => date('c'),
    'source_mid' => (string) ($q['message_id'] ?? ''),
    'source_hash' => (string) ($q['content_hash'] ?? ''),
];
file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
$report[] = 'TG_MID=' . $mid;
$report[] = 'BODY_LEN=' . mb_strlen($body, 'UTF-8');
file_put_contents($cfg['queue_dir'] . '/telegram-mirror-' . $date . '.txt',
                  implode("\n", $report) . "\n", LOCK_EX);
echo 'OK: ' . implode(' | ', $report) . "\n";
