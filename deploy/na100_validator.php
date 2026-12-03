<?php
/**
 * Валидатор текстов на хостинге — подмножество shared/format_core.py §0.
 * Обычный режим: полный чек-лист na100.
 * Режим --free (исключение для утренней новости ainow, AGENTS §0.11):
 * только запреты вёрстки, длина, воздух, заголовок, внешние ссылки и орги.
 * CTA и вопрос в этом режиме не проверяются.
 *
 * CLI: php na100_validator.php <файл> [--free]
 */
declare(strict_types=1);

require_once __DIR__ . '/na100_config.php';

function na100_blocks(string $text): array
{
    return preg_split('/\n\s*\n/u', trim($text)) ?: [];
}

function na100_is_subhead(string $line): bool
{
    $line = trim($line);
    return (bool) preg_match('/^[\W\d\x{FE0F}\x{20E3}\s]*\*\*[^*]+\*\*[\W\d\x{FE0F}\x{20E3}\s]*$/u', $line);
}

function na100_is_marker(string $line): bool
{
    $line = trim($line);
    return (bool) preg_match('/^(?:—\s|•\s|[1-5]\x{FE0F}?\x{20E3})/u', $line);
}

/**
 * Загрузить список паттернов. Fail-closed: нет файла или он битый — исключение.
 * Возвращает весь массив конфига (patterns + violence_patterns).
 */
function na100_load_patterns(array $cfg): array
{
    $path = (string) ($cfg['forbidden_file'] ?? '');
    if ($path === '' || !is_file($path)) {
        throw new RuntimeException('нет файла forbidden_orgs.json — проверка запрещённых не может отработать');
    }
    $raw = @file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('битый forbidden_orgs.json');
    }
    return $data;
}

function na100_pattern_list(array $data, string $key): array
{
    $out = [];
    foreach ((array) ($data[$key] ?? []) as $p) {
        $pat = is_array($p) ? (string) ($p['pattern'] ?? '') : (string) $p;
        if (trim($pat) !== '') {
            $out[] = $pat;
        }
    }
    return $out;
}

