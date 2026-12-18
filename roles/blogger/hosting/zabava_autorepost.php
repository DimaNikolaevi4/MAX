<?php
/**
 * zabava_autorepost.php — старая схема автопубликации «Забавного» на хостинге.
 *
 * По слоту 19:30 (если на сегодня нет approved-поста плана и ещё не было
 * автоповтора): берёт историю канала MAX, выбирает случайный старый пост
 * с текстом и медиа (видео/фото) без призыва подписаться и без ссылок,
 * скачивает медиа, добавляет случайный призыв из пула (окно 6), публикует
 * новый пост, удаляет старый и запоминает источник, чтобы не повторяться.
 *
 * CLI: php zabava_autorepost.php [--dry-run] [--run]
 *   по умолчанию dry-run; реальная публикация только с --run.
 */
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

const ZAR_API = 'https://platform-api2.max.ru';
const ZAR_CA = '/home/m/mitiba/0s3/blogger-data/russian_ca_bundle.pem';
const ZAR_CTA_FILE = 'zabava_cta.json';
const ZAR_STATE_FILE = 'state/zabava_autorepost.json';

/** HTTP-запрос к MAX API. Возвращает [code, body, err, content-type]. */
function zar_http(string $url, string $method = 'GET', array $headers = [],
                  ?string $body = null, int $timeout = 60): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    if (is_file(ZAR_CA)) {
        $opts[CURLOPT_CAINFO] = ZAR_CA;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return [$code, $resp === false ? '' : (string) $resp, $err, $ctype];
}

/** JSON-запрос к MAX API. Возвращает [code, data|null, raw, err]. */
function zar_api_json(string $token, string $method, string $path, ?array $payload = null): array
{
    $headers = [
        'Authorization: ' . $token,
        'User-Agent: MAX-blogger-cron/1.0',
    ];
    $body = null;
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
    [$code, $raw, $err] = zar_http(ZAR_API . $path, $method, $headers, $body, 90);
    $data = json_decode($raw, true);
    return [$code, is_array($data) ? $data : null, $raw, $err];
}

function zar_load_json(string $path, array $default): array
{
    if (!is_file($path)) {
        return $default;
    }
    $data = json_decode((string) @file_get_contents($path), true);
    return is_array($data) ? $data : $default;
}

function zar_write_json(string $path, array $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, $path);
}

/** Кандидаты из истории канала: текст + только фото/видео, без CTA и ссылок. */
function zar_candidates(array $messages, array $state): array
{
    $used = (array) ($state['used_sources'] ?? []);
    $out = [];
    foreach ($messages as $m) {
        $body = (array) ($m['body'] ?? []);
        $mid = trim((string) ($body['mid'] ?? ''));
        $url = trim((string) ($m['url'] ?? ''));
        $slug = $url !== '' ? basename(rtrim($url, '/')) : '';
        if ($mid === '' || isset($used[$mid]) || ($slug !== '' && isset($used[$slug]))) {
            continue;
        }
        $text = trim((string) ($body['text'] ?? ''));
        if ($text === '') {
            continue;
        }
        $atts = (array) ($body['attachments'] ?? []);
        if (!$atts) {
            continue;
        }
        $media = [];
        $ok = true;
        foreach ($atts as $a) {
            $type = (string) ($a['type'] ?? '');
            $u = (string) ($a['payload']['url'] ?? '');
            if (!in_array($type, ['image', 'video'], true) || $u === '') {
                $ok = false;
                break;
            }
            $media[] = ['type' => $type, 'url' => $u];
        }
        if (!$ok || !$media) {
            continue;
        }
        $low = mb_strtolower($text, 'UTF-8');
        if (str_contains($low, 'подпишись') || str_contains($low, 'подписывайтесь')) {
            continue;
        }
        if (str_contains($low, 'http') || str_contains($low, 'max.ru/')) {
            continue;
        }
        if (str_contains($text, '**') || str_contains($text, '](')) {
            continue;
        }
        if (mb_strlen($text, 'UTF-8') > 800) {
            continue;
        }
        $out[] = [
            'mid' => $mid,
            'url' => $url,
            'slug' => $slug,
            'text' => $text,
            'attachments' => $media,
        ];
    }
    return $out;
}

