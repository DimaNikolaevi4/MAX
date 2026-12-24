<?php
/**
 * vk_mirror_lib.php — текстовое зеркало постов ainow в VK-сообщество AI.
 *
 * Вызывается:
 *   - синхронно из post_cron.php после публикации поста ainow (12:00 / 19:30 / 21:01);
 *   - синхронно из morning_publish.php после публикации утреннего (07:00) и дневного
 *     (12:00, --label noon) выпусков ainow;
 *   - из tg_mirror_backfill.php в окне 16:00 (не более одного старого поста в сутки).
 *
 * Только ТЕКСТ, без обложек: ключ сообщества VK умеет wall.post текстом, а загрузка
 * фото через messages-upload в wall.post не сохраняется (проверено 24.12.2026).
 * CTA — обычная строка с двумя URL: VK-сообщество и MAX-канал.
 *
 * Состояние: /0s3/blogger-data/vk-mirror-state.json, ключ — mid сообщения MAX.
 * Токен:     /0s3/blogger-data/vk_ainow_token.txt (chmod 600, вне git).
 * Логи:      /0s3/blogger-data/vk-mirror-<дата>-<kind>.txt.
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/na100_validator.php';

const VKM_GROUP_ID = 244506301;
const VKM_OWNER_ID = -244506301;
const VKM_COMMUNITY_URL = 'https://vk.ru/club244506301';
const VKM_MAX_URL = 'https://max.ru/channel_ainow';
const VKM_CTA_LABEL_VK = 'AI во ВКонтакте';
const VKM_CTA_LABEL_MAX = 'AI в MAX';
const VKM_CTA_DEFAULT_PHRASE = 'про ИИ-инструменты и агентов для работы';
const VKM_API_URL = 'https://api.vk.ru/method/';
const VKM_API_VERSION = '5.199';
const VKM_SINCE = '2026-12-24T00:00:00+03:00';
const VKM_TEXT_MAX = 20000;

/** Детерминированный пропуск поста (пустой текст, forbidden_orgs, битый формат). */
class VkmSkipException extends RuntimeException
{
}

function vkmStatePath(string $dataDir): string
{
    return $dataDir . '/vk-mirror-state.json';
}

function vkmTokenPath(string $dataDir): string
{
    return $dataDir . '/vk_ainow_token.txt';
}

function vkmToken(string $dataDir): string
{
    $path = vkmTokenPath($dataDir);
    return is_file($path) ? trim((string) file_get_contents($path)) : '';
}

/** Уже опубликованные вручную посты: не должны дублироваться fresh/backfill. */
function vkmSeedMirrors(): array
{
    return [
        'mid.ffffba0066fb9aa301a2a3bd1b1906a0' => [
            'vk_post_id' => 2,
            'vk_owner_id' => VKM_OWNER_ID,
            'vk_url' => 'https://vk.ru/wall-244506301_2',
            'published_at' => '2026-12-23T00:00:00+03:00',
            'mode' => 'manual',
            'hash' => '',
        ],
        'mid.ffffba0066fb9aa301a2a634b9a00e7f' => [
            'vk_post_id' => 3,
            'vk_owner_id' => VKM_OWNER_ID,
            'vk_url' => 'https://vk.ru/wall-244506301_3',
            'published_at' => '2026-12-24T00:00:00+03:00',
            'mode' => 'fresh',
            'hash' => '',
        ],
    ];
}

