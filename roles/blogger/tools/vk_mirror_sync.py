# -*- coding: utf-8 -*-
"""Автопилот VK-зеркала ainow: свежие посты + старые по одному в день.

    py roles/blogger/tools/vk_mirror_sync.py --fresh [--dry]
    py roles/blogger/tools/vk_mirror_sync.py --backfill [--dry]

Источник — опубликованные сообщения канала MAX (GET /messages), как в
tg_mirror_lib.php; поэтому локальный репозиторий и его git-состояние не важны.
Публикация — только ТЕКСТ (без обложек): ключ сообщества VK умеет wall.post
текстом, а загрузка фото ему недоступна (см. docs/methodology/vk-mirror.md).

Состояние — local/vk-mirror-state.json (общее с vk_mirror.py):
  mirrors[mid] = {vk_post_id, vk_owner_id, vk_url, mode, source_hash, published_at}
  skipped[mid] = {reason, at}
"""
from __future__ import annotations

import argparse
import hashlib
import html
import json
import re
import sys
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

REPO = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(REPO))
sys.path.insert(0, str(Path(__file__).resolve().parent))

import vk_mirror as vm  # noqa: E402
from shared import vk_format as vf  # noqa: E402
from shared.forbidden_orgs import assert_no_forbidden_orgs  # noqa: E402

MSK = timezone(timedelta(hours=3))
LOG_PATH = REPO / "local" / "vk-mirror-sync.log"
DEFAULT_CTA_PHRASE = "про ИИ-инструменты и агентов для работы"
CTA_LINE_RE = re.compile(r"^\s*Подписывайтесь на\b.*$", re.I)
PHRASE_RE = re.compile(r"[—–-]\s*(.+?)\s*$")


class SkipPost(Exception):
    """Пост нельзя/не нужно публиковать (фиксируем в skipped)."""


def log(line: str) -> None:
    stamp = datetime.now(MSK).isoformat(timespec="seconds")
    text = f"[{stamp}] {line}"
    print(text, flush=True)
    try:
        LOG_PATH.parent.mkdir(parents=True, exist_ok=True)
        with LOG_PATH.open("a", encoding="utf-8") as fh:
            fh.write(text + "\n")
    except OSError:
        pass


def iso_now() -> str:
    return datetime.now(MSK).isoformat(timespec="seconds")


def parse_dt_ms(value: str | None) -> int:
    s = (value or "").strip().strip('"').strip("'")
    if not s:
        return 0
    try:
        dt = datetime.fromisoformat(s.replace("Z", "+00:00"))
    except ValueError:
        return 0
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=MSK)
    return int(dt.timestamp() * 1000)


def load_state(cfg: dict) -> dict:
    state = vm.load_state(cfg)
    if not isinstance(state.get("mirrors"), dict):
        state["mirrors"] = {}
    if not isinstance(state.get("skipped"), dict):
        state["skipped"] = {}
    return state


def save_state(cfg: dict, state: dict) -> None:
    vm.save_state(cfg, state)


def fetch_max_messages(channel: str) -> list[dict]:
    tokens_path = REPO / "local" / "tokens.json"
    if not tokens_path.exists():
        raise vm.ToolError("нет local/tokens.json — нечего читать из MAX")
    tokens = json.loads(tokens_path.read_text(encoding="utf-8"))
    rec = tokens.get(channel) or {}
    token = str(rec.get("token") or "").strip()
    chat_id = rec.get("chat_id")
    if not token or not chat_id:
        raise vm.ToolError(f"в local/tokens.json нет token/chat_id для {channel!r}")
    found: dict[str, dict] = {}
    from_ts: int | None = None
    for _page in range(20):
        params = {"chat_id": chat_id, "count": 100}
        if from_ts is not None:
            params["from"] = from_ts
        url = "https://platform-api2.max.ru/messages?" + urllib.parse.urlencode(params)
        req = urllib.request.Request(url, headers={
            "Authorization": token,
            "User-Agent": "curl/8.13.0",
        })
        with urllib.request.urlopen(req, context=vm._ssl_ctx(), timeout=60) as resp:
            data = json.loads(resp.read().decode("utf-8", errors="replace"))
        chunk = data.get("messages") or []
        if not chunk:
            break
        for m in chunk:
            body = m.get("body") or {}
            mid = str(body.get("mid") or "")
            ts = int(m.get("timestamp") or 0)
            if not mid or ts <= 0 or mid in found:
                continue
            found[mid] = {
                "mid": mid,
                "ts": ts,
                "text": str(body.get("text") or ""),
            }
        if len(chunk) < 100:
            break
        oldest = min(int(m.get("timestamp") or 0) for m in chunk if int(m.get("timestamp") or 0) > 0)
        if oldest <= 0:
            break
        from_ts = oldest - 1
    return sorted(found.values(), key=lambda x: x["ts"])


