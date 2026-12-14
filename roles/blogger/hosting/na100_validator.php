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

/**
 * Мягкая проверка лида: в первых 200 знаках должен появиться субъект
 * из заголовка источника. Возвращает текст предупреждения или ''.
 */
function na100_lead_subject(string $text, string $title): string
{
    $lead = mb_strtolower(mb_substr($text, 0, 200, 'UTF-8'), 'UTF-8');
    $keys = [];
    preg_match_all('/([\p{Lu}][\p{L}\-]{2,})/u', $title, $caps);
    foreach (($caps[1] ?? []) as $w) {
        $lw = mb_strtolower($w, 'UTF-8');
        if (mb_strlen($lw, 'UTF-8') < 4) {
            continue;
        }
        $keys[] = $lw;
        if (count($keys) >= 5) {
            break;
        }
    }
    if (!$keys) {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-\.]{4,}/u', $title, $m);
        foreach (($m[0] ?? []) as $w) {
            $keys[] = mb_strtolower($w, 'UTF-8');
            if (count($keys) >= 5) {
                break;
            }
        }
    }
    foreach ($keys as $k) {
        if (mb_strpos($lead, $k, 0, 'UTF-8') !== false) {
            return '';
        }
    }
    if (!$keys) {
        return '';
    }
    return 'LEAD_SUBJECT: в первых 200 знаках нет субъекта из заголовка ('
         . implode(', ', array_slice($keys, 0, 3)) . ')';
}

/** Единый конфиг стилевых запретов (fallback — прежнее поведение). */
function na100_style_guard(array $cfg): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    $path = (string) ($cfg['style_guard_file'] ?? '');
    $raw = ($path !== '' && is_file($path)) ? @file_get_contents($path) : false;
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        $data = [
            'version' => 0,
            'applies_profiles' => ['core'],
            'rules' => [
                'long_dash' => ['default' => 'error'],
                'not_just_x' => ['default' => 'warning'],
                'triad' => ['default' => 'warning'],
                'bureaucratic' => ['default' => 'error'],
                'boosters' => ['default' => 'warning'],
            ],
            'words' => [
                'bureaucratic' => ['является', 'осуществляет', 'в рамках', 'играет роль'],
                'boosters' => ['ключевой', 'важно отметить', 'беспрецедентный'],
            ],
        ];
    }
    $cache = $data;
    return $cache;
}

function na100_style_level(array $sg, string $rule, string $channel): string
{
    $rec = (array) (($sg['rules'] ?? [])[$rule] ?? []);
    $level = $rec[$channel] ?? ($rec['default'] ?? 'off');
    return strtolower(trim((string) $level));
}

