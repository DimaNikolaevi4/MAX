<?php
/**
 * vk_mirror_lib.php — текстовое зеркало постов каналов MAX (ainow, na100) в VK.
 *
 * Вызывается:
 *   - синхронно из post_cron.php после публикации поста ainow (12:00 / 19:30 / 21:01);
 *   - синхронно из morning_publish.php после публикации утреннего (07:00) и дневного
 *     (12:00, --label noon) выпусков ainow;
 *   - из tg_mirror_backfill.php в окне 16:00 (ainow — не более одного старого поста
 *     в сутки, na100 — догон всех неотзеркаленных постов/планирование отложенных);
 *   - из хука vkmSyncAll('na100', ...) в post_cron.php / morning_publish.php /
 *     tg_mirror_backfill.php: для na100 зеркалятся ВСЕ посты (опубликованные и
 *     запланированные в MAX через POST /scheduled-messages).
 *
 * Только ТЕКСТ, без обложек: ключ сообщества VK умеет wall.post текстом, а загрузка
 * фото через messages-upload в wall.post не сохраняется (проверено 24.12.2026).
 * CTA — обычная строка с двумя URL: VK-сообщество и MAX-канал.
 *
 * Каналы (group_id, URL, метки CTA, токен, состояние, lock, логи) — в vkmChannels().
 * ainow: /0s3/blogger-data/vk_ainow_token.txt, vk-mirror-state.json.
 * na100: /0s3/blogger-data/vk_na100_token.txt, vk-mirror-state-na100.json.
 * Логи:  /0s3/blogger-data/<log_prefix>-<дата>-<kind>.txt.
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/na100_validator.php';

const VKM_API_URL = 'https://api.vk.ru/method/';
const VKM_API_VERSION = '5.199';
const VKM_TEXT_MAX = 20000;

/** Детерминированный пропуск поста (пустой текст, forbidden_orgs, битый формат). */
class VkmSkipException extends RuntimeException
{
}

/** Реестр каналов VK-зеркала (должен совпадать с roles/blogger/config/vk-mirror.json). */
function vkmChannels(): array
{
    return [
        'ainow' => [
            'slug' => 'ainow',
            'group_id' => 244506301,
            'community_url' => 'https://vk.ru/club244506301',
            'max_url' => 'https://max.ru/channel_ainow',
            'cta_label_vk' => 'AI во ВКонтакте',
            'cta_label_max' => 'AI в MAX',
            'cta_default_phrase' => 'про ИИ-инструменты и агентов для работы',
            'token_file' => 'vk_ainow_token.txt',
            'state_file' => 'vk-mirror-state.json',
            'lock_file' => 'vk-mirror.lock',
            'log_prefix' => 'vk-mirror',
            'since' => '2026-12-24T00:00:00+03:00',
        ],
        'na100' => [
            'slug' => 'na100',
            'group_id' => 244523269,
            'community_url' => 'https://vk.ru/club244523269',
            'max_url' => 'https://max.ru/channel_na100',
            'cta_label_vk' => 'Своё положено во ВКонтакте',
            'cta_label_max' => 'Своё положено в MAX',
            'cta_default_phrase' => 'о льготах, выплатах и пособиях простым языком',
            'token_file' => 'vk_na100_token.txt',
            'state_file' => 'vk-mirror-state-na100.json',
            'lock_file' => 'vk-mirror-na100.lock',
            'log_prefix' => 'vk-mirror-na100',
            'since' => '2026-12-21T00:00:00+03:00',
        ],
    ];
}

function vkmChannelConfig(string $channel): array
{
    $channels = vkmChannels();
    if (!isset($channels[$channel])) {
        throw new InvalidArgumentException('неизвестный VK-канал: ' . $channel);
    }
    return $channels[$channel];
}

/** MAX-токен и chat_id канала (из na100_config.php). */
function vkmMaxChannelConfig(string $channel): array
{
    $cfg = na100_config();
    if ($channel === 'na100') {
        return ['token_file' => $cfg['na100_token_file'], 'chat_id' => $cfg['na100_chat_id']];
    }
    return ['token_file' => $cfg['token_file'], 'chat_id' => $cfg['chat_id']];
}

