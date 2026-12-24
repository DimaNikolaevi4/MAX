<?php
/**
 * text_check.php — PHP-порт shared/text_check.py для хостинга.
 * Проверка орфографии/пунктуации/грамматики через публичный LanguageTool.
 *
 * Статусы: ok | errors | unavailable.
 * errors — орфография/опечатки/пунктуация/грамматика (блокируют/ретрай),
 * warnings — стиль/регистр/повторы (только отчёт).
 */
declare(strict_types=1);

const TC_LT_URL = 'https://api.languagetool.org/v2/check';
const TC_CHUNK_LIMIT = 900;
const TC_CHUNK_SLEEP = 1;
const TC_MIN_CUT = 200;
const TC_ALLOWED_RULES = ['UPPERCASE_SENTENCE_START'];
const TC_ERROR_ISSUE_TYPES = ['misspelling', 'typographical', 'grammar', 'punctuation'];
const TC_ERROR_CATEGORY_IDS = ['TYPOS', 'PUNCTUATION', 'GRAMMAR', 'TYPOGRAPHY'];

/** Убрать markdown-разметку перед проверкой текста. */
function tc_plain_text(string $text): string
{
    $text = preg_replace('/\[([^\]]+)\]\((?:https?:\/\/)[^)]+\)/u', '$1', $text) ?? $text;
    $text = str_replace('**', '', $text);
    $text = preg_replace('/^\s*>\s?/mu', '', $text) ?? $text;
    $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/ +$/mu', '', $text) ?? $text;
    return trim($text);
}

/** Остались только замечания LanguageTool (без ошибок валидатора/языка)? */
function tc_only_spell_errors(array $errors): bool
{
    if (!$errors) {
        return false;
    }
    foreach ($errors as $e) {
        if (!str_starts_with((string) $e, 'SPELL:')) {
            return false;
        }
    }
    return true;
}