/** Выбрать призыв из пула вне последних 6 использованных. */
function zar_pick_cta(string $ctaFile): array
{
    $data = zar_load_json($ctaFile, []);
    $pool = array_values(array_filter((array) ($data['pool'] ?? []),
        static fn($p): bool => is_string($p) && trim($p) !== ''));
    if (!$pool) {
        return ['', []];
    }
    $recent = array_values(array_filter((array) ($data['recent'] ?? []),
        static fn($p): bool => is_string($p) && trim($p) !== ''));
    $blocked = array_slice($recent, -6);
    $available = array_values(array_diff($pool, $blocked));
    if (!$available) {
        $available = $pool;
    }
    $phrase = $available[random_int(0, count($available) - 1)];
    return [$phrase, $data];
}

function zar_format_cta(string $phrase): string
{
    $markdown = '**[Забавное](https://max.ru/channel_zabava)**';
    return preg_replace('/Забавное/u', $markdown, $phrase, 1) ?? $phrase;
}

/** Проверка запрещённых организаций (fail-closed, как в post_cron). */
function zar_forbidden_hit(string $text, string $dataDir): string
{
    $path = $dataDir . '/forbidden_orgs.json';
    if (!is_file($path)) {
        return 'нет forbidden_orgs.json';
    }
    $cfg = json_decode((string) @file_get_contents($path), true);
    if (!is_array($cfg)) {
        return 'битый forbidden_orgs.json';
    }
    foreach ((array) ($cfg['patterns'] ?? []) as $p) {
        $pat = trim(is_array($p) ? (string) ($p['pattern'] ?? '') : (string) $p);
        if ($pat === '') {
            continue;
        }
        $rx = str_starts_with($pat, 're:')
            ? '/' . substr($pat, 3) . '/iu'
            : '/\b' . preg_quote($pat, '/') . '\b/iu';
        if (@preg_match($rx, $text) === 1) {
            return $pat;
        }
    }
    return '';
}

/** Скачать вложение во временный файл. Возвращает путь или null. */
function zar_download_media(string $url, string $type, string $dir, int $index): ?string
{
    $tmp = $dir . '/media-' . $index . '.bin';
    $fp = fopen($tmp, 'wb');
    if (!$fp) {
        return null;
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 300,
        CURLOPT_USERAGENT => 'MAX-blogger-cron/1.0',
    ];
    if (is_file(ZAR_CA)) {
        $opts[CURLOPT_CAINFO] = ZAR_CA;
    }
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fp);
    if ($ok === false || $code < 200 || $code >= 300 || !is_file($tmp) || filesize($tmp) <= 0) {
        @unlink($tmp);
        return null;
    }
    if (str_contains($ctype, 'video')) {
        $ext = '.mp4';
    } elseif (str_contains($ctype, 'jpeg') || str_contains($ctype, 'jpg')) {
        $ext = '.jpg';
    } elseif (str_contains($ctype, 'png')) {
        $ext = '.png';
    } elseif (str_contains($ctype, 'webp')) {
        $ext = '.webp';
    } else {
        $ext = $type === 'video' ? '.mp4' : '.jpg';
    }
    $dest = $dir . '/media-' . $index . $ext;
    if (!rename($tmp, $dest)) {
        @unlink($tmp);
        return null;
    }
    return $dest;
}

