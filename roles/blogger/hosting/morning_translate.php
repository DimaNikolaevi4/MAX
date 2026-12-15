<?php
/**
 * Перевод сюжетов на русский через Cloudflare.
 * Основной путь: LLM (@cf/meta/llama-3.1-8b-instruct-fp8-fast) с жёстким
 * промптом «переводчик-редактор». Для длинных фактов (>1500 знаков) цепочка
 * начинается с 70b, затем 8b; для коротких — 8b → 8b → 70b. NMT m2m100 —
 * только последний резерв (он ломается на техническом синтаксисе).
 * Пара title+facts переводится JSON-объектом (без маркера §§§).
 * При полном провале сюжет остаётся с исходным текстом (fallback raw), а не
 * выбрасывается: лучше непереведённый сюжет, чем потерянный выпуск.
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

/**
 * Текст уже русский: кириллицы не меньше латиницы (с допуском на технические
 * термины). Защита от повторного «перевода» русских сюжетов (Habr и т.п.).
 */
function mt_is_russian(string $s): bool
{
    preg_match_all('/\p{Cyrillic}/u', $s, $cyr);
    preg_match_all('/\p{Latin}/u', $s, $lat);
    $c = count($cyr[0] ?? []);
    $l = count($lat[0] ?? []);
    if ($c < 20) {
        return false;
    }
    // Смешанные заголовки с латинскими терминами (WSL, GPT и т.п.) — русские,
    // если кириллицы не меньше латиницы. Прежний порог 1.2 их терял.
    return $c >= $l;
}

function mt_api_once(string $model, array $payload, array $cfg, string $token, string $account): array
{
    $url = 'https://api.cloudflare.com/client/v4/accounts/' . $account
         . '/ai/run/' . $model;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token,
                               'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CAINFO => $cfg['data_dir'] . '/russian_ca_bundle.pem',
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        $body = is_string($raw) ? $raw : '';
        return [['_error' => 'HTTP ' . $code, '_body' => $body], 0, 0];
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

/** Основной аккаунт, при 401/429/4006 — резервный со своей квотой. */
function mt_api(string $model, array $payload, array $cfg): array
{
    $token = na100_secret($cfg['cloudflare_token_file']);
    $account = na100_secret($cfg['cloudflare_account_file']);
    [$res, $tokens, $neurons] = mt_api_once($model, $payload, $cfg, $token, $account);
    $errStr = (string) ($res['_error'] ?? '');
    $bodyStr = (string) ($res['_body'] ?? '');
    $quota = strpos($errStr, 'HTTP 401') !== false
        || strpos($errStr, 'HTTP 429') !== false
        || strpos($errStr, 'HTTP 403') !== false
        || strpos($bodyStr, '4006') !== false;
    $bad = isset($res['_error']) && $quota;
    if (!$bad) {
        return [$res, $tokens, $neurons];
    }
    $backupToken = @$cfg['cloudflare_token_backup_file'] ?? '';
    $backupAccount = @$cfg['cloudflare_account_backup_file'] ?? '';
    if ($backupToken === '' || $backupAccount === '' || !is_file($backupToken) || !is_file($backupAccount)) {
        return [$res, $tokens, $neurons];
    }
    [$res2, $tokens2, $neurons2] = mt_api_once(
        $model, $payload, $cfg,
        trim((string) file_get_contents($backupToken)),
        trim((string) file_get_contents($backupAccount)));
    if (!isset($res2['_error'])) {
        $GLOBALS['mt_backup_used'] = ($GLOBALS['mt_backup_used'] ?? 0) + 1;
        return [$res2, $tokens2, $neurons2];
    }
    return [$res, $tokens, $neurons];
}

function mt_via_translator(string $text, array $cfg, array &$usageLog, string &$err): string
{
    $model = (string) ($cfg['cloudflare_translation_nmt_model'] ?? '@cf/meta/m2m100-1.2b');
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
    $why = '';
    if (!mt_translation_ok($text, $out, $why)) {
        $err = $model . ': ' . $why;
        return '';
    }
    if ($why !== '') {
        $GLOBALS['mt_quality_warnings'][] = $model . ': ' . $why;
    }
    $usageLog[] = ['model' => $model, 'stage' => 'translator', 'tokens' => $tokens,
                   'neurons' => $neurons];
    return $out;
}

function mt_via_llm(string $text, string $model, array $cfg, array &$usageLog,
                    string $stage, string &$err): string
{
    $prompt = "Ты — переводчик-редактор технических текстов с английского на русский. "
            . "Переведи текст ниже точно и естественным русским языком.\n"
            . "Правила:\n"
            . "- Не добавляй никакой информации, которой нет в исходном тексте.\n"
            . "- Не сокращай и не пересказывай — переводи каждый абзац и сохраняй все факты.\n"
            . "- Не объединяй и не дроби предложения без необходимости; сохраняй структуру оригинала.\n"
            . "- Пиши естественным русским языком, без кальки и английского порядка слов.\n"
            . "- Технические термины переводи общепринятыми русскими эквивалентами; "
            . "если эквивалента нет — оставь английский термин в скобках. "
            . "Имена, компании и должности — в общепринятой русской транслитерации; при сомнении оставь оригинал в скобках.\n"
            . "- Если предложение синтаксически сломано, восстанови наиболее вероятный смысл, "
            . "но не добавляй новых сущностей.\n"
            . "Верни только перевод, без комментариев.\n\n"
            . "ТЕКСТ:\n" . $text;
    $maxTokens = min(4000, max(600, (int) ceil(mb_strlen($text, 'UTF-8') / 2)));
    [$res, $tokens, $neurons] = mt_api($model, [
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => $maxTokens,
        'temperature' => 0.2,
    ], $cfg);
    if (isset($res['_error'])) {
        $err = $model . ': ' . $res['_error'];
        return '';
    }
    $choices = $res['choices'] ?? [];
    $out = trim((string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? '')));
    $why = '';
    if (!mt_translation_ok($text, $out, $why)) {
        $err = $model . ': ' . $why;
        return '';
    }
    if ($why !== '') {
        $GLOBALS['mt_quality_warnings'][] = $model . ': ' . $why;
    }
    $usageLog[] = ['model' => $model, 'stage' => $stage, 'tokens' => $tokens,
                   'neurons' => $neurons];
    return $out;
}