function vkmStatePath(string $dataDir, string $channel = 'ainow'): string
{
    return $dataDir . '/' . vkmChannelConfig($channel)['state_file'];
}

function vkmTokenPath(string $dataDir, string $channel = 'ainow'): string
{
    return $dataDir . '/' . vkmChannelConfig($channel)['token_file'];
}

function vkmToken(string $dataDir, string $channel = 'ainow'): string
{
    $path = vkmTokenPath($dataDir, $channel);
    return is_file($path) ? trim((string) file_get_contents($path)) : '';
}

/** Уже опубликованные вручную посты ainow: не должны дублироваться fresh/backfill. */
function vkmSeedMirrors(string $channel = 'ainow'): array
{
    if ($channel !== 'ainow') {
        return [];
    }
    $gid = (int) vkmChannelConfig('ainow')['group_id'];
    return [
        'mid.ffffba0066fb9aa301a2a3bd1b1906a0' => [
            'vk_post_id' => 2,
            'vk_owner_id' => -$gid,
            'vk_url' => 'https://vk.ru/wall-' . $gid . '_2',
            'published_at' => '2026-12-23T00:00:00+03:00',
            'mode' => 'manual',
            'hash' => '',
        ],
        'mid.ffffba0066fb9aa301a2a634b9a00e7f' => [
            'vk_post_id' => 3,
            'vk_owner_id' => -$gid,
            'vk_url' => 'https://vk.ru/wall-' . $gid . '_3',
            'published_at' => '2026-12-24T00:00:00+03:00',
            'mode' => 'fresh',
            'hash' => '',
        ],
    ];
}

/** Атомарная запись состояния (права 600). */
function vkmSaveState(string $dataDir, array $state, string $channel = 'ainow'): void
{
    $path = vkmStatePath($dataDir, $channel);
    $tmp = $path . '.tmp.' . getmypid();
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('не удалось собрать JSON состояния VK-зеркала');
    }
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException('не удалось записать состояние VK-зеркала: ' . $path);
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('не удалось переименовать состояние VK-зеркала: ' . $path);
    }
}

/** Загрузка состояния + seed уже опубликованных постов; при отсутствии файла создаёт его. */
function vkmLoadState(string $dataDir, string $channel = 'ainow'): array
{
    $path = vkmStatePath($dataDir, $channel);
    $exists = is_file($path);
    $raw = $exists ? json_decode((string) file_get_contents($path), true) : [];
    if (!is_array($raw)) {
        $raw = [];
    }
    $dirty = !$exists;
    if (!isset($raw['mirrors']) || !is_array($raw['mirrors'])) {
        $raw['mirrors'] = [];
        $dirty = true;
    }
    if (!isset($raw['skipped']) || !is_array($raw['skipped'])) {
        $raw['skipped'] = [];
        $dirty = true;
    }
    $raw['_'] = 'Зеркало ' . $channel . ' → VK. Ключ = mid сообщения MAX.';
    foreach (vkmSeedMirrors($channel) as $mid => $entry) {
        if (!isset($raw['mirrors'][$mid])) {
            $raw['mirrors'][$mid] = $entry;
            $dirty = true;
        }
    }
    if ($dirty) {
        vkmSaveState($dataDir, $raw, $channel);
    }
    return $raw;
}

/** GET к MAX API (для platform-api2 нужен бандл доверия). */
function vkmMaxGet(string $token, string $url, string $dataDir): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'User-Agent: curl/8.13.0'],
    ];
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

