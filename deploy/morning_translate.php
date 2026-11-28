<?php
/**
 * Перевод сюжетов на русский через Cloudflare.
 * Основной путь: @cf/meta/m2m100-1.2b (en -> ru, без додумывания).
 * Fallback: chat-модель с промтом «только перевод».
 */
declare(strict_types=1);

function mt_has_cyrillic(string $s): bool
{
    preg_match_all('/\p{Cyrillic}/u', $s, $cyr);
    preg_match_all('/\p{Latin}/u', $s, $lat);
    $c = count($cyr[0] ?? []);
    $l = count($lat[0] ?? []);
    return $c > 0 && $c >= $l;
}

function mt_api(string $model, array $payload, array $cfg): array
{
    $token = na100_secret($cfg['cloudflare_token_file']);
    $account = na100_secret($cfg['cloudflare_account_file']);
    $url = 'https://api.cloudflare.com/client/v4/accounts/' . $account
         . '/ai/run/' . $model;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token,
                               'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_CAINFO => $cfg['data_dir'] . '/russian_ca_bundle.pem',
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        return ['', 0];
    }
    $data = json_decode((string) $raw, true);
    $res = $data['result'] ?? [];
    $usage = $res['usage'] ?? [];
    $tokens = (int) ($usage['total_tokens'] ?? 0);
    if ($tokens === 0) {
        foreach ($usage as $v) {
            if (is_int($v) || is_float($v)) {
                $tokens += (int) $v;
            }
        }
    }
    return [$res, $tokens];
}

function mt_usage_tokens(array $res): int
{
    $usage = $res['usage'] ?? [];
    $tokens = (int) ($usage['total_tokens'] ?? 0);
    if ($tokens === 0) {
        foreach ($usage as $v) {
            if (is_int($v) || is_float($v)) {
                $tokens += (int) $v;
            }
        }
    }
    return $tokens;
}

function mt_via_translator(string $text, array $cfg, array &$usageLog): string
{
    $model = (string) ($cfg['cloudflare_translation_model'] ?? '@cf/meta/m2m100-1.2b');
    [$res, $tokens] = mt_api($model, [
        'text' => $text,
        'source_lang' => 'en',
        'target_lang' => 'ru',
    ], $cfg);
    if (!is_array($res)) {
        return '';
    }
    $out = trim((string) ($res['translated_text'] ?? ''));
    if ($out !== '') {
        $usageLog[] = ['model' => $model, 'tokens' => $tokens];
    }
    return $out;
}

function mt_via_llm(string $text, array $cfg, array &$usageLog): string
{
    $model = (string) ($cfg['cloudflare_translate_model'] ?? $cfg['cloudflare_model']);
    $prompt = "Переведи на русский язык. Сохрани все цифры, даты, имена и смыслы. "
            . "Не добавляй новых сведений и не сокращай. Верни только перевод.\n\n" . $text;
    [$res, $tokens] = mt_api($model, [
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => 900,
    ], $cfg);
    if (!is_array($res)) {
        return '';
    }
    $choices = $res['choices'] ?? [];
    $out = trim((string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? '')));
    if ($out !== '') {
        $usageLog[] = ['model' => $model, 'tokens' => $tokens];
    }
    return $out;
}

function mt_translate_text(string $text, array $cfg, array &$usageLog): string
{
    if ($text === '' || mt_has_cyrillic($text)) {
        return $text;
    }
    $out = mt_via_translator($text, $cfg, $usageLog);
    if ($out === '') {
        $out = mt_via_llm($text, $cfg, $usageLog);
    }
    return $out === '' ? $text : $out;
}

function mt_translate_sources(array &$sources, array $cfg, array &$usageLog): int
{
    $count = 0;
    foreach ($sources as &$it) {
        $title = (string) ($it['title'] ?? '');
        $facts = (string) ($it['facts'] ?? '');
        if (mt_has_cyrillic($title) && mt_has_cyrillic($facts)) {
            continue;
        }
        $newTitle = mt_translate_text($title, $cfg, $usageLog);
        $newFacts = mt_translate_text($facts, $cfg, $usageLog);
        if ($newTitle !== '' && mt_has_cyrillic($newTitle)) {
            $it['title'] = $newTitle;
        }
        if ($newFacts !== '' && mt_has_cyrillic($newFacts)) {
            $it['facts'] = $newFacts;
        }
        $it['translated'] = true;
        $count++;
    }
    unset($it);
    return $count;
}
