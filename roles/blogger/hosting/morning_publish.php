<?php
/**
 * Публикация утренней новости ainow из очереди хостинга.
 * DRY: php morning_publish.php --dry — всё проверяет, но не отправляет.
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/na100_validator.php';

date_default_timezone_set('Europe/Moscow');

function mp_publish_log(string $line): void
{
    echo date('c') . ' ' . $line . "\n";
}

function mp_api(string $token, string $method, string $url, ?string $payload = null,
                ?string $file = null, ?string $mime = null): string
{
    $ch = curl_init($url);
    $headers = ['Authorization: ' . $token];
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
             CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $opts[CURLOPT_POSTFIELDS] = $payload;
    }
    if ($file !== null) {
        $opts[CURLOPT_POSTFIELDS] = ['data' => new CURLFile($file, $mime ?? 'application/octet-stream')];
    }
    $ca = '/home/m/mitiba/0s3/blogger-data/russian_ca_bundle.pem';
    if (is_file($ca)) {
        $opts[CURLOPT_CAINFO] = $ca;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        throw new RuntimeException('MAX API HTTP ' . $code . ' BODY=' . substr((string) $raw, 0, 300));
    }
    return (string) $raw;
}

function mp_atomic(string $path, string $data): void
{
    $tmp = $path . '.tmp.' . getmypid();
    file_put_contents($tmp, $data, LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, $path);
}

/** Отметить пост опубликованным в state и запомнить заголовки на 7 дней. */
function mp_mark_seen(array $state, array $q, string $now): array
{
    $seen = na100_prune_fps($state, 7);
    foreach ((array) ($q['sources'] ?? []) as $src) {
        $fp = na100_title_fp((string) ($src['title'] ?? ''));
        if ($fp !== '') {
            $seen[$fp] = $now;
        }
    }
    $state['seen_titles'] = $seen;
    return $state;
}

$dry = in_array('--dry', $argv ?? [], true);
$cfg = na100_config();
// VK-зеркало na100: догон всех постов и планирование отложенных записей VK
// (в окне 07:00, до возможных ранних exit ниже). Ошибка VK не ломает MAX.
try {
    require_once __DIR__ . '/vk_mirror_lib.php';
    $na100Vk = vkmSyncAll('na100', $cfg['data_dir'], $dry);
    foreach ($na100Vk as $na100VkLine) {
        mp_publish_log('VK_NA100: ' . $na100VkLine);
    }
} catch (Throwable $e) {
    mp_publish_log('WARN vk-na100: ' . $e->getMessage());
}
$today = date('Y-m-d');
$label = '';
$channel = 'ainow';
foreach (($argv ?? []) as $i => $arg) {
    if ($arg === '--label' && isset($argv[$i + 1])) {
        $label = (string) $argv[$i + 1];
    }
    if ($arg === '--channel' && isset($argv[$i + 1])) {
        $channel = (string) $argv[$i + 1];
    }
}
$suffix = $label === '' ? '' : '-' . $label;
if ($channel === 'ainow' && is_file($cfg['queue_dir'] . '/ainow_morning_noon_pause.json')) {
    mp_publish_log('PAUSED: утренний и дневной посты ainow отключены до распоряжения владельца');
    exit(0);
}
$queueFile = $cfg['queue_dir'] . '/' . $today . $suffix . '.json';
$lockFile = $cfg['queue_dir'] . '/publish' . $suffix . '.lock';
$stateFile = $cfg['state_file'];
$report = [];

if (!is_file($queueFile)) {
    mp_publish_log('FAIL: нет очереди на ' . $today);
    exit(2);
}
$lock = fopen($lockFile, 'c+');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    mp_publish_log('FAIL: уже идёт публикация (lock)');
    exit(3);
}

$q = json_decode((string) file_get_contents($queueFile), true);
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : [];
$state['published'] = $state['published'] ?? [];
$postId = (string) ($q['post_id'] ?? '');
$status = (string) ($q['status'] ?? '');
$created = strtotime((string) ($q['created_at'] ?? ''));
$mid = '';

