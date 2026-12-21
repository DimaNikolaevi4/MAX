# -*- coding: utf-8 -*-
"""Установка иконки канала na100 через PATCH /chats/{chatId}.

Использование:
  py roles/blogger/channels/na100/tools/set_icon.py <png-файл>

Что делает: загружает картинку (POST /uploads?type=image), передаёт токен
в поле icon и контролирует результат GET /chats. Иконка квадратная 512×512.
"""
import json
import ssl
import sys
import urllib.error
import urllib.request
import uuid
from pathlib import Path

REPO = Path(r"E:\github\MAX")
API = "https://platform-api2.max.ru"
CA = REPO / "local" / "russian_ca_bundle.pem"

sys.stdout.reconfigure(encoding="utf-8", errors="replace")


def call(token, method, url, data=None, headers=None):
    if not url.startswith("http"):
        url = API + url
    req = urllib.request.Request(url, data=data, method=method)
    req.add_header("Authorization", token)
    for k, v in (headers or {}).items():
        req.add_header(k, v)
    ctx = ssl.create_default_context()
    if CA.exists():
        ctx.load_verify_locations(cafile=str(CA))
    try:
        with urllib.request.urlopen(req, context=ctx, timeout=120) as r:
            return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def main() -> int:
    path = Path(sys.argv[1])
    if not path.is_absolute():
        path = REPO / path
    tok = json.loads((REPO / "local" / "tokens.json").read_text(encoding="utf-8"))["na100"]
    token, chat_id = tok["token"], tok["chat_id"]

    code, resp = call(token, "POST", "/uploads?type=image", b"{}",
                      {"Content-Type": "application/json"})
    if code != 200:
        print(f"uploads: {code} {resp[:200]}")
        return 1
    head = json.loads(resp)
    up_url = head.get("url")
    media_token = head.get("token")

    boundary = "----mxicon" + uuid.uuid4().hex
    body = (f"--{boundary}\r\n"
            f'Content-Disposition: form-data; name="data"; filename="{path.name}"\r\n'
            "Content-Type: image/png\r\n\r\n").encode("utf-8")
    body += path.read_bytes() + f"\r\n--{boundary}--\r\n".encode("utf-8")
    code, resp = call(token, "POST", up_url, body,
                      {"Content-Type": f"multipart/form-data; boundary={boundary}"})
    if code != 200:
        print(f"upload file: {code} {resp[:200]}")
        return 1
    try:
        done = json.loads(resp)
    except json.JSONDecodeError:
        done = {}
    media_token = media_token or (done.get("photos", {}).get("0", {}) or {}).get("token")
    if not media_token:
        print(f"нет токена вложения: {resp[:200]}")
        return 1

    payload = json.dumps({"icon": {"token": media_token}}, ensure_ascii=False).encode("utf-8")
    code, resp = call(token, "PATCH", f"/chats/{chat_id}", payload,
                      {"Content-Type": "application/json"})
    print(f"PATCH icon (token): {code} {resp[:200]}")
    if code != 200:
        # запасной вариант: внешний URL, если API не принимает токен
        photo_url = (done.get("photos", {}).get("0", {}) or {}).get("url")
        if not photo_url:
            print("нет URL картинки в ответе загрузки")
            return 1
        payload = json.dumps({"icon": {"url": photo_url}}, ensure_ascii=False).encode("utf-8")
        code, resp = call(token, "PATCH", f"/chats/{chat_id}", payload,
                          {"Content-Type": "application/json"})
        print(f"PATCH icon (url): {code} {resp[:200]}")
        if code != 200:
            return 1

    code, resp = call(token, "GET", f"/chats/{chat_id}")
    data = json.loads(resp)
    print("icon.url:", (data.get("icon") or {}).get("url", "?")[:120])
    return 0


if __name__ == "__main__":
    sys.exit(main())