/** Первое совпадение паттерна в тексте или '' если чисто. */
function na100_match_patterns(string $text, array $patterns, string &$context = ''): string
{
    foreach ($patterns as $pat) {
        // Границы слова обязательны: иначе «теракт» матчит «интерактивной».
        $rx = strpos($pat, 're:') === 0
            ? '\b' . substr($pat, 3)
            : '\b' . preg_quote($pat, '/') . '\b';
        if (@preg_match('/' . $rx . '/ui', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $bytePos = (int) ($m[0][1] ?? 0);
            $charPos = mb_strlen(substr($text, 0, $bytePos), 'UTF-8');
            $context = mb_substr($text, max(0, $charPos - 45), 110);
            return $pat;
        }
    }
    return '';
}

function na100_check_links_and_forbidden(string $text, array $cfg, array &$errors): void
{
    preg_match_all('/\[[^\]]+\]\((https?:\/\/[^)\s]+)\)/u', $text, $links);
    foreach ($links[1] as $url) {
        if (!in_array($url, [$cfg['cta_url'], $cfg['ainow_url']], true)) {
            $errors[] = 'NA100_LINKS: внешняя ссылка ' . $url;
        }
    }
    try {
        $data = na100_load_patterns($cfg);
    } catch (RuntimeException $e) {
        $errors[] = 'FORBIDDEN_CONFIG: ' . $e->getMessage();
        return;
    }
    $pats = na100_pattern_list($data, 'patterns');
    if (!$pats) {
        $errors[] = 'FORBIDDEN_CONFIG: пустой список паттернов';
        return;
    }
    $hit = na100_match_patterns($text, $pats);
    if ($hit !== '') {
        $errors[] = 'FORBIDDEN_ORG: ' . $hit;
    }
}

/** Мягкая проверка хвоста для свободного формата: только предупреждения. */
function na100_warn_tail(string $text, array &$warnings): void
{
    $blocks = na100_blocks($text);
    $last = trim((string) (end($blocks) ?: ''));
    if (!preg_match('/^>\s*\*\*Подписывайтесь на \[[^\]]+\]\([^)\s]+\)\*\*\s*—\s*.+$/mu', $text)) {
        $warnings[] = 'TAIL_CTA: нет подписки — для свободного формата допустимо';
    }
    if (!preg_match('/реакц|🔥|поставьте|ставьте|жмите|лайк/ui', $text)) {
        $warnings[] = 'TAIL_REACTION: нет призыва к реакции — допустимо';
    }
    if ($last === '' || strpos($last, "\n") !== false || !preg_match('/\?$/u', $last)) {
        $warnings[] = 'TAIL_QUESTION: последний блок не вопрос — допустимо';
    }
}

function na100_validate(string $text, array $cfg, array $opts = []): array
{
    $freeTail = !empty($opts['free_tail']);
    $errors = [];
    $warnings = [];
    $text = str_replace("\r\n", "\n", $text);
    $len = mb_strlen($text, 'UTF-8');
    $maxLen = (int) ($opts['max_len'] ?? 4000);
    $minLen = (int) ($opts['min_len'] ?? 0);
    if ($len > $maxLen) {
        $errors[] = "LENGTH_MAX: {$len} > {$maxLen}";
    } elseif ($len > 3600 && !$freeTail) {
        $warnings[] = "LENGTH_SOFT: {$len} > 3600";
    }
    if ($minLen > 0 && $len < $minLen) {
        $errors[] = "LENGTH_MIN: {$len} < {$minLen}";
    }

    $lines = preg_split('/\R/u', $text) ?: [];
    $meaningful = [];
    foreach ($lines as $i => $ln) {
        if (trim($ln) !== '') {
            $meaningful[] = [$i, $ln];
        }
    }
    if (!$meaningful) {
        return [['HEADLINE: нет текста'], []];
    }
    [$firstIdx, $firstLine] = $meaningful[0];
    if (!preg_match('/^\*\*([^*]+)\*\*$/u', trim($firstLine), $m)) {
        $errors[] = 'HEADLINE: первая строка должна быть **Заголовок**';
    } else {
        $title = trim($m[1]);
        if (mb_strlen($title, 'UTF-8') > 60) {
            $errors[] = 'HEADLINE_LEN: заголовок > 60';
        }
        if (substr($title, -1) === '.') {
            $errors[] = 'HEADLINE_DOT: заголовок заканчивается точкой';
        }
    }
    if (isset($lines[$firstIdx + 1]) && trim($lines[$firstIdx + 1]) !== '') {
        $errors[] = 'AIR_HEADLINE: нет пустой строки после заголовка';
    }

    // Воздух между блоками: пустая строка между смысловыми блоками,
    // но её нет под подзаголовком и между соседними маркерами/цитатами.
    foreach ($meaningful as $k => [$idx, $line]) {
        if ($k === 0 || !isset($meaningful[$k + 1])) {
            continue;
        }
        [$nextIdx, $nextLine] = $meaningful[$k + 1];
        if ($nextIdx === $idx + 1) {
            if (na100_is_subhead($line)) {
                continue;
            }
            if (na100_is_marker($line) && na100_is_marker($nextLine)) {
                continue;
            }
            if (strpos(trim($line), '>') === 0 && strpos(trim($nextLine), '>') === 0) {
                continue;
            }
            $errors[] = 'AIR_BLOCK: нет пустой строки между блоками';
        }
    }

    foreach ($lines as $ln) {
        if (preg_match('/^\s*(?:[-*+]|\d+\.)\s+/u', $ln)) {
            $errors[] = 'MARKUP_LIST: markdown-список';
        }
        if (preg_match('/^\s*\|.*\|/u', $ln)) {
            $errors[] = 'MARKUP_TABLE: таблица';
        }
        if (preg_match('/^\s*#{1,6}\s+/u', $ln)) {
            $errors[] = 'MARKUP_HEAD: ###';
        }
        if (strpos($ln, '`') !== false) {
            $errors[] = 'MARKUP_TICK: backtick';
        }
    }

    na100_check_links_and_forbidden($text, $cfg, $errors);

    if ($freeTail) {
        // Исключение AGENTS §0.11: CTA и вопрос не проверяются вообще.
        // warn_tail — мягкие подсказки по хвосту, публикацию не блокируют.
        if (!empty($opts['warn_tail'])) {
            na100_warn_tail($text, $warnings);
        }
        return [$errors, $warnings];
    }

    $blocks = na100_blocks($text);
    $ctaIdx = null;
    $cta = null;
    foreach ($blocks as $i => $block) {
        foreach (preg_split('/\R/u', $block) ?: [] as $line) {
            if (preg_match('/^>\s*\*\*Подписывайтесь на \[([^\]]+)\]\(([^)\s]+)\)\*\*\s*—\s*(.+)$/u',
                           trim($line), $m)) {
                $ctaIdx = $i;
                $cta = $m;
                break 2;
            }
        }
    }
    if (!$cta) {
        $errors[] = 'CTA_FORMAT: нет CTA-цитаты со ссылкой';
    } else {
        if (!in_array($cta[2], [$cfg['cta_url'], $cfg['ainow_url']], true)) {
            $errors[] = 'CTA_TARGET_URL: ссылка не адресату';
        }
        if (trim($cta[3]) === '') {
            $errors[] = 'CTA_PHRASE: пустая фраза';
        }
        $last = count($blocks) - 1;
        $reactionBetween = ($last >= $ctaIdx + 2
            && count(preg_split('/\R/u', $blocks[$ctaIdx + 1]) ?: []) === 1
            && preg_match('/реакц|🔥|поставьте|ставьте|жмите|лайк/ui', $blocks[$ctaIdx + 1]));
        $want = $last - ($reactionBetween ? 2 : 1);
        if ($ctaIdx !== $want) {
            $errors[] = 'CTA_POSITION: CTA должен быть предпоследним блоком';
        }
        $question = trim($blocks[$last] ?? '');
        if (!preg_match('/\?$/u', $question) || strpos($question, "\n") !== false) {
            $errors[] = 'QUESTION: последний блок — одна строка с ?';
        } elseif (preg_match('/провер(ить|или|ьте)/ui', $question)) {
            $warnings[] = 'QUESTION_WORDING: лучше без «проверить/проверили»';
        }
    }

    $subs = [];
    $items = [];
    $current = null;
    foreach ($lines as $ln) {
        $t = trim($ln);
        if ($t === '') {
            continue;
        }
        if (preg_match('/^[1-5]\x{FE0F}?\x{20E3}\s+\*\*(.+?)\*\*$/u', $t, $m)) {
            $subs[] = $m[1];
            $current = $t;
            $items[] = '';
            continue;
        }
        if ($current !== null) {
            $items[count($items) - 1] .= $t . "\n";
        }
    }
    if (count($items) !== 5) {
        $errors[] = 'DIGEST_ITEMS: пунктов ' . count($items) . ', нужно 5';
    }
    $digits = 0;
    foreach ($subs as $s) {
        if (preg_match('/\d/u', $s)) {
            $digits++;
        }
    }
    if ($digits < 2) {
        $errors[] = 'DIGEST_DIGITS: цифр в подзаголовках ' . $digits . ', нужно >=2';
    }
    foreach ($items as $n => $item) {
        if (mb_strlen($item, 'UTF-8') > 750) {
            $errors[] = 'DIGEST_ITEM_LEN: пункт ' . ($n + 1) . ' > 750';
        }
    }
    if (substr_count($text, 'Что случилось') !== 5
        || substr_count($text, 'Почему важно') !== 5) {
        $errors[] = 'DIGEST_STRUCTURE: нужно по 5 «Что случилось» и «Почему важно»';
    }
    if (strpos($text, 'Итог дня') === false) {
        $errors[] = 'DIGEST_SUMMARY: нет «Итог дня»';
    }

    return [$errors, $warnings];
}

if (PHP_SAPI === 'cli' && isset($argv[1])
    && basename((string) ($argv[0] ?? '')) === 'na100_validator.php') {
    $free = in_array('--free', $argv, true) || in_array('--ainow-news', $argv, true);
    $raw = (string) @file_get_contents($argv[1]);
    if (preg_match('/\A---\R.*?\R---\R?/us', $raw, $m)) {
        $raw = substr($raw, strlen($m[0]));
    }
    [$errors, $warnings] = na100_validate($raw, na100_config(), ['free_tail' => $free]);
    echo json_encode(['errors' => $errors, 'warnings' => $warnings,
                      'mode' => $free ? 'free' : 'strict',
                      'ok' => count($errors) === 0], JSON_UNESCAPED_UNICODE) . "\n";
}