def build_vk_text(entry: dict, raw_text: str) -> tuple[str, str]:
    """MAX plain text -> VK HTML с CTA из двух ссылок. Возвращает (html, phrase)."""
    raw = (raw_text or "").replace("\r\n", "\n").replace("\r", "\n").strip("\n")
    if not raw.strip():
        raise SkipPost("пустой текст MAX")
    try:
        assert_no_forbidden_orgs(raw)
    except SystemExit as exc:
        raise SkipPost(str(exc)) from exc

    lines = raw.split("\n")
    kept: list[str] = []
    phrase = ""
    for line in lines:
        if CTA_LINE_RE.match(line):
            m = PHRASE_RE.search(line)
            if m:
                phrase = m.group(1).strip()
            continue
        kept.append(line)
    body = "\n".join(kept).strip("\n")
    body = re.sub(r"\n{3,}", "\n\n", body)
    if not body.strip():
        raise SkipPost("после удаления CTA не осталось текста")

    phrase = phrase or str(entry.get("cta_phrase") or DEFAULT_CTA_PHRASE)
    vk_url = str(entry.get("community_url") or "").strip()
    max_url = str(entry.get("max_url") or "").strip()
    vk_label = str(entry.get("cta_label_vk") or "").strip()
    max_label = str(entry.get("cta_label_max") or "").strip()
    if not vk_url.startswith(("https://vk.ru/", "https://vk.com/")) or "<" in vk_url:
        raise SkipPost("не заполнен community_url VK")
    if not max_url or not vk_label or not max_label:
        raise SkipPost("не заполнены метки/URL CTA в vk-mirror.json")

    # VK wall.post текстом не разбирает HTML-теги (проверено 24.12.2026: <b>/<a>
    # остаются в записи буквально), поэтому CTA — обычная строка с двумя URL;
    # VK сам делает URL кликабельными.
    cta = f"Подписывайтесь на {vk_label}: {vk_url} и на {max_label}: {max_url} — {phrase}"
    text = body.rstrip() + "\n\n" + cta
    errors = vf.validate_vk_html(text)
    if errors:
        raise SkipPost("VK-текст: " + "; ".join(errors))
    return text, phrase


def publish_text(cfg: dict, channel: str, entry: dict, item: dict, text: str,
                 kind: str, state: dict) -> dict:
    token = vm.load_token(cfg, channel)
    gid = int(entry.get("group_id") or 0)
    if gid <= 0:
        raise vm.ToolError(f"не заполнен group_id для {channel}")
    api_version = str(cfg.get("api_version") or "5.199")
    guid = hashlib.sha256(f"vk-mirror:{channel}:{item['mid']}".encode("utf-8")).hexdigest()[:32]
    post_id = vm.wall_post(token, gid, api_version, text, "", guid)
    now = iso_now()
    vk_url = f"https://vk.ru/wall-{gid}_{post_id}"
    state["mirrors"][item["mid"]] = {
        "vk_post_id": post_id,
        "vk_owner_id": -gid,
        "vk_url": vk_url,
        "source_url": "",
        "published_at": now,
        "mode": kind,
        "hash": hashlib.sha256(text.encode("utf-8")).hexdigest()[:16],
        "media": False,
    }
    state.get("skipped", {}).pop(item["mid"], None)
    save_state(cfg, state)
    return {"post_id": post_id, "vk_url": vk_url}


def _iter_enabled(cfg: dict):
    for slug, entry in (cfg.get("channels") or {}).items():
        if isinstance(entry, dict) and entry.get("enabled"):
            yield slug, entry


