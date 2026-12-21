# -*- coding: utf-8 -*-
"""Иконка канала na100 (512×512) для каталога MAX.

Использование:
  py roles/blogger/channels/na100/tools/make_icon.py --out local/digest/icon-na100.png

Дизайн: тёмно-синий градиент, золотой знак рубля, тонкая брендовая строка
внизу. Читается в маленьком размере в каталоге каналов.
"""
import argparse
import sys
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

W = H = 512
FONT_DIR = Path(r"C:\Windows\Fonts")

NAVY_TOP = (11, 26, 48)
NAVY_BOTTOM = (17, 58, 74)
ACCENT = (255, 196, 60)
WHITE = (245, 247, 250)


def font(name: str, size: int):
    path = FONT_DIR / name
    if not path.exists():
        path = FONT_DIR / "segoeuib.ttf"
    return ImageFont.truetype(str(path), size)


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--out", required=True)
    a = ap.parse_args()

    img = Image.new("RGB", (W, H), NAVY_TOP)
    draw = ImageDraw.Draw(img)
    for y in range(H):
        t = y / H
        col = tuple(int(u + (v - u) * t) for u, v in zip(NAVY_TOP, NAVY_BOTTOM))
        draw.line([(0, y), (W, y)], fill=col)

    # верхняя акцентная полоса
    draw.rectangle([0, 0, W, 18], fill=ACCENT)

    # круг со знаком рубля
    cx, cy, r = W // 2, 226, 132
    draw.ellipse([cx - r, cy - r, cx + r, cy + r], fill=ACCENT)
    rub = font("segoeuib.ttf", 190)
    sym = "₽"
    w = draw.textlength(sym, font=rub)
    draw.text((cx - w / 2, cy - rub.size * 0.68), sym, font=rub, fill=NAVY_TOP)

    # брендовая строка
    brand = font("segoeuib.ttf", 46)
    label = "СВОЁ ПОЛОЖЕНО"
    w = draw.textlength(label, font=brand)
    draw.text(((W - w) / 2, 400), label, font=brand, fill=WHITE)

    sub = font("seguisb.ttf", 26)
    label2 = "льготы · выплаты · пособия"
    w = draw.textlength(label2, font=sub)
    draw.text(((W - w) / 2, 458), label2, font=sub, fill=(168, 186, 200))

    out = Path(a.out)
    out.parent.mkdir(parents=True, exist_ok=True)
    img.save(out, "PNG")
    print(f"ok {out} {W}x{H}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
