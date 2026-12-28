# -*- coding: utf-8 -*-
"""Отложенная публикация поста канала na100 через POST /scheduled-messages.

Использование:
  py roles/blogger/channels/na100/tools/schedule_post.py <пост> --at "2026-12-22 08:30"
      [--dry-run] [--no-check]

Время --at указывается в МСК (европейское, без перевода). Что делает:
  * сверяет front matter и текст с единым движком формата (format_core);
  * загружает обложку image_file через POST /uploads и получает токен;
  * ставит сообщение в очередь MAX: POST /scheduled-messages?chat_id=...,
    заголовок Idempotency-key (UUID v4), format: markdown, notify: true;
  * дописывает во front matter поста поле scheduled_at (защита от повтора).

Коды возврата: 0 — поставлено в очередь, 1 — ошибка проверки/загрузки.
"""
import argparse
import json
import ssl
import sys
import urllib.error
import urllib.request
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path

REPO = Path(r"E:\github\MAX")
sys.path.insert(0, str(REPO / "shared"))
sys.path.insert(0, str(REPO / "roles" / "blogger" / "tools"))

import format_core  # noqa: E402

API = "https://platform-api2.max.ru"
MSK = timezone(timedelta(hours=3))
CA = REPO / "local" / "russian_ca_bundle.pem"
TOKENS = REPO / "local" / "tokens.json"
MIME = {".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg",
        ".gif": "image/gif", ".webp": "image/webp"}

sys.stdout.reconfigure(encoding="utf-8", errors="replace")


def ctx_build() -> ssl.SSLContext:
    ctx = ssl.create_default_context()
    if CA.exists():
        ctx.load_verify_locations(cafile=str(CA))
    return ctx


def call(token: str, method: str, url: str, data: bytes | None = None,
         headers: dict | None = None) -> tuple[int, str]:
    if not url.startswith("http"):
        url = API + url
    req = urllib.request.Request(url, data=data, method=method)
    req.add_header("Authorization", token)
    for k, v in (headers or {}).items():
        req.add_header(k, v)
    try:
        with urllib.request.urlopen(req, context=ctx_build(), timeout=180) as r:
            return r.status, r.read().decode("utf-8", errors="replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", errors="replace")


def upload_image(token: str, path: Path) -> str:
    """POST /uploads?type=image -> POST url (multipart) -> токен вложения."""
    code, resp = call(token, "POST", "/uploads?type=image", b"{}",
                      {"Content-Type": "application/json"})
    if code != 200:
        raise SystemExit(f"POST /uploads: {code} {resp[:200]}")
    head = json.loads(resp)
    up_url, media_token = head.get("url"), head.get("token")
    if not up_url:
        raise SystemExit(f"в /uploads нет url: {resp[:200]}")
    boundary = "----mxsched" + uuid.uuid4().hex
    mime = MIME.get(path.suffix.lower(), "application/octet-stream")
    body = (f"--{boundary}\r\n"
            f'Content-Disposition: form-data; name="data"; filename="{path.name}"\r\n'
            f"Content-Type: {mime}\r\n\r\n").encode("utf-8")
    body += path.read_bytes()
    body += f"\r\n--{boundary}--\r\n".encode("utf-8")
    code, resp = call(token, "POST", up_url, body,
                      {"Content-Type": f"multipart/form-data; boundary={boundary}"})
    if code != 200:
        raise SystemExit(f"загрузка файла: {code} {resp[:200]}")
    try:
        done = json.loads(resp)
    except json.JSONDecodeError:
        done = {}
    media_token = media_token or (done.get("photos", {}).get("0", {}) or {}).get("token")
    if not media_token:
        raise SystemExit(f"загрузка без токена: {resp[:200]}")
    return media_token


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("post", help="путь к .md посту")
    ap.add_argument("--at", required=True, help='МСК, например "2026-12-22 08:30"')
    ap.add_argument("--channel", default="na100")
    ap.add_argument("--dry-run", action="store_true", help="только проверка, без очереди")
    ap.add_argument("--no-check", action="store_true", help="пропустить check_post")
    a = ap.parse_args()

    post_path = Path(a.post)
    if not post_path.is_absolute():
        post_path = REPO / post_path
    fm, text = format_core.split_post(post_path.read_text(encoding="utf-8"))
    text = text.strip()

    tokens = json.loads(TOKENS.read_text(encoding="utf-8"))
    tok = tokens.get(a.channel, {}).get("token")
    chat_id = tokens.get(a.channel, {}).get("chat_id")
    if not (tok and chat_id):
        raise SystemExit(f"в local/tokens.json нет token/chat_id для {a.channel}")
    assert chat_id < 0, "канал должен иметь отрицательный chat_id"

    status = (fm.get("status") or "").strip().lower()
    if status == "published":
        raise SystemExit(f"{post_path.name}: уже опубликован (status: published)")
    if fm.get("scheduled_at"):
        raise SystemExit(f"{post_path.name}: уже отложен ({fm.get('scheduled_at')})")

    if not a.no_check:
        res = format_core.check_post(post_path, channel=a.channel, fm=fm, text=text,
                                     for_publish=True, check_spellcheck=False)
        for issue in res.issues:
            print(issue)
        if not res.ok:
            print("FAIL: формат не прошёл, в очередь не ставим")
            return 1

    when = datetime.strptime(a.at, "%Y-%m-%d %H:%M").replace(tzinfo=MSK)
    if when <= datetime.now(MSK):
        raise SystemExit(f"время {a.at} уже прошло (МСК)")
    epoch_ms = str(int(when.timestamp() * 1000))

    image_file = fm.get("image_file")
    attachments = []
    if image_file:
        img = REPO / image_file
        if not img.exists():
            raise SystemExit(f"обложка не найдена: {image_file}")
        attachments = [{"type": "image",
                        "payload": {"token": upload_image(tok, img)}}]

    payload = {"text": text, "format": "markdown", "notify": True,
               "scheduled_at": epoch_ms}
    if attachments:
        payload["attachments"] = attachments

    if a.dry_run:
        print(f"DRY-RUN: {post_path.name} -> {when:%Y-%m-%d %H:%M} МСК, "
              f"вложений: {len(attachments)}")
        return 0

    code, resp = call(tok, "POST", f"/scheduled-messages?chat_id={chat_id}",
                      json.dumps(payload, ensure_ascii=False).encode("utf-8"),
                      {"Content-Type": "application/json",
                       "Idempotency-key": str(uuid.uuid4())})
    if code != 200:
        print(f"ОШИБКА {code}: {resp[:400]}")
        return 1
    created = json.loads(resp)
    sched_id = (created.get("scheduled_message") or created).get("id") \
        if isinstance(created, dict) else None

    fm.set("scheduled_at", when.isoformat())
    body = "---\n" + "\n".join(fm.lines) + "\n---\n\n" + text + "\n"
    post_path.write_text(body, encoding="utf-8")
    print(f"OK {post_path.name} -> {when:%Y-%m-%d %H:%M} МСК (id={sched_id})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
