<?php
/**
 * vk_mirror_na100_sync.php — полный догон VK-зеркала na100 (все посты).
 *
 * Зеркалит ВСЕ неотзеркаленные опубликованные посты MAX и планирует отложенные
 * записи VK для сообщений из GET /scheduled-messages (publish_date = scheduled_at),
 * чтобы запись в VK вышла одновременно с постом в MAX.
 *
 * Запуск вручную: php vk_mirror_na100_sync.php [--run|--dry] [--limit=N].
 * По умолчанию DRY: выборка и сборка текстов без публикации в VK.
 * В cron отдельный вызов не нужен: vkmSyncAll('na100', ...) вызывается из
 * post_cron.php, morning_publish.php и tg_mirror_backfill.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/vk_mirror_lib.php';

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/na100_config.php';
    date_default_timezone_set('Europe/Moscow');
    $args = $argv ?? [];
    $dry = !in_array('--run', $args, true) || in_array('--dry', $args, true);
    $limit = 0;
    foreach ($args as $arg) {
        if (str_starts_with((string) $arg, '--limit=')) {
            $limit = max(0, (int) substr((string) $arg, 8));
        }
    }
    $cfg = na100_config();
    $lines = vkmSyncAll('na100', $cfg['data_dir'], $dry, $limit);
    foreach ($lines as $line) {
        echo $line . "\n";
    }
    exit(0);
}
