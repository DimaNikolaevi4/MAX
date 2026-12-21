# -*- coding: utf-8 -*-
"""Служебный поиск ссылок на министерских страницах (одноразовый разбор)."""
import html as H
import re
import sys
import urllib.request

sys.stdout.reconfigure(encoding="utf-8", errors="replace")

url = sys.argv[1]
pat = sys.argv[2] if len(sys.argv) > 2 else r"."
raw = urllib.request.urlopen(
    urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"}),
    timeout=30).read().decode("utf-8", "replace")
rx = re.compile(pat, re.I)
for m in re.finditer(r'<a[^>]+href="([^"]+)"[^>]*>([\s\S]{5,200}?)</a>', raw):
    title = re.sub(r"\s+", " ", H.unescape(re.sub(r"<[^>]+>", "", m.group(2)))).strip()
    if rx.search(title):
        print(title, "|", m.group(1))
