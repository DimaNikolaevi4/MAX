# Сбор новостей по темам: RSS -> скоринг по весам -> дедуп -> фильтр
# (Совместимо со старым API collect/assemble, добавлены продвинутый скоринг и здоровья фидов).
from __future__ import annotations

import datetime
import html
import re
import ssl
import unicodedata
import urllib.request
import xml.etree.ElementTree as ET
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
from feeds_config import FEEDS, KEYWORDS, NEGATIVE_KEYWORDS, SCORE_THRESHOLD, DEDUP_FILE, FEED_HEALTH_FILE
from dedup import load_seen, is_new, prune_seen, save_seen
from feed_health import record_fetch, is_healthy

# Обратная совместимость со старым форматом FEEDS (словарь url)
LEGACY_FEEDS = {k: v["url"] if isinstance(v, dict) else v for k, v in FEEDS.items()}

SYNONYMS = {
    "ии": ["ии", "искусственн", "нейросет", "llm", "gpt", "машинн", "ai "],
    "нейросети": ["нейросет", "нейрон", "llm", "gpt", "ии", "искусственн"],
    "айти": ["it-", "айти", "разработчик", "программист", " стартап"],
}

def _normalize(text: str) -> str:
    text = unicodedata.normalize("NFKC", html.unescape(text or ""))
    return text.replace("\u00a0", " ")

def strip_html(fragment: str) -> str:
    text = re.sub(r"<[^>]+>", " ", fragment or "")
    text = re.sub(r"\s+", " ", _normalize(text)).strip()
    return text

def fetch_feed(url: str) -> list[dict]:
    req = urllib.request.Request(url, headers={"User-Agent": "ainow-newsbot/1.0"})
    with urllib.request.urlopen(req, context=ssl.create_default_context(), timeout=25) as resp:
        xml = resp.read()
    root = ET.fromstring(xml)
    items = []
    for elem in root.iter():
        tag = elem.tag.rsplit("}", 1)[-1]
        if tag not in ("item", "entry"):
            continue
        title = link = description = pub = ""
        for child in elem:
            ctag = child.tag.rsplit("}", 1)[-1]
            if ctag == "title":
                title = _normalize(child.text or "")
            elif ctag == "link":
                # Atom ленты (OpenNet/Habr) часто хранят ссылку в атрибуте href
                link = (child.get("href") or child.text or "").strip()
            elif ctag in ("description", "summary"):
                description = strip_html(child.text or "")
            elif ctag in ("pubDate", "updated", "date"):
                pub = (child.text or "").strip()
        if title and link:
            items.append({"title": title, "link": link, "description": description, "pub": pub})
    return items

def score_entry(title: str, summary: str) -> float:
    text = f"{title} {summary}".lower()
    score = sum(w for w, kws in KEYWORDS.items() for kw in kws if kw in text)
    score += sum(w for w, kws in NEGATIVE_KEYWORDS.items() for kw in kws if kw in text)
    return score

def collect(user: dict, max_items: int = 4) -> list[dict]:
    """Продвинутый сбор с весами источников, скорингом и постоянным дедупом."""
    seen = load_seen(str(Path(__file__).resolve().parent.parent / DEDUP_FILE))
    prune_seen(seen)
    health_path = str(Path(__file__).resolve().parent.parent / FEED_HEALTH_FILE)

    candidates: list[dict] = []
    for name, cfg in FEEDS.items():
        url = cfg["url"] if isinstance(cfg, dict) else cfg
        weight = cfg.get("weight", 1.0) if isinstance(cfg, dict) else 1.0

        if not is_healthy(name, health_path):
            continue

        try:
            items_list = fetch_feed(url)
            record_fetch(name, True, len(items_list), health_path)
        except Exception:
            record_fetch(name, False, 0, health_path)
            continue

        for item in items_list:
            if not is_new(item["link"], item["title"], seen):
                continue
            
            # Считаем вес по ключевым словам
            s = score_entry(item["title"], item["description"])
            s *= weight

            # Если порог пройден или в user запрошены конкретные темы — берём
            if s >= SCORE_THRESHOLD or not KEYWORDS:
                item["source"] = name
                item["score"] = round(s, 2)
                candidates.append(item)

    candidates.sort(key=lambda x: -x.get("score", 0))
    save_seen(seen, str(Path(__file__).resolve().parent.parent / DEDUP_FILE))

    chosen = []
    seen_titles = set()
    for item in candidates:
        if item["title"] in seen_titles:
            continue
        seen_titles.add(item["title"])
        chosen.append(item)
        if len(chosen) >= max_items:
            break
    return chosen

def block_text(item: dict) -> str:
    note = item.get("description") or ""
    if len(note) > 160:
        note = note[:157].rstrip() + "…"
    lines = [f"**{item['title']}**"]
    if note:
        lines.append(note)
    lines.append(f"[читать]({item['link']})")
    return "\n".join(lines)

def assemble(items: list[dict], user: dict) -> str:
    now = datetime.datetime.now()
    themes_label = ", ".join(user.get("themes") or ["ИИ и технологии"])
    header = f"**Новости** · {themes_label} · {now:%d.%m %H:%M}\n"
    blocks = [f"▪️ {block_text(i)}" for i in items]
    text = header + "\n\n" + "\n\n".join(blocks)
    if len(text) > 4000:
        while len(text) > 4000 and items:
            longest = max(range(len(items)), key=lambda k: len(items[k].get("description") or ""))
            items[longest]["description"] = ""
            blocks = [f"▪️ {block_text(i)}" for i in items]
            text = header + "\n\n" + "\n\n".join(blocks)
        if len(text) > 4000:
            blocks = blocks[: max(1, len(blocks) - 1)]
            text = header + "\n\n" + "\n\n".join(blocks)
    return text
