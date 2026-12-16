<?php
/**
 * Конфигурация утреннего выпуска na100 на хостинге.
 * Секреты НЕ лежат в репозитории: читаются из /0s3/blogger-data/.
 */
declare(strict_types=1);

function na100_config(): array
{
    $data = '/home/m/mitiba/0s3/blogger-data';
    return [
        'data_dir' => $data,
        'queue_dir' => $data . '/na100',
        'state_file' => $data . '/state/na100_state.json',
        'media_dir' => $data . '/media/na100',
        'token_file' => $data . '/na100_token.txt',
        'chat_id' => -76964086179165,
        'na100_token_file' => $data . '/na100_token.txt',
        'na100_chat_id' => -76927529477469,
        'calendar_token_file' => $data . '/calendar_token.txt',
        'calendar_chat_id' => -81186287281501,
        'cloudflare_token_file' => $data . '/cloudflare-token.txt',
        'cloudflare_account_file' => $data . '/cloudflare-account.txt',
        // Резерв: отдельный аккаунт со своей квотой Neurons.
        'cloudflare_token_backup_file' => $data . '/cloudflare-token-backup.txt',
        'cloudflare_account_backup_file' => $data . '/cloudflare-account-backup.txt',
        'cloudflare_model' => '@cf/qwen/qwen3.8-27b',
        // Резерв генерации: другая семья моделей на случай таймаута/5xx qwen.
        // gpt-oss-120b — reasoning, ему нужен запас max_tokens; llama-3.3-70b — быстрый второй.
        'cloudflare_model_fallback1' => '@cf/openai/gpt-oss-120b',
        'cloudflare_model_fallback2' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
        // Перевод сюжетов: основной путь — LLM (держит терминологию и контекст),
        // m2m100 оставлен последним резервом (NMT ломается на сложном синтаксисе).
        'cloudflare_translation_model' => '@cf/meta/llama-3.1-8b-instruct-fp8-fast',
        'cloudflare_translation_nmt_model' => '@cf/meta/m2m100-1.2b',
        // NMT-перевод считаем браком: в выпуск не пускаем (только с флагом true).
        'allow_nmt_translation' => false,
        // Короткие заголовки для обложки: дешёвая LLM без reasoning.
        'image_titles_model' => '@cf/meta/llama-3.1-8b-instruct-fp8-fast',
        // Fallback 1, если translation API недоступен или язык не en.
        'cloudflare_translate_model' => '@cf/meta/llama-3.1-8b-instruct-fast',
        // Fallback 2: после двух неудач перевод считается аномалией.
        'cloudflare_translate_fallback2_model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
        // endpoint: direct = /ai/run/<model>; gateway = /ai/run + cf-aig-gateway-id.
        'cloudflare_endpoint_mode' => 'direct',
        'cloudflare_gateway_id' => 'default',
        // Standard = счёт в конце цикла; unified = предоплаченные AI Gateway credits.
        'cloudflare_billing' => 'standard',
        'free_neurons_per_day' => 10000,
        // Минимальный объём facts сюжета до перевода; тонкие заменяются следующими по рангу.
        'min_story_facts_chars' => 300,
        'rate_limit_per_minute' => 300,
        'token_verify_endpoint' => '/user/tokens/verify',
        'forbidden_file' => $data . '/forbidden_orgs.json',
        // Единый конфиг стилевых запретов (источник — roles/blogger/config/style-guard.json).
        'style_guard_file' => $data . '/style-guard.json',
        'feeds_file' => $data . '/techdigest_feeds.json',
        'stop_file' => $data . '/stop_list.json',
        'publish_time' => '07:30',
        'cta_url' => 'https://max.ru/channel_na100',
        'cta_label' => 'Новости технологий ИИ, нейросетей и инноваций',
        'ainow_url' => 'https://max.ru/channel_ainow',
        'ainow_label' => 'AI',
    ];
}

function na100_secret(string $path): string
{
    $value = is_file($path) ? trim((string) file_get_contents($path)) : '';
    if ($value === '') {
        throw new RuntimeException('нет секретного файла: ' . basename($path));
    }
    return $value;
}

/** Отпечаток заголовка для защиты от повтора между выпусками. */
function na100_title_fp(string $title): string
{
    $t = mb_strtolower($title, 'UTF-8');
    $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t) ?? '';
    $t = preg_replace('/\s+/u', ' ', trim($t)) ?? '';
    return $t === '' ? '' : substr(sha1($t), 0, 16);
}

/** Отпечатки, опубликованные за последние $days дней. */
function na100_recent_fps(array $state, int $days = 7): array
{
    $out = [];
    $limit = time() - $days * 86400;
    foreach ((array) ($state['seen_titles'] ?? []) as $fp => $date) {
        $ts = strtotime((string) $date);
        if ($ts && $ts >= $limit) {
            $out[(string) $fp] = true;
        }
    }
    return $out;
}

/** Урезать список отпечатков до последних $days дней и 200 записей. */
function na100_prune_fps(array $state, int $days = 7): array
{
    $kept = [];
    $limit = time() - $days * 86400;
    foreach ((array) ($state['seen_titles'] ?? []) as $fp => $date) {
        $ts = strtotime((string) $date);
        if ($ts && $ts >= $limit) {
            $kept[(string) $fp] = (string) $date;
        }
    }
    if (count($kept) > 200) {
        $kept = array_slice($kept, -200, null, true);
    }
    return $kept;
}
