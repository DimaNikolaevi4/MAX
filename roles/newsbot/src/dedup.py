# dedup.py — слияние дублей между лентами и постоянный кеш

from __future__ import annotations
import json
import os
import re
import hashlib
import time
from urllib.parse import urlparse, urlunparse, unquote

def normalize_url(url: str) -> str:
    """Приводим URL к канонической форме: без UTM, якорей, слэшей, регистра хоста."""
    if not url:
        return ""
    url = unquote(url).strip().lower()
    parsed = urlparse(url)
    clean = urlunparse((parsed.scheme or "https", parsed.netloc.replace("www.", ""),
                        parsed.path.rstrip("/"), "", "", ""))
    clean = re.sub(r"[?&](utm_\w+|yclid|gclid|from)=\w+", "", clean)
    clean = re.sub(r"/\d{6,}/", "/{id}/", clean)
    return clean

def title_fingerprint(title: str) -> str:
    """Фингерпринт заголовка: ловит случаи, когда URL разные, а текст тот же."""
    words = re.findall(r"[а-яёa-z]{4,}", title.lower())
    key = " ".join(sorted(set(words), key=len, reverse=True)[:6])
    return hashlib.md5(key.encode()).hexdigest()

def load_seen(path: str) -> dict:
    if os.path.exists(path):
        try:
            with open(path, "r", encoding="utf-8") as f:
                return json.load(f)
        except Exception:
            pass
    return {"urls": {}, "fp": {}}

def is_new(entry_url: str, entry_title: str, seen: dict, ttl_days: int = 7) -> bool:
    u_hash = hashlib.md5(normalize_url(entry_url).encode()).hexdigest()
    fp = title_fingerprint(entry_title)
    now = time.time()
    if u_hash in seen["urls"] or fp in seen["fp"]:
        return False
    seen["urls"][u_hash] = now
    seen["fp"][fp] = now
    return True

def prune_seen(seen: dict, ttl_days: int = 7):
    cutoff = time.time() - ttl_days * 86400
    seen["urls"] = {k: v for k, v in seen["urls"].items() if v > cutoff}
    seen["fp"]   = {k: v for k, v in seen["fp"].items() if v > cutoff}

def save_seen(seen: dict, path: str):
    try:
        with open(path, "w", encoding="utf-8") as f:
            json.dump(seen, f, ensure_ascii=False, indent=1)
    except Exception:
        pass
