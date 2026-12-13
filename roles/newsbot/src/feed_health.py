# feed_health.py — мониторинг здоровья фидов (circuit breaker)

from __future__ import annotations
import json
import os
import time

def record_fetch(name: str, ok: bool, items: int, health_path: str):
    health = {}
    if os.path.exists(health_path):
        try:
            with open(health_path, "r", encoding="utf-8") as f:
                health = json.load(f)
        except Exception:
            pass
    h = health.setdefault(name, {"ok": 0, "fail": 0, "last_ok": 0, "last_items": 0})
    if ok:
        h["ok"] += 1
        h["last_ok"] = time.time()
        h["last_items"] = items
    else:
        h["fail"] += 1
    try:
        with open(health_path, "w", encoding="utf-8") as f:
            json.dump(health, f, ensure_ascii=False, indent=1)
    except Exception:
        pass

def is_healthy(name: str, health_path: str, max_fails: int = 5) -> bool:
    try:
        if not os.path.exists(health_path):
            return True
        with open(health_path, "r", encoding="utf-8") as f:
            health = json.load(f)
        h = health.get(name, {})
        return h.get("fail", 0) < max_fails
    except Exception:
        return True