/** Загрузить медиа в MAX: POST /uploads?type=... -> POST файла -> token. */
function zar_upload_media(string $token, string $path): ?array
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $video = in_array($ext, ['mp4', 'mov', 'mkv', 'webm'], true);
    $kind = $video ? 'video' : 'image';
    $mime = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime',
             'mkv' => 'video/x-matroska', 'webm' => 'video/webm',
             'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
             'png' => 'image/png', 'webp' => 'image/webp',
             'gif' => 'image/gif'][$ext] ?? 'application/octet-stream';
    [$code, $head] = zar_api_json($token, 'POST', '/uploads?type=' . $kind, []);
    $upUrl = (string) ($head['url'] ?? '');
    if ($code !== 200 || $upUrl === '') {
        return null;
    }
    $ch = curl_init($upUrl);
    $opts = [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 300,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token],
        CURLOPT_POSTFIELDS => ['data' => new CURLFile($path, $mime, basename($path))],
    ];
    if (is_file(ZAR_CA)) {
        $opts[CURLOPT_CAINFO] = ZAR_CA;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $code < 200 || $code >= 300) {
        return null;
    }
    $done = json_decode((string) $resp, true);
    $mediaToken = $done['photos']['0']['token'] ?? $done['videos']['0']['token']
        ?? $head['token'] ?? null;
    return $mediaToken ? ['kind' => $kind, 'token' => (string) $mediaToken] : null;
}

/** Опубликовать новый пост с вложениями. */
function zar_publish(string $token, int $chatId, string $text, array $attachments): array
{
    $payload = [
        'text' => $text,
        'format' => 'markdown',
        'notify' => true,
    ];
    if ($attachments) {
        $payload['attachments'] = $attachments;
    }
    $delays = [3, 6, 10, 15];
    for ($try = 0; ; $try++) {
        [$code, $data, $raw] = zar_api_json($token, 'POST',
            '/messages?chat_id=' . $chatId, $payload);
        $mid = (string) ($data['message']['body']['mid'] ?? '');
        if ($code === 200 && $mid !== '') {
            return ['ok' => true, 'mid' => $mid,
                    'url' => (string) ($data['message']['url'] ?? '')];
        }
        if ($try < count($delays) && str_contains($raw, 'attachment.not.ready')) {
            sleep($delays[$try]);
            continue;
        }
        return ['ok' => false, 'error' => 'HTTP ' . $code . ': ' . substr($raw, 0, 220)];
    }
}

/** Удалить исходный пост. Возвращает [ok, сообщение]. */
function zar_delete_source(string $token, string $mid): array
{
    [$code, $raw] = zar_api_json($token, 'DELETE',
        '/messages?message_id=' . rawurlencode($mid));
    if ($code === 200 || $code === 404) {
        return [true, 'HTTP ' . $code];
    }
    return [false, 'HTTP ' . $code . ': ' . substr($raw, 0, 200)];
}

function zar_cleanup_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
}

/**
 * Один проход старой схемы. Возвращает отчёт; при dry ничего не меняет.
 */