/** VK API: POST к api.vk.ru с Bearer-токеном. Повтор только для 6/9. */
function vkmApi(string $method, string $token, array $params): array
{
    $payload = [];
    foreach ($params as $k => $v) {
        if ($v === null) {
            continue;
        }
        $payload[(string) $k] = is_bool($v) ? ($v ? '1' : '0') : (string) $v;
    }
    $payload['v'] = VKM_API_VERSION;
    $body = http_build_query($payload);
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/x-www-form-urlencoded',
        'User-Agent: max-vk-mirror/1.0',
    ];
    $attempts = 3;
    for ($attempt = 0; $attempt < $attempts; $attempt++) {
        $ch = curl_init(VKM_API_URL . $method);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('VK API ' . $method . ': сетевая ошибка: ' . $err);
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('VK API ' . $method . ': ответ не JSON (HTTP ' . $code . ')');
        }
        if (isset($data['error']) && is_array($data['error'])) {
            $ec = (int) ($data['error']['error_code'] ?? 0);
            $em = (string) ($data['error']['error_msg'] ?? '');
            if (($ec === 6 || $ec === 9) && $attempt < $attempts - 1) {
                sleep(2 * ($attempt + 1));
                continue;
            }
            throw new RuntimeException('VK API ' . $method . ' error ' . $ec . ': ' . $em);
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('VK API ' . $method . ' HTTP ' . $code);
        }
        if (!array_key_exists('response', $data)) {
            throw new RuntimeException('VK API ' . $method . ': нет response');
        }
        return is_array($data['response']) ? $data['response'] : [$data['response']];
    }
    throw new RuntimeException('VK API ' . $method . ': исчерпаны повторы');
}

/** Текст одного опубликованного сообщения MAX (GET /messages/{mid}). */
function vkmFetchSource(string $mid, string $channel, string $dataDir): array
{
    $mcfg = vkmMaxChannelConfig($channel);
    $token = na100_secret($mcfg['token_file']);
    $msg = vkmMaxGet($token, 'https://platform-api2.max.ru/messages/' . rawurlencode($mid), $dataDir);
    $body = $msg['body'] ?? $msg;
    $text = (string) ($body['text'] ?? '');
    $markup = $body['markup'] ?? [];
    return [
        'text' => $text,
        'hash' => hash('sha256', $text),
        'markup' => is_array($markup) ? $markup : [],
    ];
}

