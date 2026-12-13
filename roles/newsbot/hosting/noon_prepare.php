<?php
/**
 * Запускается из post_cron.php в слоте 12:00, если <дата>-noon.json имеет
 * status=draft (главную тему дня готовит morning_prepare.php в 06:30).
 * Подготовка дневного аналитического поста (Deep Dive, слот 12:00) на хостинге.
 * Берёт файл YYYY-MM-DD-noon.json, подготовленный утренним скриптом,
 * извлекает full_text главной темы дня и генерирует публицистический лонгрид
 * через Cloudflare AI (Qwen 3.8 27B) с публицистическим промтом и валидацией.
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';
require_once __DIR__ . '/na100_validator.php';
require_once __DIR__ . '/morning_cover.php';
require_once __DIR__ . '/morning_image.php';

date_default_timezone_set('Europe/Moscow');

function np_log(string $line): void
{
    echo date('c') . ' ' . $line . "\n";
}

function np_atomic_write(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $tmp = $path . '.' . mt_rand(1000, 9999) . '.tmp';
    if (@file_put_contents($tmp, $content) === false) {
        throw new RuntimeException('не удалось записать во временный файл: ' . $path);
    }
    @chmod($tmp, 0600);
    @rename($tmp, $path);
}

function np_call_model_once(string $prompt, array $cfg, string $token, string $account): array
{
    $url = 'https://api.cloudflare.com/client/v4/accounts/' . $account
         . '/ai/run/' . $cfg['cloudflare_model'];
    $payloadData = [
        'messages' => [
            ['role' => 'system', 'content' => 'Отвечай только готовым текстом, без рассуждений.'],
            ['role' => 'user', 'content' => $prompt],
        ],
        'reasoning_effort' => 'low',
    ];
    $payload = json_encode($payloadData, JSON_UNESCAPED_UNICODE);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 300,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        $body = is_string($raw) ? substr($raw, 0, 240) : '';
        return ['', 'HTTP ' . $code . ' ERR=' . substr($curlErr, 0, 120) . ' BODY=' . $body];
    }
    $data = json_decode((string) $raw, true);
    $usage = (array) ($data['result']['usage'] ?? []);
    $GLOBALS['np_model_neurons'] = ($GLOBALS['np_model_neurons'] ?? 0) + (float) ($usage['neurons'] ?? 0);
    $GLOBALS['np_model_tokens'] = ($GLOBALS['np_model_tokens'] ?? 0)
        + (int) ($usage['total_tokens'] ?? ($usage['prompt_tokens'] ?? 0) + ($usage['completion_tokens'] ?? 0));
    $choices = $data['result']['choices'] ?? [];
    $text = (string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? ''));
    if ($text === '') {
        return ['', 'EMPTY_RESPONSE RAW=' . mb_substr((string) $raw, 0, 600, 'UTF-8')];
    }
    return [$text, ''];
}

/** Основной аккаунт; при 401/429/4006 или пустом ответе — резервный со своей квотой. */
function np_call_model(string $prompt, array $cfg): array
{
    $token = na100_secret($cfg['cloudflare_token_file']);
    $account = na100_secret($cfg['cloudflare_account_file']);
    [$text, $error] = np_call_model_once($prompt, $cfg, $token, $account);
    if ($text !== '' && $error === '') {
        return [$text, ''];
    }
    $isQuota = strpos($error, 'HTTP 401') !== false
        || strpos($error, 'HTTP 429') !== false
        || strpos($error, '4006') !== false
        || strpos($error, 'EMPTY_RESPONSE') !== false;
    if (!$isQuota) {
        return [$text, $error];
    }
    $backupToken = (string) ($cfg['cloudflare_token_backup_file'] ?? '');
    $backupAccount = (string) ($cfg['cloudflare_account_backup_file'] ?? '');
    if ($backupToken === '' || $backupAccount === ''
        || !is_file($backupToken) || !is_file($backupAccount)) {
        return [$text, $error];
    }
    [$text2, $error2] = np_call_model_once(
        $prompt, $cfg, trim((string) file_get_contents($backupToken)),
        trim((string) file_get_contents($backupAccount)));
    if ($text2 !== '' && $error2 === '') {
        $GLOBALS['np_model_backup_used'] = 1;
        return [$text2, ''];
    }
    return [$text, $error . ' BACKUP=' . $error2];
}

