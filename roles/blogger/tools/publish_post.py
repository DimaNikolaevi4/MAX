# -*- coding: utf-8 -*-
"""Публикация поста в канал MAX (параметризовано по каналу).

Использование:
  python roles/blogger/tools/publish_post.py [--channel ainow] <post.md>

Транспорт (раздел 5 AGENTS.md, TLS-проблемы 06.11):
  $env:MAX_HTTP='python'                          # весь HTTP на stdlib urllib
  $env:MAX_CA_CERT=local/russian_ca_bundle.pem    # доверие += бандл Минцифры
  По умолчанию HTTP идёт через curl.exe (--cacert, если MAX_CA_CERT задан);
  schannel не принимает российскую цепочку iu.oneme.ru даже с --cacert,
  поэтому для загрузки обложки на Windows использовать MAX_HTTP=python.

Файл поста: front matter + тело (Markdown). Обязательные поля front matter:
  channel: <slug>            — должен совпадать с --channel (или папкой)
  image_file: <путь>         — карточка поста (относительно корня репозитория)
  video_file: <путь>         — видео вместо карточки (что-то одно: image_file
                               или video_file); видео и есть обложка поста
  video_source: <канал>:<mid> — откуда взять видео, если файла нет на этой
                               машине (скачивание с CDN по GET /messages/{mid})
  notify: true|false         — пуш-уведомление (по умолчанию true)
  status: approved           — черновики, hold, published и удалённые не идут
  format_core: 1             — НОВЫЕ посты ядра создаются с этим полем;
                               старые посты без поля живут в legacy-режиме
  cta_target: self|ainow     — адресат CTA (чередование в cta-history.json);
                               для каналов с tail_enabled: false не пишется
Поля, дописываемые после публикации: status: published, published_at,
message_id, channel_id, url, image.

Проверки перед POST делегированы shared/format_core.py (AGENTS.md §0):
длина, заголовок, воздух, CTA-цитата со ссылкой адресату, вопрос, реакции,
медиа (включая видео), вёрстка, перелинковка, запрещённые организации.
Параметры канала — roles/blogger/config/channels.json. Все неизвестные поля
front matter сохраняются при перезаписи архива.
После POST: GET-контроль (вложение, CTA, вопрос, ссылки) и запись архива.

Отчёт: local/publish-<канал>.txt (UTF-8, читать инструментом чтения файлов —
консоль в cp1251).
"""
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request
import ssl
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path

sys.path.insert(0, str(next(p for p in Path(__file__).resolve().parents if (p / ".git").exists())))
from shared.paths import REPO, CONFIG, ensure_publish_allowed  # noqa: E402
from shared import format_core  # noqa: E402
from shared.post_guard import assert_channel_chat_id  # noqa: E402
from shared.text_check import check_text, format_issue  # noqa: E402
from shared.readability import check_readability, format_issue as format_read_issue  # noqa: E402
from shared.lexicon import check_lexicon  # noqa: E402
API = "https://platform-api2.max.ru"
REPORT = []


def fail(message: str, channel: str = "common") -> None:
    """Записывает отчёт и отказывает в публикации."""
    REPORT.append("FAIL: " + message)
    (REPO / f"local/publish-{channel}.txt").write_text(
        "\n".join(REPORT), encoding="utf-8")
    raise SystemExit(message)


MIME = {".mp4": "video/mp4", ".mov": "video/quicktime",
        ".mkv": "video/x-matroska", ".webm": "video/webm"}
READY_DELAYS = (5, 10, 20, 30, 60)