/** История опубликованных сообщений канала MAX с пагинацией (from = «не новее метки»). */
function vkmListMessages(string $channel, string $dataDir): array
{
    $mcfg = vkmMaxChannelConfig($channel);
    $token = na100_secret($mcfg['token_file']);
    $found = [];
    $from = null;
    for ($page = 0; $page < 20; $page++) {
        $url = 'https://platform-api2.max.ru/messages?chat_id=' . $mcfg['chat_id'] . '&count=100'
             . ($from === null ? '' : '&from=' . $from);
        $data = vkmMaxGet($token, $url, $dataDir);
        $chunk = (isset($data['messages']) && is_array($data['messages'])) ? $data['messages'] : [];
        if (!$chunk) {
            break;
        }
        $minTs = 0;
        foreach ($chunk as $m) {
            $body = is_array($m['body'] ?? null) ? $m['body'] : [];
            $mid = (string) ($body['mid'] ?? '');
            $ts = (int) ($m['timestamp'] ?? 0);
            if ($ts > 0 && ($minTs === 0 || $ts < $minTs)) {
                $minTs = $ts;
            }
            if ($mid === '' || $ts <= 0 || isset($found[$mid])) {
                continue;
            }
            $markup = $body['markup'] ?? [];
            $found[$mid] = [
                'mid' => $mid,
                'ts' => $ts,
                'text' => (string) ($body['text'] ?? ''),
                'markup' => is_array($markup) ? $markup : [],
            ];
        }
        if (count($chunk) < 100 || $minTs <= 0) {
            break;
        }
        $from = $minTs - 1;
    }
    $out = array_values($found);
    usort($out, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
    return $out;
}

/** Отложенные сообщения канала MAX (GET /scheduled-messages). */
function vkmListScheduledMessages(string $channel, string $dataDir): array
{
    $mcfg = vkmMaxChannelConfig($channel);
    $token = na100_secret($mcfg['token_file']);
    $url = 'https://platform-api2.max.ru/scheduled-messages?chat_id=' . $mcfg['chat_id'];
    $data = vkmMaxGet($token, $url, $dataDir);
    $chunk = (isset($data['messages']) && is_array($data['messages'])) ? $data['messages'] : [];
    $out = [];
    foreach ($chunk as $m) {
        $body = is_array($m['body'] ?? null) ? $m['body'] : [];
        $mid = (string) ($body['mid'] ?? '');
        $schedMs = (int) ($m['scheduled_at'] ?? 0);
        if ($mid === '' || $schedMs <= 0) {
            continue;
        }
        $markup = $body['markup'] ?? [];
        $out[$mid] = [
            'mid' => $mid,
            'ts' => $schedMs,
            'text' => (string) ($body['text'] ?? ''),
            'markup' => is_array($markup) ? $markup : [],
        ];
    }
    $out = array_values($out);
    usort($out, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
    return $out;
}

/** Куда ведёт CTA исходного поста MAX (self-канал или ainow) — по ссылке в markup. */
function vkmCtaTarget(string $sourceChannel, $markup): string
{
    if (is_string($markup)) {
        $markup = json_decode($markup, true);
    }
    if (!is_array($markup)) {
        return $sourceChannel;
    }
    $channels = vkmChannels();
    $byUrl = [];
    $byPath = [];
    foreach ($channels as $slug => $ch) {
        $u = rtrim(strtolower((string) $ch['max_url']), '/');
        $byUrl[$u] = $slug;
        $p = trim((string) (parse_url($u, PHP_URL_PATH) ?? ''), '/');
        if ($p !== '') {
            $byPath[$p] = $slug;
        }
    }
    $found = '';
    foreach ($markup as $entry) {
        if (!is_array($entry) || ($entry['type'] ?? '') !== 'link') {
            continue;
        }
        $url = rtrim(strtolower(trim((string) ($entry['url'] ?? ''))), '/');
        if ($url === '') {
            continue;
        }
        if (isset($byUrl[$url])) {
            $found = $byUrl[$url];
            continue;
        }
        $path = trim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/');
        if ($path !== '' && isset($byPath[$path])) {
            $found = $byPath[$path];
        }
    }
    return $found !== '' ? $found : $sourceChannel;
}

/**
 * MAX plain text -> VK plain text с CTA из двух URL.
 * Строка «Подписывайтесь на ...» вырезается, фраза после тире сохраняется.
 * Адресат CTA (self канала или ainow) определяется по ссылке в markup MAX.
 * Возвращает ['text' => ..., 'phrase' => ..., 'cta_target' => ...].
 *
 * @throws VkmSkipException детерминированный пропуск (пустой текст, forbidden_orgs, битый формат)
 */
function vkmBuildText(string $rawText, string $channel = 'ainow', string $ctaTarget = '', $markup = null): array
{
    $sourceCfg = vkmChannelConfig($channel);
    if ($ctaTarget === '') {
        $ctaTarget = $markup !== null ? vkmCtaTarget($channel, $markup) : $channel;
    }
    if (!isset(vkmChannels()[$ctaTarget])) {
        $ctaTarget = $channel;
    }
    $targetCfg = vkmChannelConfig($ctaTarget);

    $raw = str_replace(["\r\n", "\r"], "\n", $rawText);
    $raw = trim($raw, "\n");
    if (trim($raw) === '') {
        throw new VkmSkipException('пустой текст MAX');
    }

    // Гейт forbidden_orgs — fail-closed (исключение конфига не глотаем).
    $patternsData = na100_load_patterns(na100_config());
    $pats = na100_pattern_list($patternsData, 'patterns');
    if (!$pats) {
        throw new RuntimeException('FORBIDDEN_CONFIG: пустой список паттернов');
    }
    $hit = na100_match_patterns(mb_strtolower($raw, 'UTF-8'), $pats);
    if ($hit !== '') {
        throw new VkmSkipException('FORBIDDEN=' . $hit);
    }

    $lines = explode("\n", $raw);
    $kept = [];
    $phrase = '';
    foreach ($lines as $line) {
        if (preg_match('/^\s*(?:>\s*)?\*{0,2}Подписывайтесь\s+на(?:\s|$)/iu', $line)) {
            if (preg_match('/[—–-]\s*(.+?)\s*$/u', $line, $m)) {
                $phrase = trim($m[1]);
            }
            continue;
        }
        $kept[] = $line;
    }
    $body = trim(implode("\n", $kept), "\n");
    $body = preg_replace('/\n{3,}/u', "\n\n", $body) ?? $body;
    if (trim($body) === '') {
        throw new VkmSkipException('после удаления CTA не осталось текста');
    }

    if ($phrase === '') {
        $phrase = (string) ($targetCfg['cta_default_phrase'] ?? $sourceCfg['cta_default_phrase']);
    }
    $cta = 'Подписывайтесь на ' . $targetCfg['cta_label_vk'] . ': ' . $targetCfg['community_url']
         . ' и на ' . $targetCfg['cta_label_max'] . ': ' . $targetCfg['max_url'] . ' — ' . $phrase;
    $text = rtrim($body) . "\n\n" . $cta;

    if (mb_strlen($text, 'UTF-8') > VKM_TEXT_MAX) {
        throw new VkmSkipException('VK-текст длиннее ' . VKM_TEXT_MAX . ' знаков');
    }
    if (str_contains($text, '<b>') || preg_match('/<a\s/i', $text) || str_contains($text, '**')) {
        throw new VkmSkipException('VK-текст: осталась HTML/markdown-разметка');
    }
    return ['text' => $text, 'phrase' => $phrase, 'cta_target' => $ctaTarget];
}

/**
 * Основная точка входа: опубликовать одно сообщение канала как текстовое зеркало VK.
 * $source — заранее полученный массив ['text'=>..., 'markup'=>...] (иначе GET MAX).
 * $publishDate — Unix-время отложенной публикации VK (wall.post publish_date); null — сразу.
 */
function vkmPublish(string $sourceMid, string $dataDir, string $kind = 'fresh', string $channel = 'ainow',
                    ?array $source = null, ?int $publishDate = null): array
{
    $cfg = vkmChannelConfig($channel);
    $report = ['SOURCE_MID=' . $sourceMid, 'CHANNEL=' . $channel, 'KIND=' . $kind];
    $reportFile = $dataDir . '/' . $cfg['log_prefix'] . '-' . date('Y-m-d') . '-' . $kind . '.txt';
    $writeReport = static function () use (&$report, $reportFile): void {
        @file_put_contents($reportFile, implode("\n", $report) . "\n", FILE_APPEND | LOCK_EX);
    };

    $token = vkmToken($dataDir, $channel);
    if ($token === '') {
        $report[] = 'WARN: нет токена ' . $cfg['token_file'] . ' — VK-зеркало пропущено';
        $writeReport();
        return $report;
    }

    $lockPath = $dataDir . '/' . $cfg['lock_file'];
    $lock = @fopen($lockPath, 'c+');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) {
            fclose($lock);
        }
        $report[] = 'SKIP: lock busy';
        $writeReport();
        return $report;
    }

    try {
        $state = vkmLoadState($dataDir, $channel);
        if (isset($state['mirrors'][$sourceMid])) {
            $vkId = (string) ($state['mirrors'][$sourceMid]['vk_post_id'] ?? '?');
            $report[] = 'SKIP already mirrored vk_post_id=' . $vkId;
            return $report;
        }

        $src = $source !== null ? $source : vkmFetchSource($sourceMid, $channel, $dataDir);
        $srcText = (string) ($src['text'] ?? '');
        $srcMarkup = $src['markup'] ?? [];
        $report[] = 'SRC_LEN=' . mb_strlen($srcText, 'UTF-8');
        if (trim($srcText) === '') {
            $report[] = 'SKIP: пустой текст MAX';
            $state['skipped'][$sourceMid] = [
                'reason' => 'пустой текст MAX',
                'at' => date('c'),
                'kind' => $kind,
            ];
            vkmSaveState($dataDir, $state, $channel);
            return $report;
        }

        try {
            $built = vkmBuildText($srcText, $channel, '', $srcMarkup);
        } catch (VkmSkipException $e) {
            $reason = $e->getMessage();
            $report[] = 'SKIP: ' . $reason;
            $state['skipped'][$sourceMid] = [
                'reason' => $reason,
                'at' => date('c'),
                'kind' => $kind,
            ];
            vkmSaveState($dataDir, $state, $channel);
            return $report;
        }

        $text = $built['text'];
        $report[] = 'BODY_LEN=' . mb_strlen($text, 'UTF-8');
        $report[] = 'CTA_TARGET=' . $built['cta_target'];

        $guid = substr(hash('sha256', 'vk-mirror:' . $channel . ':' . $sourceMid), 0, 32);
        $params = [
            'owner_id' => -(int) $cfg['group_id'],
            'from_group' => 1,
            'signed' => 0,
            'message' => $text,
            'guid' => $guid,
        ];
        $delayed = $publishDate !== null && $publishDate > time();
        if ($delayed) {
            $params['publish_date'] = $publishDate;
        }
        $res = vkmApi('wall.post', $token, $params);
        $postId = (int) ($res['post_id'] ?? 0);
        if ($postId <= 0) {
            throw new RuntimeException('wall.post: в ответе нет post_id');
        }
        $now = date('c');
        $vkUrl = 'https://vk.ru/wall-' . (int) $cfg['group_id'] . '_' . $postId;

        $state = vkmLoadState($dataDir, $channel);
        $entry = [
            'vk_post_id' => $postId,
            'vk_owner_id' => -(int) $cfg['group_id'],
            'vk_url' => $vkUrl,
            'published_at' => $now,
            'mode' => $kind,
            'hash' => substr(hash('sha256', $text), 0, 16),
        ];
        if ($delayed) {
            $entry['scheduled_at'] = date('c', $publishDate);
        }
        $state['mirrors'][$sourceMid] = $entry;
        unset($state['skipped'][$sourceMid]);
        vkmSaveState($dataDir, $state, $channel);

        $report[] = 'VK_POST_ID=' . $postId;
        $report[] = 'URL=' . $vkUrl;
        if ($delayed) {
            $report[] = 'PUBLISH_DATE=' . date('c', $publishDate);
        }
        $report[] = 'OK';
    } catch (Throwable $e) {
        $report[] = 'FAIL=' . $e->getMessage();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
        $writeReport();
    }
    return $report;
}

