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

function mc_wrap(string $s, int $max, int $limit = 2): array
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
    return array_slice($lines, 0, $limit);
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
                       array $sources, string $date): void
{
    $im = mc_crop_16x9($bgFile);
    imagealphablending($im, true);
    $bright = mc_brightness($im) > 110;
    mc_overlay($im, 0, 0, 900, 900, $bright ? 65 : 45);
    mc_overlay($im, 900, 0, 700, 900, $bright ? 70 : 55);

    $white = imagecolorallocate($im, 245, 248, 255);
    $green = imagecolorallocate($im, 64, 230, 160);
    $gray = imagecolorallocate($im, 150, 165, 190);
    $line = imagecolorallocate($im, 70, 90, 120);

    imagettftext($im, 42, 0, 70, 95, $gray, $font, '7:00');
    imagettftext($im, 96, 0, 70, 320, $white, $font, 'Новости ИИ');
    imagettftext($im, 96, 0, 70, 440, $white, $font, 'и технологии');
    imagettftext($im, 48, 0, 70, 570, $green, $font, mc_ru_date($date));
    imagettftext($im, 36, 0, 70, 655, $gray, $font, 'Ежедневный утренний обзор');
    imagettftext($im, 30, 0, 70, 745, $gray, $font, 'max.ru/channel_ainow');

    imageline($im, 900, 60, 900, 840, $line);
    imagettftext($im, 34, 0, 970, 100, $white, $font, 'Ф О Р М А Т');
    $y = 215;
    foreach (array_slice($sources, 0, 5) as $i => $src) {
        $num = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
        imagettftext($im, 46, 0, 960, $y, $green, $font, $num);
        $title = mc_short_title((string) ($src['title'] ?? ''));
        foreach (mc_wrap($title, 22) as $j => $lineText) {
            imagettftext($im, 28, 0, 1100, $y - 8 + $j * 38, $white, $font, $lineText);
        }
        imageline($im, 960, $y + 95, 1540, $y + 95, $line);
        $y += 135;
    }
    imagepng($im, $outFile);
    imagedestroy($im);
}

/**
 * Обложка дневного выпуска (12:00): случайный фон из пула, «Дневные
 * размышления», дата и один заголовок главной новости.
 */
function mc_make_noon_cover(string $bgFile, string $font, string $outFile,
                            string $headline, string $date): void
{
    $im = mc_crop_16x9($bgFile);
    imagealphablending($im, true);
    $bright = mc_brightness($im) > 110;
    mc_overlay($im, 0, 0, 1600, 900, $bright ? 70 : 54);

    $white = imagecolorallocate($im, 245, 248, 255);
    $green = imagecolorallocate($im, 64, 230, 160);
    $gray = imagecolorallocate($im, 150, 165, 190);
    $line = imagecolorallocate($im, 90, 110, 140);

    imagettftext($im, 40, 0, 70, 95, $gray, $font, '12:00');
    imagettftext($im, 28, 0, 215, 92, $gray, $font, 'дневной выпуск');
    imageline($im, 70, 128, 1530, 128, $line);

    imagettftext($im, 76, 0, 70, 268, $white, $font, 'Дневные');
    imagettftext($im, 76, 0, 70, 356, $white, $font, 'размышления');
    imagettftext($im, 40, 0, 70, 424, $green, $font, mc_ru_date($date));

    $headline = trim(preg_replace('/\s+/u', ' ', $headline) ?? $headline);
    if (mb_strlen($headline, 'UTF-8') > 92) {
        $headline = rtrim(mb_substr($headline, 0, 91, 'UTF-8')) . '…';
    }
    $y = 530;
    foreach (mc_wrap($headline, 34, 3) as $lineText) {
        imagettftext($im, 48, 0, 70, $y, $white, $font, $lineText);
        $y += 66;
    }

    imagettftext($im, 28, 0, 70, 852, $gray, $font, 'max.ru/channel_ainow');

    imagepng($im, $outFile);
    imagedestroy($im);
}
