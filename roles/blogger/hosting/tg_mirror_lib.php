<?php
/**
 * tg_mirror_lib.php — зеркало постов ainow в Telegram-канал tg_neuro.
 *
 * Вызывается:
 *   - синхронно из deploy/post_cron.php после публикации поста ainow (12:00/21:30);
 *   - синхронно из deploy/morning_publish.php после публикации утреннего выпуска;
 *   - из deploy/tg_mirror_backfill.php (одна старая запись за запуск, cron 16:00).
 *
 * Источник текста и картинки — опубликованное сообщение MAX (GET /messages/{mid}),
 * а не markdown из репозитория: в канале может быть ручная правка владельца.
 *
 * Состояние: /0s3/blogger-data/na100/telegram-mirror-state.json,
 * ключ — source_mid (mid сообщения в ainow). Старые date-ключи мигрируются
 * при первой загрузке (внутри них уже сохранён source_mid).
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/na100_validator.php';
require_once __DIR__ . '/morning_translate.php';

const TGM_CHAT_ID = '@Neuro_Animation_Studio';
const TGM_TG_URL = 'https://t.me/Neuro_Animation_Studio';
const TGM_MAX_URL = 'https://max.ru/channel_ainow';
const TGM_RELAY_URL = 'https://0s3.ru/tg-relay/tg-relay.php';
const TGM_BODY_MAX = 4000;      // лимит sendMessage в Telegram — 4096
const TGM_MEDIA_ENABLED = false; // caption к фото режет текст до 1024: зеркало — только текст

/** Путь к состоянию зеркала. */
function tgmStatePath(array $cfg): string
{
    return $cfg['queue_dir'] . '/telegram-mirror-state.json';
}

/** Атомарная запись состояния. */
function tgmSaveState(array $cfg, array $state): void
{
    $path = tgmStatePath($cfg);
    $tmp = $path . '.tmp.' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, $path);
}

/** Загрузка состояния + миграция старых date-ключей в source_mid. */
function tgmLoadState(array $cfg): array
{
    $path = tgmStatePath($cfg);
    $raw = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    if (!is_array($raw)) {
        $raw = [];
    }
    $mirrors = (isset($raw['mirrors']) && is_array($raw['mirrors'])) ? $raw['mirrors'] : [];
    $dirty = false;
    foreach ($raw as $key => $val) {
        if ($key === 'mirrors' || $key === '_' || !is_array($val)) {
            continue;
        }
        $sourceMid = (string) ($val['source_mid'] ?? '');
        if ($sourceMid === '') {
            continue;
        }
        $mirrors[$sourceMid] = [
            'tg_mid' => (string) ($val['mid'] ?? ''),
            'at' => (string) ($val['at'] ?? ''),
            'source_hash' => (string) ($val['source_hash'] ?? ''),
            'kind' => 'fresh',
        ];
        $dirty = true;
    }
    $state = [
        '_' => 'Зеркало ainow → tg_neuro. Ключ = source_mid (mid сообщения в MAX).',
        'mirrors' => $mirrors,
    ];
    if ($dirty) {
        tgmSaveState($cfg, $state);
    }
    return $state;
}

/** Markdown → HTML для Telegram (parse_mode=HTML). */
function tgmHtml(string $text): string
{
    $t = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '<a href="$2">$1</a>', $t) ?? $t;
    $t = preg_replace('/\*\*([^*]+)\*\*/u', '<b>$1</b>', $t) ?? $t;
    return $t;
}

/** GET/POST к MAX API (для platform-api2 нужен бандл доверия). */
function tgmApi(string $token, string $url, string $dataDir, ?array $payload = null): array
{
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
             CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'User-Agent: curl/8.13.0']];
    if ($payload !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    $ca = $dataDir . '/russian_ca_bundle.pem';
    if (is_file($ca)) {
        $opts[CURLOPT_CAINFO] = $ca;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        throw new RuntimeException('MAX API HTTP ' . $code . ' ' . $err . ' BODY=' . substr((string) $raw, 0, 200));
    }
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : [];
}