def py_api(channel_token: str, method: str, url: str, payload: Path | None,
           form_file: Path | None, out: Path | None,
           mime: str = "image/png") -> str:
    """Запасной транспорт: stdlib urllib. Используется, когда TLS curl/schannel
    не принимает сертификат Минцифры (MAX_HTTP=python, см. README)."""
    if not url.startswith("http"):
        url = f"{API}{url}"
    if form_file:
        boundary = "----mxagent" + uuid.uuid4().hex
        body = (f"--{boundary}\r\n"
                f'Content-Disposition: form-data; name="data"; '
                f'filename="{form_file.name}"\r\n'
                f"Content-Type: {mime}\r\n\r\n").encode("utf-8")
        body += form_file.read_bytes()
        body += f"\r\n--{boundary}--\r\n".encode("utf-8")
        headers = {"Content-Type": f"multipart/form-data; boundary={boundary}"}
    elif payload:
        body = payload.read_bytes()
        headers = {"Content-Type": "application/json"}
    elif method in ("POST", "PUT", "PATCH"):
        # API ждёт тело: без Content-Length запрос к /uploads возвращает пустой ответ
        body, headers = b"{}", {"Content-Type": "application/json"}
    else:
        body, headers = None, {}
    req = urllib.request.Request(url, data=body, method=method)
    req.add_header("Authorization", channel_token)
    for k, v in headers.items():
        req.add_header(k, v)
    ctx = ssl.create_default_context()  # системное хранилище Windows
    ca = os.environ.get("MAX_CA_CERT")
    if ca:
        ctx.load_verify_locations(cafile=ca)
    https_handler = urllib.request.HTTPSHandler(context=ctx)
    opener = urllib.request.build_opener(https_handler)
    try:
        with opener.open(req, timeout=180) as r:
            resp = r.read().decode("utf-8", errors="replace")
    except urllib.error.HTTPError as e:
        resp = e.read().decode("utf-8", errors="replace")
    if out:
        Path(out).write_text(resp, encoding="utf-8")
    return resp


def api(channel_token: str, method: str, url: str, payload: Path | None = None,
        out: Path | None = None, form_file: Path | None = None,
        mime: str = "image/png") -> str:
    if os.environ.get("MAX_HTTP") == "python":
        return py_api(channel_token, method, url, payload, form_file, out, mime)
    cmd = ["curl.exe", "-s", "-X", method, "-H", f"Authorization: {channel_token}"]
    ca = os.environ.get("MAX_CA_CERT")
    if ca:
        cmd += ["--cacert", ca]
    if payload:
        cmd += ["-H", "Content-Type: application/json", "--data-binary", f"@{payload}"]
    if form_file:
        cmd += ["-F", f"data=@{form_file};type={mime}"]
    cmd.append(url if url.startswith("http") else f"{API}{url}")
    if out:
        cmd += ["-o", str(out)]
    r = subprocess.run(cmd, capture_output=True)
    return (r.stdout or b"").decode("utf-8", errors="replace")


def plain_text(md: str) -> str:
    """LanguageTool должен читать человеческий текст, а не markdown:
    убираем ссылки (оставляя текст), выделение, цитаты и заголовки."""
    t = re.sub(r"\[([^\]]+)\]\([^)]*\)", r"\1", md)
    t = re.sub(r"[*_`]{1,3}", "", t)
    t = re.sub(r"^>\s?", "", t, flags=re.M)
    t = re.sub(r"^#{1,6}\s?", "", t, flags=re.M)
    return t


def resolve_media(name: str):
    """Абсолютный путь к файлу медиа по значению image_file/video_file.

    Методика (явная, без пробелов и неоднозначностей):
      1) имя с префиксом (local/...) — путь от корня репозитория;
      2) bare-имя — сначала корень репозитория, затем локализация инструментов
         (local/images/<имя>, local/media-cache/<имя>).
    Возвращает None, если файл нигде не найден.
    """
    if not name:
        return None
    cand = REPO / name
    if cand.exists():
        return cand
    if "/" not in name:
        for sub in ("local/images", "local/media-cache"):
            alt = REPO / sub / name
            if alt.exists():
                return alt
    return None


def check_header_aspect(fm, ch: dict, exempt: bool = False) -> None:
    """Тонкий вызов format_core: проверка одиночного изображения и видео."""
    if exempt:
        REPORT.append("WARN (медиа): media_aspect_exempt — проверка отключена")
        return
    result = format_core.CheckResult(
        channel=ch.get("slug", ""), profile=format_core.profile_of(ch), mode="CORE")
    format_core.check_media_aspect(fm, ch, result, require_exists=False)
    for issue in result.issues:
        REPORT.append(str(issue))
    if not result.ok:
        (REPO / f"local/publish-{ch.get('slug', 'common')}.txt").write_text(
            "\n".join(REPORT), encoding="utf-8")
        raise SystemExit("пропорции медиа: " + "; ".join(i.message for i in result.errors))