/**
 * Бэкфилл одного старого поста в VK (окно 16:00, вызывается из tg_mirror_backfill.php).
 * DRY-режим только выбирает кандидата и собирает текст, ничего не публикует.
 * За сутки публикуется не более одного старого поста (backfill_last_date в состоянии).
 *
 * @return string[] строки отчёта
 */
function vkmBackfillRun(string $dataDir, bool $dry = false, string $forcedMid = '', string $channel = 'ainow'): array
{
    $cfg = vkmChannelConfig($channel);
    try {
        $messages = vkmListMessages($channel, $dataDir);
    } catch (Throwable $e) {
        return ['FAIL MAX: ' . $e->getMessage()];
    }
    $state = vkmLoadState($dataDir, $channel);
    $mirrors = $state['mirrors'];
    $skipped = $state['skipped'];
    $today = date('Y-m-d');
    if (!$dry && $forcedMid === '' && (string) ($state['backfill_last_date'] ?? '') === $today) {
        return ['SKIP: VK-бэкфилл уже выполнялся сегодня (' . $today . ')'];
    }

    $sinceMs = !empty($cfg['since']) ? ((int) strtotime((string) $cfg['since'])) * 1000 : 0;
    $candidates = [];
    $byMid = [];
    foreach ($messages as $m) {
        $mid = (string) $m['mid'];
        $ts = (int) $m['ts'];
        if ($mid === '' || $ts <= 0) {
            continue;
        }
        $date = date('Y-m-d', intdiv($ts, 1000));
        $item = ['mid' => $mid, 'ts' => $ts, 'date' => $date, 'text' => (string) ($m['text'] ?? '')];
        if ($forcedMid !== '') {
            if ($mid === $forcedMid) {
                $byMid[$mid] = $item;
            }
            continue;
        }
        if ($date === $today || ($sinceMs > 0 && $ts >= $sinceMs)) {
            continue;
        }
        if (isset($mirrors[$mid]) || isset($skipped[$mid])) {
            continue;
        }
        $candidates[] = $item;
        $byMid[$mid] = $item;
    }
    usort($candidates, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);

    if ($forcedMid !== '') {
        if (isset($mirrors[$forcedMid])) {
            return ['SKIP already mirrored vk_post_id=' . (string) ($mirrors[$forcedMid]['vk_post_id'] ?? '?')];
        }
        $candidates = [$byMid[$forcedMid] ?? ['mid' => $forcedMid, 'ts' => 0, 'date' => '?', 'text' => '']];
    }
    if (!$candidates) {
        return ['SKIP: нет кандидатов для VK-бэкфилла'];
    }

    if (!$dry && $forcedMid === '') {
        // Не более одного старого поста в сутки, даже если запуск был ручным/повторным.
        $state['backfill_last_date'] = $today;
        vkmSaveState($dataDir, $state, $channel);
    }

    $report = ['KIND=backfill'];
    $attempts = 0;
    while ($attempts < 5 && $candidates) {
        $attempts++;
        $pick = array_shift($candidates);
        $mid = (string) $pick['mid'];

        if ($dry) {
            try {
                $rawText = (string) $pick['text'];
                $markup = [];
                if ($rawText === '') {
                    $src = vkmFetchSource($mid, $channel, $dataDir);
                    $rawText = $src['text'];
                    $markup = $src['markup'] ?? [];
                }
                $built = vkmBuildText($rawText, $channel, '', $markup);
                $report[] = 'DRY attempt=' . $attempts . ' mid=' . $mid . ' date=' . $pick['date']
                          . ' chars=' . mb_strlen($built['text'], 'UTF-8');
                return $report;
            } catch (VkmSkipException $e) {
                $report[] = 'SKIP mid=' . $mid . ': ' . $e->getMessage();
                continue;
            } catch (Throwable $e) {
                $report[] = 'FAIL mid=' . $mid . ': ' . $e->getMessage();
                return $report;
            }
        }

        $res = vkmPublish($mid, $dataDir, 'backfill', $channel);
        foreach ($res as $line) {
            $report[] = $line;
        }
        $joined = implode("\n", $res);
        if (str_contains($joined, 'OK')) {
            $report[] = 'BACKFILL_OK mid=' . $mid;
            return $report;
        }
        if (str_contains($joined, 'SKIP already mirrored') || str_contains($joined, 'SKIP: lock busy')) {
            return $report;
        }
        if (str_contains($joined, 'WARN: нет токена')) {
            return $report;
        }
        if (str_contains($joined, 'SKIP:')) {
            // Детерминированный пропуск уже записан в skipped — пробуем следующего кандидата.
            continue;
        }
        // FAIL (сеть/API) — не пропускаем пост, повторим на следующий день.
        return $report;
    }
    if (!str_contains(implode("\n", $report), 'FAIL')) {
        $report[] = 'SKIP: подходящих кандидатов не осталось';
    }
    return $report;
}

