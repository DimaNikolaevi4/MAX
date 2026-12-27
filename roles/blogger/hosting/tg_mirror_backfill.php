<?php
/**
 * tg_mirror_backfill.php — публикация одного старого поста ainow в Telegram.
 * Запуск: cron 16:00 ежедневно (1 пост за запуск).
 * DRY: php tg_mirror_backfill.php --dry — выбор кандидата без публикации.
 * Ручной выбор: php tg_mirror_backfill.php --mid=mid.xxx — опубликовать конкретный пост.
 * Приоритет: /0s3/blogger-data/na100/backfill-priority.txt — по одному mid в строке.
 * Пропуски: /0s3/blogger-data/na100/backfill-skip.txt — детерминированные отказы (FORBIDDEN/пусто).
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/tg_mirror_lib.php';

date_default_timezone_set('Europe/Moscow');

$dry = in_array('--dry', $argv ?? [], true);
$forcedMid = '';
foreach (($argv ?? []) as $arg) {
    if (str_starts_with((string) $arg, '--mid=')) {
        $forcedMid = trim(substr((string) $arg, 6));
    }
}
$cfg = na100_config();
$today = date('Y-m-d');
$token = na100_secret($cfg['token_file']);
$ca = $cfg['data_dir'] . '/russian_ca_bundle.pem';

// VK-зеркало: один старый пост в сутки в том же окне 16:00. Вызываем ДО
// TG-логики: у TG-скрипта есть ранние exit(0), иначе VK-бэкфилл мог бы не
// выполниться. Ошибка VK не должна ломать TG-бэкфилл.
try {
    require_once __DIR__ . '/vk_mirror_backfill.php';
    $vkmLines = vkmBackfillRun($cfg['data_dir'], $dry, $forcedMid);
    foreach ($vkmLines as $vkmLine) {
        echo 'VK: ' . $vkmLine . "\n";
    }
} catch (Throwable $e) {
    echo 'WARN vk-backfill: ' . $e->getMessage() . "\n";
}

// VK-зеркало na100: в окне 16:00 догоняем все неотзеркаленные посты и
// планируем отложенные записи VK на ближайшие слоты MAX.
try {
    require_once __DIR__ . '/vk_mirror_lib.php';
    $na100VkLines = vkmSyncAll('na100', $cfg['data_dir'], $dry);
    foreach ($na100VkLines as $na100VkLine) {
        echo 'VK na100: ' . $na100VkLine . "\n";
    }
} catch (Throwable $e) {
    echo 'WARN vk-na100: ' . $e->getMessage() . "\n";
}

// История ainow: листаем страницами по 100 (from = «не новее метки»), иначе
// при росте канала старейшие посты выпадают из выборки и бэкфилл их теряет.
$messages = [];
$from = null;
for ($page = 0; $page < 20; $page++) {
    $url = 'https://platform-api2.max.ru/messages?chat_id=' . $cfg['chat_id'] . '&count=100'
         . ($from === null ? '' : '&from=' . $from);
    $req = curl_init($url);
    curl_setopt_array($req, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                             CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'User-Agent: curl/8.13.0']]);
    if (is_file($ca)) {
        curl_setopt($req, CURLOPT_CAINFO, $ca);
    }
    $raw = curl_exec($req);
    $code = (int) curl_getinfo($req, CURLINFO_HTTP_CODE);
    $err = curl_error($req);
    curl_close($req);
    if ($raw === false || $code < 200 || $code >= 300) {
        echo 'FAIL: MAX API HTTP ' . $code . ' ' . $err . "\n";
        exit(1);
    }
    $data = json_decode((string) $raw, true);
    $chunk = is_array($data) ? ($data['messages'] ?? []) : [];
    if (!$chunk) {
        break;
    }
    $messages = array_merge($messages, $chunk);
    $oldest = min(array_map(static fn($m) => (int) ($m['timestamp'] ?? 0), $chunk));
    if (count($chunk) < 100 || $oldest <= 0) {
        break;
    }
    $from = $oldest - 1;
}
$uniq = [];
foreach ($messages as $m) {
    $mid = (string) ($m['body']['mid'] ?? '');
    if ($mid !== '') {
        $uniq[$mid] = $m;
    }
}
$messages = array_values($uniq);

$state = tgmLoadState($cfg);
$mirrors = $state['mirrors'] ?? [];

// Кандидаты: все посты, кроме сегодняшнего (уже уходит как fresh) и уже зеркалированных.
// По умолчанию берём самый старый из неотзеркаленных — бэкфилл хронологически.
$candidates = [];
$byMid = [];
foreach ($messages as $m) {
    $body = $m['body'] ?? [];
    $mid = (string) ($body['mid'] ?? '');
    $ts = (int) ($m['timestamp'] ?? 0);
    if ($mid === '' || $ts <= 0) {
        continue;
    }
    $date = date('Y-m-d', (int) ($ts / 1000));
    if ($date === $today && $mid !== $forcedMid) {
        continue;
    }
    if (isset($mirrors[$mid])) {
        continue;
    }
    $item = ['mid' => $mid, 'ts' => $ts, 'date' => $date];
    $candidates[] = $item;
    $byMid[$mid] = $item;
}
usort($candidates, static fn($a, $b) => $a['ts'] <=> $b['ts']);

// Приоритетная очередь (например, свежие промахи) — публикуем раньше старых.
$priority = [];
$priorityFile = $cfg['queue_dir'] . '/backfill-priority.txt';
if (is_file($priorityFile)) {
    foreach (file($priorityFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && !str_starts_with($line, '#')) {
            $priority[] = $line;
        }
    }
}

// Пропущенные посты (детерминированный отказ: запрещённые паттерны, пустой текст).
// Чтобы очередь не вставала навсегда, такие mid дописываются сюда автоматически.
$skipFile = $cfg['queue_dir'] . '/backfill-skip.txt';
$skips = [];
if (is_file($skipFile)) {
    foreach (file($skipFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && !str_starts_with($line, '#')) {
            $skips[$line] = true;
        }
    }
}

$pick = null;
$origin = 'PICK';
for ($attempt = 1; $attempt <= 5; $attempt++) {
    $pick = null;
    $origin = 'PICK';
    if ($forcedMid !== '') {
        $pick = $byMid[$forcedMid] ?? ['mid' => $forcedMid, 'ts' => 0, 'date' => '?'];
        $origin = 'FORCED';
    } else {
        foreach ($priority as $pmid) {
            if (isset($byMid[$pmid]) && !isset($skips[$pmid])) {
                $pick = $byMid[$pmid];
                $origin = 'PRIORITY';
                break;
            }
        }
        if ($pick === null) {
            foreach ($candidates as $c) {
                if (!isset($skips[$c['mid']])) {
                    $pick = $c;
                    break;
                }
            }
        }
    }

    if ($pick === null) {
        echo "SKIP: нет кандидатов для бэкфилла\n";
        exit(0);
    }
    echo $origin . ': ' . $pick['date'] . ' ' . $pick['mid']
       . ' (всего кандидатов ' . count($candidates) . ', в приоритете ' . count($priority) . ")\n";
    if ($dry) {
        echo "DRY OK\n";
        exit(0);
    }

    $report = tgmPublish($pick['mid'], $cfg['data_dir'], 'backfill');
    echo implode("\n", $report) . "\n";

    $retry = false;
    foreach ($report as $line) {
        if (str_starts_with($line, 'FAIL FORBIDDEN=') || $line === 'SKIP: пустой текст') {
            file_put_contents($skipFile, $pick['mid'] . ' # auto ' . date('c') . ' ' . $line . PHP_EOL,
                              FILE_APPEND | LOCK_EX);
            $skips[$pick['mid']] = true;
            $candidates = array_values(array_filter($candidates, static fn($c) => $c['mid'] !== $pick['mid']));
            unset($byMid[$pick['mid']]);
            $retry = true;
        }
    }
    if (!$retry || $forcedMid !== '') {
        break;
    }
}