function na100_style_hit(string $level, array &$errors, array &$warnings, string $msg): void
{
    if ($level === 'error') {
        $errors[] = $msg;
    } elseif ($level === 'warning') {
        $warnings[] = $msg;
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
        // Структурные проверки — только для дайджеста (утренний выпуск).
        // Дневной Deep Dive имеет другую структуру и их не проходит.
        if (!empty($opts['digest'])) {
            preg_match_all('/\*\*(.+?)\*\*/u', $text, $bm);
            $bolds = $bm[1] ?? [];
            $blocks = array_slice($bolds, 1);          // без заголовка
            if ($blocks && strpos((string) end($blocks), 'Подпис') !== false) {
                array_pop($blocks);                     // без строки подписки
            }
            $storyBlocks = [];
            foreach ($blocks as $block) {
                $heading = trim((string) $block);
                if (preg_match('/^(?:Итог(?:и)?|Главное\s+за\s+сутки)\b/ui', $heading)) {
                    $errors[] = 'SERVICE_BLOCK: обобщающий блок «' . $heading . '» запрещён';
                    continue;
                }
                $storyBlocks[] = $block;
            }
            $expected = array_key_exists('story_count', $opts)
                ? max(0, (int) $opts['story_count']) : -1;
            if ($expected >= 0 && count($storyBlocks) !== $expected) {
                $errors[] = 'BLOCK_COUNT: сюжетных подзаголовков ' . count($storyBlocks)
                          . ', нужно ' . $expected;
            } elseif ($expected < 0 && (count($storyBlocks) < 1 || count($storyBlocks) > 5)) {
                $errors[] = 'BLOCK_COUNT: сюжетных подзаголовков ' . count($storyBlocks)
                          . ', нужно 1–5';
            }

            // Пустая строка под подзаголовком запрещена. После заголовка — обязательна.
            foreach ($lines as $i => $ln) {
                if ($i === $firstIdx) {
                    continue;
                }
                if (na100_is_subhead($ln) && isset($lines[$i + 1]) && trim($lines[$i + 1]) === '') {
                    $errors[] = 'AIR_SUBHEAD: пустая строка под подзаголовком';
                    break;
                }
            }
        }

        // Стилевые запреты — из единого конфига style-guard.json.
        $sg = na100_style_guard($cfg);
        $sgChannel = (string) ($opts['channel'] ?? 'ainow');
        $sgText = preg_replace('/^>.*$/mu', '', $text) ?? $text;
        $sgText = preg_replace('/«[^»]{0,300}»/u', '', $sgText) ?? $sgText;
        $sgText = preg_replace('/"[^"]{0,300}"/u', '', $sgText) ?? $sgText;

        $level = na100_style_level($sg, 'long_dash', $sgChannel);
        if ($level !== 'off' && preg_match('/—/u', $sgText)) {
            na100_style_hit($level, $errors, $warnings,
                'LONG_DASH: длинное тире (—), замените дефисом, двоеточием или точкой');
        }

        $level = na100_style_level($sg, 'not_just_x', $sgChannel);
        if ($level !== 'off'
            && preg_match('/это\s+не\s+просто[^.!?\n]{1,140}?,\s*это/ui', $sgText)) {
            na100_style_hit($level, $errors, $warnings,
                'NOT_JUST_X: конструкция «это не просто X, это Y»');
        }

        $level = na100_style_level($sg, 'triad', $sgChannel);
        if ($level !== 'off'
            && preg_match('/([\p{L}]+(?:ый|ий|ой|ая|яя|ое|ее|ые|ие)),\s+'
                . '([\p{L}]+(?:ый|ий|ой|ая|яя|ое|ее|ые|ие))\s+и\s+'
                . '([\p{L}]+(?:ый|ий|ой|ая|яя|ое|ее|ые|ие))/ui', $sgText)) {
            na100_style_hit($level, $errors, $warnings,
                'TRIAD: три прилагательных подряд');
        }

        $level = na100_style_level($sg, 'bureaucratic', $sgChannel);
        if ($level !== 'off') {
            foreach ((array) (($sg['words'] ?? [])['bureaucratic'] ?? []) as $w) {
                $rx = '/(?<![\p{L}])' . preg_quote((string) $w, '/') . '(?![\p{L}])/ui';
                if (preg_match($rx, $sgText)) {
                    na100_style_hit($level, $errors, $warnings,
                        'BUREAUCRATIC: «' . $w . '» — перепиши живым языком');
                    break;
                }
            }
        }

        // Дневной разбор: субъект новости должен быть в лиде (только warning).
        $titleIn = trim((string) ($opts['title'] ?? ''));
        if ($titleIn !== '') {
            $leadWarn = na100_lead_subject($text, $titleIn);
            if ($leadWarn !== '') {
                $warnings[] = $leadWarn;
            }
        }

        $level = na100_style_level($sg, 'boosters', $sgChannel);
        if ($level !== 'off') {
            foreach ((array) (($sg['words'] ?? [])['boosters'] ?? []) as $w) {
                $rx = '/(?<![\p{L}])' . preg_quote((string) $w, '/') . '(?![\p{L}])/ui';
                if (preg_match($rx, $sgText)) {
                    na100_style_hit($level, $errors, $warnings,
                        'BOOSTER: «' . $w . '»');
                    break;
                }
            }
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
    $storyCount = null;
    foreach ($argv as $arg) {
        if (preg_match('/^--story-count=(\d+)$/', (string) $arg, $m)) {
            $storyCount = (int) $m[1];
        }
    }
    $raw = (string) @file_get_contents($argv[1]);
    if (preg_match('/\A---\R.*?\R---\R?/us', $raw, $m)) {
        $raw = substr($raw, strlen($m[0]));
    }
    $opts = [
        'free_tail' => $free,
        'digest' => in_array('--digest', $argv, true),
    ];
    if ($storyCount !== null) {
        $opts['story_count'] = $storyCount;
    }
    [$errors, $warnings] = na100_validate($raw, na100_config(), $opts);
    echo json_encode(['errors' => $errors, 'warnings' => $warnings,
                      'mode' => $free ? 'free' : 'strict',
                      'ok' => count($errors) === 0], JSON_UNESCAPED_UNICODE) . "\n";
}