/**
 * Достаём текст и URL картинки из уже опубликованного сообщения ainow.
 * Режем только CTA-строку; реакция и финальный вопрос остаются.
 */
function tgmFetchSource(string $mid, array $cfg, string $dataDir): array
{
    $token = na100_secret($cfg['token_file']);
    $msg = tgmApi($token, 'https://platform-api2.max.ru/messages/' . rawurlencode($mid), $dataDir);
    $body = $msg['body'] ?? $msg;
    $text = (string) ($body['text'] ?? '');
    // CTA в тексте MAX приходит обычной строкой (без '>' — blockquote в markup не отражается).
    $text = preg_replace('/^\s*Подписывайтесь на\b.*$/mu', '', $text) ?? $text;
    $text = preg_replace('/\R{3,}/u', "\n\n", trim($text)) ?? $text;
    $image = '';
    foreach ((array) ($body['attachments'] ?? []) as $a) {
        if ((string) ($a['type'] ?? '') === 'image') {
            $image = (string) (($a['payload'] ?? [])['url'] ?? '');
            if ($image !== '') {
                break;
            }
        }
    }
    return ['text' => $text, 'image' => $image, 'hash' => hash('sha256', $text)];
}

/** Адаптация текста через gpt-oss-120b; провал модели → исходный текст. */
function tgmAdapt(string $text, array $cfg, array &$report): string
{
    $prompt = "Перепиши пост для канала «Избранное | AI Практик» в мессенджере Telegram. "
        . "Правила: первая строка — жирный заголовок с эмодзи до 60 знаков без точки; "
        . "весь текст до 1000 знаков; только факты из исходного поста, не выдумывай; "
        . "сохрани призыв к реакциям и итоговый вопрос, если они есть в исходном тексте; "
        . "слово «Telegram» можно использовать, когда речь идёт о мессенджере; "
        . "не добавляй никаких ссылок — ссылки будут отдельными кнопками; "
        . "верни только готовый текст.\n\nИСХОДНЫЙ ПОСТ:\n" . $text;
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

/**
 * Замена упоминаний YouTube на нейтральное «видеохостинг» (бэкфилл: исходник без
 * запрещённых слов). Падеж подбирается по предлогу, иначе — именительный.
 */
function tgmNeutralizeYoutube(string $text): string
{
    $pairs = [
        '/(?<![\p{L}\p{N}])(с|со)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинга',
        '/(?<![\p{L}\p{N}])(на)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинге',
        '/(?<![\p{L}\p{N}])(до)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинга',
        '/(?<![\p{L}\p{N}])(для)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинга',
        '/(?<![\p{L}\p{N}])(из|от)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинга',
        '/(?<![\p{L}\p{N}])(в)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинге',
        '/(?<![\p{L}\p{N}])(требований|требования|требование)\s+(?:youtube|you\s*tube)\b/iu' => '$1 видеохостинга',
    ];
    foreach ($pairs as $rx => $rep) {
        $text = preg_replace($rx, $rep, $text) ?? $text;
    }
    return preg_replace(
        '/(?<![\p{L}\p{N}])(?:you\s*tube|youtube|ютуб\p{L}*|ютюб\p{L}*)(?![\p{L}\p{N}])/iu',
        'видеохостинг',
        $text
    ) ?? $text;
}

/** Ограничение длины по границе предложения + эмодзи в заголовке. */
function tgmNormalize(string $body): string
{
    $body = preg_replace('/\R{2,}/u', "\n\n", trim($body)) ?? $body;
    if (mb_strlen($body, 'UTF-8') > TGM_BODY_MAX) {
        $cut = mb_substr($body, 0, TGM_BODY_MAX, 'UTF-8');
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
    return implode("\n", $lines);
}

/** Скачивание картинки с CDN MAX (без кастомного CA — бандл ломает i.oneme.ru). */
function tgmDownloadImage(string $url, string $dest, array &$report): bool
{
    $fp = fopen($dest, 'wb');
    if (!$fp) {
        $report[] = 'IMAGE_FAIL=open ' . $dest;
        return false;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
                            CURLOPT_USERAGENT => 'curl/8.13.0', CURLOPT_FILE => $fp]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($ok === false || $code < 200 || $code >= 300) {
        $report[] = 'IMAGE_FAIL=' . $code . ' ' . $err;
        @unlink($dest);
        return false;
    }
    $report[] = 'IMAGE_OK_BYTES=' . (is_file($dest) ? filesize($dest) : 0);
    return true;
}

/** Отправка через релей: две кнопки, HTML, opциональная обложка. */
function tgmSend(string $html, ?string $imagePath, string $dataDir, array &$report): string
{
    $secretFile = $dataDir . '/tg-relay-secret.txt';
    if (!is_file($secretFile)) {
        throw new RuntimeException('нет tg-relay-secret.txt');
    }
    $boundary = '----TGMRELAY' . bin2hex(random_bytes(12));
    $parts = [];
    $field = static function (string $name, string $value) use ($boundary, &$parts): void {
        $parts[] = "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
    };
    $field('secret', trim((string) file_get_contents($secretFile)));
    $field('chat_id', TGM_CHAT_ID);
    $field('text', $html);
    $field('button_url', TGM_TG_URL);
    $field('button_text', 'Мы в Telegram');
    $field('button2_url', TGM_MAX_URL);
    $field('button2_text', 'Мы в MAX');
    $payload = implode('', $parts);
    if ($imagePath !== null && is_file($imagePath)) {
        $payload .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo_file\"; filename=\"cover.png\"\r\n"
            . "Content-Type: " . (mime_content_type($imagePath) ?: 'image/png') . "\r\n\r\n"
            . file_get_contents($imagePath) . "\r\n";
    }
    $payload .= "--{$boundary}--\r\n";

    $ch = curl_init(TGM_RELAY_URL);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
                            CURLOPT_HTTPHEADER => ['Content-Type: multipart/form-data; boundary=' . $boundary],
                            CURLOPT_POSTFIELDS => $payload]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        throw new RuntimeException('relay HTTP ' . $code . ' ' . $err . ' BODY=' . substr((string) $raw, 0, 300));
    }
    $resp = json_decode((string) $raw, true);
    if (!is_array($resp) || empty($resp['ok'])) {
        throw new RuntimeException('relay not ok: ' . substr((string) $raw, 0, 300));
    }
    $mid = (string) (($resp['result'] ?? [])['message_id'] ?? '');
    $report[] = 'TG_MID=' . $mid;
    return $mid;
}

