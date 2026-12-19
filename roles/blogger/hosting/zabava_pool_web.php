<?php
/**
 * zabava_pool_web.php — защищённая web-обёртка для пул-автоповтора zabava.
 * Не трогает post_cron.php и другие каналы.
 *
 *   https://0s3.ru/blogger/zabava_pool_web.php?s=<секрет>        — DRY
 *   https://0s3.ru/blogger/zabava_pool_web.php?s=<секрет>&go=1   — реальный проход
 */
declare(strict_types=1);

$secretFile = '/home/m/mitiba/0s3/blogger-data/blogger_secret.txt';
$secret = is_file($secretFile) ? trim((string) file_get_contents($secretFile)) : '';
$given = (string) ($_GET['s'] ?? '');
if ($secret === '' || !hash_equals($secret, $given)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('forbidden');
}
header('Content-Type: text/plain; charset=utf-8');
define('ZABAVA_WEB_RUN', true);
require '/home/m/mitiba/0s3/blogger-cron/zabava_autorepost.php';