function np_fix_headline(string $text): string
{
    $lines = preg_split('/\R/u', $text) ?: [];
    if (!isset($lines[0])) {
        return $text;
    }
    $h = trim($lines[0]);
    if (mb_strpos($h, '**') !== 0 || mb_strrpos($h, '**') !== mb_strlen($h, 'UTF-8') - 2) {
        $h = preg_replace('/^\*+|\*+$/u', '', $h);
        $h = '**' . trim($h ?? '') . '**';
    }
    $raw = strip_tags($h);
    if (mb_strlen($raw, 'UTF-8') > 60) {
        $raw = mb_substr($raw, 0, 57, 'UTF-8') . '...';
        $h = '**' . $raw . '**';
    }
    $h = rtrim($h, '.');
    $lines[0] = $h;
    return implode("\n", $lines);
}

function np_fix_air_headline(string $text): string
{
    $lines = preg_split('/\R/u', $text) ?: [];
    if (count($lines) < 2 || trim($lines[0]) === '') {
        return $text;
    }
    if (trim($lines[1]) === '') {
        return $text;
    }
    array_splice($lines, 1, 0, ['']);
    return implode("\n", $lines);
}

function np_normalize_cta(string $text, array $cfg): string
{
    $lines = preg_split('/\R/u', $text) ?: [];
    foreach ($lines as &$line) {
        if (mb_strpos($line, 'Подписывайтесь на AI', 0, 'UTF-8') === false) {
            continue;
        }
        if (mb_strpos($line, '[AI](', 0, 'UTF-8') !== false) {
            continue;
        }
        $line = '> **Подписывайтесь на [AI](' . $cfg['ainow_url'] . ')** — разбираем главные прорывы без воды!';
        break;
    }
    return implode("\n", $lines);
}

// ==================== MAIN ====================

$cfg = na100_config();
$today = date('Y-m-d');
$noonFile = $cfg['queue_dir'] . '/' . $today . '-noon.json';
$report = [];

if (!is_file($noonFile)) {
    np_log('FAIL: нет файла главной темы дня ' . basename($noonFile));
    exit(2);
}

$noonData = json_decode((string) file_get_contents($noonFile), true);
if (!is_array($noonData) || empty($noonData['main_story'])) {
    np_log('FAIL: некорректный формат -noon.json');
    exit(2);
}

$inStatus = (string) ($noonData['status'] ?? '');
if (in_array($inStatus, ['prepared', 'publishing', 'published'], true)) {
    np_log('SKIP: дневной пост уже в статусе ' . $inStatus);
    exit(0);
}
if ($inStatus !== 'draft') {
    np_log('FAIL: ожидался draft, получен ' . $inStatus);
    exit(2);
}

$story = $noonData['main_story'];
$title = (string) ($story['title'] ?? 'Главная новость дня');
$source = (string) ($story['source'] ?? 'веб');
$fullText = (string) ($story['full_text'] ?? ($story['facts'] ?? ''));

$promptTemplate = <<<'PROMPT'
Ты — публицист технологического канала AI. Твоя задача — написать глубокий авторский разбор (2500–3900 знаков) по предоставленной статье. 
Пиши на живом русском языке с ноткой здоровой иронии. Разбери суть события, почему это действительно важно и как это повлияет на индустрию. 
Факты не выдумывай, опирайся исключительно на текст статьи ниже.
ПРАВИЛА: первая строка — жирный заголовок до 60 знаков без точки; между смысловыми блоками пустая строка; под жирным подзаголовком пустой строки нет; длина 2500-3900 знаков; жирных не больше 6; согласуй слова в роде, числе и падеже.
ЗАПРЕЩЕНО: выдумывать факты, цифры, даты; markdown-списки, таблицы, ###, backtick, обёртки; писать любые ссылки; слова «проверить», «проверили», «проверьте», «а вы что думаете?».
Подписку оформи как `> **Подписывайтесь на AI** — короткая фраза`.
ВЕРНИ ТОЛЬКО готовый текст поста.