/**
 * Основная точка входа: опубликовать одно сообщение ainow как зеркало.
 * \$kind = fresh (событие) | backfill (старый пост по одному в день).
 */
function tgmPublish(string $sourceMid, string $dataDir, string $kind = 'fresh',
                    ?string $localImage = null): array
{
    $cfg = na100_config();
    $lockPath = $cfg['queue_dir'] . '/telegram-mirror.lock';
    $lock = fopen($lockPath, 'c+');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['SKIP' => 'mirror lock busy'];
    }
    $report = ['SOURCE_MID=' . $sourceMid, 'KIND=' . $kind];
    try {
        $state = tgmLoadState($cfg);
        if (isset($state['mirrors'][$sourceMid])) {
            $report[] = 'SKIP already mirrored tg_mid=' . $state['mirrors'][$sourceMid]['tg_mid'];
            return $report;
        }
        $src = tgmFetchSource($sourceMid, $cfg, $dataDir);
        if ($src['text'] === '') {
            $report[] = 'SKIP: пустой текст';
            return $report;
        }
        $report[] = 'SRC_LEN=' . mb_strlen($src['text'], 'UTF-8');

        // Бэкфилл: запрещённое слово YouTube заменяем нейтральным «видеохостинг»
        // (решение владельца 14.12.2026), иначе гейт forbidden_orgs не пропустит пост.
        if ($kind === 'backfill') {
            $src['text'] = tgmNeutralizeYoutube($src['text']);
            $report[] = 'YOUTUBE_NEUTRALIZED=1';
        }

        // safety: запрещённые организации (кроме упоминаний Telegram/мессенджеров) и ссылки.
        $patternsData = na100_load_patterns($cfg);
        $pats = array_values(array_filter(
            na100_pattern_list($patternsData, 'patterns'),
            static fn($p) => !preg_match('/telegram|телеграм|мессенджер/i', (string) $p)));
        $hit = na100_match_patterns(mb_strtolower($src['text'], 'UTF-8'), $pats);
        if ($hit !== '') {
            $report[] = 'FAIL FORBIDDEN=' . $hit;
            return $report;
        }

        // Механическая обработка (без ИИ-агента): текст как есть.
        $body = tgmNormalize($src['text']);
        $report[] = 'ADAPT=SKIPPED-MODE';
        // В тексте не должно быть посторонних ссылок (они уходят в кнопки).
        // Исключение — бэкфилл: публикуем старый исходник как есть, ссылки в нём часть текста.
        if ($kind !== 'backfill' && preg_match_all('/https?:\/\/[^\s<]+/u', $body, $links)) {
            foreach (($links[0] ?? []) as $url) {
                if (!in_array($url, [TGM_MAX_URL, TGM_TG_URL, $cfg['ainow_url'], $cfg['cta_url']], true)) {
                    $report[] = 'FAIL LINK=' . $url;
                    return $report;
                }
            }
        }
        if ($kind === 'backfill') {
            $report[] = 'LINKS_ALLOWED=backfill';
        }
        $html = tgmHtml($body);
        $report[] = 'BODY_LEN=' . mb_strlen($body, 'UTF-8');

        // Медиа: сначала локальная обложка (надёжно), затем CDN MAX, иначе текст.
        // По умолчанию выключено: caption к фото ограничен 1024 символами.
        $imagePath = null;
        $isTemp = false;
        if (!TGM_MEDIA_ENABLED) {
            $localImage = null;
        }
        if ($localImage !== null && is_file($localImage)) {
            $ext = strtolower(pathinfo($localImage, PATHINFO_EXTENSION));
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                $imagePath = $localImage;
                $report[] = 'IMAGE_LOCAL=' . basename($localImage)
                          . ' BYTES=' . filesize($localImage);
            }
        }
        if (TGM_MEDIA_ENABLED && $imagePath === null && $src['image'] !== '') {
            $tmp = $cfg['queue_dir'] . '/tg-mirror-' . getmypid() . '.img';
            if (tgmDownloadImage($src['image'], $tmp, $report)) {
                $imagePath = $tmp;
                $isTemp = true;
                $report[] = 'IMAGE_SRC=cdn';
            }
        }
        try {
            $tgMid = tgmSend($html, $imagePath, $dataDir, $report);
        } catch (Throwable $e) {
            if ($imagePath === null) {
                throw $e;
            }
            // Фото не ушло (размер/лимит релея/Telegram) — отправляем текст.
            $report[] = 'PHOTO_FAIL=' . mb_substr($e->getMessage(), 0, 160) . ' RETRY_TEXT';
            $tgMid = tgmSend($html, null, $dataDir, $report);
        }
        if ($isTemp && is_file($imagePath)) {
            @unlink($imagePath);
        }
        $state['mirrors'][$sourceMid] = [
            'tg_mid' => $tgMid,
            'at' => date('c'),
            'source_hash' => $src['hash'],
            'kind' => $kind,
        ];
        tgmSaveState($cfg, $state);
        $report[] = 'OK';
    } catch (Throwable $e) {
        $report[] = 'FAIL=' . $e->getMessage();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    $reportFile = $cfg['queue_dir'] . '/telegram-mirror-' . date('Y-m-d') . '-' . $kind . '.txt';
    file_put_contents($reportFile, implode("\n", $report) . "\n", FILE_APPEND | LOCK_EX);
    return $report;
}