/** Проверка переведённого поля: facts — русский текст, title — русский или неизменённый. */
function mt_field_ok(string $src, string $out, bool $isTitle): bool
{
    if ($out === '') {
        return false;
    }
    if (!$isTitle) {
        return mt_is_russian($out);
    }
    if (mt_is_russian($out)) {
        return true;
    }
    if (mb_strtolower($out, 'UTF-8') === mb_strtolower($src, 'UTF-8')) {
        return true;
    }
    // Заголовок может быть коротким: достаточно любой кириллицы,
    // если модель не оставила его без изменений.
    return preg_match('/\p{Cyrillic}/u', $out) === 1;
}

/** Разобрать JSON-ответ модели: {"title": "...", "text": "..."} */
function mt_parse_json_pair(string $out): array
{
    $out = trim($out);
    if ($out === '') {
        return ['', ''];
    }
    $out = preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', $out) ?? $out;
    $start = strpos($out, '{');
    $end = strrpos($out, '}');
    if ($start === false || $end === false || $end <= $start) {
        return ['', ''];
    }
    $data = json_decode(substr($out, $start, $end - $start + 1), true);
    if (!is_array($data)) {
        return ['', ''];
    }
    $title = trim((string) ($data['title'] ?? ''));
    $text = trim((string) ($data['text'] ?? ''));
    if ($title === '' || $text === '') {
        return ['', ''];
    }
    return [$title, $text];
}

