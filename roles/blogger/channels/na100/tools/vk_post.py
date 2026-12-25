# -*- coding: utf-8 -*-
"""Публикация поста na100 в сообщество VK (только от имени сообщества).

Использование:
  py roles/blogger/channels/na100/tools/vk_post.py <post.md> [--at "2026-12-30 18:30"] [--dry-run]

Правила (заданы владельцем):
  * публикация ТОЛЬКО от имени сообщества: owner_id = -group_id, from_group = 1;
  * токен хранится в local/vk.json (не выводится и не коммитится);
  * без отдельной команды владельца посты не публикуются (dry-run по умолчанию
    рекомендуется: публикация только с явным --publish).

Конвейер: чтение markdown MAX -> конвертация в HTML-разметку VK ->
загрузка обложки (photos.getWallUploadServer -> saveWallPhoto) ->
wall.post с from_group=1 и опциональным publish_date (отложенная публикация).

Лимиты VK: wall.post не чаще 1 раза в секунду, суточный лимит зависит от
возраста сообщества; код 214 (FLOOD) и 9 (FLOOD) обрабатываются с паузой.
"""
import argparse
import json
import mimetypes
import re
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path

REPO = Path(r"E:\github\MAX")
VK = "https://api.vk.com/method/"
V = "5.199"
MSK = timezone(timedelta(hours=3))

sys.stdout.reconfigure(encoding="utf-8", errors="replace")


def api(method, **params):
    """GET-вызов VK API. Токен в лог не выводится."""
    params.setdefault("v", V)
    url = VK + method + "?" + urllib.parse.urlencode(params)
    ctx = ssl.create_default_context()
    req = urllib.request.Request(url, headers={"User-Agent": "na100-bot/1.0"})
    try:
        with urllib.request.urlopen(req, context=ctx, timeout=60) as r:
            data = json.loads(r.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"{method}: HTTP {e.code}") from e
    if "error" in data:
        err = data["error"]
        raise RuntimeError(f"{method}: error {err.get('error_code')}: {err.get('error_msg')}")
    return data["response"]


def split_front_matter(text):
    m = re.match(r"^---\n([\s\S]*?)\n---\n?([\s\S]*)$", text)
    if not m:
        return {}, text
    fm = {}
    for line in m.group(1).splitlines():
        if ":" in line:
            k, v = line.split(":", 1)
            fm[k.strip()] = v.strip()
    return fm, m.group(2).strip("\n")


def md_to_vk_html(body: str) -> str:
    """MAX-markdown -> HTML VK: **bold** -> <b>, [t](u) -> <a>, '>' убираем."""
    out = []
    for line in body.splitlines():
        s = line.rstrip()
        if s.startswith("> "):
            s = s[2:]
        s = re.sub(r"\*\*([^*]+)\*\*", r"<b>\1</b>", s)
        s = re.sub(r"\[([^\]]+)\]\(([^)]+)\)", r'<a href="\2">\1</a>', s)
        out.append(s)
    text = "\n".join(out)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def upload_cover(token: str, group_id: int, path: Path) -> str:
    """Загрузка фото на стену -> строка attachment 'photo<owner>_<id>'."""
    srv = api("photos.getWallUploadServer", group_id=group_id, access_token=token)
    upload_url = srv["upload_url"]
    boundary = "----vkcover" + uuid.uuid4().hex
    ctype = mimetypes.guess_type(path.name)[0] or "image/png"
    body = (f"--{boundary}\r\n"
            f'Content-Disposition: form-data; name="photo"; filename="{path.name}"\r\n'
            f"Content-Type: {ctype}\r\n\r\n").encode("utf-8")
    body += path.read_bytes() + f"\r\n--{boundary}--\r\n".encode("utf-8")
    req = urllib.request.Request(upload_url, data=body, method="POST")
    req.add_header("Content-Type", f"multipart/form-data; boundary={boundary}")
    ctx = ssl.create_default_context()
    try:
        with urllib.request.urlopen(req, context=ctx, timeout=120) as r:
            up = json.loads(r.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"upload: HTTP {e.code} {e.read()[:200]!r}") from e
    if "error" in up:
        raise RuntimeError(f"upload: {up['error']}")
    saved = api("photos.saveWallPhoto", group_id=group_id, access_token=token,
                photo=up["photo"], server=up["server"], hash=up["hash"])
    ph = saved[0]
    return f"photo{ph['owner_id']}_{ph['id']}"


def post(token: str, owner_id: int, message: str, attachments: str = "",
         publish_date: int | None = None) -> int:
    params = dict(access_token=token, owner_id=owner_id, from_group=1,
                  message=message, signed=0)
    if attachments:
        params["attachments"] = attachments
    if publish_date:
        params["publish_date"] = publish_date
    for attempt in range(3):
        try:
            resp = api("wall.post", **params)
            return int(resp["post_id"])
        except RuntimeError as e:
            if "214" in str(e) or "FLOOD" in str(e):
                wait = 60 * (attempt + 1)
                print(f"  FLOOD, жду {wait} c...")
                time.sleep(wait)
                continue
            raise
    raise RuntimeError("wall.post: лимит исчерпан")


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("post")
    ap.add_argument("--at", help='МСК "YYYY-MM-DD HH:MM" (publish_date)')
    ap.add_argument("--publish", action="store_true",
                    help="реальная публикация (без флага только dry-run)")
    ap.add_argument("--no-image", action="store_true")
    a = ap.parse_args()

    cfg = json.loads((REPO / "local" / "vk.json").read_text(encoding="utf-8"))
    # структура: {"na100": {"token": ..., "group_id": ...}, "ainow": {...}}
    ch = cfg["na100"]
    token, gid = ch["token"], int(ch["group_id"])
    owner = -gid

    path = Path(a.post)
    if not path.is_absolute():
        path = REPO / path
    fm, body = split_front_matter(path.read_text(encoding="utf-8"))
    html = md_to_vk_html(body)
    print(f"пост: {path.name}")
    print(f"символов (VK): {len(html)} (лимит 20000, запас {20000 - len(html)})")
    print(f"от имени сообщества: owner_id={owner}, from_group=1")

    publish = None
    if a.at:
        dt = datetime.strptime(a.at, "%Y-%m-%d %H:%M").replace(tzinfo=MSK)
        publish = int(dt.timestamp())
        print(f"отложенная публикация: {a.at} МСК")

    if not a.publish:
        print("DRY-RUN: публикации нет (для публикации --publish)")
        print("--- текст сообщения ---")
        print(html[:600] + ("..." if len(html) > 600 else ""))
        return 0

    att = ""
    img = fm.get("image_file")
    if img and not a.no_image:
        img_path = REPO / img
        if img_path.exists():
            att = upload_cover(token, gid, img_path)
            print(f"обложка загружена: {att}")
        else:
            print(f"ВНИМАНИЕ: нет файла {img}, публикую без обложки")

    pid = post(token, owner, html, att, publish)
    print(f"OK post_id={pid} https://vk.com/wall-{gid}_{pid}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