function zabava_autorepost_run(array $conf, string $dataDir, bool $dry = false,
                               ?callable $log = null): array
{
    $log = $log ?? static function (string $m): void {
        echo date('c') . ' ' . $m . "\n";
    };
    $tag = '[zabava]';
    $tokenFile = (string) ($conf['token_file'] ?? '');
    $chatId = (int) ($conf['chat_id'] ?? 0);
    if ($tokenFile === '' || !is_file($tokenFile) || $chatId === 0) {
        $log("$tag FAIL autorepost: нет файла токена или chat_id");
        return ['ok' => false, 'error' => 'no token/chat'];
    }
    $token = trim((string) @file_get_contents($tokenFile));
    if ($token === '') {
        $log("$tag FAIL autorepost: пустой токен");
        return ['ok' => false, 'error' => 'empty token'];
    }
    $lockFile = $dataDir . '/state/zabava_autorepost.lock';
    $lock = @fopen($lockFile, 'c+');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        $log("$tag autorepost skip: уже идёт другой запуск");
        return ['ok' => false, 'error' => 'locked'];
    }
    try {
        $stateFile = $dataDir . '/' . ZAR_STATE_FILE;
        $state = zar_load_json($stateFile, ['used_sources' => [], 'last_date' => '', 'history' => []]);
        $today = date('Y-m-d');

        [$code, $data, $raw, $err] = zar_api_json($token, 'GET',
            '/messages?chat_id=' . $chatId . '&count=100');
        if ($code !== 200 || !is_array($data) || !isset($data['messages'])) {
            $log("$tag FAIL autorepost: GET /messages HTTP $code " . substr($raw, 0, 160));
            return ['ok' => false, 'error' => 'GET messages HTTP ' . $code];
        }
        $messages = (array) $data['messages'];
        $cands = zar_candidates($messages, $state);
        $log("$tag autorepost: история=" . count($messages) . " кандидатов=" . count($cands));
        if (!$cands) {
            $log("$tag FAIL autorepost: подходящих старых постов без призыва нет");
            return ['ok' => false, 'error' => 'no candidates'];
        }
        $source = $cands[random_int(0, count($cands) - 1)];

        $ctaFile = $dataDir . '/' . ZAR_CTA_FILE;
        [$phrase, $ctaData] = zar_pick_cta($ctaFile);
        if ($phrase === '' || !str_contains($phrase, 'Забавное')) {
            $log("$tag FAIL autorepost: нет подходящей фразы в $ctaFile");
            return ['ok' => false, 'error' => 'no cta phrase'];
        }
        $cta = zar_format_cta($phrase);
        $body = trim($source['text']);
        $body = preg_replace('/\.+\s*$/u', '', $body) ?? $body;
        $body = trim($body);
        if ($body === '') {
            $log("$tag FAIL autorepost: пустой текст после чистки");
            return ['ok' => false, 'error' => 'empty body'];
        }
        $newText = $body . "\n\n" . $cta;
        if (mb_strlen($newText, 'UTF-8') > 4000) {
            $log("$tag FAIL autorepost: текст длиннее 4000 знаков");
            return ['ok' => false, 'error' => 'text too long'];
        }
        $forbidden = zar_forbidden_hit($newText, $dataDir);
        if ($forbidden !== '') {
            $log("$tag FAIL autorepost: запрещённая организация $forbidden");
            return ['ok' => false, 'error' => 'forbidden: ' . $forbidden];
        }
        $types = array_values(array_unique(array_column($source['attachments'], 'type')));
        $brief = mb_substr($body, 0, 90, 'UTF-8');
        $log("$tag autorepost выбран источник: " . ($source['slug'] ?: $source['mid'])
            . " mid=" . $source['mid'] . " media=" . count($source['attachments'])
            . " (" . implode(',', $types) . ") текст=\"" . $brief . "\" cta=\"" . $phrase . "\"");
        if ($dry) {
            $log("$tag autorepost WOULD publish новый пост и удалить старый (" . $source['mid'] . ")");
            return ['ok' => true, 'dry' => true, 'source_mid' => $source['mid'],
                    'source_slug' => $source['slug'], 'cta' => $phrase];
        }

        $tempDir = $dataDir . '/tmp/zabava-autorepost-' . $today . '-' . bin2hex(random_bytes(3));
        if (!is_dir($tempDir) && !mkdir($tempDir, 0700, true)) {
            $log("$tag FAIL autorepost: не создан временный каталог");
            return ['ok' => false, 'error' => 'temp dir'];
        }
        try {
            $attachments = [];
            foreach ($source['attachments'] as $i => $att) {
                $file = zar_download_media((string) $att['url'], (string) $att['type'], $tempDir, $i + 1);
                if ($file === null) {
                    $log("$tag FAIL autorepost: не скачалось вложение #" . ($i + 1));
                    return ['ok' => false, 'error' => 'download media'];
                }
                $up = zar_upload_media($token, $file);
                if ($up === null) {
                    $log("$tag FAIL autorepost: не загрузилось вложение #" . ($i + 1));
                    return ['ok' => false, 'error' => 'upload media'];
                }
                $attachments[] = ['type' => $up['kind'], 'payload' => ['token' => $up['token']]];
            }
            $pub = zar_publish($token, $chatId, $newText, $attachments);
            if (!$pub['ok']) {
                $log("$tag FAIL autorepost: публикация: " . $pub['error']);
                return ['ok' => false, 'error' => $pub['error']];
            }
            $newMid = (string) $pub['mid'];
            $newUrl = (string) $pub['url'];
            $log("$tag autorepost OK: новый пост mid=" . $newMid
                . ($newUrl !== '' ? " url=" . $newUrl : '')
                . " (источник " . ($source['slug'] ?: $source['mid']) . ")");

            [$deleted, $delMsg] = zar_delete_source($token, $source['mid']);
            if ($deleted) {
                $log("$tag autorepost: старый пост удалён mid=" . $source['mid'] . " (" . $delMsg . ")");
            } else {
                $log("$tag WARN autorepost: старый пост не удалён mid=" . $source['mid'] . " (" . $delMsg . ")");
            }

            // Обновить окно CTA (последние 6) и использованные источники.
            $recent = array_values((array) ($ctaData['recent'] ?? []));
            $recent[] = $phrase;
            $ctaData['recent'] = array_slice($recent, -6);
            zar_write_json($ctaFile, $ctaData);
            $state['used_sources'][$source['mid']] = $today;
            if ($source['slug'] !== '') {
                $state['used_sources'][$source['slug']] = $today;
            }
            $state['last_date'] = $today;
            $history = (array) ($state['history'] ?? []);
            $history[] = [
                'date' => $today,
                'at' => date('c'),
                'source_mid' => $source['mid'],
                'source_slug' => $source['slug'],
                'new_mid' => $newMid,
                'new_url' => $newUrl,
                'cta' => $phrase,
                'source_deleted' => $deleted,
            ];
            $state['history'] = array_slice($history, -40);
            zar_write_json($stateFile, $state);
            return ['ok' => true, 'mid' => $newMid, 'url' => $newUrl,
                    'source_mid' => $source['mid'], 'source_slug' => $source['slug'],
                    'cta' => $phrase, 'deleted' => $deleted];
        } finally {
            zar_cleanup_dir($tempDir);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Хук из post_cron.php: автоповтор только в окне 19:30–19:59, если на сегодня
 * не было обычного поста плана и автоповтор ещё не выполнялся.
 */
function zabava_maybe_autorepost(string $slug, array $conf, bool $isDry, string $dataDir): void
{
    if ($slug !== 'zabava') {
        return;
    }
    $today = date('Y-m-d');
    $state = function_exists('loadState') ? loadState($conf['state_file'])
        : zar_load_json($conf['state_file'], []);
    if (!empty($state['ghost'])) {
        logLine('[zabava] autorepost skip: ghost-режим');
        return;
    }
    foreach (array_keys((array) ($state['published'] ?? [])) as $name) {
        if (str_starts_with((string) $name, $today . '-')) {
            return; // на сегодня уже был пост плана
        }
    }
    $auto = zar_load_json($dataDir . '/' . ZAR_STATE_FILE, []);
    if ((string) ($auto['last_date'] ?? '') === $today) {
        return; // автоповтор сегодня уже был
    }
    if (!$isDry) {
        $hm = date('H:i');
        if ($hm < '19:30' || $hm >= '20:00') {
            logLine('[zabava] autorepost skip: окно 19:30–19:59, сейчас ' . $hm);
            return;
        }
    }
    zabava_autorepost_run($conf, $dataDir, $isDry, 'logLine');
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $dry = !in_array('--run', $argv ?? [], true);
    $dataDir = '/home/m/mitiba/0s3/blogger-data';
    $conf = [
        'token_file' => $dataDir . '/zabava_token.txt',
        'chat_id' => -71021572420957,
    ];
    $res = zabava_autorepost_run($conf, $dataDir, $dry);
    exit(!empty($res['ok']) ? 0 : 1);
}