/** Перевод пары title+facts через JSON-протокол (без строковых маркеров). */
function mt_via_llm_pair(string $title, string $facts, string $model, array $cfg,
                         array &$usageLog, string $stage, string &$err): array
{
    $input = json_encode(['title' => $title, 'text' => $facts], JSON_UNESCAPED_UNICODE);
    $prompt = "Ты — переводчик-редактор технических текстов с английского на русский. "
            . "Переведи поля title и text точно и естественным русским языком. "
            . "Правила: не добавляй информацию, которой нет в исходнике; не сокращай и не пересказывай; "
            . "не объединяй и не дроби предложения без необходимости, сохраняй все факты и структуру; "
            . "пиши естественным русским без кальки и английского порядка слов; "
            . "технические термины переводи общепринятыми русскими эквивалентами, "
            . "при отсутствии эквивалента оставь английский термин в скобках; "
            . "имена, компании и должности — в общепринятой русской транслитерации, при сомнении оставь оригинал в скобках. "
            . "Верни строго JSON без пояснений и markdown: "
            . "{\"title\": \"...\", \"text\": \"...\"}.\n\n"
            . "ВХОД:\n" . $input;
    $maxTokens = min(4000, max(600, (int) ceil(
        (mb_strlen($title, 'UTF-8') + mb_strlen($facts, 'UTF-8')) / 2) + 100));
    [$res, $tokens, $neurons] = mt_api($model, [
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => $maxTokens,
        'temperature' => 0.2,
    ], $cfg);
    if (isset($res['_error'])) {
        $err = $model . ': ' . $res['_error'];
        return ['', ''];
    }
    $choices = $res['choices'] ?? [];
    $out = trim((string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? '')));
    [$t, $f] = mt_parse_json_pair($out);
    if ($t === '' || $f === '') {
        $err = $model . ': невалидный JSON пары';
        return ['', ''];
    }
    $why = '';
    if (!mt_field_ok($title, $t, true) || !mt_field_ok($facts, $f, false)
        || !mt_translation_ok($facts, $f, $why)) {
        $err = $model . ': ' . ($why !== '' ? $why : 'нет русского текста');
        return ['', ''];
    }
    if ($why !== '') {
        $GLOBALS['mt_quality_warnings'][] = $model . ': ' . $why;
    }
    $usageLog[] = ['model' => $model, 'stage' => $stage, 'tokens' => $tokens,
                   'neurons' => $neurons];
    return [$t, $f];
}

/** Цепочка LLM: для длинных фактов (>1500 знаков) первой идёт 70b. */
function mt_llm_chain(array $cfg, bool $prefer70b): array
{
    $m8fp8 = (string) ($cfg['cloudflare_translation_model'] ?? '@cf/meta/llama-3.1-8b-instruct-fp8-fast');
    $m8fast = (string) ($cfg['cloudflare_translate_model'] ?? '@cf/meta/llama-3.1-8b-instruct-fast');
    $m70 = (string) ($cfg['cloudflare_translate_fallback2_model'] ?? '@cf/meta/llama-3.3-70b-instruct-fp8-fast');
    if ($prefer70b) {
        return [
            ['llm', $m70, 'primary_70b'],
            ['llm', $m8fp8, 'fallback1_8b_fp8'],
            ['llm', $m8fast, 'fallback2_8b_fast'],
        ];
    }
    return [
        ['llm', $m8fp8, 'primary'],
        ['llm', $m8fast, 'fallback1'],
        ['llm', $m70, 'fallback2'],
    ];
}

/** Цепочка LLM для пары title+facts; NMT сюда не подходит (не JSON). */
function mt_translate_pair(string $title, string $facts, array $cfg, array &$usageLog,
                           array &$failures, array &$stages): array
{
    $chain = mt_llm_chain($cfg, mb_strlen($facts, 'UTF-8') > 1500);
    foreach ($chain as [$kind, $model, $stage]) {
        $err = '';
        [$t, $f] = mt_via_llm_pair($title, $facts, $model, $cfg, $usageLog, $stage, $err);
        if ($t !== '' && $f !== '') {
            $stages[] = $stage;
            return [$t, $f];
        }
        $failures[] = $err;
    }
    return ['', ''];
}

/**
 * Проверка качества перевода: русский текст и длина >= 75% исходника —
 * жёсткие; число предложений вне ±20% — только предупреждение (модель может
 * объединять предложения, не сокращая текст).
 */
