#!/usr/bin/env python3
"""
Сверка зеркала roles/blogger/hosting/ с боевыми файлами /0s3/blogger-cron/.

Правило проекта: локальные копии должны быть побайтно равны боевым (кроме
файлов из DRAFTS, например noon_prepare.php, который помечен как черновик).

Запуск:
    py roles/blogger/hosting/sync_check.py

Креды FTP берутся из E:/github/cross-autoposting/local/ftp-creds.json
(вне репозитория, не коммитятся).
"""
import hashlib
import io
import json
import pathlib
import sys
import ftplib

HOST_DIR = "0s3/blogger-cron"
LOCAL_DIR = pathlib.Path(__file__).resolve().parent
CREDS = pathlib.Path("E:/github/cross-autoposting/local/ftp-creds.json")

# Файлы, которые сознательно отличаются от боевых (черновики/эксперименты).
DRAFTS = set()

# Локальные файлы, которых нет и не должно быть на хостинге.
LOCAL_ONLY = {"bot1_webhook_template.php", "tg-relay.php", "zabava_pool_web.php"}


def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()[:16]


def main() -> int:
    creds = json.loads(CREDS.read_text(encoding="utf-8"))
    ftp = ftplib.FTP(creds["host"], creds["login"], creds["password"])
    ftp.cwd(HOST_DIR)

    remote = sorted(n for n in ftp.nlst() if n.endswith(".php") and ".backup" not in n and ".broken" not in n)
    local = sorted(p.name for p in LOCAL_DIR.glob("*.php"))

    problems = 0
    for name in remote:
        buf = io.BytesIO()
        ftp.retrbinary("RETR " + name, buf.write)
        r = buf.getvalue()
        lp = LOCAL_DIR / name
        if not lp.exists():
            print(f"ONLY-HOSTING  {name}")
            problems += 1
            continue
        l = lp.read_bytes()
        if l == r:
            state = "DRAFT-SAME" if name in DRAFTS else "SAME"
        else:
            state = "DRAFT-DIFF" if name in DRAFTS else "DIFF"
            if name not in DRAFTS:
                problems += 1
        print(f"{state:12s} {name:32s} local={sha(l)} remote={sha(r)}")

    # Стилевой конфиг: источник — roles/blogger/config, копия — blogger-data.
    guard_local = LOCAL_DIR.parent / "config" / "style-guard.json"
    if guard_local.exists():
        buf = io.BytesIO()
        try:
            ftp.cwd("/0s3/blogger-data")
            ftp.retrbinary("RETR style-guard.json", buf.write)
            remote_guard = buf.getvalue()
            state = "SAME" if guard_local.read_bytes() == remote_guard else "DIFF"
            print(f"{state:12s} {'style-guard.json':32s} "
                  f"local={sha(guard_local.read_bytes())} remote={sha(remote_guard)}")
            if state == "DIFF":
                problems += 1
        except Exception as exc:
            print(f"GUARD-ERROR  style-guard.json: {exc}")
            problems += 1
    local = sorted(p.name for p in LOCAL_DIR.glob("*.php"))

    for name in local:
        if name not in remote:
            if name in LOCAL_ONLY:
                continue
            print(f"ONLY-LOCAL    {name}")
            problems += 1

    ftp.quit()
    print()
    print("OK: зеркало совпадает" if problems == 0 else f"ВНИМАНИЕ: расхождений {problems}")
    return 0 if problems == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
