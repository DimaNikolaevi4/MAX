<?php
/**
 * Подбор изображения для утреннего выпуска:
 * 1) товарный знак/публичный бренд одного из героев сюжета из RSS;
 * 2) изображение с домена из allowed с подтверждённой лицензией;
 * 3) свой фон (обрабатывается вызывающим кодом).
 * Геометрия проверяется на шагах 1 и 2: >600 px и 16:9 ±15%.
 */
declare(strict_types=1);

function mi_json(string $path): array
{
    $raw = is_file($path) ? @file_get_contents($path) : false;
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function mi_domain(string $url): string
{
    $host = parse_url($url, PHP_URL_HOST);
    return strtolower(is_string($host) ? $host : '');
}

/** Герои — только компании из major_players: случайная картинка сюжета не считается знаком. */
function mi_hero_tokens(array $selected, array $cfg): array
{
    $players = mi_json($cfg['data_dir'] . '/major_players.json');
    $tokens = [];
    foreach ((array) ($players['companies'] ?? []) as $c) {
        $c = mb_strtolower((string) $c, 'UTF-8');
        if (mb_strlen($c, 'UTF-8') >= 3) {
            $tokens[] = $c;
        }
    }
    return array_values(array_unique($tokens));
}

/** Скачать и проверить кандидата. Возвращает метаданные или null. */
function mi_validate_image(string $url, array $cfg): ?array
{
    if (!preg_match('/^https?:\/\//i', $url)) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_MAXFILESIZE => 6 * 1024 * 1024,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; ai-digest/1.0)',
        CURLOPT_CAINFO => $cfg['data_dir'] . '/russian_ca_bundle.pem',
    ]);
    $data = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($data === false || $code < 200 || $code >= 300 || strlen($data) > 6 * 1024 * 1024) {
        return null;
    }
    $size = @getimagesizefromstring($data);
    if (!is_array($size)) {
        return null;
    }
    $w = (int) $size[0];
    $h = (int) $size[1];
    $mime = (string) ($size['mime'] ?? '');
    if ($w <= 600 || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return null;
    }
    $ratio = $w / max(1, $h);
    $target = 16 / 9;
    if (abs($ratio - $target) / $target > 0.15) {
        return null;
    }
    return ['data' => $data, 'w' => $w, 'h' => $h, 'mime' => $mime];
}

/**
 * Выбрать изображение. Возвращает ['file','url','source','credit_line','meta']
 * или null — тогда вызывающий код берёт свой фон.
 */
function mi_pick_image(array $selected, array $cfg, array &$report): ?array
{
    $imgCfg = mi_json($cfg['data_dir'] . '/image_sources.json');
    $denied = [];
    foreach ((array) ($imgCfg['denied'] ?? []) as $d) {
        $denied[] = mb_strtolower((string) $d, 'UTF-8');
    }
    $allowed = [];
    foreach ((array) ($imgCfg['allowed'] ?? []) as $a) {
        if (!is_array($a) || empty($a['domain']) || empty($a['basis']) || empty($a['rules_copy'])) {
            continue;
        }
        $allowed[mb_strtolower((string) $a['domain'], 'UTF-8')] = $a;
    }
    $heroes = mi_hero_tokens($selected, $cfg);
    $report[] = 'IMAGE_RULES allowed=' . count($allowed) . ' denied=' . count($denied);

    // Шаг 1: публичный товарный знак героя сюжета прямо из RSS.
    // Герой — компания из major_players, упомянутая в заголовке сюжета;
    // кандидат берётся только из этого сюжета.
    foreach ($selected as $it) {
        $titleLow = mb_strtolower((string) ($it['title'] ?? ''), 'UTF-8');
        $hero = '';
        foreach ($heroes as $t) {
            if (mb_strpos($titleLow, $t, 0, 'UTF-8') !== false) {
                $hero = $t;
                break;
            }
        }
        if ($hero === '') {
            continue;
        }
        foreach ((array) ($it['image_candidates'] ?? []) as $cand) {
            $url = is_array($cand) ? (string) ($cand['url'] ?? '') : (string) $cand;
            $label = is_array($cand) ? (string) ($cand['label'] ?? '') : '';
            $domain = mi_domain($url);
            // Шаг 1: бренд должен быть явно указан в alt/имени файла,
            // домен — не в denied. Требование allowed относится только к шагу 2.
            if ($domain === '' || in_array($domain, $denied, true)) {
                continue;
            }
            if (mb_strpos($label, $hero, 0, 'UTF-8') === false) {
                continue;
            }
            $img = mi_validate_image($url, $cfg);
            if ($img === null) {
                continue;
            }
            $result = mi_save_image($img, $url, 'rss-trademark', 'Иллюстрация: ' . $domain,
                                    'illustration', $cfg, $report);
            $result['meta']['hero'] = $hero;
            $report[] = 'IMAGE_HERO=' . $hero;
            return $result;
        }
    }

    // Шаг 2: только домены с подтверждённой лицензией.
    foreach ($selected as $it) {
        foreach ((array) ($it['image_candidates'] ?? []) as $cand) {
            $url = is_array($cand) ? (string) ($cand['url'] ?? '') : (string) $cand;
            $domain = mi_domain($url);
            if (!isset($allowed[$domain]) || in_array($domain, $denied, true)) {
                continue;
            }
            $img = mi_validate_image($url, $cfg);
            if ($img === null) {
                continue;
            }
            $entry = $allowed[$domain];
            $company = (string) ($entry['company'] ?? $domain);
            $credit = ($entry['credit_type'] ?? 'illustration') === 'documentary'
                ? 'Фото: пресс-служба ' . $company
                : 'Иллюстрация: ' . $domain;
            $type = ($entry['credit_type'] ?? 'illustration') === 'documentary'
                ? 'documentary' : 'illustration';
            return mi_save_image($img, $url, 'rss-allowed', $credit, $type, $cfg, $report);
        }
    }
    return null;
}

function mi_save_image(array $img, string $url, string $source, string $credit,
                       string $type, array $cfg, array &$report): array
{
    $ext = $img['mime'] === 'image/png' ? 'png' : ($img['mime'] === 'image/webp' ? 'webp' : 'jpg');
    $dir = $cfg['media_dir'] . '/' . date('Y-m-d');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $file = $dir . '/image-source-' . date('Y-m-d') . '.' . $ext;
    file_put_contents($file, $img['data'], LOCK_EX);
    $report[] = 'IMAGE_SOURCE=' . $source . ' SIZE=' . $img['w'] . 'x' . $img['h']
              . ' DOMAIN=' . mi_domain($url);
    return [
        'file' => $file,
        'url' => $url,
        'source' => $source,
        'credit_line' => $credit,
        'meta' => [
            'type' => $type,
            'source' => $source,
            'domain' => mi_domain($url),
            'url' => $url,
            'credit_line' => $credit,
            'width' => $img['w'],
            'height' => $img['h'],
            'mime' => $img['mime'],
        ],
    ];
}
