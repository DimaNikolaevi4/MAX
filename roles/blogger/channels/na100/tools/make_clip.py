# -*- coding: utf-8 -*-
"""Пилотный клип VK: слайды (PIL) + озвучка (edge-tts) + сборка (ffmpeg).

Использование: python make_clip.py --slug <имя> (файлы в local/clips/<slug>/)
Кадры1080x1920,4 слайда, каждый под свою озвучку.
"""
import argparse
import asyncio
import subprocess
import sys
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

sys.stdout.reconfigure(encoding='utf-8', errors='replace')

REPO = Path(r'E:\github\MAX')
FFMPEG = str(Path(__file__).resolve().parents[3] / '..' / '..')  # placeholder
import imageio_ffmpeg  # noqa: E402
FFMPEG = imageio_ffmpeg.get_ffmpeg_exe()

FONT_B = r'C:\Windows\Fonts\segoeuib.ttf'
FONT_R = r'C:\Windows\Fonts\segoeui.ttf'
W, H = 1080, 1920

BG = (23, 42, 71)        # тёмно-синий
ACCENT = (255, 196, 0)   # жёлтый
WHITE = (244, 246, 250)
GREY = (170, 182, 200)


def wrap(text, font, max_w, draw):
    words, lines, cur = text.split(), [], ''
    for w in words:
        t = (cur + ' ' + w).strip()
        if draw.textlength(t, font=font) <= max_w:
            cur = t
        else:
            if cur:
                lines.append(cur)
            cur = w
    if cur:
        lines.append(cur)
    return lines


def slide(title, body, badge):
    img = Image.new('RGB', (W, H), BG)
    d = ImageDraw.Draw(img)
    # акцентная полоса сверху
    d.rectangle([0, 0, W, 14], fill=ACCENT)
    # бейдж
    fb = ImageFont.truetype(FONT_B, 44)
    d.text((80, 170), badge, font=fb, fill=ACCENT)
    # заголовок
    ft = ImageFont.truetype(FONT_B, 92)
    y = 280
    for ln in wrap(title, ft, W - 160, d):
        d.text((80, y), ln, font=ft, fill=WHITE)
        y += 112
    y += 40
    # тело
    fr = ImageFont.truetype(FONT_R, 62)
    for ln in wrap(body, fr, W - 160, d):
        d.text((80, y), ln, font=fr, fill=GREY)
        y += 84
    # подвал
    d.rectangle([0, H - 130, W, H], fill=(15, 28, 50))
    ff = ImageFont.truetype(FONT_B, 48)
    d.text((80, H - 96), 'Своё положено · max.ru/channel_na100', font=ff, fill=ACCENT)
    return img


def tts(text, out_mp3, tries=4):
    import edge_tts
    last = None
    for k in range(tries):
        try:
            asyncio.run(edge_tts.Communicate(text, 'ru-RU-DmitryNeural').save(str(out_mp3)))
            return
        except Exception as e:  # сетевые сбои edge-tts — повторяем
            last = e
            import time
            time.sleep(2 + 2 * k)
    raise SystemExit(f'TTS не прошёл после {tries} попыток: {last}')


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--slug', required=True)
    a = ap.parse_args()

    out = REPO / 'local' / 'clips' / a.slug
    out.mkdir(parents=True, exist_ok=True)

    # слайды: (заголовок, текст, бейдж, озвучка)
    slides = [
        ('Пенсии начнут назначать\nбез заявлений',
         'Социальный фонд назначит страховую пенсию по старости автоматически - уже с середины 2027 года.',
         'НОВОСТИ',
         'Пенсии начнут назначать без заявлений. Социальный фонд назначит страховую пенсию по старости автоматически - уже с середины двадцатого двадцать седьмого года.'),
        ('С января - проактивно',
         'Надбавка за сельский стаж будет устанавливаться автоматически: обращение с заявлением больше не потребуется.',
         'ЧТО ИЗМЕНИТСЯ',
         'С января надбавка за сельский стаж будет устанавливаться автоматически. Обращение с заявлением больше не потребуется.'),
        ('А пока - 15 лет и 30 баллов',
         'Для назначения пенсии в 2026 году нужно 15 лет стажа и 30 индивидуальных пенсионных коэффициентов.',
         'УСЛОВИЯ',
         'А пока для назначения пенсии в двадцать двадцать шестом году нужно пятнадцать лет стажа и тридцать индивидуальных пенсионных коэффициентов.'),
        ('Подписывайся -\nльготы и выплаты',
         'Разбираем суммы, сроки и условия - простыми словами.',
         'СВОЁ ПОЛОЖЕНО',
         'Подписывайся на Своё положено. Льготы и выплаты разбираем суммы, сроки и условия - простыми словами.'),
    ]

    segs = []
    for i, (title, body, badge, voice) in enumerate(slides, 1):
        img = slide(title.replace('\n', ' '), body, badge)
        png = out / f'slide{i}.png'
        img.save(png)
        mp3 = out / f'slide{i}.mp3'
        tts(voice, mp3)
        # длительность аудио
        probe = subprocess.run(
            [FFMPEG, '-i', str(mp3), '-f', 'null', '-'],
            capture_output=True, text=True)
        dur = 0.0
        for line in probe.stderr.splitlines():
            if 'Duration:' in line:
                t = line.split('Duration:')[1].split(',')[0].strip().rstrip(':')
                h, m, s = t.split(':')
                dur = int(h) * 3600 + int(m) * 60 + float(s)
        segs.append((png, mp3, max(dur + 0.6, 3.0)))
        print(f'slide {i}: {dur:.1f}s')

    # собираем сегменты
    parts = []
    for i, (png, mp3, dur) in enumerate(segs, 1):
        part = out / f'part{i}.mp4'
        subprocess.run([
            FFMPEG, '-y', '-loop', '1', '-i', str(png), '-i', str(mp3),
            '-c:v', 'libx264', '-tune', 'stillimage', '-c:a', 'aac',
            '-b:a', '128k', '-pix_fmt', 'yuv420p', '-r', '30',
            '-t', f'{dur:.2f}', str(part)], capture_output=True)
        parts.append(part)
        print(f'part {i} ok')

    # конкатенация
    lst = out / 'list.txt'
    lst.write_text('\n'.join(f"file '{p.as_posix()}'" for p in parts), encoding='utf-8')
    final = out / 'clip.mp4'
    subprocess.run([FFMPEG, '-y', '-f', 'concat', '-safe', '0', '-i', str(lst),
                    '-c', 'copy', str(final)], capture_output=True)
    print('FINAL', final, final.stat().st_size // 1024, 'KB')


if __name__ == '__main__':
    main()
