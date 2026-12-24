<?php
/**
 * vk_mirror_backfill.php — публикация одного старого поста ainow в VK.
 * Запуск: из tg_mirror_backfill.php в окне 16:00 (общий вызов vkmBackfillRun),
 * либо вручную: php vk_mirror_backfill.php [--run|--dry] [--mid=mid.xxx].
 * По умолчанию DRY: выбор кандидата и сборка текста без публикации.
 * Не более одного старого поста в сутки (backfill_last_date в состоянии).
 */
declare(strict_types=1);

require_once __DIR__ . '/vk_mirror_lib.php';

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/na100_config.php';
    date_default_timezone_set('Europe/Moscow');
    $args = $argv ?? [];
    $dry = !in_array('--run', $args, true) || in_array('--dry', $args, true);
    $forcedMid = '';
    foreach ($args as $arg) {
        if (str_starts_with((string) $arg, '--mid=')) {
            $forcedMid = trim(substr((string) $arg, 6));
        }
    }
    $cfg = na100_config();
    $lines = vkmBackfillRun($cfg['data_dir'], $dry, $forcedMid);
    foreach ($lines as $line) {
        echo $line . "\n";
    }
    exit(0);
}