// Под захваченным lock статус publishing — след упавшего запуска (сетевой
// сбой, обрыв процесса). Не оставляем очередь залипшей: опубликованное
// чиним в published, остальное помечаем failed (слот 12:00 освобождается).
if ($status === 'publishing' && !$dry) {
    $now = date('c');
    $stateMid = (string) ($state['published'][$postId]['mid'] ?? '');
    $queueMid = (string) ($q['message_id'] ?? '');
    if ($stateMid !== '' || $queueMid !== '') {
        $q['status'] = 'published';
        $q['message_id'] = $stateMid !== '' ? $stateMid : $queueMid;
        $q['published_at'] = (string) ($state['published'][$postId]['at']
            ?? ($q['published_at'] ?? $now));
        mp_atomic($queueFile, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        // Очередь сохранила mid, а state — нет: восстанавливаем и state,
        // иначе пост не попадёт в антиповтор и статистику.
        if ($stateMid === '') {
            $state['published'][$postId] = [
                'mid' => $queueMid,
                'at' => (string) ($q['published_at'] ?? $now),
                'hash' => (string) ($q['content_hash'] ?? ''),
                'cta_target' => (string) ($q['cta_target'] ?? 'self'),
                'has_reaction_call' => $q['has_reaction_call'] ?? null,
            ];
            $state = mp_mark_seen($state, $q, $now);
            mp_atomic($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        mp_publish_log('OK: восстановлен published ' . $q['message_id']);
        flock($lock, LOCK_UN);
        fclose($lock);
        exit(0);
    }
    $q['status'] = 'failed';
    $q['last_error'] = 'recovered: предыдущий запуск прерван на этапе публикации';
    $q['last_attempt_at'] = $now;
    mp_atomic($queueFile, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    mp_publish_log('WARN: publishing без mid помечен failed; проверьте канал и запустите повторно');
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

try {
    if ($status !== 'prepared' && $status !== 'failed') {
        throw new RuntimeException('статус очереди ' . $status . ', ждём prepared');
    }
    if ($status === 'failed' && trim((string) ($q['text'] ?? '')) === '') {
        throw new RuntimeException('статус очереди failed без текста');
    }
    if ($status === 'failed') {
        $report[] = 'RETRY=FAILED';
    }
    if (isset($state['published'][$postId])) {
        throw new RuntimeException('уже опубликовано по state');
    }
    if (!$created || (time() - $created) > 36 * 3600) {
        $q['status'] = 'skipped_stale';
        $q['last_error'] = 'TTL 36h exceeded';
        mp_atomic($queueFile, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        throw new RuntimeException('post старше 36 часов, skipped_stale');
    }
    [$errors, $warnings] = na100_validate((string) ($q['text'] ?? ''), $cfg,
        ['free_tail' => true, 'digest' => ($label === ''), 'channel' => $channel,
         'story_count' => count((array) ($q['sources'] ?? []))]);
    if ($errors) {
        throw new RuntimeException('валидатор: ' . implode('; ', $errors));
    }
    $cover = $cfg['media_dir'] . '/' . $today . '/' . (string) ($q['cover_file'] ?? '');
    if (!is_file($cover)) {
        throw new RuntimeException('нет обложки ' . $cover);
    }
    if ($warnings) {
        $report[] = 'WARN=' . implode('; ', $warnings);
    }
    $hash = (string) ($q['content_hash'] ?? '');
    $report[] = 'POST_ID=' . $postId;
    $report[] = 'HASH=' . $hash;
    $report[] = 'COVER_BYTES=' . filesize($cover);

    if ($dry) {
        $report[] = 'DRY=WOULD_PUBLISH';
        mp_publish_log('DRY OK: ' . implode(' | ', $report));
    } else {
        $q['status'] = 'publishing';
        mp_atomic($queueFile, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $tokenFile = $channel === 'calendar' ? $cfg['calendar_token_file']
                   : ($channel === 'na100' ? $cfg['na100_token_file'] : $cfg['token_file']);
        $token = na100_secret($tokenFile);
        $chatId = $channel === 'calendar' ? $cfg['calendar_chat_id']
                : ($channel === 'na100' ? $cfg['na100_chat_id'] : $cfg['chat_id']);
        $head = json_decode(mp_api($token, 'POST', 'https://platform-api2.max.ru/uploads?type=image'), true);
        $upUrl = (string) ($head['url'] ?? '');
        if ($upUrl === '') {
            throw new RuntimeException('нет upload url');
        }
        $doneRaw = mp_api($token, 'POST', $upUrl, null, $cover,
                          mime_content_type($cover) ?: 'image/png');
        $done = json_decode($doneRaw, true);
        $mediaToken = (string) ($head['token'] ?? ($done['photos']['0']['token'] ?? ''));
        if ($mediaToken === '') {
            throw new RuntimeException('нет media token');
        }
        $message = [
            'text' => $q['text'],
            'format' => 'markdown',
            'attachments' => [['type' => 'image', 'payload' => ['token' => $mediaToken]]],
        ];
        if ($channel !== 'calendar') {
            $message['notify'] = true;
        }
        $payload = json_encode($message, JSON_UNESCAPED_UNICODE);
        $res = json_decode(mp_api($token, 'POST',
                                  'https://platform-api2.max.ru/messages?chat_id='
                                  . $chatId, $payload), true);
        $body = $res['message']['body'] ?? [];
        $mid = (string) ($body['mid'] ?? '');
        if ($mid === '') {
            throw new RuntimeException('нет mid в ответе MAX');
        }
        $now = date('c');
        // Фиксируем mid сразу после отправки: если процесс оборвётся до
        // записи state, очередь сохранит факт успешной публикации.
        $q['message_id'] = $mid;
        $q['published_at'] = $now;
        mp_atomic($queueFile, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $state['published'][$postId] = [
            'mid' => $mid,
            'at' => $now,
            'hash' => $hash,
            'cta_target' => $q['cta_target'] ?? 'self',
            'has_reaction_call' => $q['has_reaction_call'] ?? null,
        ];
        // Запоминаем заголовки выпуска, чтобы они не повторились в следующие 7 дней.
        $state = mp_mark_seen($state, $q, $now);
        mp_atomic($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        unset($q['last_error']);
        $q['status'] = 'published';
        $q['published_at'] = $now;
        $q['message_id'] = $mid;
        mp_atomic($queueFile, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $report[] = 'MID=' . $mid;
        $report[] = 'PUBLISHED=YES';
        mp_publish_log('OK: ' . implode(' | ', $report));
        // Зеркало выпуска в Telegram, только для ainow.
        // kind: fresh для утреннего слота, имя метки (noon) для дневного Deep Dive.
        if ($channel === 'ainow') {
            try {
                require_once __DIR__ . '/tg_mirror_lib.php';
                $mirrorKind = $label === '' ? 'fresh' : $label;
                $mirrorReport = tgmPublish($mid, $cfg['data_dir'], $mirrorKind, $cover);
                mp_publish_log('TG_MIRROR: ' . implode(' | ', $mirrorReport));
            } catch (Throwable $e) {
                mp_publish_log('WARN tg-mirror: ' . $e->getMessage());
            }
            // Зеркало в VK (текст, fresh): 07:00 утренний и 12:00 дневной (--label noon).
            try {
                require_once __DIR__ . '/vk_mirror_lib.php';
                $vkReport = vkmPublish($mid, $cfg['data_dir'], 'fresh', 'ainow');
                mp_publish_log('VK_MIRROR: ' . implode(' | ', $vkReport));
            } catch (Throwable $e) {
                mp_publish_log('WARN vk-mirror: ' . $e->getMessage());
            }
        }
    }
    mp_atomic($cfg['queue_dir'] . '/publish-report-' . $today . $suffix . '.txt',
              implode("\n", $report) . "\n");
} catch (Throwable $e) {
    $report[] = 'FAIL=' . $e->getMessage();
    // Не оставляем очередь в publishing: иначе сетевой сбой блокирует
    // и повтор, и (для слота 12:00) выход резервного поста плана.
    try {
        $cur = json_decode((string) @file_get_contents($queueFile), true);
        if (!$dry && is_array($cur) && (string) ($cur['status'] ?? '') === 'publishing') {
            $now = date('c');
            $stateMid = (string) ($state['published'][$postId]['mid'] ?? '');
            $midNow = $stateMid !== '' ? $stateMid : (string) ($cur['message_id'] ?? $mid);
            if ($midNow !== '') {
                $cur['status'] = 'published';
                $cur['message_id'] = $midNow;
                $cur['published_at'] = (string) ($state['published'][$postId]['at']
                    ?? ($cur['published_at'] ?? $now));
                if ($stateMid === '') {
                    $state['published'][$postId] = [
                        'mid' => $midNow,
                        'at' => $now,
                        'hash' => (string) ($cur['content_hash'] ?? ''),
                        'cta_target' => (string) ($cur['cta_target'] ?? 'self'),
                        'has_reaction_call' => $cur['has_reaction_call'] ?? null,
                    ];
                    $state = mp_mark_seen($state, $cur, $now);
                    mp_atomic($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                }
                $report[] = 'RECOVERED=PUBLISHED';
            } else {
                $cur['status'] = 'failed';
                $cur['last_error'] = $e->getMessage();
                $cur['last_attempt_at'] = $now;
                $report[] = 'RECOVERED=FAILED';
            }
            mp_atomic($queueFile, json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    } catch (Throwable $inner) {
        $report[] = 'RECOVER_FAIL=' . $inner->getMessage();
    }
    mp_atomic($cfg['queue_dir'] . '/publish-report-' . $today . $suffix . '.txt',
              implode("\n", $report) . "\n");
    mp_publish_log('FAIL: ' . $e->getMessage());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