def main() -> None:
    args = sys.argv[1:]
    allow_narrow = "--allow-narrow" in args
    if allow_narrow:
        args.remove("--allow-narrow")
        sys.argv = [a for a in sys.argv if a != "--allow-narrow"]
        REPORT.append("WARN (5д): проверка формата медиа отключена --allow-narrow")
    channel = "ainow"
    if "--channel" in args:
        i = args.index("--channel")
        channel = args[i + 1]
        del args[i:i + 2]
    post_path = Path(args[0])
    if not post_path.is_absolute():
        post_path = REPO / post_path

    cfg = json.loads((CONFIG / "channels.json").read_text(encoding="utf-8"))
    ch = next((c for c in cfg["channels"] if c["slug"] == channel), None)
    if not ch:
        raise SystemExit(f"канал {channel!r} не найден в roles/blogger/config/channels.json")
    ensure_publish_allowed(channel, tool="publish_post")
    tail_on = format_core.tail_enabled(ch)
    if tail_on and not (ch.get("cta_label") and ch.get("cta_url")):
        raise SystemExit(f"для {channel!r} нет cta_label/cta_url")

    tokens = json.loads((REPO / "local" / "tokens.json").read_text(encoding="utf-8"))
    tok = tokens.get(channel, {}).get("token")
    chat_id = tokens.get(channel, {}).get("chat_id")
    if not (tok and chat_id):
        raise SystemExit(f"в local/tokens.json нет token/chat_id для {channel!r}")
    # Сторож: каналы — только отрицательный chat_id (диалоги/группы запрещены).
    assert_channel_chat_id(chat_id, tool="publish_post")

    fm, text = format_core.split_post(post_path.read_text(encoding="utf-8"))
    text = text.strip()

    if fm.get("channel") != channel:
        fail(f"front matter channel={fm.get('channel')!r} != --channel {channel!r}", channel)
    # Статус: публикуем только approved. Остальные состояния — отказ.
    status = (fm.get("status") or "").strip().lower()
    if status in ("published", "deleted", "to_delete", "draft", "hold", ""):
        fail(f"статус {status or 'не задан'!r}: публикация возможна только из approved", channel)

    # CTA-адресат: self/ainow, чередование пишется в cta-history.json.
    if tail_on:
        if fm.get("cta_target") and fm.get("cta_target") not in ("self", "ainow"):
            fail(f"cta_target={fm.get('cta_target')!r}, допустимо self или ainow", channel)
        target, cta_warning = format_core.choose_cta_target(channel, fm, ch)
        expected_label, cta_url = format_core.cta_for_target(channel, target, fm=None, ch=ch)
        if fm.get("cta_url") and fm.get("cta_url") != cta_url:
            fail(f"cta_url во front matter ({fm.get('cta_url')!r}) не соответствует "
                 f"адресату {target!r} ({cta_url!r})", channel)
        if fm.get("cta_label") and fm.get("cta_label") != expected_label:
            fail(f"cta_label во front matter ({fm.get('cta_label')!r}) не соответствует "
                 f"адресату {target!r} ({expected_label!r})", channel)
        cta_label = expected_label
        if cta_warning:
            REPORT.append("WARN: " + format_core.CTA_MISSING_WARNING)
        fm.set("cta_target", target)
    else:
        if fm.get("cta_target") or fm.get("cta_label") or fm.get("cta_url"):
            fail("канал без хвоста: поля cta_target/cta_label/cta_url не используются", channel)
        target, cta_label, cta_url = None, "", ""

    # --- единый движок формата перед POST ---
    spellcheck = "--no-spellcheck" not in args
    if not spellcheck:
        args.remove("--no-spellcheck")
    core_result = format_core.check_post(
        post_path, channel=channel, fm=fm, text=text,
        for_publish=True, check_spellcheck=False,  # слой 1 ниже, без второго вызова API
        check_media=not allow_narrow, resolve_media_path_fn=resolve_media)
    for issue in core_result.issues:
        REPORT.append(str(issue))
    if not core_result.ok:
        fail("format_core: " + "; ".join(i.message for i in core_result.errors), channel)

    # --- проверка русского языка (LanguageTool) ---
    if spellcheck:
        spell_ignore = [w.strip() for w in (fm.get("spell_ignore") or "").split(",") if w.strip()]
        # канальный список исключений: channels/<slug>/spell-ignore.json
        ign_path = REPO / "roles" / "blogger" / "channels" / channel / "spell-ignore.json"
        if ign_path.exists():
            ign_data = json.loads(ign_path.read_text(encoding="utf-8"))
            spell_ignore = sorted(
                {w.strip() for w in spell_ignore}
                | {w.strip() for w in ign_data.get("words", []) if w.strip()})
        spell = check_text(plain_text(text), ignore_words=spell_ignore)
        if spell.get("status") == "unavailable":
            REPORT.append("WARN: проверка орфографии недоступна: " + spell.get("message", ""))
        else:
            for issue in spell.get("errors") or []:
                REPORT.append("FAIL: " + format_issue(issue))
            for issue in spell.get("warnings") or []:
                REPORT.append("WARN: " + format_issue(issue))
            REPORT.append("проверка текста: " + spell.get("message", ""))
            if spell.get("ignored"):
                REPORT.append(f"исключённые слова: {spell['ignored']}")
            if spell.get("errors"):
                (REPO / f"local/publish-{channel}.txt").write_text(
                    "\n".join(REPORT), encoding="utf-8")
                raise SystemExit(
                    f"орфография/грамматика: ошибок {len(spell['errors'])}, см. отчёт")

    # --- эвристики читаемости (только предупреждения, не блокируют) ---
    for issue in check_readability(plain_text(text)):
        REPORT.append("WARN (читаемость): " + format_read_issue(issue))

    # --- сканер штампов humanizer-ru (опционально, только предупреждения) ---
    lex_ign_path = REPO / "roles" / "blogger" / "channels" / channel / "lexicon-ignore.json"
    lex_ignore = []
    if lex_ign_path.exists():
        lex_ignore = [c.strip() for c in
                      json.loads(lex_ign_path.read_text(encoding="utf-8")).get("categories", [])
                      if c.strip()]
    lex = check_lexicon(plain_text(text), ignore_categories=lex_ignore)
    if lex.get("status") == "unavailable":
        REPORT.append("WARN (лексика): сканер недоступен: " + lex.get("message", ""))
    else:
        for item in lex.get("items") or []:
            REPORT.append("WARN (лексика): " + item)
        REPORT.append("сканер лексики: " + lex.get("message", ""))

    # --- калибровочный лог слоя 3 (дополнение к отчёту, не влияет на выпуск) ---
    # Сырые баллы по каждому выпуску копятся в канальном jsonl; по ним
    # калибруется порог номинальности (сейчас 2.5 откалиброван под marketing).
    try:
        if lex.get("status") == "ok":
            rec = {
                "type": "scan",
                "ts": datetime.now(timezone(timedelta(hours=3))).isoformat(),
                "post": post_path.name,
                "readability_warn": len(check_readability(plain_text(text))),
                **(lex.get("metrics") or {}),
            }
            cal = REPO / "roles" / "blogger" / "channels" / channel / \
                "lexicon-calibration.jsonl"
            with cal.open("a", encoding="utf-8") as f:
                f.write(json.dumps(rec, ensure_ascii=False) + "\n")
    except Exception as e:  # noqa: BLE001
        REPORT.append(f"WARN (лексика): калибровочный лог не записан: {e!r}"[:160])

    # --- загрузка медиа: картинка или видео (видео заменяет обложку) ---
    image_file = fm.get("image_file")
    video_file = fm.get("video_file")
    # альбом: список картинок через " | " (catden, решение 12.11.2026)
    image_files_raw = fm.get("image_files")
    image_files = [x.strip() for x in image_files_raw.split("|")] if image_files_raw else []
    if image_files and (image_file or video_file):
        raise SystemExit("укажите что-то одно: image_file, video_file или image_files")
    if image_file and video_file:
        raise SystemExit("укажите что-то одно: image_file или video_file")
    attachments = []
    media_kind = ""
    if video_file and resolve_media(video_file) is None and fm.get("video_source"):
        # файла нет на этой машине: берём ссылку на файл из поста-источника
        src_channel, _, src_mid = fm["video_source"].partition(":")
        src_token = tokens.get(src_channel, {}).get("token")
        if not src_token or not src_mid:
            raise SystemExit(f"video_source не разобран: {fm['video_source']!r}")
        src_file = REPO / "local" / "media-cache" / f"{src_mid.replace('.', '_')}.mp4"
        src_file.parent.mkdir(parents=True, exist_ok=True)
        src_resp = api(src_token, "GET", f"/messages/{src_mid}",
                       out=src_file.with_suffix(".json"))
        try:
            src_url = (((json.loads(src_resp)["body"].get("attachments") or [{}])[0]
                        .get("payload") or {}).get("url"))
        except (KeyError, IndexError, json.JSONDecodeError):
            src_url = None
        if not src_url:
            raise SystemExit(f"в {fm['video_source']} нет видео: {src_resp[:200]}")
        req = urllib.request.Request(src_url, headers={"User-Agent": "curl/8.13.0"})
        ctx_dl = ssl.create_default_context()
        ca_dl = os.environ.get("MAX_CA_CERT")
        if ca_dl:
            ctx_dl.load_verify_locations(cafile=ca_dl)
        with urllib.request.urlopen(req, timeout=600, context=ctx_dl) as r, \
                src_file.open("wb") as fh:
            while True:
                chunk = r.read(1 << 20)
                if not chunk:
                    break
                fh.write(chunk)
        video_file = str(src_file.relative_to(REPO)).replace("\\", "/")
        REPORT.append(f"видео скачано из {fm['video_source']}: {src_file.stat().st_size} Б")
    if image_file or video_file:
        media_kind = "video" if video_file else "image"
        media_path = resolve_media(video_file or image_file)
        if not media_path or not media_path.exists():
            raise SystemExit(f"медиа не найдено: {video_file or image_file}")
        # Пропорции изображения и видео уже проверены format_core перед POST.
        mime = MIME.get(media_path.suffix.lower(), "application/octet-stream")
        up_resp = api(tok, "POST", f"/uploads?type={media_kind}")
        up_json_head = json.loads(up_resp)
        up_url = up_json_head.get("url")
        if not up_url:
            raise SystemExit(f"POST /uploads без url: {up_resp[:200]}")
        up_done = api(tok, "POST", up_url, form_file=media_path, mime=mime)
        try:
            up_json = json.loads(up_done)
        except json.JSONDecodeError:
            # загрузка видео на okcdn отвечает не JSON, а <retval>1</retval>;
            # токен вложения приходит в первом ответе POST /uploads
            up_json = {}
        media_token = up_json_head.get("token")
        if not media_token:
            media_token = (up_json.get("photos", {}).get("0", {}) or {}).get("token")
        if not media_token:
            media_token = (up_json.get("videos", {}).get("0", {}) or {}).get("token")
        if not media_token:
            raise SystemExit(f"upload без токена: {up_done[:200]}")
        attachments = [{"type": media_kind, "payload": {"token": media_token}}]
        if media_kind == "video":
            REPORT.append(f"видео загружено: {media_path.name} ({media_path.stat().st_size} Б)")
    if image_files:
        media_kind = "image"
        for pth in image_files:
            media_path = REPO / pth
            if not media_path.exists():
                raise SystemExit(f"медиа не найдено: {media_path}")
            mime = MIME.get(media_path.suffix.lower(), "application/octet-stream")
            up_resp = api(tok, "POST", "/uploads?type=image")
            up_json_head = json.loads(up_resp)
            up_url = up_json_head.get("url")
            if not up_url:
                raise SystemExit(f"POST /uploads без url: {up_resp[:200]}")
            up_done = api(tok, "POST", up_url, form_file=media_path, mime=mime)
            try:
                up_json = json.loads(up_done)
            except json.JSONDecodeError:
                up_json = {}
            media_token = up_json_head.get("token") or \
                (up_json.get("photos", {}).get("0", {}) or {}).get("token")
            if not media_token:
                raise SystemExit(f"upload без токена: {up_done[:200]}")
            attachments.append({"type": "image", "payload": {"token": media_token}})
            REPORT.append(f"картинка загружена: {media_path.name}")

    # --- POST /messages ---
    payload = {"text": text, "format": "markdown",
               "notify": not (fm.get("notify") or "").lower() == "false"}
    if attachments:
        payload["attachments"] = attachments
    pay_f = REPO / "local" / f"publish-payload-{channel}.json"
    pay_f.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")
    post_resp = api(tok, "POST", f"/messages?chat_id={chat_id}", payload=pay_f)
    for delay in READY_DELAYS:
        if "attachment.not.ready" not in (post_resp or ""):
            break
        REPORT.append(f"медиа ещё обрабатывается, повтор через {delay} с")
        time.sleep(delay)
        post_resp = api(tok, "POST", f"/messages?chat_id={chat_id}", payload=pay_f)
    try:
        resp = json.loads(post_resp)
    except json.JSONDecodeError:
        raise SystemExit(f"POST /messages не JSON: {post_resp[:200]}")
    if not resp.get("success", True) or not isinstance(resp.get("message"), dict):
        raise SystemExit(f"POST /messages ошибка: {post_resp[:300]}")
    msg = resp["message"]
    mid = msg.get("body", {}).get("mid")
    url = msg.get("url") or ""
    if not mid:
        raise SystemExit(f"POST без mid: {post_resp[:300]}")

    # --- GET-контроль ---
    time.sleep(0.6)
    get_f = REPO / "local" / f"publish-verify-{channel}.json"
    api(tok, "GET", f"/messages/{mid}", out=get_f)
    body = json.loads(get_f.read_text(encoding="utf-8"))["body"]
    t2 = body["text"]
    markup = body.get("markup") or []
    tail = t2[-300:]
    last_line = t2.strip().splitlines()[-1] if t2.strip() else ""
    core_mode = format_core.mode_of(fm)
    checks = {
        "вложения": len(body.get("attachments") or []) == (
            len(image_files) if image_files else (1 if media_kind else 0)),
        "длина в лимите": len(t2) <= int(ch.get("length_hard", 4000)),
        "все ссылки на месте": all(
            u in [x.get("url") for x in markup]
            for u in re.findall(r"\]\((https?://[^)]+)\)", text)),
    }
    if tail_on:
        checks["CTA в конце"] = (f"Подписывайтесь на {cta_label}" in tail
                                 and (cta_url in tail or cta_url in
                                      [x.get("url") for x in markup]))
        checks["вопрос последним"] = (core_mode != "CORE") or "?" in last_line
    for k, v in checks.items():
        REPORT.append(f"{'PASS' if v else 'FAIL'}: {k}")
    if not all(checks.values()):
        REPORT.append(f"FAIL: POST вернул успех, но контроль не пройден; mid={mid}")
        raise SystemExit("контроль FAIL, см. отчёт")

    # --- архив: дописываем front matter ---
    now = datetime.now(timezone(timedelta(hours=3))).strftime("%Y-%m-%dT%H:%M:%S+03:00")
    media_url = ""
    media_extra = {}
    if media_kind:
        atts = body.get("attachments") or []
        media_url = (atts[0].get("payload", {}) or {}).get("url", "") if atts else ""
        if media_kind == "video" and atts:
            if atts[0].get("duration"):
                media_extra["video_duration"] = atts[0]["duration"]
            media_extra["media_count"] = 1
    # Сохраняем ВСЕ поля исходного front matter (format_core, cta_target,
    # reactions, approved_by_owner, spell_ignore, media_note,
    # media_aspect_exempt, publish_time и любые другие) и их порядок.
    fm_out = {"channel": channel, "status": "published", "format": "markdown",
              "notify": fm.get("notify", "true"), "published_at": now,
              "message_id": mid, "channel_id": str(chat_id)}
    if tail_on:
        fm_out["cta_target"] = target
    if url:
        fm_out["url"] = url
    if video_file:
        fm_out["video_file"] = video_file
    if image_file:
        fm_out["image_file"] = image_file
    if image_files:
        fm_out["image_files"] = image_files_raw
    if media_url:
        fm_out["video" if media_kind == "video" else "image"] = media_url
    fm_out.update(media_extra)
    fm.update(fm_out)
    post_path.write_text(fm.render() + ("\n" if not text.startswith("\n") else "") + text,
                         encoding="utf-8", newline="\n")
    if tail_on:
        format_core.record_cta_target(channel, post_path.name, target, cta_url, now)

    REPORT.append(f"OK: {post_path.name} -> {url or mid}")
    REPORT.append(f"текст {len(t2)} симв., разметка {len(markup)}")
    (REPO / "local" / f"publish-{channel}.txt").write_text("\n".join(REPORT), encoding="utf-8")
    print("ok")




def _refresh_calendar_plan() -> None:
    """Пересобрать plan.json для общего календаря: опубликованные посты -> done."""
    try:
        import subprocess, sys
        subprocess.run(
            [sys.executable, str(REPO / "roles" / "blogger" / "tools" / "export_plan.py")],
            cwd=str(REPO), capture_output=True, timeout=120)
    except Exception:
        pass

if __name__ == "__main__":
    main()
    _refresh_calendar_plan()