/** Атомарная запись состояния (права 600). */
function vkmSaveState(string $dataDir, array $state): void
{
    $path = vkmStatePath($dataDir);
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
function vkmLoadState(string $dataDir): array
{
    $path = vkmStatePath($dataDir);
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
    $raw['_'] = 'Зеркало ainow → VK. Ключ = mid сообщения MAX.';
    foreach (vkmSeedMirrors() as $mid => $entry) {
        if (!isset($raw['mirrors'][$mid])) {
            $raw['mirrors'][$mid] = $entry;
            $dirty = true;
        }
    }
    if ($dirty) {
        vkmSaveState($dataDir, $raw);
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
function vkmFetchSource(string $mid, array $cfg, string $dataDir): array
{
    $token = na100_secret($cfg['token_file']);
    $msg = vkmMaxGet($token, 'https://platform-api2.max.ru/messages/' . rawurlencode($mid), $dataDir);
    $body = $msg['body'] ?? $msg;
    $text = (string) ($body['text'] ?? '');
    return ['text' => $text, 'hash' => hash('sha256', $text)];
}

/** История сообщений ainow с пагинацией (from = «не новее метки»). */
function vkmListMessages(array $cfg, string $dataDir): array
{
    $token = na100_secret($cfg['token_file']);
    $found = [];
    $from = null;
    for ($page = 0; $page < 20; $page++) {
        $url = 'https://platform-api2.max.ru/messages?chat_id=' . $cfg['chat_id'] . '&count=100'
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
            $found[$mid] = [
                'mid' => $mid,
                'ts' => $ts,
                'text' => (string) ($body['text'] ?? ''),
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

/**
 * MAX plain text -> VK plain text с CTA из двух URL.
 * Строка «Подписывайтесь на ...» вырезается, фраза после тире сохраняется.
 * Возвращает ['text' => ..., 'phrase' => ...].
 *
 * @throws VkmSkipException детерминированный пропуск (пустой текст, forbidden_orgs, битый формат)
 */
function vkmBuildText(string $rawText, array $cfg): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", $rawText);
    $raw = trim($raw, "\n");
    if (trim($raw) === '') {
        throw new VkmSkipException('пустой текст MAX');
    }

    // Гейт forbidden_orgs — fail-closed (исключение конфига не глотаем).
    $patternsData = na100_load_patterns($cfg);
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
        if (preg_match('/^\s*Подписывайтесь\s+на(?:\s|$)/iu', $line)) {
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

    $phrase = $phrase !== '' ? $phrase : VKM_CTA_DEFAULT_PHRASE;
    $cta = 'Подписывайтесь на ' . VKM_CTA_LABEL_VK . ': ' . VKM_COMMUNITY_URL
         . ' и на ' . VKM_CTA_LABEL_MAX . ': ' . VKM_MAX_URL . ' — ' . $phrase;
    $text = rtrim($body) . "\n\n" . $cta;

    if (mb_strlen($text, 'UTF-8') > VKM_TEXT_MAX) {
        throw new VkmSkipException('VK-текст длиннее ' . VKM_TEXT_MAX . ' знаков');
    }
    if (str_contains($text, '<b>') || preg_match('/<a\s/i', $text) || str_contains($text, '**')) {
        throw new VkmSkipException('VK-текст: осталась HTML/markdown-разметка');
    }
    return ['text' => $text, 'phrase' => $phrase];
}

/** Основная точка входа: опубликовать одно сообщение ainow как текстовое зеркало VK. */
function vkmPublish(string $sourceMid, string $dataDir, string $kind = 'fresh'): array
{
    $cfg = na100_config();
    $report = ['SOURCE_MID=' . $sourceMid, 'KIND=' . $kind];
    $reportFile = $dataDir . '/vk-mirror-' . date('Y-m-d') . '-' . $kind . '.txt';
    $writeReport = static function () use (&$report, $reportFile): void {
        @file_put_contents($reportFile, implode("\n", $report) . "\n", FILE_APPEND | LOCK_EX);
    };

    $token = vkmToken($dataDir);
    if ($token === '') {
        $report[] = 'WARN: нет токена vk_ainow_token.txt — VK-зеркало пропущено';
        $writeReport();
        return $report;
    }

    $lockPath = $dataDir . '/vk-mirror.lock';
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
        $state = vkmLoadState($dataDir);
        if (isset($state['mirrors'][$sourceMid])) {
            $vkId = (string) ($state['mirrors'][$sourceMid]['vk_post_id'] ?? '?');
            $report[] = 'SKIP already mirrored vk_post_id=' . $vkId;
            return $report;
        }

        $src = vkmFetchSource($sourceMid, $cfg, $dataDir);
        $report[] = 'SRC_LEN=' . mb_strlen($src['text'], 'UTF-8');
        if (trim($src['text']) === '') {
            $report[] = 'SKIP: пустой текст MAX';
            $state['skipped'][$sourceMid] = [
                'reason' => 'пустой текст MAX',
                'at' => date('c'),
                'kind' => $kind,
            ];
            vkmSaveState($dataDir, $state);
            return $report;
        }

        try {
            $built = vkmBuildText($src['text'], $cfg);
        } catch (VkmSkipException $e) {
            $reason = $e->getMessage();
            $report[] = 'SKIP: ' . $reason;
            $state['skipped'][$sourceMid] = [
                'reason' => $reason,
                'at' => date('c'),
                'kind' => $kind,
            ];
            vkmSaveState($dataDir, $state);
            return $report;
        }

        $text = $built['text'];
        $report[] = 'BODY_LEN=' . mb_strlen($text, 'UTF-8');

        $guid = substr(hash('sha256', 'vk-mirror:ainow:' . $sourceMid), 0, 32);
        $res = vkmApi('wall.post', $token, [
            'owner_id' => VKM_OWNER_ID,
            'from_group' => 1,
            'signed' => 0,
            'message' => $text,
            'guid' => $guid,
        ]);
        $postId = (int) ($res['post_id'] ?? 0);
        if ($postId <= 0) {
            throw new RuntimeException('wall.post: в ответе нет post_id');
        }
        $now = date('c');
        $vkUrl = 'https://vk.ru/wall-' . VKM_GROUP_ID . '_' . $postId;

        $state = vkmLoadState($dataDir);
        $state['mirrors'][$sourceMid] = [
            'vk_post_id' => $postId,
            'vk_owner_id' => VKM_OWNER_ID,
            'vk_url' => $vkUrl,
            'published_at' => $now,
            'mode' => $kind,
            'hash' => substr(hash('sha256', $text), 0, 16),
        ];
        unset($state['skipped'][$sourceMid]);
        vkmSaveState($dataDir, $state);

        $report[] = 'VK_POST_ID=' . $postId;
        $report[] = 'URL=' . $vkUrl;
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
function vkmBackfillRun(string $dataDir, bool $dry = false, string $forcedMid = ''): array
{
    $cfg = na100_config();
    try {
        $messages = vkmListMessages($cfg, $dataDir);
    } catch (Throwable $e) {
        return ['FAIL MAX: ' . $e->getMessage()];
    }
    $state = vkmLoadState($dataDir);
    $mirrors = $state['mirrors'];
    $skipped = $state['skipped'];
    $today = date('Y-m-d');
    if (!$dry && $forcedMid === '' && (string) ($state['backfill_last_date'] ?? '') === $today) {
        return ['SKIP: VK-бэкфилл уже выполнялся сегодня (' . $today . ')'];
    }

    $sinceMs = ((int) strtotime(VKM_SINCE)) * 1000;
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
        if ($date === $today || $ts >= $sinceMs) {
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
        vkmSaveState($dataDir, $state);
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
                if ($rawText === '') {
                    $src = vkmFetchSource($mid, $cfg, $dataDir);
                    $rawText = $src['text'];
                }
                $built = vkmBuildText($rawText, $cfg);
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

        $res = vkmPublish($mid, $dataDir, 'backfill');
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
