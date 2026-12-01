<?php
/**
 * tg_mirror_backfill.php — публикация одного старого поста ainow в Telegram.
 * Запуск: cron 16:00 ежедневно (1 пост за запуск).
 * DRY: php tg_mirror_backfill.php --dry — выбор кандидата без публикации.
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/tg_mirror_lib.php';

date_default_timezone_set('Europe/Moscow');

$dry = in_array('--dry', $argv ?? [], true);
$cfg = na100_config();
$today = date('Y-m-d');
$token = na100_secret($cfg['token_file']);

// Список сообщений ainow (сначала новые) — берём как источник бэкфилла.
$req = curl_init('https://platform-api2.max.ru/messages?chat_id=' . $cfg['chat_id'] . '&count=100');
curl_setopt_array($req, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                         CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'User-Agent: curl/8.13.0']]);
$ca = $cfg['data_dir'] . '/russian_ca_bundle.pem';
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
$messages = is_array($data) ? ($data['messages'] ?? []) : [];

$state = tgmLoadState($cfg);
$mirrors = $state['mirrors'] ?? [];

// Кандидаты: все посты, кроме сегодняшнего (уже уходит как fresh) и уже зеркалированных.
// Берём самый старый из неотзеркаленных — бэкфилл хронологически.
$candidates = [];
foreach ($messages as $m) {
    $body = $m['body'] ?? [];
    $mid = (string) ($body['mid'] ?? '');
    $ts = (int) ($m['timestamp'] ?? 0);
    if ($mid === '' || $ts <= 0) {
        continue;
    }
    $date = date('Y-m-d', (int) ($ts / 1000));
    if ($date === $today) {
        continue;
    }
    if (isset($mirrors[$mid])) {
        continue;
    }
    $candidates[] = ['mid' => $mid, 'ts' => $ts, 'date' => $date];
}
usort($candidates, static fn($a, $b) => $a['ts'] <=> $b['ts']);

if (!$candidates) {
    echo "SKIP: нет кандидатов для бэкфилла\n";
    exit(0);
}
$pick = $candidates[0];
echo 'PICK: ' . $pick['date'] . ' ' . $pick['mid'] . ' (всего кандидатов ' . count($candidates) . ")\n";
if ($dry) {
    echo "DRY OK\n";
    exit(0);
}
$report = tgmPublish($pick['mid'], $cfg['data_dir'], 'backfill');
echo implode("\n", $report) . "\n";
