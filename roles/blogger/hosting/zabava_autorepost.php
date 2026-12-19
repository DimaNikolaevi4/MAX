<?php
/**
 * zabava_autorepost.php — пул-автоповтор «Забавного» на хостинге.
 *
 * Пул = ВСЕ посты канала, собранные постранично (from=<timestamp>), с тегами:
 *   media       — только медиа, без текста (не кандидат);
 *   text        — медиа + текст без призыва;
 *   text_cta    — медиа + текст + призыв.
 *
 * Обход от самого старого поста к newest, курсор и pass сохраняются в
 * /0s3/blogger-data/state/zabava_pool.json. Кандидат — text/text_cta, у которого
 * last_used_at старше 180 дней. Найденный кандидат публикуется заново со свежей
 * CTA-фразой, исходник удаляется, запись в пуле заменяется новой.
 * Дойдя до конца пула, скрипт полностью сверяет пул с каналом и делает второй
 * проход с начала. Если и во второй раз кандидатов нет — останавливается
 * (без публикации), чтобы не уйти в бесконечный цикл.
 *
 * CLI:  php zabava_autorepost.php             — DRY (по умолчанию)
 *       php zabava_autorepost.php --run       — реальный проход
 * WEB:  zabava_pool_web.php?s=<секрет>        — DRY
 *       zabava_pool_web.php?s=<секрет>&go=1   — реальный проход
 */
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

const ZAR_API = 'https://platform-api2.max.ru';
const ZAR_CA = '/home/m/mitiba/0s3/blogger-data/russian_ca_bundle.pem';
const ZAR_CTA_FILE = 'zabava_cta.json';
const ZAR_STATE_FILE = 'state/zabava_autorepost.json';
const ZAR_POOL_FILE = 'state/zabava_pool.json';
const ZAR_INTERVAL_DAYS = 180;
const ZAR_BODY_MAX = 800;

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
    $headers = ['Authorization: ' . $token, 'User-Agent: MAX-blogger-cron/2.0'];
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
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        return;
    }
    $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, $path);
}

