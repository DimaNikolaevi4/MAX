# -*- coding: utf-8 -*-
"""Печатает абзацы (<p>) указанных статей — для сбора фактов в посты.

Использование:
  py roles/blogger/channels/na100/tools/fetch_article.py <url> [url...]
"""
import html as H
import re
import ssl
import sys
import urllib.request

sys.stdout.reconfigure(encoding="utf-8", errors="replace")
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0 Safari/537.36")
CTX = ssl.create_default_context()


def paragraphs(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, context=CTX, timeout=30) as r:
        page = r.read().decode("utf-8", "replace")
    page = re.sub(r"<script[\s\S]*?</script>", " ", page)
    page = re.sub(r"<style[\s\S]*?</style>", " ", page)
    out = []
    for m in re.finditer(r"<p[^>]*>([\s\S]*?)</p>", page):
        t = re.sub(r"<[^>]+>", " ", m.group(1))
        t = re.sub(r"\s+", " ", H.unescape(t)).strip()
        if len(t) > 40:
            out.append(t)
    return out


def main():
    for url in sys.argv[1:]:
        print("=" * 20, url)
        try:
            for p in paragraphs(url):
                print("—", p)
        except Exception as e:  # noqa: BLE001
            print("ошибка:", e)
        print()
    return 0


if __name__ == "__main__":
    sys.exit(main())
