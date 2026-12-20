# -*- coding: utf-8 -*-
"""Генератор обложек канала na100 («Своё положено»), стандарт с 20.12.2026.

Использование:
  py roles/blogger/channels/na100/tools/make_cover.py \
      --title "Пенсия за 80 лет: +10 998 руб. автоматически" \
      --rubric "Суммы" --out local/digest/cover-<дата>-<slug>.png

Что рисует (1920×1080, 16:9):
  * фирменный градиентный фон с мягкой сеткой-акцентом;
  * верхняя строка: бренд «СВОЁ ПОЛОЖЕНО» + плашка рубрики;
  * крупный заголовок поста (автоподбор кегля, до 3 строк);
  * футер: «льготы · выплаты · пособия» и max.ru/channel_na100.

Текст всегда светлый на тёмном — контраст держится стилем, не темой фона.
"""
import argparse
import sys
from pathlib import Path

from PIL import Image, ImageDraw, ImageFilter, ImageFont

W, H = 1920, 1080
FONT_DIR = Path(r"C:\Windows\Fonts")

NAVY_TOP = (11, 26, 48)
NAVY_BOTTOM = (17, 58, 74)
ACCENT = (255, 196, 60)      # тёплое «деньги»
WHITE = (245, 247, 250)
MUTED = (168, 186, 200)
CHIP_BG = (255, 196, 60)
CHIP_FG = (14, 30, 46)

RUBRICS = {
    "проверь своё": "ПРОВЕРЬ СВОЁ",
    "сроки": "СРОКИ",
    "как оформить": "КАК ОФОРМИТЬ",
    "суммы": "СУММЫ",
    "разбор": "РАЗБОР",
    "дайджест": "ДАЙДЖЕСТ",
}


def font(name: str, size: int) -> ImageFont.FreeTypeFont:
    path = FONT_DIR / name
    if not path.exists():
        path = FONT_DIR / "segoeuib.ttf"
    return ImageFont.truetype(str(path), size)


def wrap(text: str, fnt, max_w: int, draw: ImageDraw.ImageDraw) -> list[str]:
    words, lines, cur = text.split(), [], ""
    for w in words:
        trial = (cur + " " + w).strip()
        if draw.textlength(trial, font=fnt) <= max_w or not cur:
            cur = trial
        else:
            lines.append(cur)
            cur = w
    if cur:
        lines.append(cur)
    return lines


def fit_title(title: str, draw, max_w: int, max_h: int) -> tuple:
    for size in (96, 88, 80, 72, 64, 56):
        fnt = font("segoeuib.ttf", size)
        lines = wrap(title, fnt, max_w, draw)
        if len(lines) <= 3 and len(lines) * int(size * 1.18) <= max_h:
            return fnt, lines
    fnt = font("segoeuib.ttf", 56)
    return fnt, wrap(title, fnt, max_w, draw)[:4]


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--title", required=True, help="заголовок поста")
    ap.add_argument("--rubric", default="", help="рубрика (Проверь своё, Сроки, …)")
    ap.add_argument("--out", required=True, help="куда сохранить PNG")
    ap.add_argument("--footer", default="льготы · выплаты · пособия")
    a = ap.parse_args()

    img = Image.new("RGB", (W, H), NAVY_TOP)
    draw = ImageDraw.Draw(img)
    for y in range(H):
        t = y / H
        col = tuple(int(u + (v - u) * t) for u, v in zip(NAVY_TOP, NAVY_BOTTOM))
        draw.line([(0, y), (W, y)], fill=col)

    # мягкая диагональная подсветка
    glow = Image.new("RGB", (W, H), (0, 0, 0))
    gd = ImageDraw.Draw(glow)
    gd.ellipse([W - 900, -420, W + 420, 700], fill=(48, 110, 140))
    glow = glow.filter(ImageFilter.GaussianBlur(160))
    img = Image.blend(img, glow, 0.35)

    draw = ImageDraw.Draw(img)

    # верхняя акцентная линия
    draw.rectangle([0, 0, W, 10], fill=ACCENT)

    # бренд
    brand = font("segoeuib.ttf", 46)
    draw.text((110, 96), "СВОЁ ПОЛОЖЕНО", font=brand, fill=WHITE)
    bw = draw.textlength("СВОЁ ПОЛОЖЕНО", font=brand)
    draw.rectangle([110 + bw + 34, 108, 110 + bw + 34 + 96, 132], fill=ACCENT)

    # плашка рубрики
    if a.rubric:
        label = RUBRICS.get(a.rubric.strip().lower(), a.rubric.upper())
        rf = font("segoeuib.ttf", 40)
        tw = draw.textlength(label, font=rf)
        x0, y0, x1, y1 = 110, 196, 110 + int(tw) + 64, 196 + 84
        draw.rounded_rectangle([x0, y0, x1, y1], radius=16, fill=CHIP_BG)
        draw.text((x0 + 32, y0 + 16), label, font=rf, fill=CHIP_FG)

    # заголовок
    title_y = 340 if a.rubric else 300
    fnt, lines = fit_title(a.title, draw, W - 260, H - title_y - 260)
    lh = int(fnt.size * 1.18)
    for i, line in enumerate(lines):
        draw.text((110, title_y + i * lh), line, font=fnt, fill=WHITE)

    # акцентная черта под заголовком
    y_rule = title_y + len(lines) * lh + 44
    draw.rectangle([110, y_rule, 110 + 220, y_rule + 8], fill=ACCENT)

    # футер
    foot = font("seguisb.ttf", 40)
    draw.text((110, H - 150), a.footer, font=foot, fill=MUTED)
    addr = font("segoeuib.ttf", 44)
    addr_text = "max.ru/channel_na100"
    aw = draw.textlength(addr_text, font=addr)
    draw.text((W - 110 - aw, H - 152), addr_text, font=addr, fill=ACCENT)

    out = Path(a.out)
    out.parent.mkdir(parents=True, exist_ok=True)
    img.save(out, "PNG")
    print(f"ok {out} {W}x{H}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