/**
 * Полный догон канала (na100): зеркалит ВСЕ неотзеркаленные опубликованные посты
 * и планирует отложенные записи VK (wall.post publish_date) для сообщений из
 * GET /scheduled-messages, чтобы они вышли одновременно с публикацией в MAX.
 * Идемпотентно по mid в отдельном состоянии канала. DRY-режим ничего не публикует.
 *
 * @return string[] строки отчёта
 */
function vkmSyncAll(string $channel, string $dataDir, bool $dry = false, int $maxPerRun = 0): array
{
    $cfg = vkmChannelConfig($channel);
    $token = vkmToken($dataDir, $channel);
    if ($token === '') {
        return ['WARN: нет токена ' . $cfg['token_file'] . ' — VK-зеркало ' . $channel . ' пропущено'];
    }
    try {
        $published = vkmListMessages($channel, $dataDir);
    } catch (Throwable $e) {
        return ['FAIL MAX published: ' . $e->getMessage()];
    }
    $report = [];
    $scheduled = [];
    try {
        $scheduled = vkmListScheduledMessages($channel, $dataDir);
    } catch (Throwable $e) {
        $report[] = 'WARN MAX scheduled: ' . $e->getMessage();
    }

    $state = vkmLoadState($dataDir, $channel);
    $now = time();
    $jobs = [];
    foreach ($published as $m) {
        $mid = (string) ($m['mid'] ?? '');
        if ($mid === '' || isset($state['mirrors'][$mid]) || isset($state['skipped'][$mid])) {
            continue;
        }
        $jobs[] = [
            'mid' => $mid,
            'ts' => (int) $m['ts'],
            'text' => (string) ($m['text'] ?? ''),
            'markup' => $m['markup'] ?? [],
            'kind' => 'sync',
            'publish_date' => null,
            'source_type' => 'published',
        ];
    }
    foreach ($scheduled as $m) {
        $mid = (string) ($m['mid'] ?? '');
        if ($mid === '' || isset($state['mirrors'][$mid]) || isset($state['skipped'][$mid])) {
            continue;
        }
        $publishAt = intdiv((int) $m['ts'], 1000);
        if ($publishAt <= $now + 60) {
            // Слишком близко/в прошлом: не плодим отложенную запись, догоним после выхода в MAX.
            continue;
        }
        $jobs[] = [
            'mid' => $mid,
            'ts' => (int) $m['ts'],
            'text' => (string) ($m['text'] ?? ''),
            'markup' => $m['markup'] ?? [],
            'kind' => 'scheduled',
            'publish_date' => $publishAt,
            'source_type' => 'scheduled',
        ];
    }
    usort($jobs, static function (array $a, array $b): int {
        $pa = $a['source_type'] === 'scheduled' ? 1 : 0;
        $pb = $b['source_type'] === 'scheduled' ? 1 : 0;
        return $pa <=> $pb ?: $a['ts'] <=> $b['ts'];
    });

    if (!$jobs) {
        return array_merge($report, [
            'SYNC channel=' . $channel . ': новых постов и отложенных нет (в MAX опубликовано '
            . count($published) . ', отложено ' . count($scheduled) . ')',
        ]);
    }

    $done = 0;
    $ok = 0;
    $fail = 0;
    foreach ($jobs as $job) {
        if ($maxPerRun > 0 && $done >= $maxPerRun) {
            break;
        }
        $done++;
        if ($dry) {
            try {
                $built = vkmBuildText($job['text'], $channel, '', $job['markup']);
                $ts = date('c', intdiv((int) $job['ts'], 1000));
                $report[] = 'DRY type=' . $job['source_type'] . ' mid=' . $job['mid']
                          . ' ts=' . $ts . ' chars=' . mb_strlen($built['text'], 'UTF-8')
                          . ' cta_target=' . $built['cta_target'];
            } catch (VkmSkipException $e) {
                $report[] = 'DRY SKIP mid=' . $job['mid'] . ': ' . $e->getMessage();
            } catch (Throwable $e) {
                $report[] = 'DRY FAIL mid=' . $job['mid'] . ': ' . $e->getMessage();
                $fail++;
            }
            continue;
        }
        $res = vkmPublish($job['mid'], $dataDir, $job['kind'], $channel, [
            'text' => $job['text'],
            'hash' => hash('sha256', $job['text']),
            'markup' => $job['markup'],
        ], $job['publish_date']);
        foreach ($res as $line) {
            $report[] = $line;
        }
        $joined = implode("\n", $res);
        if (str_contains($joined, 'OK')) {
            $ok++;
            if ($job['source_type'] === 'scheduled') {
                usleep(500000);
            } else {
                sleep(1);
            }
        } elseif (str_contains($joined, 'FAIL=')) {
            $fail++;
            $report[] = 'WARN continue after FAIL mid=' . $job['mid'];
        }
    }
    $report[] = 'SYNC channel=' . $channel . ': jobs=' . $done . ' ok=' . $ok . ' fail=' . $fail
              . ' published_total=' . count($published) . ' scheduled_total=' . count($scheduled);
    return $report;
}