def run_fresh(cfg: dict, state: dict, dry: bool) -> int:
    rc = 0
    for channel, entry in _iter_enabled(cfg):
        since_ms = parse_dt_ms(entry.get("since"))
        try:
            messages = fetch_max_messages(channel)
        except Exception as exc:  # noqa: BLE001
            log(f"FRESH {channel} FAIL MAX: {exc}")
            rc = 1
            continue
        pending = []
        for m in messages:
            mid = m["mid"]
            if mid in state["mirrors"] or mid in state.get("skipped", {}):
                continue
            if since_ms and m["ts"] < since_ms:
                continue
            pending.append(m)
        if not pending:
            log(f"FRESH {channel}: новых постов нет (всего в MAX {len(messages)})")
            continue
        for m in pending:
            try:
                html_text, phrase = build_vk_text(entry, m["text"])
            except SkipPost as exc:
                state.setdefault("skipped", {})[m["mid"]] = {
                    "reason": str(exc), "at": iso_now(), "kind": "fresh",
                }
                save_state(cfg, state)
                log(f"FRESH {channel} SKIP mid={m['mid']} reason={str(exc)[:160]}")
                continue
            if dry:
                log(f"FRESH {channel} DRY mid={m['mid']} chars={len(html_text)} cta_phrase={ascii(phrase)[:80]}")
                continue
            try:
                res = publish_text(cfg, channel, entry, m, html_text, "fresh", state)
                log(f"FRESH {channel} OK mid={m['mid']} vk_url={res['vk_url']} chars={len(html_text)}")
            except Exception as exc:  # noqa: BLE001
                log(f"FRESH {channel} FAIL mid={m['mid']}: {exc}")
                rc = 1
                break
    return rc


def run_backfill(cfg: dict, state: dict, dry: bool) -> int:
    rc = 0
    for channel, entry in _iter_enabled(cfg):
        since_ms = parse_dt_ms(entry.get("since"))
        try:
            messages = fetch_max_messages(channel)
        except Exception as exc:  # noqa: BLE001
            log(f"BACKFILL {channel} FAIL MAX: {exc}")
            rc = 1
            continue
        candidates = [
            m for m in messages
            if m["mid"] not in state["mirrors"]
            and m["mid"] not in state.get("skipped", {})
            and (not since_ms or m["ts"] < since_ms)
        ]
        candidates.sort(key=lambda x: x["ts"])
        if not candidates:
            log(f"BACKFILL {channel}: кандидатов нет (всего в MAX {len(messages)})")
            continue
        published = False
        for attempt, m in enumerate(candidates[:5], start=1):
            try:
                html_text, phrase = build_vk_text(entry, m["text"])
            except SkipPost as exc:
                state.setdefault("skipped", {})[m["mid"]] = {
                    "reason": str(exc), "at": iso_now(), "kind": "backfill",
                }
                save_state(cfg, state)
                log(f"BACKFILL {channel} SKIP mid={m['mid']} reason={str(exc)[:160]}")
                continue
            if dry:
                log(
                    f"BACKFILL {channel} DRY attempt={attempt} mid={m['mid']} "
                    f"ts={m['ts']} chars={len(html_text)} cta_phrase={ascii(phrase)[:80]}"
                )
                published = True
                break
            try:
                res = publish_text(cfg, channel, entry, m, html_text, "backfill", state)
                log(f"BACKFILL {channel} OK mid={m['mid']} vk_url={res['vk_url']} chars={len(html_text)}")
                published = True
                break
            except Exception as exc:  # noqa: BLE001
                log(f"BACKFILL {channel} FAIL mid={m['mid']}: {exc}")
                rc = 1
                break
        if not published and rc == 0:
            log(f"BACKFILL {channel}: подходящих кандидатов не осталось")
    return rc


def main(argv: list[str] | None = None) -> int:
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(encoding="utf-8", errors="replace")
        except Exception:  # noqa: BLE001
            pass
    ap = argparse.ArgumentParser(description="VK-зеркало ainow: свежие посты / бэкафилл старых")
    g = ap.add_mutually_exclusive_group(required=True)
    g.add_argument("--fresh", action="store_true", help="зеркалировать новые посты (с since)")
    g.add_argument("--backfill", action="store_true", help="зеркалировать один старый пост")
    ap.add_argument("--dry", action="store_true", help="только показать, ничего не публиковать")
    args = ap.parse_args(argv)
    try:
        cfg = vm.load_config()
        state = load_state(cfg)
        if args.fresh:
            return run_fresh(cfg, state, args.dry)
        return run_backfill(cfg, state, args.dry)
    except (vm.ToolError, vf.VkFormatError) as exc:
        log(f"ERROR: {exc}")
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
