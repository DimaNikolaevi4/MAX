# -*- coding: utf-8 -*-
"""Забор свежих новостей по теме «льготы и выплаты» из открытых RSS.

Использование:
  py roles/blogger/channels/na100/tools/fetch_news.py [--days 3] [--full]

Фиды (проверены 20.12.2026): lenta.ru/rss/news, mintrud.gov.ru/news/rss/official,
garant.ru/rss/news/, consultant.ru/law/rss/. Ключевые слова — по теме канала.
Печатает заголовок, дату, ссылку; при --full — кусок текста статьи.
"""
import argparse
import html as H
import re
import ssl
import sys
import urllib.request
from datetime import datetime, timedelta, timezone

sys.stdout.reconfigure(encoding="utf-8", errors="replace")

FEEDS = {
    "lenta": "https://lenta.ru/rss/news",
    "mintrud": "https://mintrud.gov.ru/news/rss/official",
    "garant": "https://www.garant.ru/rss/news/",
    "consultant": "https://www.consultant.ru/law/rss/",
    "rg": "https://rg.ru/rss/ekonomika",
}

KW = re.compile(
    r"(пенси|пособи|выплат|льгот|субсид|маткапит|ЕДВ|соцконтракт|МРОТ|инвалид|"
    r"вычет|индексац|многодет|детск|Госуслуг|оплат[аы] труда|зарплат|капремонт|"
    r"жиль|жку|коммунал|уход за ребёнком|самозанят|больничн)", re.I)

BAD = re.compile(r"(Залужн|Украин|Медведев назвал|войн|спецопер)", re.I)
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0 Safari/537.36")
CTX = ssl.create_default_context()


def fetch(url, timeout=25):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, context=CTX, timeout=timeout) as r:
        return r.read().decode("utf-8", "replace")


def strip_tags(s):
    s = re.sub(r"<script[\s\S]*?</script>", " ", s)
    s = re.sub(r"<style[\s\S]*?</style>", " ", s)
    s = re.sub(r"<[^>]+>", " ", s)
    return re.sub(r"\s+", " ", H.unescape(s)).strip()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--days", type=int, default=4)
    ap.add_argument("--full", action="store_true")
    ap.add_argument("--feed", default=None)
    args = ap.parse_args()

    cutoff = datetime.now(timezone.utc) - timedelta(days=args.days)
    seen = set()
    for name, url in FEEDS.items():
        if args.feed and args.feed != name:
            continue
        try:
            raw = fetch(url)
        except Exception as e:  # noqa: BLE001
            print(f"== {name}: ОШИБКА {e}")
            continue
        items = re.findall(r"<item>([\s\S]*?)</item>", raw)
        print(f"== {name}: {len(items)} элементов")
        for it in items:
            t = re.search(r"<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?</title>", it, re.S)
            title = H.unescape(t.group(1)).strip() if t else ""
            if not KW.search(title) or BAD.search(title):
                continue
            d = re.search(r"<pubDate>(.*?)</pubDate>", it, re.S)
            when = None
            if d:
                try:
                    when = datetime.strptime(d.group(1).strip()[:16],
                                             "%a, %d %b %Y").replace(
                        tzinfo=timezone.utc)
                except ValueError:
                    when = None
            if when and when < cutoff:
                continue
            link_m = re.search(r"<link>(.*?)</link>", it, re.S)
            link = link_m.group(1).strip() if link_m else ""
            if link in seen:
                continue
            seen.add(link)
            print(f"\n### {name} | {d.group(1)[:16] if d else '?'} | {title}")
            print(f"    {link}")
            if args.full and link:
                try:
                    page = fetch(link)
                    m = re.search(r"(news-text|article-text|story__text|"
                                  r"lenta__content)", page)
                    chunk = page[m.start():m.start() + 40000] if m else page
                    txt = strip_tags(chunk)
                    print("    " + txt[:1600])
                except Exception as e:  # noqa: BLE001
                    print(f"    (статья не открылась: {e})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
