<?php
/**
 * Брендированная обложка утреннего выпуска на хостинге (PHP/GD).
 * Фон берётся из локального пула; шрифт загружен на хостинг.
 */
declare(strict_types=1);

function mc_ru_date(string $date): string
{
    $weekdays = [1 => 'Понедельник', 'Вторник', 'Среда', 'Четверг',
                 'Пятница', 'Суббота', 'Воскресенье'];
    $months = [1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля',
               5 => 'мая', 6 => 'июня', 7 => 'июля', 8 => 'августа',
               9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря'];
    $ts = strtotime($date);
    return $weekdays[(int) date('N', $ts)] . ', ' . date('j', $ts) . ' '
         . $months[(int) date('n', $ts)];
}

function mc_crop_16x9(string $bg, int $w = 1600, int $h = 900): GdImage
{
    $mime = (string) (@getimagesize($bg)['mime'] ?? '');
    if ($mime === 'image/png') {
        $src = imagecreatefrompng($bg);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $src = imagecreatefromwebp($bg);
    } else {
        $src = imagecreatefromjpeg($bg);
    }
    if (!$src) {
        throw new RuntimeException('не удалось прочитать фон обложки');
    }
    $sw = imagesx($src);
    $sh = imagesy($src);
    $target = $w / $h;
    if ($sw / $sh > $target) {
        $nw = (int) round($sh * $target);
        $nh = $sh;
        $sx = (int) round(($sw - $nw) / 2);
        $sy = 0;
    } else {
        $nh = (int) round($sw / $target);
        $sx = 0;
        $sy = (int) round(($sh - $nh) / 2);
        $nw = $sw;
    }
    $out = imagecreatetruecolor($w, $h);
    imagecopyresampled($out, $src, 0, 0, $sx, $sy, $w, $h, $nw, $nh);
    imagedestroy($src);
    return $out;
}

function mc_brightness(GdImage $im): float
{
    $sum = 0;
    $n = 0;
    for ($y = 20; $y < imagesy($im); $y += 60) {
        for ($x = 20; $x < imagesx($im); $x += 60) {
            $rgb = imagecolorat($im, $x, $y);
            $sum += (($rgb >> 16) & 0xFF) * 0.299 + (($rgb >> 8) & 0xFF) * 0.587
                  + ($rgb & 0xFF) * 0.114;
            $n++;
        }
    }
    return $n ? $sum / $n : 0;
}

function mc_overlay(GdImage $im, int $x, int $y, int $w, int $h, int $percent): void
{
    $layer = imagecreatetruecolor($w, $h);
    $black = imagecolorallocate($layer, 4, 8, 20);
    imagefilledrectangle($layer, 0, 0, $w, $h, $black);
    imagecopymerge($im, $layer, $x, $y, 0, 0, $w, $h, max(0, min(100, $percent)));
    imagedestroy($layer);
}

function mc_wrap(string $s, int $max): array
{
    $words = preg_split('/\s+/u', trim($s)) ?: [];
    $lines = [];
    $cur = '';
    foreach ($words as $word) {
        $cand = $cur === '' ? $word : $cur . ' ' . $word;
        if (mb_strlen($cand, 'UTF-8') > $max && $cur !== '') {
            $lines[] = $cur;
            $cur = $word;
        } else {
            $cur = $cand;
        }
    }
    if ($cur !== '') {
        $lines[] = $cur;
    }
    return array_slice($lines, 0, 2);
}

/**
 * Разложить текст по строкам, подбирая кегль под ширину плашки.
 * Возвращает [кегль, строки]. Если даже минимальный кегль не влезает,
 * обрезает по словам с многоточием (не рубит на полуслове).
 */
function mc_fit_lines(string $text, string $font, int $maxWidth,
                      int $maxLines = 2, array $sizes = [28, 25, 22]): array
{
    $words = preg_split('/\s+/u', trim($text)) ?: [];
    if (!$words) {
        return [22, []];
    }
    $build = function (int $size) use ($words, $font, $maxWidth): array {
        $lines = [];
        $cur = '';
        foreach ($words as $w) {
            $cand = $cur === '' ? $w : $cur . ' ' . $w;
            $bbox = imagettfbbox($size, 0, $font, $cand);
            $width = abs(($bbox[2] ?? 0) - ($bbox[0] ?? 0));
            if ($width > $maxWidth && $cur !== '') {
                $lines[] = $cur;
                $cur = $w;
            } else {
                $cur = $cand;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines;
    };

    foreach ($sizes as $size) {
        $lines = $build($size);
        if (count($lines) <= $maxLines) {
            return [$size, $lines];
        }
    }

    // Не влезло минимальным кеглем: оставляем maxLines строк, последнюю сжимаем.
    $size = (int) end($sizes);
    $lines = $build($size);
    $lines = array_slice($lines, 0, $maxLines);
    $last = (string) end($lines);
    while ($last !== '') {
        $cand = rtrim($last) . '…';
        $bbox = imagettfbbox($size, 0, $font, $cand);
        if (abs(($bbox[2] ?? 0) - ($bbox[0] ?? 0)) <= $maxWidth) {
            $lines[count($lines) - 1] = $cand;
            break;
        }
        $pos = mb_strrpos($last, ' ', 0, 'UTF-8');
        if ($pos === false) {
            $lines[count($lines) - 1] = '…';
            break;
        }
        $last = mb_substr($last, 0, $pos, 'UTF-8');
    }
    return [$size, $lines];
}

function mc_short_title(string $s): string
{
    $s = preg_replace('/^(?:[0-9]+[.)]\s*)/u', '', $s) ?? $s;
    $words = preg_split('/\s+/u', trim($s)) ?: [];
    $out = implode(' ', array_slice($words, 0, 6));
    if (count($words) > 6) {
        $out .= '…';
    }
    return $out;
}

function mc_make_cover(string $bgFile, string $font, string $outFile,
                       array $sources, string $date, array $titles = [],
                       array $opts = []): void
{
    // Надписи слота: у утреннего выпуска свои, у дневного разбора — свои.
    $timeLabel = (string) ($opts['time'] ?? '7:00');
    $kicker = (string) ($opts['kicker'] ?? 'Ежедневный утренний обзор');
    $section = (string) ($opts['section'] ?? 'Ф О Р М А Т');
    $layout = (string) ($opts['layout'] ?? 'split');

    $im = mc_crop_16x9($bgFile);
    imagealphablending($im, true);
    $bright = mc_brightness($im) > 110;

    if ($layout === 'full') {
        mc_overlay($im, 0, 0, 1600, 900, $bright ? 68 : 52);
        $white = imagecolorallocate($im, 245, 248, 255);
        $green = imagecolorallocate($im, 64, 230, 160);
        $gray = imagecolorallocate($im, 150, 165, 190);
        $line = imagecolorallocate($im, 70, 90, 120);

        imagettftext($im, 42, 0, 80, 110, $white, $font, $section);
        $timeBox = imagettfbbox(38, 0, $font, $timeLabel);
        $timeW = abs(($timeBox[2] ?? 0) - ($timeBox[0] ?? 0));
        imagettftext($im, 38, 0, 1520 - $timeW, 110, $gray, $font, $timeLabel);
        imageline($im, 80, 155, 1520, 155, $line);

        $src = $sources[0] ?? null;
        if (is_array($src)) {
            $raw = (string) ($titles['01'] ?? '');
            if ($raw === '') {
                $raw = (string) ($src['title'] ?? '');
            }
            [$size, $lines] = mc_fit_lines($raw, $font, 1290, 2, [68, 60, 56, 52, 48, 44]);
            $lineHeight = (int) round($size * 1.28);
            $blockH = count($lines) * $lineHeight;
            $firstBaseline = (int) round(460 - $blockH / 2 + $size * 0.85);
            imagettftext($im, 72, 0, 80, $firstBaseline, $green, $font, '01');
            foreach ($lines as $j => $lineText) {
                imagettftext($im, $size, 0, 230, $firstBaseline + $j * $lineHeight,
                             $white, $font, $lineText);
            }
        }

        imagettftext($im, 36, 0, 80, 825, $green, $font, mc_ru_date($date));
        $brand = 'max.ru/channel_ainow';
        $brandBox = imagettfbbox(28, 0, $font, $brand);
        $brandW = abs(($brandBox[2] ?? 0) - ($brandBox[0] ?? 0));
        imagettftext($im, 28, 0, 1520 - $brandW, 825, $gray, $font, $brand);
        imagepng($im, $outFile);
        imagedestroy($im);
        return;
    }

    mc_overlay($im, 0, 0, 900, 900, $bright ? 65 : 45);
    mc_overlay($im, 900, 0, 700, 900, $bright ? 70 : 55);

    $white = imagecolorallocate($im, 245, 248, 255);
    $green = imagecolorallocate($im, 64, 230, 160);
    $gray = imagecolorallocate($im, 150, 165, 190);
    $line = imagecolorallocate($im, 70, 90, 120);

    imagettftext($im, 42, 0, 70, 95, $gray, $font, $timeLabel);
    imagettftext($im, 96, 0, 70, 320, $white, $font, 'Новости ИИ');
    imagettftext($im, 96, 0, 70, 440, $white, $font, 'и технологии');
    imagettftext($im, 48, 0, 70, 570, $green, $font, mc_ru_date($date));
    imagettftext($im, 36, 0, 70, 655, $gray, $font, $kicker);
    imagettftext($im, 30, 0, 70, 745, $gray, $font, 'max.ru/channel_ainow');

    imageline($im, 900, 60, 900, 840, $line);
    imagettftext($im, 34, 0, 970, 100, $white, $font, $section);
    $y = 215;
    foreach (array_slice($sources, 0, 5) as $i => $src) {
        $num = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
        imagettftext($im, 46, 0, 960, $y, $green, $font, $num);
        $raw = (string) ($titles[$num] ?? '');
        if ($raw === '') {
            $raw = mc_short_title((string) ($src['title'] ?? ''));
        }
        [$size, $lines] = mc_fit_lines($raw, $font, 440, 2);
        $lineHeight = (int) round($size * 1.35);
        foreach ($lines as $j => $lineText) {
            imagettftext($im, $size, 0, 1100, $y - 8 + $j * $lineHeight, $white, $font, $lineText);
        }
        imageline($im, 960, $y + 95, 1540, $y + 95, $line);
        $y += 135;
    }
    imagepng($im, $outFile);
    imagedestroy($im);
}