ЗАГОЛОВОК ИСТОЧНИКА: {{TITLE}}
ИСТОЧНИК: {{SOURCE}}
ПОЛНЫЙ ТЕКСТ СТАТЬИ:
{{FULL_TEXT}}
PROMPT;

$prompt = str_replace(
    ['{{TITLE}}', '{{SOURCE}}', '{{FULL_TEXT}}'],
    [$title, $source, $fullText],
    $promptTemplate
);

[$text, $modelError] = np_call_model($prompt, $cfg);
$attempts = 1;
$validationErrors = [];
$minLen = 2500;

while ($text !== '') {
    $text = np_normalize_cta($text, $cfg);
    $text = np_fix_headline($text);
    $text = np_fix_air_headline($text);
    [$errors, $warnings] = na100_validate($text, $cfg, ['free_tail' => true, 'min_len' => $minLen, 'max_len' => 3900]);
    if (!$errors) {
        break;
    }
    $validationErrors = $errors;
    if ($attempts >= 5) {
        $text = '';
        break;
    }
    $attempts++;
    $fix = "\nПРЕДЫДУЩИЙ ВЫВОД НЕ ПРОШЕЛ ПРОВЕРКУ: " . implode('; ', $errors)
         . "\nМинимум 2500 знаков, максимум 3900. Исправь и верни готовый текст.\n";
    [$text, $modelError] = np_call_model($prompt . $fix, $cfg);
}

if ($text === '') {
    np_log('FAIL: не удалось сгенерировать дневной пост (' . ($modelError ?: 'VALIDATION_FAILED') . ')');
    exit(1);
}

// Генерация обложки 16:9 для дневного слота
$dir = $cfg['media_dir'] . '/' . $today;
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$coverFile = 'noon-' . $today . '.png';
$bgDir = $cfg['data_dir'] . '/media/na100/backgrounds';
$backgrounds = glob($bgDir . '/*.jpg') ?: glob($bgDir . '/*.jpeg') ?: [];
if (!$backgrounds) {
    throw new RuntimeException('нет фонов для обложки');
}
sort($backgrounds);
$bgFile = $backgrounds[abs(crc32($today . '-noon')) % count($backgrounds)];
$font = $cfg['data_dir'] . '/fonts/segoeuib.ttf';
mc_make_cover($bgFile, $font, $dir . '/' . $coverFile, [$story], $today);

// Финальная запись очереди на публикацию в 12:00
$queue = [
    'schema_version' => 1,
    'post_id' => 'ainow-noon-' . $today,
    'date' => $today,
    'status' => 'prepared',
    'created_at' => date('c'),
    'model' => $cfg['cloudflare_model'],
    'prompt_version' => 2,
    'sources' => [$story],
    'cta_target' => 'self',
    'cta_label' => 'AI',
    'cta_url' => 'https://max.ru/channel_ainow',
    'tail_mode' => 'free',
    'text' => $text,
    'content_hash' => hash('sha256', $text),
    'validation_errors' => [],
    'attempts' => $attempts,
    'cover_file' => $coverFile,
    'cover_source' => 'branded/php-gd',
    'cover_background' => basename($bgFile),
    'image_credit' => '',
    'image_source' => 'own-pool',
    'cover_license' => 'own-pool',
    'cover_bytes' => filesize($dir . '/' . $coverFile),
    'has_reaction_call' => (int) (bool) preg_match('/реакц|🔥/ui', $text),
    'reaction_count' => null,
];

$finalQueueFile = $cfg['queue_dir'] . '/' . $today . '-noon.json';
np_atomic_write($finalQueueFile, json_encode($queue, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
np_log('OK: Дневной аналитический пост в 12:00 подготовлен (len=' . mb_strlen($text, 'UTF-8')
    . ', attempts=' . $attempts
    . ', neurons=' . round((float) ($GLOBALS['np_model_neurons'] ?? 0), 3)
    . ', tokens=' . (int) ($GLOBALS['np_model_tokens'] ?? 0)
    . ', backup=' . (int) ($GLOBALS['np_model_backup_used'] ?? 0) . ').');
