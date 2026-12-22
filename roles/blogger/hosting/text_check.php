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

/** Загрузить игнор-слова из общего файла на хостинге. */
function tc_load_ignore_words(string $dataDir): array
{
    $path = rtrim($dataDir, '/') . '/spell_ignore.json';
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string) @file_get_contents($path), true);
    if (!is_array($data)) {
        return [];
    }
    $words = $data['words'] ?? $data;
    if (!is_array($words)) {
        return [];
    }
    $out = [];
    foreach ($words as $w) {
        if (is_string($w) && trim($w) !== '') {
            $out[] = trim($w);
        }
    }
    return array_values(array_unique($out));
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