/** Выбрать призыв из пула вне последних 6 использованных. */
function zar_pick_cta(string $ctaFile): array
{
    $data = zar_load_json($ctaFile, []);
    $pool = array_values(array_filter((array) ($data['pool'] ?? []),
        static fn($p): bool => is_string($p) && trim($p) !== ''));
    if (!$pool) {
        return ['', $data];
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
        CURLOPT_USERAGENT => 'MAX-blogger-cron/2.0',
    ];
    if (is_file(ZAR_CA)) {
        $opts[CURLOPT_CAINFO] = ZAR_CA;
    }
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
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

function zar_publish(string $token, int $chatId, string $text, array $attachments): array
{
    $payload = ['text' => $text, 'format' => 'markdown', 'notify' => true];
    if ($attachments) {
        $payload['attachments'] = $attachments;
    }
    $delays = [3, 6, 10, 15];
    for ($try = 0; ; $try++) {
        [$code, $data, $raw] = zar_api_json($token, 'POST', '/messages?chat_id=' . $chatId, $payload);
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

function zar_delete_source(string $token, string $mid): array
{
    [$code, $raw] = zar_api_json($token, 'DELETE', '/messages?message_id=' . rawurlencode($mid));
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

/* -------------------------- пул постов -------------------------- */

function zar_msg_ts(array $m): int
{
    return (int) ($m['timestamp'] ?? ($m['body']['timestamp'] ?? 0));
}

/** Чистый текст без призыва подписаться. */
function zar_body_clean(string $text): string
{
    $t = preg_replace('/\s*Подписывайтесь на\b.*$/us', '', $text) ?? $text;
    $t = preg_replace('/\s*Подпишись на\b.*$/us', '', $t) ?? $t;
    return trim($t);
}

function zar_has_cta(string $text): bool
{
    return str_contains($text, 'Подпишись на') || str_contains($text, 'Подписывайтесь на');
}

/** Тег поста: media / text / text_cta. */
function zar_kind(string $text, array $media): string
{
    if (!$media) {
        return 'media';
    }
    if ($text === '') {
        return 'media';
    }
    return zar_has_cta($text) ? 'text_cta' : 'text';
}

/** Запись пула из сообщения MAX. */
function zar_entry_from_message(array $m): array
{
    $b = (array) ($m['body'] ?? []);
    $text = trim((string) ($b['text'] ?? ''));
    $media = [];
    foreach ((array) ($b['attachments'] ?? []) as $a) {
        $type = (string) ($a['type'] ?? '');
        $url = (string) ($a['payload']['url'] ?? '');
        if (in_array($type, ['image', 'video'], true) && $url !== '') {
            $media[] = ['type' => $type, 'url' => $url];
        }
    }
    $clean = zar_body_clean($text);
    // Тег определяется по ОРИГИНАЛЬному тексту: CTA срезается только для body_clean.
    $kind = zar_kind($text, $media);
    $ts = zar_msg_ts($m);
    $date = $ts > 0 ? date('Y-m-d', (int) ($ts / 1000)) : '';
    $url = (string) ($m['url'] ?? '');
    return [
        'mid' => (string) ($b['mid'] ?? ''),
        'url' => $url,
        'slug' => $url !== '' ? basename(rtrim($url, '/')) : '',
        'date' => $date,
        'timestamp' => $ts,
        'kind' => $kind,
        'body_clean' => $clean,
        'media' => $media,
        // Для уже существующих CTA-постов считаем, что они использованы в день публикации.
        'last_used_at' => $kind === 'text_cta' ? $date : null,
        'status' => 'active',
    ];
}

/** Все сообщения канала: count <= 100, обход назад через from=<timestamp>. */
function zar_fetch_all_messages(string $token, int $chatId): array
{
    $all = [];
    $seen = [];
    $cursor = null;
    for ($page = 0; $page < 30; $page++) {
        $path = '/messages?chat_id=' . $chatId . '&count=100';
        if ($cursor !== null) {
            $path .= '&from=' . $cursor;
        }
        [$code, $data] = zar_api_json($token, 'GET', $path);
        if ($code !== 200 || !is_array($data) || empty($data['messages'])) {
            break;
        }
        $batch = (array) $data['messages'];
        foreach ($batch as $m) {
            $bodyArr = (array) ($m['body'] ?? []);
            $mid = (string) ($bodyArr['mid'] ?? '');
            if ($mid !== '' && !isset($seen[$mid])) {
                $seen[$mid] = true;
                $all[] = $m;
            }
        }
        $times = [];
        foreach ($batch as $m) {
            $ts = zar_msg_ts($m);
            if ($ts > 0) {
                $times[] = $ts;
            }
        }
        if (!$times || count($batch) < 100) {
            break;
        }
        $oldest = min($times);
        if ($cursor !== null && $oldest >= $cursor) {
            break;
        }
        $cursor = $oldest - 1;
    }
    usort($all, static fn(array $a, array $b): int => zar_msg_ts($a) <=> zar_msg_ts($b));
    return $all;
}

/** Построить пул из канала (если файла ещё нет). */
function zar_build_pool(string $token, int $chatId, string $today): array
{
    $entries = [];
    foreach (zar_fetch_all_messages($token, $chatId) as $m) {
        $e = zar_entry_from_message($m);
        if ($e['mid'] !== '') {
            $entries[] = $e;
        }
    }
    return [
        'cursor' => 0,
        'pass' => 1,
        'interval_days' => ZAR_INTERVAL_DAYS,
        'last_run' => '',
        'last_stop' => '',
        'last_date' => '',
        'used_sources' => [],
        'history' => [],
        'posts' => $entries,
    ];
}

function zar_pool_load(string $path, string $token, int $chatId, string $today): array
{
    if (is_file($path)) {
        $pool = zar_load_json($path, []);
        if (!empty($pool['posts']) && is_array($pool['posts'])) {
            return $pool;
        }
    }
    $pool = zar_build_pool($token, $chatId, $today);
    zar_write_json($path, $pool);
    return $pool;
}

function zar_pool_save(string $path, array $pool): void
{
    zar_write_json($path, $pool);
}

/** Можно ли использовать запись как источник. */
function zar_pool_is_candidate(array $e, string $today, int $interval): bool
{
    if (($e['status'] ?? 'active') !== 'active') {
        return false;
    }
    if (!in_array((string) ($e['kind'] ?? ''), ['text', 'text_cta'], true)) {
        return false;
    }
    $body = trim((string) ($e['body_clean'] ?? ''));
    if ($body === '' || mb_strlen($body, 'UTF-8') > ZAR_BODY_MAX) {
        return false;
    }
    if (empty($e['media'])) {
        return false;
    }
    $used = (string) ($e['last_used_at'] ?? '');
    if ($used === '') {
        return true;
    }
    $cutoff = date('Y-m-d', strtotime($today . ' -' . $interval . ' days'));
    return strcmp($used, $cutoff) < 0;
}

/** Первый кандидат, начиная с индекса $from. */
function zar_pool_find(array $pool, int $from, string $today, int $interval): ?int
{
    $posts = (array) ($pool['posts'] ?? []);
    $n = count($posts);
    for ($i = max(0, $from); $i < $n; $i++) {
        if (zar_pool_is_candidate((array) $posts[$i], $today, $interval)) {
            return $i;
        }
    }
    return null;
}

/**
 * Полная сверка пула с каналом: пропавшие помечаем deleted, новые добавляем.
 * Возвращает [pool, добавлено, удалено].
 */
function zar_pool_reconcile(string $path, string $token, int $chatId, array $pool): array
{
    $actual = [];
    foreach (zar_fetch_all_messages($token, $chatId) as $m) {
        $e = zar_entry_from_message($m);
        if ($e['mid'] !== '') {
            $actual[$e['mid']] = $e;
        }
    }
    $posts = (array) ($pool['posts'] ?? []);
    $seen = [];
    $removed = 0;
    foreach ($posts as $i => $e) {
        $mid = (string) ($e['mid'] ?? '');
        if ($mid !== '' && isset($actual[$mid])) {
            $seen[$mid] = true;
            // Тег и медиа мог измениться — подтягиваем к факту.
            $posts[$i]['kind'] = $actual[$mid]['kind'];
            $posts[$i]['body_clean'] = $actual[$mid]['body_clean'];
            $posts[$i]['media'] = $actual[$mid]['media'];
            $posts[$i]['status'] = 'active';
        } elseif (($e['status'] ?? 'active') !== 'deleted') {
            $posts[$i]['status'] = 'deleted';
            $removed++;
        }
    }
    $added = 0;
    foreach ($actual as $mid => $e) {
        if (!isset($seen[$mid])) {
            $posts[] = $e;
            $added++;
        }
    }
    $pool['posts'] = $posts;
    zar_pool_save($path, $pool);
    return [$pool, $added, $removed];
}

/** Один проход пул-автоповтора. При $dry ничего не меняет. */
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
        $today = date('Y-m-d');
        $poolFile = $dataDir . '/' . ZAR_POOL_FILE;
        $pool = zar_pool_load($poolFile, $token, $chatId, $today);
        $n = count((array) ($pool['posts'] ?? []));
        $interval = (int) ($pool['interval_days'] ?? ZAR_INTERVAL_DAYS);
        $cursor = (int) ($pool['cursor'] ?? 0);
        $pass = (int) ($pool['pass'] ?? 1);
        $log("$tag pool: записей=$n курсор=$cursor проход=$pass интервал=$interval дн.");

        $idx = zar_pool_find($pool, $cursor, $today, $interval);
        if ($idx === null && $pass === 1) {
            $log("$tag pool: конец пула — полная сверка с каналом");
            [$pool, $added, $removed] = zar_pool_reconcile($poolFile, $token, $chatId, $pool);
            $log("$tag pool: сверка добавлено=$added помечено_удалёнными=$removed");
            $pass = 2;
            $cursor = 0;
            $pool['pass'] = $pass;
            $pool['cursor'] = $cursor;
            $idx = zar_pool_find($pool, $cursor, $today, $interval);
        }
        if ($idx === null) {
            $pool['pass'] = 1;
            $pool['cursor'] = 0;
            $pool['last_stop'] = $today;
            $pool['last_run'] = date('c');
            zar_pool_save($poolFile, $pool);
            $log("$tag STOP: кандидатов нет и после второго прохода — публикации нет (зацикливание предотвращено)");
            return ['ok' => true, 'stopped' => true, 'reason' => 'no candidates after 2 passes'];
        }

        $posts = (array) $pool['posts'];
        $source = (array) $posts[$idx];
        $body = trim((string) ($source['body_clean'] ?? ''));
        $body = preg_replace('/\.+\s*$/u', '', $body) ?? $body;
        $body = trim($body);
        if ($body === '') {
            $log("$tag FAIL: пустой текст после чистки (запись $idx)");
            return ['ok' => false, 'error' => 'empty body'];
        }
        $ctaFile = $dataDir . '/' . ZAR_CTA_FILE;
        [$phrase, $ctaData] = zar_pick_cta($ctaFile);
        if ($phrase === '' || !str_contains($phrase, 'Забавное')) {
            $log("$tag FAIL: нет подходящей фразы в $ctaFile");
            return ['ok' => false, 'error' => 'no cta phrase'];
        }
        $newText = $body . "\n\n" . zar_format_cta($phrase);
        if (mb_strlen($newText, 'UTF-8') > 4000) {
            $log("$tag FAIL: текст длиннее 4000 знаков");
            return ['ok' => false, 'error' => 'text too long'];
        }
        $forbidden = zar_forbidden_hit($newText, $dataDir);
        if ($forbidden !== '') {
            $log("$tag FAIL: запрещённая организация $forbidden");
            return ['ok' => false, 'error' => 'forbidden: ' . $forbidden];
        }
        $brief = mb_substr($body, 0, 90, 'UTF-8');
        $log("$tag выбран источник #$idx " . ($source['slug'] ?: $source['mid'])
            . " mid=" . $source['mid'] . " media=" . count((array) ($source['media'] ?? []))
            . " текст=\"$brief\" cta=\"$phrase\"");
        if ($dry) {
            $log("$tag WOULD: опубликовать копию с CTA и удалить исходник " . $source['mid']);
            return ['ok' => true, 'dry' => true, 'index' => $idx,
                    'source_mid' => $source['mid'], 'cta' => $phrase, 'text' => $newText];
        }

        $tempDir = $dataDir . '/tmp/zabava-autorepost-' . $today . '-' . bin2hex(random_bytes(3));
        if (!is_dir($tempDir) && !mkdir($tempDir, 0700, true)) {
            $log("$tag FAIL: не создан временный каталог");
            return ['ok' => false, 'error' => 'temp dir'];
        }
        try {
            $attachments = [];
            foreach ((array) ($source['media'] ?? []) as $i => $att) {
                $file = zar_download_media((string) ($att['url'] ?? ''), (string) ($att['type'] ?? ''),
                    $tempDir, $i + 1);
                if ($file === null) {
                    $log("$tag FAIL: не скачалось вложение #" . ($i + 1));
                    return ['ok' => false, 'error' => 'download media'];
                }
                $up = zar_upload_media($token, $file);
                if ($up === null) {
                    $log("$tag FAIL: не загрузилось вложение #" . ($i + 1));
                    return ['ok' => false, 'error' => 'upload media'];
                }
                $attachments[] = ['type' => $up['kind'], 'payload' => ['token' => $up['token']]];
            }
            $pub = zar_publish($token, $chatId, $newText, $attachments);
            if (!$pub['ok']) {
                $log("$tag FAIL публикация: " . $pub['error']);
                return ['ok' => false, 'error' => $pub['error']];
            }
            $newMid = (string) $pub['mid'];
            $newUrl = (string) $pub['url'];
            $log("$tag OK: новый пост mid=$newMid url=$newUrl (источник #$idx " . ($source['slug'] ?: $source['mid']) . ")");

            $oldMid = (string) ($source['mid'] ?? '');
            $oldSlug = (string) ($source['slug'] ?? '');
            [$deleted, $delMsg] = zar_delete_source($token, $oldMid);
            $log($deleted
                ? "$tag исходник удалён mid=" . $oldMid . " ($delMsg)"
                : "$tag WARN исходник не удалён mid=" . $oldMid . " ($delMsg)");

            // Обновляем пул: старую запись заменяем новой (размер пула не меняется).
            $source['mid'] = $newMid;
            $source['url'] = $newUrl;
            $source['slug'] = $newUrl !== '' ? basename(rtrim($newUrl, '/')) : '';
            $source['date'] = $today;
            $source['timestamp'] = time() * 1000;
            $source['kind'] = 'text_cta';
            $source['last_used_at'] = $today;
            $source['status'] = 'active';
            $posts[$idx] = $source;
            $pool['posts'] = $posts;
            $pool['cursor'] = $idx + 1 >= count($posts) ? 0 : $idx + 1;
            $pool['pass'] = 1;
            $pool['last_run'] = date('c');
            $pool['last_stop'] = '';
            $pool['last_date'] = $today;
            zar_pool_save($poolFile, $pool);

            // Окно CTA и Legacy-state — для совместимости со старым хуком/отчётами.
            $recent = array_values((array) ($ctaData['recent'] ?? []));
            $recent[] = $phrase;
            $ctaData['recent'] = array_slice($recent, -6);
            zar_write_json($ctaFile, $ctaData);

            $stateFile = $dataDir . '/' . ZAR_STATE_FILE;
            $state = zar_load_json($stateFile, ['used_sources' => [], 'last_date' => '', 'history' => []]);
            $state['used_sources'][$oldMid] = $today;
            if ($oldSlug !== '') {
                $state['used_sources'][$oldSlug] = $today;
            }
            $state['last_date'] = $today;
            $history = (array) ($state['history'] ?? []);
            $history[] = ['date' => $today, 'at' => date('c'),
                          'source_mid' => $oldMid,
                          'new_mid' => $newMid, 'new_url' => $newUrl,
                          'cta' => $phrase, 'source_deleted' => $deleted];
            $state['history'] = array_slice($history, -40);
            zar_write_json($stateFile, $state);

            return ['ok' => true, 'mid' => $newMid, 'url' => $newUrl,
                    'source_mid' => (string) ($source['mid'] ?? ''),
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
 * Хук из post_cron.php: автоповтор, если на сегодня нет поста плана.
 * Web-запуск (post_web.php / zabava_pool_web.php) не проверяет окно 19:30–19:59.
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
    $poolFile = $dataDir . '/' . ZAR_POOL_FILE;
    $pool = zar_load_json($poolFile, []);
    if ((string) ($pool['last_date'] ?? '') === $today) {
        return; // автоповтор сегодня уже был
    }
    if (!$isDry && PHP_SAPI !== 'cli') {
        // web-запуск: окно не проверяем (вызов защищён секретом).
    } elseif (!$isDry) {
        $hm = date('H:i');
        if ($hm < '19:30' || $hm >= '20:00') {
            logLine('[zabava] autorepost skip: окно 19:30–19:59, сейчас ' . $hm);
            return;
        }
    }
    zabava_autorepost_run($conf, $dataDir, $isDry, 'logLine');
}

if ((PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) || defined('ZABAVA_WEB_RUN')) {
    $dry = defined('ZABAVA_WEB_RUN') ? !isset($_GET['go']) : !in_array('--run', $argv ?? [], true);
    $dataDir = '/home/m/mitiba/0s3/blogger-data';
    $conf = [
        'token_file' => $dataDir . '/zabava_token.txt',
        'chat_id' => -71021572420957,
    ];
    $res = zabava_autorepost_run($conf, $dataDir, $dry);
    exit(!empty($res['ok']) ? 0 : 1);
}
