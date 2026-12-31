# -*- coding: utf-8 -*-
"""Публикация клипа (вертикального видео) в канал MAX na100.

Использование:
  python roles/blogger/channels/na100/tools/clip_publish.py <пост.md> [--dry-run]

Файл поста (front matter + текст в формате core):
  channel: na100
  status: approved            — публикация только из approved
  video_file: <путь>          — mp4, до 250 МБ (обычно local/clips/<slug>/clip.mp4)

Что делает:
  * сверяет текст с единым движком формата (format_core, профиль core);
  * загружает видео (POST /uploads?type=video -> multipart) и отправляет
    сообщение с видео-вложением в канал;
  * GET-контроль: видео на месте, текст и CTA-ссылка совпадают;
  * дописывает во front matter message_id/url/published_at (защита от повтора).

Коды возврата: 0 — опубликовано, 1 — ошибка проверки/загрузки.
Транспорт — общий с publish_video.py (http/upload_media), CA: local/russian_ca_bundle.pem.
"""
import json
import sys
import time
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path

HERE = Path(__file__).resolve()
REPO = next(p for p in HERE.parents if (p / ".git").exists())
sys.path.insert(0, str(REPO / "shared"))
sys.path.insert(0, str(REPO / "roles" / "blogger" / "tools"))

import publish_video as pv  # noqa: E402  (общий транспорт MAX)
from shared import format_core  # noqa: E402

MSK = timezone(timedelta(hours=3))
sys.stdout.reconfigure(encoding="utf-8", errors="replace")


def now() -> str:
    return datetime.now(MSK).isoformat(timespec="seconds")


def main() -> int:
    args = sys.argv[1:]
    dry = "--dry-run" in args
    if dry:
        args.remove("--dry-run")
    if len(args) != 1:
        raise SystemExit("Использование: clip_publish.py <пост.md> [--dry-run]")

    post_path = Path(args[0])
    if not post_path.is_absolute():
        post_path = REPO / post_path

    fm, text = format_core.split_post(post_path.read_text(encoding="utf-8"))
    text = text.strip()

    if (fm.get("channel") or "").strip() != "na100":
        raise SystemExit(f"channel={fm.get('channel')!r}, ожидается na100")
    status = (fm.get("status") or "").strip().lower()
    if status == "published":
        raise SystemExit(f"{post_path.name}: уже опубликован (status: published)")
    if status != "approved":
        raise SystemExit(f"статус {status or 'не задан'!r}: публикация только из approved")

    tokens = json.loads((REPO / "local" / "tokens.json").read_text(encoding="utf-8"))
    entry = tokens.get("na100") or {}
    token, chat_id = entry.get("token"), entry.get("chat_id")
    if not (token and chat_id):
        raise SystemExit("в local/tokens.json нет token/chat_id для na100")

    video_value = fm.get("video_file")
    if not video_value:
        raise SystemExit("во front matter нет video_file")
    video_path = pv.resolve_path(video_value)
    if not video_path.exists():
        raise SystemExit(f"видео не найдено: {video_path}")
    if video_path.suffix.lower() not in pv.VIDEO_EXT:
        raise SystemExit(f"формат {video_path.suffix} не поддерживается")
    size_mb = video_path.stat().st_size / 1024**2
    if size_mb > 250:
        raise SystemExit(f"видео {size_mb:.1f} МБ > 250 МБ")

    # единый движок формата (профиль core канала na100)
    res = format_core.check_post(post_path, channel="na100", fm=fm, text=text,
                                 for_publish=True, check_spellcheck=False)
    for issue in res.issues:
        print(issue)
    if not res.ok:
        print("FAIL: формат не прошёл, в публикацию не идём")
        return 1

    print(f"пост: {post_path.name}")
    print(f"видео: {video_path} ({size_mb:.2f} МБ)")
    print(f"текст: {len(text)} символов")

    if dry:
        print("DRY-RUN: загрузка и отправка не выполнялись")
        return 0

    print("загрузка видео...")
    media_token = pv.upload_media(token, video_path, "video")
    attachments = [{"type": "video", "payload": {"token": media_token}}]
    print(f"  video: токен {media_token[:12]}...")

    payload = {
        "text": text,
        "format": "markdown",
        "notify": fm.get("notify", "true") != "false",
        "attachments": attachments,
    }
    body, code, mid, url, err = "", 0, "", "", ""
    for attempt, delay in enumerate([0] + pv.READY_DELAYS):
        if delay:
            time.sleep(delay)
            print(f"  медиа ещё обрабатывается, повтор через {delay} с")
        body, code = pv.http(f"/messages?chat_id={chat_id}", "POST", token=token,
                             data=json.dumps(payload, ensure_ascii=False).encode("utf-8"),
                             headers={"Content-Type": "application/json"})
        try:
            obj = json.loads(body)
        except json.JSONDecodeError:
            err = f"HTTP {code}: {body[:200]}"
            continue
        if obj.get("code"):
            err = f"{obj.get('code')}: {obj.get('message')}"
            if "attachment.not.ready" in err:
                continue
            break
        msg = obj.get("message") or {}
        mid = (msg.get("body") or {}).get("mid") or ""
        url = msg.get("url") or ""
        err = ""
        break

    if not mid:
        print(f"FAIL: отправка не удалась: {err}")
        return 1

    # GET-контроль. MAX отдаёт рендер (без markdown), поэтому сравниваем
    # нормализованные тексты: снимаем **, ссылки, цитаты и схлопываем переводы.
    got_body, got_code = pv.http(f"/messages/{mid}", "GET", token=token)
    try:
        got = json.loads(got_body)
    except json.JSONDecodeError:
        print(f"FAIL: GET /messages/{mid} не JSON, HTTP {got_code}")
        return 1
    b = got.get("body") or {}
    got_text = b.get("text") or ""
    atts = b.get("attachments") or []
    types = [a.get("type") for a in atts]

    def norm(s: str) -> str:
        import re
        s = re.sub(r"\[([^\]]*)\]\([^)]*\)", r"\1", s)   # [текст](url) -> текст
        s = s.replace("**", "").replace("`", "")
        s = re.sub(r"(?m)^>\s?", "", s)                  # маркер цитаты
        s = re.sub(r"\n+", "\n", s)                      # схлопываем переводы
        return s.strip()

    checks = {
        "видео на месте": "video" in types,
        "текст совпадает": norm(got_text) == norm(text),
        "CTA-ссылка в разметке": any(
            m.get("type") == "link" and m.get("url") == "https://max.ru/channel_na100"
            for m in (b.get("markup") or [])),
    }
    for k, v in checks.items():
        print(f"{'PASS' if v else 'FAIL'}: {k}")

    fm_out = {
        "status": "published",
        "published_at": now(),
        "message_id": mid,
        "channel_id": str(chat_id),
    }
    if url:
        fm_out["url"] = url
    fm.update(fm_out)
    post_path.write_text(
        fm.render() + ("\n" if not text.startswith("\n") else "") + text,
        encoding="utf-8", newline="\n")

    if not all(checks.values()):
        print(f"FAIL: контроль не пройден, mid={mid} (пост опубликован)")
        return 1
    print(f"OK: {post_path.name} -> {url or mid}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
