<?php
/**
 * Перевод подзаголовков иfacts сюжетов на русский через Cloudflare.
 * Ничего не добавляет: только перевод с сохранением цифр, дат и имён.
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

function mt_call(string $prompt, array $cfg): string
{
    $token = na100_secret($cfg['cloudflare_token_file']);
    $account = na100_secret($cfg['cloudflare_account_file']);
    $model = (string) ($cfg['cloudflare_translate_model'] ?? $cfg['cloudflare_model']);
    $url = 'https://api.cloudflare.com/client/v4/accounts/' . $account
         . '/ai/run/' . $model;
    $payload = json_encode([
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => 900,
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($url);
    $opts = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token,
                               'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_CAINFO => $cfg['data_dir'] . '/russian_ca_bundle.pem',
    ];
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        return '';
    }
    $data = json_decode((string) $raw, true);
    $choices = $data['result']['choices'] ?? [];
    return (string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? ''));
}

function mt_extract_json(string $text): ?array
{
    if (preg_match('/\{.*\}/us', $text, $m)) {
        $d = json_decode($m[0], true);
        if (is_array($d)) {
            return $d;
        }
    }
    return null;
}

function mt_translate_sources(array &$sources, array $cfg): int
{
    $count = 0;
    foreach ($sources as &$it) {
        $title = (string) ($it['title'] ?? '');
        $facts = (string) ($it['facts'] ?? '');
        if (mt_has_cyrillic($title) && mt_has_cyrillic($facts)) {
            continue;
        }
        $prompt = "Переведи на русский язык подзаголовок и факты. "
                . "Сохрани все цифры, даты, имена, названия компаний и смыслы. "
                . "Не добавляй новых сведений и не сокращай. "
                . "Верни только JSON: {\"подзаголовок\":\"...\", \"факты\":\"...\"}.\n\n"
                . "подзаголовок: " . $title . "\nфакты: " . $facts;
        $raw = mt_call($prompt, $cfg);
        $d = mt_extract_json($raw);
        if (!$d) {
            continue;
        }
        $newTitle = trim((string) ($d['подзаголовок'] ?? ''));
        $newFacts = trim((string) ($d['факты'] ?? ''));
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
