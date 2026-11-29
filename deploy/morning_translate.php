<?php
/**
 * Перевод сюжетов на русский через Cloudflare.
 * Основной путь: @cf/meta/m2m100-1.2b (en -> ru, без додумывания).
 * Два fallback на chat-модели. Если оба не дали русского текста — это аномалия:
 * сюжет не попадает в промт, ошибка пишется в отчёт.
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
        return [['_error' => 'HTTP ' . $code], 0, 0];
    }
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        return [['_error' => 'BAD_JSON'], 0, 0];
    }
    $res = $data['result'] ?? [];
    if (!is_array($res)) {
        return [['_error' => 'BAD_RESULT'], 0, 0];
    }
    $usage = $res['usage'] ?? [];
    $tokens = (int) ($usage['total_tokens'] ?? 0);
    if ($tokens === 0) {
        foreach ($usage as $v) {
            if (is_int($v) || is_float($v)) {
                $tokens += (int) $v;
            }
        }
    }
    $neurons = (float) ($usage['neurons'] ?? 0);
    return [$res, $tokens, $neurons];
}

function mt_via_translator(string $text, array $cfg, array &$usageLog, string &$err): string
{
    $model = (string) ($cfg['cloudflare_translation_model'] ?? '@cf/meta/m2m100-1.2b');
    [$res, $tokens, $neurons] = mt_api($model, [
        'text' => $text,
        'source_lang' => 'en',
        'target_lang' => 'ru',
    ], $cfg);
    if (isset($res['_error'])) {
        $err = $model . ': ' . $res['_error'];
        return '';
    }
    $out = trim((string) ($res['translated_text'] ?? ''));
    if ($out === '') {
        $err = $model . ': пустой перевод';
        return '';
    }
    if (!mt_has_cyrillic($out)) {
        $err = $model . ': перевод без кириллицы';
        return '';
    }
    $usageLog[] = ['model' => $model, 'stage' => 'translator', 'tokens' => $tokens,
                   'neurons' => $neurons];
    return $out;
}

function mt_via_llm(string $text, string $model, array $cfg, array &$usageLog,
                    string $stage, string &$err): string
{
    $prompt = "Переведи на русский язык. Сохрани все цифры, даты, имена и смыслы. "
            . "Не добавляй новых сведений и не сокращай. Верни только перевод.\n\n" . $text;
    [$res, $tokens, $neurons] = mt_api($model, [
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => 900,
    ], $cfg);
    if (isset($res['_error'])) {
        $err = $model . ': ' . $res['_error'];
        return '';
    }
    $choices = $res['choices'] ?? [];
    $out = trim((string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? '')));
    if ($out === '' || !mt_has_cyrillic($out)) {
        $err = $model . ': нет русского текста';
        return '';
    }
    $usageLog[] = ['model' => $model, 'stage' => $stage, 'tokens' => $tokens,
                   'neurons' => $neurons];
    return $out;
}

/**
 * Перевести один текст. Возвращает '' если все три попытки провалились.
 * Массив $failures получает причины каждой неудачной попытки.
 */
function mt_translate_text(string $text, array $cfg, array &$usageLog, array &$failures): string
{
    if ($text === '' || mt_has_cyrillic($text)) {
        return $text;
    }
    $err = '';
    $out = mt_via_translator($text, $cfg, $usageLog, $err);
    if ($out !== '') {
        return $out;
    }
    $failures[] = $err;

    $err = '';
    $model1 = (string) ($cfg['cloudflare_translate_model'] ?? $cfg['cloudflare_model']);
    $out = mt_via_llm($text, $model1, $cfg, $usageLog, 'fallback1', $err);
    if ($out !== '') {
        return $out;
    }
    $failures[] = $err;

    $err = '';
    $model2 = (string) ($cfg['cloudflare_translate_fallback2_model']
                        ?? '@cf/meta/llama-3.3-70b-instruct-fp8-fast');
    $out = mt_via_llm($text, $model2, $cfg, $usageLog, 'fallback2', $err);
    if ($out !== '') {
        return $out;
    }
    $failures[] = $err;
    return '';
}

/**
 * Перевести все сюжеты. Непереведённые удаляются из $sources.
 * Возвращает статистику: translated / failed / details.
 */
/** Разделить переведённый текст на заголовок и facts по маркеру §§§. */
function mt_split_pair(string $out): array
{
    $parts = explode('§§§', $out);
    if (count($parts) < 2) {
        return ['', ''];
    }
    $title = trim(array_shift($parts));
    $facts = trim(implode('§§§', $parts));
    return [$title, $facts];
}

function mt_translate_sources(array &$sources, array $cfg, array &$usageLog): array
{
    $kept = [];
    $translated = 0;
    $failed = [];
    foreach ($sources as $it) {
        $title = (string) ($it['title'] ?? '');
        $facts = (string) ($it['facts'] ?? '');
        $titleNeed = $title !== '' && !mt_has_cyrillic($title);
        $factsNeed = $facts !== '' && !mt_has_cyrillic($facts);
        if (!$titleNeed && !$factsNeed) {
            $kept[] = $it;
            continue;
        }
        $fails = [];
        $newTitle = $title;
        $newFacts = $facts;
        if ($titleNeed && $factsNeed) {
            // Один вызов на сюжет вместо двух. Маркер §§§ не переводится.
            $combined = $title . "\n§§§\n" . $facts;
            $out = mt_translate_text($combined, $cfg, $usageLog, $fails);
            [$t, $f] = mt_split_pair($out);
            if ($t !== '' && $f !== '' && mt_has_cyrillic($t) && mt_has_cyrillic($f)) {
                $newTitle = $t;
                $newFacts = $f;
            } else {
                // Маркер потерян — старая схема с двумя вызовами.
                $fails = [];
                $newTitle = mt_translate_text($title, $cfg, $usageLog, $fails);
                $newFacts = mt_translate_text($facts, $cfg, $usageLog, $fails);
            }
        } elseif ($titleNeed) {
            $newTitle = mt_translate_text($title, $cfg, $usageLog, $fails);
        } else {
            $newFacts = mt_translate_text($facts, $cfg, $usageLog, $fails);
        }
        if ($newTitle === '' || $newFacts === ''
            || !mt_has_cyrillic($newTitle) || !mt_has_cyrillic($newFacts)) {
            $failed[] = [
                'title' => mb_substr($title, 0, 80),
                'errors' => array_values(array_unique($fails)),
            ];
            continue;
        }
        $it['title'] = $newTitle;
        $it['facts'] = $newFacts;
        $it['translated'] = true;
        $it['translation_mode'] = ($titleNeed && $factsNeed) ? 'combined' : 'single';
        $kept[] = $it;
        $translated++;
    }
    $sources = $kept;
    return ['translated' => $translated, 'failed' => count($failed), 'details' => $failed];
}