/** Загрузить игнор-слова: базовый файл + автоматический кэш арбитра. */
function tc_load_ignore_words(string $dataDir): array
{
    $out = [];
    foreach (['spell_ignore.json', 'spell_ignore_auto.json'] as $file) {
        $path = rtrim($dataDir, '/') . '/' . $file;
        if (!is_file($path)) {
            continue;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        if (!is_array($data)) {
            continue;
        }
        $words = $data['words'] ?? $data;
        if (!is_array($words)) {
            continue;
        }
        foreach ($words as $w) {
            if (is_string($w) && trim($w) !== '') {
                $out[] = trim($w);
            }
        }
    }
    return array_values(array_unique($out));
}

/** Добавить подтверждённые арбитром слова в автоматический игнор-кэш. */
function tc_add_auto_ignore_words(string $dataDir, array $words): void
{
    $clean = [];
    foreach ($words as $w) {
        $w = trim((string) $w);
        if ($w !== '' && mb_strlen($w, 'UTF-8') <= 120) {
            $clean[] = mb_strtolower($w, 'UTF-8');
        }
    }
    if (!$clean) {
        return;
    }
    $dir = rtrim($dataDir, '/');
    if (!is_dir($dir)) {
        return;
    }
    $path = $dir . '/spell_ignore_auto.json';
    $lock = @fopen($path . '.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) {
        if ($lock) {
            fclose($lock);
        }
        return;
    }
    try {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : [];
        $existing = is_array($data) ? (array) ($data['words'] ?? $data) : [];
        $merged = [];
        foreach ($existing as $w) {
            if (is_string($w) && trim($w) !== '') {
                $merged[] = mb_strtolower(trim($w), 'UTF-8');
            }
        }
        foreach ($clean as $w) {
            $merged[] = $w;
        }
        $merged = array_values(array_unique($merged));
        sort($merged);
        $payload = [
            '_' => 'Автоматический кэш слов, подтверждённых LLM-арбитром как нормальные (LanguageTool).',
            'words' => $merged,
        ];
        $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
        @chmod($tmp, 0600);
        @rename($tmp, $path);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Разбить текст на куски <= 900 знаков по границам предложений/строк. */
function tc_split_chunks(string $text): array
{
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $n = count($chars);
    $chunks = [];
    $pos = 0;
    while ($pos < $n) {
        if ($n - $pos <= TC_CHUNK_LIMIT) {
            $chunks[] = [$pos, implode('', array_slice($chars, $pos))];
            break;
        }
        $windowChars = array_slice($chars, $pos, TC_CHUNK_LIMIT);
        $window = implode('', $windowChars);
        $cands = [];
        if (preg_match_all('/[.!?…]\s/u', $window, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $hit) {
                $byteEnd = (int) $hit[1] + strlen((string) $hit[0]);
                $cands[] = mb_strlen(substr($window, 0, $byteEnd), 'UTF-8');
            }
        }
        if (preg_match_all('/\n/u', $window, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $hit) {
                $cands[] = mb_strlen(substr($window, 0, (int) $hit[1] + strlen((string) $hit[0])), 'UTF-8');
            }
        }
        $cands = array_values(array_filter($cands,
            static fn(int $c): bool => $c >= TC_MIN_CUT && $c < TC_CHUNK_LIMIT));
        if ($cands) {
            $cut = max($cands);
        } else {
            $spacePos = -1;
            for ($i = min(TC_CHUNK_LIMIT - 1, count($windowChars) - 1); $i >= TC_MIN_CUT; $i--) {
                if ($windowChars[$i] === ' ') {
                    $spacePos = $i;
                    break;
                }
            }
            $cut = $spacePos > 0 ? $spacePos : count($windowChars);
        }
        $chunks[] = [$pos, implode('', array_slice($chars, $pos, $cut))];
        $pos += $cut;
    }
    return $chunks;
}

function tc_line_col(string $text, int $charOffset): array
{
    $before = mb_substr($text, 0, max(0, $charOffset), 'UTF-8');
    $line = substr_count($before, "\n") + 1;
    $lastNl = mb_strrpos($before, "\n", 0, 'UTF-8');
    $col = $lastNl === false ? $charOffset + 1 : $charOffset - (int) $lastNl;
    return [$line, $col];
}

function tc_u16_to_char(string $s, int $u16): int
{
    if ($u16 <= 0) {
        return 0;
    }
    $acc = 0;
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($chars as $i => $ch) {
        $w = mb_ord($ch, 'UTF-8') > 0xFFFF ? 2 : 1;
        if ($acc + $w > $u16) {
            return $i;
        }
        $acc += $w;
        if ($acc === $u16) {
            return $i + 1;
        }
    }
    return count($chars);
}

function tc_http_post(string $text, string $language, int $timeout): array
{
    $post = http_build_query([
        'text' => $text,
        'language' => $language,
        'enabledOnly' => 'false',
    ]);
    $ch = curl_init(TC_LT_URL);
    $opts = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $post,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: MAX-blogger-cron/1.0'],
    ];
    $ca = '/home/m/mitiba/0s3/blogger-data/russian_ca_bundle.pem';
    if (is_file($ca)) {
        $opts[CURLOPT_CAINFO] = $ca;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['', 0, $err];
    }
    return [(string) $raw, $code, ''];
}

/**
 * Проверить текст. Возвращает:
 *  [status => ok|errors|unavailable, errors => [...], warnings => [...], ignored => int, message => string]
 * $skipLatin=true игнорирует фрагменты с латиницей (имена/бренды/термины).
 */
function tc_check_text(string $text, string $language = 'ru-RU', int $timeout = 30,
                       array $ignoreWords = [], bool $skipLatin = true): array
{
    $text = trim($text);
    if ($text === '') {
        return ['status' => 'ok', 'errors' => [], 'warnings' => [], 'ignored' => 0,
                'message' => 'пустой текст'];
    }
    $ignoredSet = [];
    foreach ($ignoreWords as $w) {
        $w = mb_strtolower(trim((string) $w), 'UTF-8');
        if ($w !== '') {
            $ignoredSet[] = $w;
        }
    }
    $chunks = tc_split_chunks($text);
    $issues = [];
    $ignored = 0;
    foreach ($chunks as $idx => [$shift, $chunk]) {
        if ($idx > 0) {
            sleep(TC_CHUNK_SLEEP);
        }
        $body = '';
        $code = 0;
        foreach ([$timeout, 45] as $attempt => $to) {
            [$body, $code] = tc_http_post($chunk, $language, $to);
            if ($code === 200) {
                break;
            }
            if ($attempt === 0) {
                sleep(2);
            }
        }
        if ($code !== 200) {
            return ['status' => 'unavailable', 'errors' => [], 'warnings' => [], 'ignored' => 0,
                    'message' => 'LanguageTool HTTP ' . $code . ' (кусок ' . ($idx + 1) . '/' . count($chunks) . '): '
                                 . mb_substr($body, 0, 160, 'UTF-8')];
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return ['status' => 'unavailable', 'errors' => [], 'warnings' => [], 'ignored' => 0,
                    'message' => 'LanguageTool вернул не JSON (кусок ' . ($idx + 1) . '/' . count($chunks) . ')'];
        }
        foreach ((array) ($data['matches'] ?? []) as $match) {
            $u16 = (int) ($match['offset'] ?? 0);
            $lenU16 = (int) ($match['length'] ?? 0);
            $start = tc_u16_to_char($chunk, $u16);
            $end = tc_u16_to_char($chunk, $u16 + $lenU16);
            $length = max(0, $end - $start);
            $fragment = mb_substr($chunk, $start, $length, 'UTF-8');
            if (trim($fragment) === '') {
                $ignored++;
                continue;
            }
            $fullOffset = $shift + $start;
            [$line, $col] = tc_line_col($text, $fullOffset);
            $rule = (array) ($match['rule'] ?? []);
            $ruleId = (string) ($rule['id'] ?? '');
            $issueType = (string) ($rule['issueType'] ?? '');
            $category = (array) ($rule['category'] ?? []);
            $categoryId = (string) ($category['id'] ?? '');
            $replacements = [];
            foreach ((array) ($match['replacements'] ?? []) as $r) {
                if (isset($r['value'])) {
                    $replacements[] = (string) $r['value'];
                }
            }
            $isError = !in_array($ruleId, TC_ALLOWED_RULES, true)
                && (in_array($issueType, TC_ERROR_ISSUE_TYPES, true)
                    || in_array($categoryId, TC_ERROR_CATEGORY_IDS, true));
            $fragLower = mb_strtolower(trim($fragment), 'UTF-8');
            $isIgnored = false;
            if ($fragLower !== '') {
                foreach ($ignoredSet as $word) {
                    if ($fragLower === $word || str_contains($word, $fragLower) || str_contains($fragLower, $word)) {
                        $isIgnored = true;
                        break;
                    }
                }
            }
            if (!$isIgnored && $skipLatin && preg_match('/[A-Za-z]/u', $fragment)) {
                $isIgnored = true;
            }
            if ($isIgnored) {
                $ignored++;
                continue;
            }
            $issues[] = [
                'offset' => $fullOffset,
                'length' => $length,
                'line' => $line,
                'col' => $col,
                'fragment' => $fragment,
                'message' => (string) ($match['message'] ?? $rule['description'] ?? ''),
                'issue_type' => $issueType,
                'rule_id' => $ruleId,
                'category_id' => $categoryId,
                'replacements' => array_slice($replacements, 0, 5),
                'is_error' => $isError,
            ];
        }
    }
    $errors = [];
    $warnings = [];
    foreach ($issues as $issue) {
        if ($issue['is_error']) {
            $errors[] = $issue;
        } else {
            $warnings[] = $issue;
        }
    }
    return [
        'status' => $errors ? 'errors' : 'ok',
        'errors' => $errors,
        'warnings' => $warnings,
        'ignored' => $ignored,
        'message' => ($errors ? 'ошибок: ' . count($errors) : 'ошибок нет') . ', кусков: ' . count($chunks),
    ];
}

function tc_format_issue(array $issue): string
{
    $frag = str_replace("\n", ' ', (string) ($issue['fragment'] ?? ''));
    $msg = trim((string) ($issue['message'] ?? ''));
    $repl = implode(', ', array_map('strval', (array) ($issue['replacements'] ?? [])));
    $tail = $repl !== '' ? ' -> ' . $repl : '';
    return 'строка ' . (int) ($issue['line'] ?? 0) . ', символ ' . (int) ($issue['col'] ?? 0)
         . ': «' . $frag . '» — ' . $msg . $tail;
}

function tc_context_snippet(string $text, int $offset, int $length): string
{
    $total = mb_strlen($text, 'UTF-8');
    $start = max(0, $offset - 120);
    $end = min($total, $offset + $length + 120);
    $snippet = mb_substr($text, $start, max(0, $end - $start), 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $snippet) ?? $snippet);
}

function tc_parse_arbiter_json(string $raw): ?array
{
    $s = trim($raw);
    $s = preg_replace('/^```(?:json)?\s*|\s*```$/ui', '', $s) ?? $s;
    $start = strpos($s, '{');
    $end = strrpos($s, '}');
    if ($start === false || $end === false || $end < $start) {
        return null;
    }
    $data = json_decode(substr($s, $start, $end - $start + 1), true);
    if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
        return null;
    }
    $out = [];
    foreach ($data['items'] as $it) {
        if (!is_array($it)) {
            continue;
        }
        $id = (int) ($it['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $verdict = strtolower(trim((string) ($it['verdict'] ?? '')));
        if (!in_array($verdict, ['ok', 'typo', 'unsure'], true)) {
            $verdict = 'unsure';
        }
        $out[$id] = [
            'verdict' => $verdict,
            'correction' => trim((string) ($it['correction'] ?? '')),
            'reason' => trim((string) ($it['reason'] ?? '')),
        ];
    }
    return $out ?: null;
}

/** Один вызов Cloudflare Workers AI для арбитра. */
function tc_cf_call_once(string $prompt, string $model, string $token, string $account): array
{
    $isQwen = stripos($model, 'qwen3.8') !== false;
    $url = 'https://api.cloudflare.com/client/v4/accounts/' . $account . '/ai/run/' . $model;
    if ($isQwen) {
        $payload = [
            'messages' => [
                ['role' => 'system', 'content' => 'Ты — строгий корректор русского текста. Отвечай только JSON без пояснений.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'reasoning_effort' => 'low',
        ];
    } else {
        $payload = [
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'max_tokens' => 4000,
        ];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $isQwen ? 180 : 120,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        $body = is_string($raw) ? substr($raw, 0, 200) : '';
        return ['', 'HTTP ' . $code . ' ' . substr($curlErr, 0, 100) . ' ' . $body, ['neurons' => 0.0, 'tokens' => 0]];
    }
    $data = json_decode((string) $raw, true);
    $usageData = (array) ($data['result']['usage'] ?? []);
    $usage = [
        'neurons' => (float) ($usageData['neurons'] ?? 0),
        'tokens' => (int) ($usageData['total_tokens']
            ?? (($usageData['prompt_tokens'] ?? 0) + ($usageData['completion_tokens'] ?? 0))),
    ];
    $choices = $data['result']['choices'] ?? [];
    $text = (string) (($choices[0]['message']['content'] ?? '') ?: ($choices[0]['text'] ?? ''));
    if ($text === '') {
        return ['', 'EMPTY_RESPONSE ' . mb_substr((string) $raw, 0, 200, 'UTF-8'), $usage];
    }
    return [$text, '', $usage];
}

function tc_add_model_usage(array $usage): void
{
    $neurons = (float) ($usage['neurons'] ?? 0);
    $tokens = (int) ($usage['tokens'] ?? 0);
    foreach ([['mp_model_neurons', 'mp_model_tokens'], ['np_model_neurons', 'np_model_tokens']] as [$nk, $tk]) {
        if (array_key_exists($nk, $GLOBALS)) {
            $GLOBALS[$nk] = (float) ($GLOBALS[$nk] ?? 0) + $neurons;
            $GLOBALS[$tk] = (int) ($GLOBALS[$tk] ?? 0) + $tokens;
        }
    }
    $GLOBALS['tc_arbiter_neurons'] = (float) ($GLOBALS['tc_arbiter_neurons'] ?? 0) + $neurons;
    $GLOBALS['tc_arbiter_tokens'] = (int) ($GLOBALS['tc_arbiter_tokens'] ?? 0) + $tokens;
}

/**
 * LLM-арбитр для спорных SPELL-фрагментов LanguageTool.
 * Сильные модели: qwen3.8-27b → gpt-oss-120b → llama-3.3-70b (без 8b).
 */
function tc_arbitrate_issues(array $issues, string $text, array $cfg): array
{
    $issues = array_values($issues);
    if (!$issues) {
        return ['status' => 'ok', 'errors' => [], 'warnings' => [], 'confirmed_ok' => [],
                'model' => '', 'message' => 'нет спорных слов'];
    }
    $limited = array_slice($issues, 0, 20);
    $lines = [];
    foreach ($limited as $idx => $issue) {
        $id = $idx + 1;
        $word = (string) ($issue['fragment'] ?? '');
        $ctx = tc_context_snippet($text, (int) ($issue['offset'] ?? 0), (int) ($issue['length'] ?? 0));
        $sugg = implode(', ', array_slice((array) ($issue['replacements'] ?? []), 0, 5));
        $lines[] = $id . '. слово: «' . $word . '»; подсказки LanguageTool: '
                 . ($sugg !== '' ? $sugg : 'нет')
                 . '; сообщение LT: ' . (string) ($issue['message'] ?? '')
                 . '; контекст: «' . $ctx . '»';
    }
    $prompt = "Ты — строгий корректор русского текста. Ниже слова, которые LanguageTool пометил как возможные ошибки, и контекст.\n"
        . "Для каждого слова реши: это реальная орфографическая/грамматическая ошибка в русском тексте или нормальное слово (имя, бренд, термин, неологизм)?\n"
        . "Правила:\n"
        . "- Не оценивай стиль, факты и смысл, не переписывай предложения.\n"
        . "- Если слово нормальное — verdict \"ok\", correction \"\".\n"
        . "- Если ошибка — verdict \"typo\" и minimal correction только для слова/фразы.\n"
        . "- Если не уверен — verdict \"unsure\".\n"
        . "Верни строго JSON без markdown и пояснений:\n"
        . "{\"items\":[{\"id\":1,\"verdict\":\"ok|typo|unsure\",\"correction\":\"...\",\"reason\":\"...\"}]}\n\n"
        . "Пункты:\n" . implode("\n", $lines);
    $models = [];
    foreach (['cloudflare_model', 'cloudflare_model_fallback1', 'cloudflare_model_fallback2'] as $key) {
        $m = trim((string) ($cfg[$key] ?? ''));
        if ($m !== '' && !in_array($m, $models, true)) {
            $models[] = $m;
        }
    }
    $accounts = [];
    foreach ([['cloudflare_token_file', 'cloudflare_account_file'],
              ['cloudflare_token_backup_file', 'cloudflare_account_backup_file']] as [$tf, $af]) {
        $tp = (string) ($cfg[$tf] ?? '');
        $ap = (string) ($cfg[$af] ?? '');
        if ($tp !== '' && $ap !== '' && is_file($tp) && is_file($ap)) {
            $t = trim((string) @file_get_contents($tp));
            $a = trim((string) @file_get_contents($ap));
            if ($t !== '' && $a !== '') {
                $accounts[] = [$t, $a];
            }
        }
    }
    if (!$models || !$accounts) {
        return ['status' => 'unavailable', 'errors' => [], 'warnings' => $issues,
                'confirmed_ok' => [], 'model' => '', 'message' => 'нет модели/аккаунта для арбитра'];
    }
    $usageTotal = ['neurons' => 0.0, 'tokens' => 0];
    $lastError = '';
    $lastModel = '';
    foreach ($models as $model) {
        foreach ($accounts as [$token, $account]) {
            $lastModel = $model;
            [$raw, $err, $usage] = tc_cf_call_once($prompt, $model, $token, $account);
            $usageTotal['neurons'] += (float) ($usage['neurons'] ?? 0);
            $usageTotal['tokens'] += (int) ($usage['tokens'] ?? 0);
            if ($err === '' && $raw !== '') {
                $parsed = tc_parse_arbiter_json($raw);
                if ($parsed !== null) {
                    tc_add_model_usage($usageTotal);
                    $errs = [];
                    $warns = [];
                    $confirmedOk = [];
                    foreach ($limited as $idx => $issue) {
                        $id = $idx + 1;
                        $v = $parsed[$id] ?? null;
                        if ($v === null) {
                            $warns[] = $issue;
                            continue;
                        }
                        if ($v['verdict'] === 'ok') {
                            $frag = trim((string) ($issue['fragment'] ?? ''));
                            if ($frag !== '') {
                                $confirmedOk[] = $frag;
                            }
                            continue;
                        }
                        if ($v['verdict'] === 'typo') {
                            $corr = trim((string) $v['correction']);
                            if ($corr !== '') {
                                $reps = array_values((array) ($issue['replacements'] ?? []));
                                if (!in_array($corr, $reps, true)) {
                                    array_unshift($reps, $corr);
                                }
                                $issue['replacements'] = array_slice($reps, 0, 5);
                                $issue['arbiter_correction'] = $corr;
                            }
                            $errs[] = $issue;
                            continue;
                        }
                        $warns[] = $issue;
                    }
                    foreach (array_slice($issues, 20) as $rest) {
                        $warns[] = $rest;
                    }
                    if ($confirmedOk) {
                        tc_add_auto_ignore_words((string) ($cfg['data_dir'] ?? ''), $confirmedOk);
                    }
                    return ['status' => 'ok', 'errors' => $errs, 'warnings' => $warns,
                            'confirmed_ok' => $confirmedOk, 'model' => $model,
                            'message' => 'арбитр: ' . $model];
                }
                $lastError = 'невалидный JSON арбитра: ' . mb_substr($raw, 0, 160, 'UTF-8');
            } else {
                $lastError = $err;
            }
        }
    }
    tc_add_model_usage($usageTotal);
    return ['status' => 'unavailable', 'errors' => [], 'warnings' => $issues,
            'confirmed_ok' => [], 'model' => $lastModel, 'message' => $lastError];
}

/**
 * Полный слой вычитки для автогенерации: LanguageTool + LLM-арбитр
 * подтверждает или отклоняет спорные SPELL-слова. Возвращает ошибки/варнинги
 * строками, готовыми для валидатора и отчёта.
 */
function tc_review_text(string $markdownText, array $cfg, array $ignoreWords): array
{
    $plain = tc_plain_text($markdownText);
    $lt = tc_check_text($plain, 'ru-RU', 30, $ignoreWords, true);
    $outWarn = [];
    foreach ((array) ($lt['warnings'] ?? []) as $issue) {
        $outWarn[] = 'SPELL_WARN: ' . tc_format_issue($issue);
    }
    if ($lt['status'] === 'unavailable') {
        $outWarn[] = 'SPELL_UNAVAILABLE: ' . $lt['message'];
        return ['status' => 'unavailable', 'errors' => [], 'warnings' => $outWarn,
                'fixes' => [], 'arbiter' => '', 'message' => $lt['message']];
    }
    if ($lt['status'] !== 'errors' || !$lt['errors']) {
        return ['status' => 'ok', 'errors' => [], 'warnings' => $outWarn,
                'fixes' => [], 'arbiter' => '', 'message' => $lt['message']];
    }
    $arb = tc_arbitrate_issues((array) $lt['errors'], $plain, $cfg);
    if ($arb['status'] === 'unavailable') {
        foreach ((array) $lt['errors'] as $issue) {
            $outWarn[] = 'SPELL_UNVERIFIED: ' . tc_format_issue($issue);
        }
        return ['status' => 'unverified', 'errors' => [], 'warnings' => $outWarn,
                'fixes' => [], 'arbiter' => 'unavailable', 'message' => $arb['message']];
    }
    $errs = [];
    $fixes = [];
    foreach ((array) $arb['errors'] as $issue) {
        $errs[] = 'SPELL: ' . tc_format_issue($issue);
        $frag = trim((string) ($issue['fragment'] ?? ''));
        $corr = trim((string) ($issue['arbiter_correction'] ?? ''));
        if ($frag !== '' && $corr !== '' && $frag !== $corr) {
            $fixes[] = ['fragment' => $frag, 'replacement' => $corr];
        }
    }
    foreach ((array) $arb['warnings'] as $issue) {
        $outWarn[] = 'SPELL_UNVERIFIED: ' . tc_format_issue($issue);
    }
    return ['status' => $errs ? 'errors' : 'ok', 'errors' => $errs, 'warnings' => $outWarn,
            'fixes' => $fixes, 'arbiter' => (string) $arb['model'], 'message' => $arb['message']];
}

/**
 * Точечно применить подтверждённые арбитром замены к готовому markdown-тексту,
 * не перегенерируя весь пост (сохраняет авторский стиль и формулировки).
 * Возвращает [новый текст, список применённых замен].
 */
function tc_apply_spell_fixes(string $markdownText, array $fixes): array
{
    $applied = [];
    foreach ($fixes as $fix) {
        $frag = (string) ($fix['fragment'] ?? '');
        $repl = (string) ($fix['replacement'] ?? '');
        if ($frag === '' || $repl === '' || $frag === $repl) {
            continue;
        }
        $count = 0;
        $next = str_replace($frag, $repl, $markdownText, $count);
        if ($count > 0) {
            $markdownText = $next;
            $applied[] = $frag . ' -> ' . $repl . ($count > 1 ? ' (x' . $count . ')' : '');
        }
    }
    return [$markdownText, $applied];
}