function mt_translation_ok(string $src, string $out, string &$why): bool
{
    $why = '';
    if ($out === '' || !mt_is_russian($out)) {
        $why = 'нет русского текста';
        return false;
    }
    $sl = mb_strlen($src, 'UTF-8');
    $ol = mb_strlen($out, 'UTF-8');
    if ($sl >= 120 && $ol < (int) ($sl * 0.75)) {
        $why = 'перевод короче 75% (' . $ol . '/' . $sl . ')';
        return false;
    }
    if ($sl >= 200) {
        $sc = count(preg_split('/[.!?…]+/u', $src, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $oc = count(preg_split('/[.!?…]+/u', $out, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($sc >= 3 && ($oc < (int) ($sc * 0.8) || $oc > (int) ceil($sc * 1.25))) {
            $why = 'число предложений вне ±20% (' . $oc . '/' . $sc . ') — предупреждение';
        }
    }
    return true;
}

/**
 * Перевести один текст: LLM -> LLM -> LLM -> NMT.
 * Возвращает '' если все попытки провалились.
 */
function mt_translate_text(string $text, array $cfg, array &$usageLog, array &$failures,
                           array &$stages = []): string
{
    if ($text === '' || mt_is_russian($text)) {
        return $text;
    }

    $chain = mt_llm_chain($cfg, mb_strlen($text, 'UTF-8') > 1500);
    $chain[] = ['nmt', (string) ($cfg['cloudflare_translation_nmt_model'] ?? '@cf/meta/m2m100-1.2b'), 'fallback_nmt'];

    foreach ($chain as [$kind, $model, $stage]) {
        $err = '';
        if ($kind === 'nmt') {
            $out = mt_via_translator($text, $cfg, $usageLog, $err);
        } else {
            $out = mt_via_llm($text, $model, $cfg, $usageLog, $stage, $err);
        }
        if ($out !== '') {
            if ($kind === 'nmt') {
                $GLOBALS['mt_nmt_used'] = ($GLOBALS['mt_nmt_used'] ?? 0) + 1;
            }
            $stages[] = $stage;
            return $out;
        }
        $failures[] = $err;
    }
    return '';
}

/**
 * Короткие заголовки для плашек обложки. Один дешёвый вызов LLM (без reasoning).
 * Возвращает ['01' => '...', ...]; пустой массив = использовать fallback художника.
 */
function mt_image_titles(array $stories, array $cfg, array &$usageLog): array
{
    if (!$stories) {
        return [];
    }
    $model = (string) ($cfg['image_titles_model'] ?? '@cf/meta/llama-3.1-8b-instruct-fp8-fast');
    $input = [];
    foreach (array_values($stories) as $i => $s) {
        $num = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
        $title = trim((string) ($s['title'] ?? ''));
        $snip = mb_substr(trim((string) ($s['facts'] ?? '')), 0, 150, 'UTF-8');
        $input[] = $num . ': ' . $title . ' | ' . $snip;
    }
    $prompt = "Ты — редактор новостной инфографики. Сделай очень короткие заголовки "
            . "для карточек на обложке.\n"
            . "ПРАВИЛА:\n"
            . "- Длина строго до 32 символов (включая пробелы).\n"
            . "- Максимум 2-3 слова.\n"
            . "- Без точки в конце.\n"
            . "- Принцип «существительное + действие» или «компания + суть». "
            . "Плохо: «Проблема автономных агентов». Хорошо: «Агент сжёг ПК». "
            . "Плохо: «Не нейралес, не гуманизм». Хорошо: «Язык ИИ».\n"
            . "- Сохрани главную сущность (компанию, технологию или действие).\n"
            . "- Без воды и кликбейта.\n"
            . "Верни СТРОГО JSON: ключи от \"01\" до номера последней темы, "
            . "значения — короткие заголовки. Никакого другого текста.\n"
            . "Пример: {\"01\": \"Язык ИИ и агенты\", \"02\": \"Проблемы чипов\"}\n\n"
            . "ВХОД:\n" . implode("\n", $input);

    [$res, $tokens, $neurons] = mt_api($model, [
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => 200,
        'temperature' => 0.3,
    ], $cfg);
    if (isset($res['_error'])) {
        return [];
    }
    $choices = $res['choices'] ?? [];
    $out = trim((string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? '')));
    if ($out === '') {
        return [];
    }
    if (preg_match('/\{.*\}/s', $out, $m)) {
        $out = $m[0];
    }
    $data = json_decode($out, true);
    if (!is_array($data)) {
        return [];
    }
    if (array_is_list($data)) {
        $norm = [];
        foreach ($data as $i => $v) {
            $norm[str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)] = $v;
        }
        $data = $norm;
    }
    $titles = [];
    foreach ($data as $k => $v) {
        if (!is_string($v)) {
            continue;
        }
        $digits = preg_replace('/\D+/', '', (string) $k) ?? '';
        if ($digits === '') {
            continue;
        }
        $key = str_pad($digits, 2, '0', STR_PAD_LEFT);
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
        $v = rtrim($v, ". \t");
        if ($v === '') {
            continue;
        }
        $titles[$key] = mb_substr($v, 0, 40, 'UTF-8');
    }
    if (!$titles) {
        return [];
    }
    $usageLog[] = ['model' => $model, 'stage' => 'image_titles', 'tokens' => $tokens,
                   'neurons' => $neurons];
    return $titles;
}

function mt_translate_sources(array &$sources, array $cfg, array &$usageLog): array
{
    $kept = [];
    $translated = 0;
    $fallbackDetails = [];
    $allowNmt = (bool) ($cfg['allow_nmt_translation'] ?? false);

    foreach ($sources as $it) {
        $title = (string) ($it['title'] ?? '');
        $facts = (string) ($it['facts'] ?? '');
        $titleNeed = $title !== '' && !mt_is_russian($title);
        $factsNeed = $facts !== '' && !mt_is_russian($facts);
        if (!$titleNeed && !$factsNeed) {
            $kept[] = $it;
            continue;
        }

        $fails = [];
        $stages = [];
        $newTitle = $title;
        $newFacts = $facts;
        $fallback = false;

        if ($titleNeed && $factsNeed) {
            // JSON-пара вместо строкового маркера §§§.
            [$t, $f] = mt_translate_pair($title, $facts, $cfg, $usageLog, $fails, $stages);
            if ($t !== '' && $f !== '') {
                $newTitle = $t;
                $newFacts = $f;
            } else {
                $fallback = true;
            }
        } elseif ($titleNeed) {
            $newTitle = mt_translate_text($title, $cfg, $usageLog, $fails, $stages);
            if ($newTitle === ''
                || (in_array('fallback_nmt', $stages, true) && !$allowNmt)) {
                $fallback = true;
                $newTitle = $title;
            }
        } else {
            $newFacts = mt_translate_text($facts, $cfg, $usageLog, $fails, $stages);
            if ($newFacts === ''
                || (in_array('fallback_nmt', $stages, true) && !$allowNmt)) {
                $fallback = true;
                $newFacts = $facts;
            }
        }

        if (!$fallback
            && (($titleNeed && !mt_field_ok($title, $newTitle, true))
                || ($factsNeed && !mt_field_ok($facts, $newFacts, false)))) {
            $fallback = true;
            $newTitle = $title;
            $newFacts = $facts;
        }

        if ($fallback) {
            // Перевод не критичен: сюжет остаётся в выпуске с исходным текстом.
            if (in_array('fallback_nmt', $stages, true) && !$allowNmt) {
                $fails[] = 'low_quality_nmt: fallback raw';
            }
            $it['translation_fallback_raw'] = 1;
            $it['translation_stage'] = implode(',', array_values(array_unique($stages)));
            $fallbackDetails[] = [
                'title' => mb_substr($title, 0, 80),
                'errors' => array_values(array_unique($fails)),
            ];
            $kept[] = $it;
            continue;
        }

        $it['title'] = $newTitle;
        $it['facts'] = $newFacts;
        $it['translated'] = true;
        $it['translation_mode'] = ($titleNeed && $factsNeed) ? 'combined_json' : 'single';
        $it['translation_stage'] = implode(',', array_values(array_unique($stages)));
        $it['translation_low_quality'] = in_array('fallback_nmt', $stages, true) ? 1 : 0;
        $kept[] = $it;
        $translated++;
    }

    $sources = $kept;
    return [
        'translated' => $translated,
        'failed' => 0,
        'fallback_raw' => count($fallbackDetails),
        'details' => $fallbackDetails,
        'fallback_details' => $fallbackDetails,
    ];
}
