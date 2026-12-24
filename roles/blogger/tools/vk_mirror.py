# -*- coding: utf-8 -*-
"""Зеркало поста MAX в сообщество ВКонтакте (ручной пилот M0/M1).

    py roles/blogger/tools/vk_mirror.py <post.md> [--channel <slug>]
        [--dry-run] [--publish] [--no-image] [--allow-old]
        [--check-max] [--skip-max-check] [--report-dir <dir>]

Правила и решения владельца — `docs/methodology/vk-mirror.md`:
  * по умолчанию dry-run: ничего не отправляется, пишется превью в `local/`;
  * публикация — только с явным `--publish` и заполненными group_id/community_url
    в `roles/blogger/config/vk-mirror.json` и токеном сообщества в `local/vk.json`;
  * секреты не выводятся в консоль и не попадают в отчёт;
  * в текущем пилоте только одиночное изображение (`image_file`); альбомы и видео —
    после отработки пилота (понятная ошибка, без тихой обрезки). Проверено
    24.12.2026: обложка, загруженная ключом сообщества через messages-upload,
    в wall.post не сохраняется — для публикации используйте --no-image;
  * CTA MAX заменяется на строку с двумя ссылками: VK-сообщество и MAX-канал.

Выход: превью `local/vk-preview-<slug>-<post>.{txt,html}` (dry-run) или отчёт
`local/vk-publish-<slug>-<post>.txt` (после публикации).
"""
from __future__ import annotations

import argparse
import hashlib
import json
import mimetypes
import os
import re
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from pathlib import Path

REPO = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(REPO))

from shared import format_core as fc  # noqa: E402
from shared import vk_format as vf  # noqa: E402
from shared.forbidden_orgs import assert_no_forbidden_orgs  # noqa: E402

VK_CONFIG_PATH = REPO / "roles" / "blogger" / "config" / "vk-mirror.json"
VK_API = "https://api.vk.ru/method/"
MSK = timezone(timedelta(hours=3))


class ToolError(RuntimeError):
    """Ошибка сценария без стектрейса для пользователя."""


class VkApiError(ToolError):
    def __init__(self, method: str, code: int, message: str):
        super().__init__(f"{method}: VK error {code}: {message}")
        self.method = method
        self.code = code


@dataclass
class MediaPlan:
    bytes_data: bytes | None
    filename: str
    note: str


# ---------------------------------------------------------------------------
# Конфиг и состояние
# ---------------------------------------------------------------------------

def _repo_path(value: str | os.PathLike) -> Path:
    p = Path(value)
    return p if p.is_absolute() else REPO / p


def load_config() -> dict:
    if not VK_CONFIG_PATH.exists():
        raise ToolError(f"нет конфига {VK_CONFIG_PATH}")
    try:
        cfg = json.loads(VK_CONFIG_PATH.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise ToolError(f"битый JSON в {VK_CONFIG_PATH}: {exc}") from exc
    if not isinstance(cfg.get("channels"), dict):
        raise ToolError("в vk-mirror.json нет секции channels")
    return cfg


def _state_path(cfg: dict) -> Path:
    return _repo_path(cfg.get("state_file") or "local/vk-mirror-state.json")


def load_state(cfg: dict) -> dict:
    path = _state_path(cfg)
    if not path.exists():
        return {"_": "Зеркало MAX -> VK. Ключ = message_id MAX.", "mirrors": {}}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise ToolError(f"битый JSON состояния {path}: {exc}") from exc
    if not isinstance(data, dict) or not isinstance(data.get("mirrors"), dict):
        raise ToolError(f"неожиданный формат состояния {path}")
    return data


def save_state(cfg: dict, state: dict) -> None:
    path = _state_path(cfg)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(f"{path.name}.tmp.{os.getpid()}")
    tmp.write_text(json.dumps(state, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    try:
        os.chmod(tmp, 0o600)
    except OSError:
        pass
    os.replace(tmp, path)


def load_token(cfg: dict, channel: str) -> str:
    path = _repo_path(cfg.get("secrets_file") or "local/vk.json")
    if not path.exists():
        raise ToolError(
            f"нет {path.relative_to(REPO).as_posix()} — создайте файл с токеном сообщества "
            f'{{"{channel}": {{"token": "..."}}}} (файл в git не попадает)'
        )
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise ToolError(f"битый JSON в {path}: {exc}") from exc
    rec = data.get(channel) if isinstance(data, dict) else None
    if isinstance(rec, dict) and str(rec.get("token") or "").strip():
        return str(rec["token"]).strip()
    if isinstance(data, dict) and str(data.get("token") or "").strip():
        # совместимость с прототипом vk_post.py (плоский файл для одного канала)
        return str(data["token"]).strip()
    raise ToolError(f"в {path.relative_to(REPO).as_posix()} нет токена для канала {channel!r}")


# ---------------------------------------------------------------------------
# Разбор поста, проверки, медиа
# ---------------------------------------------------------------------------

def parse_dt(value: str | None) -> datetime | None:
    s = (value or "").strip().strip('"').strip("'")
    if not s:
        return None
    try:
        dt = datetime.fromisoformat(s.replace("Z", "+00:00"))
    except ValueError:
        return None
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=MSK)
    return dt


def _local_media_file(fm: fc.FrontMatter, slug: str) -> Path | None:
    name = (fm.get("image_file") or "").strip()
    if not name:
        return None
    found = fc.resolve_media_path(name)
    if found and found.is_file():
        return found
    if "/" not in name and "\\" not in name:
        for sub in (
            f"local/images/{slug}",
            f"local/covers/{slug}",
            f"local/media-cache/{slug}",
            "local/media-cache",
        ):
            alt = REPO / sub / name
            if alt.is_file():
                return alt
    return None


def _ssl_ctx() -> ssl.SSLContext:
    ctx = ssl.create_default_context()
    ca = REPO / "local" / "russian_ca_bundle.pem"
    if ca.is_file():
        try:
            ctx.load_verify_locations(cafile=str(ca))
        except Exception:  # noqa: BLE001
            pass
    return ctx


def fetch_max_message(channel: str, mid: str) -> dict:
    """GET /messages/{mid} в MAX: нужен для сверки текста и URL обложки."""
    tokens_path = REPO / "local" / "tokens.json"
    if not tokens_path.exists():
        raise ToolError("нет local/tokens.json — сверка с MAX невозможна (есть --skip-max-check)")
    try:
        tokens = json.loads(tokens_path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise ToolError(f"битый local/tokens.json: {exc}") from exc
    rec = tokens.get(channel)
    token = str(rec.get("token") or "").strip() if isinstance(rec, dict) else ""
    if not token:
        raise ToolError(f"в local/tokens.json нет токена MAX для канала {channel!r}")
    url = "https://platform-api2.max.ru/messages/" + urllib.parse.quote(mid, safe="")
    req = urllib.request.Request(url, headers={
        "Authorization": token,
        "User-Agent": "curl/8.13.0",
    })
    try:
        with urllib.request.urlopen(req, context=_ssl_ctx(), timeout=45) as resp:
            data = json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as exc:
        raise ToolError(f"MAX GET messages/{mid}: HTTP {exc.code}") from exc
    except Exception as exc:  # noqa: BLE001
        raise ToolError(f"MAX GET messages/{mid}: {exc}") from exc
    body = data.get("body") if isinstance(data, dict) else None
    if not isinstance(body, dict):
        message = data.get("message") if isinstance(data, dict) else None
        body = message.get("body") if isinstance(message, dict) else None
    if not isinstance(body, dict):
        raise ToolError("MAX GET: неожиданный формат ответа")
    return body


def extract_max_image_urls(max_body: dict) -> list[str]:
    urls: list[str] = []
    for att in max_body.get("attachments") or []:
        if not isinstance(att, dict):
            continue
        if att.get("type") in ("image", "photo"):
            payload = att.get("payload") or {}
            url = payload.get("url") if isinstance(payload, dict) else None
            if url:
                urls.append(str(url))
    return urls


def verify_text_against_max(md_body: str, max_body: dict) -> None:
    left = vf.normalize_plain(fc.plain_text(md_body))
    right = vf.normalize_plain(str(max_body.get("text") or ""))
    if left == right:
        return
    pos = next((i for i, (a, b) in enumerate(zip(left, right)) if a != b),
               min(len(left), len(right)))
    raise ToolError(
        "текст md расходится с опубликованным сообщением MAX "
        f"(первое расхождение на позиции {pos}); вероятно, владелец правил пост в MAX — "
        "синхронизируйте md (D1) перед зеркалированием; обход только --skip-max-check"
    )


def _download_url(url: str) -> bytes:
    req = urllib.request.Request(url, headers={"User-Agent": "curl/8.13.0"})
    with urllib.request.urlopen(req, context=_ssl_ctx(), timeout=60) as resp:
        data = resp.read()
    if not data:
        raise ToolError(f"пустой ответ при загрузке {url[:80]}")
    return data


def plan_media(fm: fc.FrontMatter, slug: str, *, publish: bool, no_image: bool,
               max_body: dict | None, warnings: list[str]) -> MediaPlan:
    if no_image:
        return MediaPlan(None, "", "изображение отключено --no-image")
    if (fm.get("video_file") or "").strip():
        raise ToolError("видео не поддержано в пилоте (zabava/administrator — после пилота)")
    if (fm.get("image_files") or "").strip():
        raise ToolError("альбомы не поддержаны в пилоте (catden — после пилота)")
    img_name = (fm.get("image_file") or "").strip()
    if not img_name:
        return MediaPlan(None, "", "текст без изображения")

    local = _local_media_file(fm, slug)
    if local is not None:
        data = local.read_bytes() if publish else None
        rel = local.relative_to(REPO).as_posix() if local.is_relative_to(REPO) else str(local)
        return MediaPlan(data, local.name, f"локальный файл: {rel}")

    max_urls = extract_max_image_urls(max_body) if max_body else []
    if len(max_urls) > 1:
        raise ToolError("в MAX-сообщении несколько изображений — альбомы после пилота")
    url = (max_urls[0] if max_urls else (fm.get("image") or "").strip())
    filename = Path(img_name).name or "cover"
    if not url:
        if publish:
            raise ToolError(
                f"обложка {img_name!r} не найдена локально, а URL из MAX получить не удалось; "
                "положите файл в local/images или проверьте доступ к MAX"
            )
        warnings.append(f"обложка {img_name!r} не найдена локально; при публикации будет взята из MAX")
        return MediaPlan(None, "", f"обложка {img_name}: из MAX при публикации")

    if not publish:
        return MediaPlan(None, filename, "обложка: из MAX/CDN (скачается при публикации)")

    last_exc: Exception | None = None
    for candidate in [url] + [u for u in max_urls if u != url]:
        try:
            data = _download_url(candidate)
            return MediaPlan(data, filename, "обложка: загружена из MAX/CDN")
        except Exception as exc:  # noqa: BLE001
            last_exc = exc
    raise ToolError(f"не удалось скачать обложку из MAX/CDN: {last_exc}")


# ---------------------------------------------------------------------------
# VK API
# ---------------------------------------------------------------------------

def vk_api(method: str, token: str, params: dict, api_version: str) -> object:
    """POST к api.vk.ru с Bearer-токеном. Повтор только для 6/9 (не для 214!)."""
    payload = {str(k): v for k, v in params.items() if v is not None}
    payload["v"] = api_version
    data = urllib.parse.urlencode(payload).encode("utf-8")
    headers = {
        "Authorization": f"Bearer {token}",
        "Content-Type": "application/x-www-form-urlencoded",
        "User-Agent": "max-vk-mirror/1.0",
    }
    attempts = 3
    for attempt in range(attempts):
        req = urllib.request.Request(VK_API + method, data=data, headers=headers, method="POST")
        try:
            with urllib.request.urlopen(req, context=_ssl_ctx(), timeout=60) as resp:
                raw = resp.read().decode("utf-8", errors="replace")
        except urllib.error.HTTPError as exc:
            raw = exc.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(raw)
            except Exception:  # noqa: BLE001
                raise ToolError(f"{method}: HTTP {exc.code}") from exc
            err = parsed.get("error") if isinstance(parsed, dict) else None
            if not isinstance(err, dict):
                raise ToolError(f"{method}: HTTP {exc.code}") from exc
            code = int(err.get("error_code") or 0)
            msg = str(err.get("error_msg") or "")
            if code in (6, 9) and attempt < attempts - 1:
                time.sleep(2 * (attempt + 1))
                continue
            raise VkApiError(method, code, msg) from exc
        except Exception as exc:  # noqa: BLE001
            raise ToolError(f"{method}: сетевая ошибка: {exc}") from exc

        try:
            parsed = json.loads(raw)
        except json.JSONDecodeError as exc:
            raise ToolError(f"{method}: ответ не JSON: {raw[:120]!r}") from exc
        if isinstance(parsed, dict) and isinstance(parsed.get("error"), dict):
            err = parsed["error"]
            code = int(err.get("error_code") or 0)
            msg = str(err.get("error_msg") or "")
            if code in (6, 9) and attempt < attempts - 1:
                time.sleep(2 * (attempt + 1))
                continue
            raise VkApiError(method, code, msg)
        if not isinstance(parsed, dict) or "response" not in parsed:
            raise ToolError(f"{method}: неожиданный ответ VK API")
        return parsed["response"]
    raise ToolError(f"{method}: исчерпаны повторы")


def _sniff_image(data: bytes, filename: str) -> tuple[str, str]:
    """Расширение и MIME по сигнатуре файла (MAX CDN может отдавать WebP под именем .png)."""
    if data.startswith(b"\x89PNG\r\n\x1a\n"):
        return ".png", "image/png"
    if data.startswith(b"\xff\xd8\xff"):
        return ".jpg", "image/jpeg"
    if data[:6] in (b"GIF87a", b"GIF89a"):
        return ".gif", "image/gif"
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return ".webp", "image/webp"
    ext = Path(filename).suffix.lower() or ".png"
    return ext, mimetypes.guess_type("x" + ext)[0] or "application/octet-stream"


def _multipart_upload(upload_url: str, filename: str, data: bytes, ctype: str) -> dict:
    boundary = "----vkmirror" + uuid.uuid4().hex
    body = (
        f"--{boundary}\r\n"
        f'Content-Disposition: form-data; name="photo"; filename="{filename}"\r\n'
        f"Content-Type: {ctype}\r\n\r\n"
    ).encode("utf-8")
    body += data + f"\r\n--{boundary}--\r\n".encode("utf-8")
    req = urllib.request.Request(upload_url, data=body, method="POST", headers={
        "Content-Type": f"multipart/form-data; boundary={boundary}",
        "User-Agent": "max-vk-mirror/1.0",
    })
    try:
        with urllib.request.urlopen(req, context=_ssl_ctx(), timeout=120) as resp:
            up = json.loads(resp.read().decode("utf-8", errors="replace"))
    except urllib.error.HTTPError as exc:
        raise ToolError(f"upload photo: HTTP {exc.code}") from exc
    except Exception as exc:  # noqa: BLE001
        raise ToolError(f"upload photo: сетевая ошибка: {exc}") from exc
    if not isinstance(up, dict) or "error" in up:
        raise ToolError(f"upload photo: VK вернул ошибку: {str(up)[:200]}")
    for key in ("photo", "server", "hash"):
        if key not in up:
            raise ToolError(f"upload photo: в ответе нет поля {key}")
    return up


def _save_uploaded_photo(srv: dict, save_method: str, token: str, group_id: int,
                         api_version: str, filename: str, data: bytes) -> str:
    if not isinstance(srv, dict) or not srv.get("upload_url"):
        raise ToolError(f"{save_method}: нет upload_url")
    ext, ctype = _sniff_image(data, filename)
    upload_name = (Path(filename).stem or "cover") + ext
    up = _multipart_upload(str(srv["upload_url"]), upload_name, data, ctype)
    photo = up["photo"] if isinstance(up["photo"], str) else json.dumps(up["photo"], ensure_ascii=False)
    params = {
        "photo": photo,
        "server": up["server"],
        "hash": up["hash"],
    }
    if save_method == "photos.saveWallPhoto":
        params["group_id"] = group_id
    saved = vk_api(save_method, token, params, api_version)
    items = saved if isinstance(saved, list) else (saved.get("items") if isinstance(saved, dict) else None)
    if not items or not isinstance(items[0], dict):
        raise ToolError(f"{save_method}: пустой ответ")
    ph = items[0]
    return f"photo{ph['owner_id']}_{ph['id']}"


def upload_photo(token: str, group_id: int, api_version: str, filename: str, data: bytes,
                 warnings: list[str] | None = None) -> str:
    """Загрузка обложки.

    1) Пользовательский токен: photos.getWallUploadServer -> saveWallPhoto.
    2) Ключ сообщества: getWallUploadServer недоступен (27, group auth), поэтому
       fallback на photos.getMessagesUploadServer -> photos.saveMessagesPhoto.
       ПРОВЕРЕНО 24.12.2026: VK принимает такое вложение в wall.post и молча
       выбрасывает его из записи (в событии wall_post_new attachments пуст) —
       обложки через этот fallback не публикуются; для поста используйте --no-image.
    """
    try:
        srv = vk_api("photos.getWallUploadServer", token, {"group_id": group_id}, api_version)
        return _save_uploaded_photo(srv, "photos.saveWallPhoto", token, group_id,
                                   api_version, filename, data)
    except VkApiError as exc:
        if "unavailable with group auth" not in str(exc):
            raise
        if warnings is not None:
            warnings.append(
                "photos.getWallUploadServer недоступен ключу сообщества — обложка загружена "
                "через photos.getMessagesUploadServer/saveMessagesPhoto, но VK не сохраняет "
                "её в wall.post (проверено 24.12.2026) — публикуйте с --no-image"
            )
    srv = vk_api("photos.getMessagesUploadServer", token, {"group_id": group_id}, api_version)
    return _save_uploaded_photo(srv, "photos.saveMessagesPhoto", token, group_id,
                                api_version, filename, data)


def wall_post(token: str, group_id: int, api_version: str, message: str,
              attachment: str, guid: str) -> int:
    params = {
        "owner_id": -int(group_id),
        "from_group": 1,
        "signed": 0,
        "message": message,
        "guid": guid,
    }
    if attachment:
        params["attachments"] = attachment
    resp = vk_api("wall.post", token, params, api_version)
    if not isinstance(resp, dict) or "post_id" not in resp:
        raise ToolError("wall.post: в ответе нет post_id")
    return int(resp["post_id"])


def wall_get_by_id(token: str, group_id: int, post_id: int, api_version: str) -> dict | None:
    resp = vk_api("wall.getById", token, {"posts": f"-{int(group_id)}_{int(post_id)}"}, api_version)
    items = resp.get("items") if isinstance(resp, dict) else resp
    if isinstance(items, list) and items and isinstance(items[0], dict):
        return items[0]
    return None


# ---------------------------------------------------------------------------
# Сборка и отчёты
# ---------------------------------------------------------------------------

def _make_target_resolver(cfg: dict, *, allow_placeholder: bool, warnings: list[str]):
    def resolve(label: str, max_url: str) -> vf.CtaTarget:
        slug = vf.parse_max_channel_url(max_url)
        if not slug:
            for candidate, entry in cfg["channels"].items():
                if (entry.get("max_url") or "").rstrip("/") == max_url.rstrip("/"):
                    slug = candidate
                    break
        if not slug or slug not in cfg["channels"]:
            raise vf.VkFormatError(f"CTA ведёт на неизвестный MAX-канал: {max_url}")
        entry = cfg["channels"][slug]
        vk_url = str(entry.get("community_url") or "").strip()
        if not vk_url:
            if allow_placeholder:
                vk_url = f"https://vk.ru/<community-{slug}>"
                warnings.append(
                    f"community_url для {slug} не заполнен — в превью плейсхолдер {vk_url}"
                )
            else:
                raise ToolError(
                    f"не заполнен community_url для {slug} в roles/blogger/config/vk-mirror.json"
                )
        if not vk_url.startswith(("https://vk.ru/", "https://vk.com/")):
            raise ToolError(f"community_url для {slug} должен начинаться с https://vk.ru/ или https://vk.com/")
        vk_label = str(entry.get("cta_label_vk") or "").strip()
        max_label = str(entry.get("cta_label_max") or "").strip()
        target_max_url = str(entry.get("max_url") or max_url).strip()
        if not vk_label or not max_label:
            raise ToolError(f"не заполнены cta_label_vk/cta_label_max для {slug}")
        return vf.CtaTarget(
            slug=slug, vk_url=vk_url, vk_label=vk_label,
            max_url=target_max_url, max_label=max_label,
        )

    return resolve


def _preview_files(report_dir: Path, slug: str, post_path: Path) -> tuple[Path, Path]:
    base = f"vk-preview-{slug}-{post_path.stem}"
    return report_dir / f"{base}.txt", report_dir / f"{base}.html"


def write_preview(report_dir: Path, channel: str, post_path: Path, html_text: str,
                  meta: dict, media: MediaPlan, warnings: list[str], checks: list[str]) -> tuple[Path, Path]:
    txt_path, html_path = _preview_files(report_dir, channel, post_path)
    txt_path.parent.mkdir(parents=True, exist_ok=True)
    cta = meta.get("cta") or {}
    lines = [
        f"VK-превью поста {post_path.name}",
        f"канал: {channel}",
        f"CTA: цель={cta.get('target')} · vk={cta.get('vk_url')} · max={cta.get('max_url')}",
        f"ссылок <a>: {meta.get('links')} · символов HTML: {meta.get('chars')} / {vf.VK_TEXT_MAX}",
        f"медиа: {media.note}",
        f"проверки: {'; '.join(checks) if checks else '—'}",
        "предупреждения: " + ("; ".join(warnings) if warnings else "—"),
        "",
        "--- VK HTML ---",
        html_text,
        "",
        "--- ЧИТАЕМЫЙ ТЕКСТ ---",
        vf.html_to_plain(html_text),
        "",
    ]
    txt_path.write_text("\n".join(lines), encoding="utf-8")
    preview_html = (
        "<!doctype html>\n<html lang=\"ru\"><head><meta charset=\"utf-8\">"
        f"<title>VK preview: {post_path.name}</title>"
        "<style>body{background:#edeef0;margin:0;padding:24px;font-family:Arial,sans-serif}"
        ".post{max-width:640px;margin:0 auto;background:#fff;border-radius:8px;padding:20px;"
        "white-space:pre-wrap;line-height:1.45;font-size:15px;color:#000}"
        "a{color:#2688eb;text-decoration:none}</style></head><body>"
        f"<div class=\"post\">{html_text}</div></body></html>\n"
    )
    html_path.write_text(preview_html, encoding="utf-8")
    return txt_path, html_path


def write_publish_report(report_dir: Path, channel: str, post_path: Path, *,
                         vk_url: str, post_id: int, verified: str, created_at: str,
                         warnings: list[str], media: MediaPlan) -> Path:
    path = report_dir / f"vk-publish-{channel}-{post_path.stem}.txt"
    path.parent.mkdir(parents=True, exist_ok=True)
    lines = [
        f"VK-публикация: {post_path.name}",
        f"канал: {channel}",
        f"vk_post_id: {post_id}",
        f"vk_url: {vk_url}",
        f"опубликовано: {created_at}",
        f"проверка: {verified}",
        f"медиа: {media.note}",
        "предупреждения: " + ("; ".join(warnings) if warnings else "—"),
        "",
    ]
    path.write_text("\n".join(lines), encoding="utf-8")
    return path


def update_post_front_matter(post_path: Path, updates: dict[str, str]) -> None:
    raw = post_path.read_text(encoding="utf-8")
    fm, body = fc.split_post(raw)
    for key, value in updates.items():
        fm.set(key, value)
    post_path.write_text(fc.join_post(fm, body), encoding="utf-8")


# ---------------------------------------------------------------------------
# Сценарий
# ---------------------------------------------------------------------------

def run(args: argparse.Namespace) -> int:
    cfg = load_config()
    post_path = _repo_path(args.post)
    if not post_path.exists():
        raise ToolError(f"файл поста не найден: {post_path}")
    raw = post_path.read_text(encoding="utf-8")
    fm, body = fc.split_post(raw)
    if not body.strip():
        raise ToolError("пустое тело поста")

    fm_channel = (fm.get("channel") or "").strip()
    channel = (args.channel or fm_channel).strip()
    if not channel:
        raise ToolError("не указан канал (--channel или поле channel во front matter)")
    if fm_channel and fm_channel != channel:
        raise ToolError(f"канал в файле ({fm_channel}) не совпадает с --channel ({channel})")
    entry = cfg["channels"].get(channel)
    if not isinstance(entry, dict):
        raise ToolError(f"канал {channel!r} не описан в roles/blogger/config/vk-mirror.json")
    if not entry.get("enabled"):
        raise ToolError(
            f"канал {channel!r} не включён в VK-пилот (enabled=false); "
            "альбомы/видео и остальные каналы — после отработки пилота ainow"
        )

    publish = bool(args.publish)
    dry_run = not publish
    if args.dry_run and publish:
        raise ToolError("нельзя одновременно --dry-run и --publish")

    # Для публикации сразу проверяем доступы, не тратя сеть на MAX/медиа.
    gid = 0
    token = ""
    api_version = str(cfg.get("api_version") or "5.199")
    if publish:
        gid = int(entry.get("group_id") or 0)
        if gid <= 0:
            raise ToolError(
                f"в roles/blogger/config/vk-mirror.json для {channel} не заполнен group_id "
                "(создайте сообщество VK и впишите числовой id)"
            )
        vk_community_url = str(entry.get("community_url") or "").strip()
        if not vk_community_url.startswith(("https://vk.ru/", "https://vk.com/")) or "<" in vk_community_url:
            raise ToolError(f"в конфиге для {channel} не заполнен корректный community_url VK-сообщества")
        token = load_token(cfg, channel)

    status = (fm.get("status") or "").strip().lower()
    if status != "published":
        raise ToolError(f"зеркалируются только опубликованные посты MAX (status: published), сейчас {status or 'нет'!r}")
    if (fm.get("hold") or "").strip():
        raise ToolError("пост на паузе (hold) — зеркалирование запрещено")
    mid = (fm.get("message_id") or "").strip()
    if not mid:
        raise ToolError("нет message_id — нечего сверять с MAX и нечем защищаться от дублей")
    if (fm.get("vk_post_id") or "").strip():
        raise ToolError(f"пост уже зеркалирован (vk_post_id={fm.get('vk_post_id')}); повтор запрещён")

    state = load_state(cfg)
    if mid in state["mirrors"]:
        prev = state["mirrors"][mid]
        raise ToolError(f"сообщение {mid} уже зеркалировано: {prev.get('vk_url') or prev.get('vk_post_id')}")

    checks: list[str] = []
    warnings: list[str] = []
    published_at = parse_dt(fm.get("published_at"))
    since = parse_dt(entry.get("since"))
    if publish:
        if published_at is None:
            raise ToolError("нет/нечитаем published_at — нельзя проверить gate since")
        if since is not None and published_at < since and not args.allow_old:
            raise ToolError(
                f"пост опубликован {published_at.isoformat()} раньше since {since.isoformat()}; "
                "для ручного старого поста используйте --allow-old"
            )
    else:
        if published_at is None:
            warnings.append("нет/нечитаем published_at")
        elif since is not None and published_at < since:
            warnings.append(
                f"пост старше since ({since.isoformat()}); --publish потребует --allow-old"
            )

    try:
        assert_no_forbidden_orgs(body)
    except SystemExit as exc:
        raise ToolError(str(exc)) from exc
    checks.append("forbidden_orgs: чисто")

    # Сверка с MAX и обложка из MAX
    max_body: dict | None = None
    need_max = (publish and not args.skip_max_check) or bool(args.check_max)
    if args.skip_max_check and publish:
        warnings.append("--skip-max-check: сверка текста с MAX пропущена (только по прямой команде)")
    if need_max:
        max_body = fetch_max_message(channel, mid)
        verify_text_against_max(body, max_body)
        checks.append("сверка текста с MAX: OK")
    elif dry_run:
        checks.append("сверка с MAX: не выполнялась (dry-run; --check-max для проверки)")

    media = plan_media(fm, channel, publish=publish, no_image=bool(args.no_image),
                       max_body=max_body, warnings=warnings)

    def rewrite_link(url: str) -> str | None:
        for item in state["mirrors"].values():
            if isinstance(item, dict) and item.get("source_url") and item["source_url"] == url:
                return str(item.get("vk_url") or "") or None
        return None

    resolver = _make_target_resolver(cfg, allow_placeholder=dry_run, warnings=warnings)
    html_text, meta = vf.adapt_post(body, resolver, link_rewriter=rewrite_link)
    errors = vf.validate_vk_html(html_text)
    if errors:
        raise ToolError("VK HTML не прошёл проверку: " + "; ".join(errors))
    checks.append(f"HTML: OK, ссылок {meta['links']}")

    report_dir = _repo_path(args.report_dir) if args.report_dir else (REPO / "local")
    report_dir.mkdir(parents=True, exist_ok=True)

    if dry_run:
        txt_path, html_path = write_preview(report_dir, channel, post_path, html_text,
                                            meta, media, warnings, checks)
        print(f"DRY-RUN ok channel={channel} html_chars={meta['chars']} links={meta['links']} "
              f"warnings={len(warnings)}")
        print(f"PREVIEW_TXT={txt_path.relative_to(REPO).as_posix() if txt_path.is_relative_to(REPO) else txt_path}")
        print(f"PREVIEW_HTML={html_path.relative_to(REPO).as_posix() if html_path.is_relative_to(REPO) else html_path}")
        for w in warnings:
            print(f"WARN {w}")
        return 0

    # --- публикация (group_id/community_url/токен уже проверены выше) ---
    attachment = ""
    if media.bytes_data:
        attachment = upload_photo(token, gid, api_version, media.filename, media.bytes_data,
                                  warnings=warnings)
        checks.append("обложка загружена в VK")

    guid = hashlib.sha256(f"vk-mirror:{channel}:{mid}".encode("utf-8")).hexdigest()[:32]
    try:
        post_id = wall_post(token, gid, api_version, html_text, attachment, guid)
    except VkApiError as exc:
        if exc.code == 214:
            raise ToolError(
                "wall.post: ошибка 214 (Access to adding post denied) — это не FLOOD; "
                "проверьте owner_id=-group_id, from_group=1, стену сообщества, права и лимиты. "
                "Исходная ошибка: " + str(exc)
            ) from exc
        if exc.code == 7:
            raise ToolError(
                "wall.post: ошибка 7 (нет прав) — ключу сообщества не хватает wall/photos; "
                "пересоздайте ключ в настройках сообщества"
            ) from exc
        if exc.code == 27:
            raise ToolError("wall.post: ошибка 27 (ключ сообщества недействителен) — пересоздайте ключ") from exc
        raise

    created_at = datetime.now(MSK).isoformat(timespec="seconds")
    vk_url = f"https://vk.ru/wall-{gid}_{post_id}"
    verified = "не проверялось"
    try:
        got = wall_get_by_id(token, gid, post_id, api_version)
        if got is not None:
            verified = "wall.getById: OK"
            checks.append(verified)
        else:
            verified = "wall.getById: запись не найдена (проверьте вручную)"
            warnings.append(verified)
    except ToolError as exc:
        verified = f"wall.getById: ошибка ({exc})"
        warnings.append(verified)

    state = load_state(cfg)
    state["mirrors"][mid] = {
        "vk_post_id": post_id,
        "vk_owner_id": -gid,
        "vk_url": vk_url,
        "source_url": (fm.get("url") or "").strip(),
        "published_at": created_at,
        "mode": "backfill" if (since is not None and published_at is not None and published_at < since) else "fresh",
        "hash": hashlib.sha256(html_text.encode("utf-8")).hexdigest()[:16],
        "media": bool(attachment),
    }
    save_state(cfg, state)
    try:
        update_post_front_matter(post_path, {
            "vk_post_id": str(post_id),
            "vk_url": vk_url,
            "vk_published_at": created_at,
        })
    except Exception as exc:  # noqa: BLE001
        warnings.append(
            f"пост опубликован и записан в состояние, но vk_* не записаны в md: {exc}"
        )
    report_path = write_publish_report(
        report_dir, channel, post_path,
        vk_url=vk_url, post_id=post_id, verified=verified, created_at=created_at,
        warnings=warnings, media=media,
    )
    print(f"OK channel={channel} vk_post_id={post_id} url={vk_url}")
    print(f"REPORT={report_path.relative_to(REPO).as_posix() if report_path.is_relative_to(REPO) else report_path}")
    for w in warnings:
        print(f"WARN {w}")
    return 0


def build_parser() -> argparse.ArgumentParser:
    ap = argparse.ArgumentParser(
        description="Зеркало поста MAX в сообщество VK: dry-run по умолчанию, публикация — --publish",
    )
    ap.add_argument("post", help="путь к md-файлу поста")
    ap.add_argument("--channel", default="", help="slug канала (иначе из front matter)")
    ap.add_argument("--dry-run", action="store_true", help="только превью (режим по умолчанию)")
    ap.add_argument("--publish", action="store_true", help="реальная публикация в VK (явное действие)")
    ap.add_argument("--no-image", action="store_true", help="опубликовать без обложки")
    ap.add_argument("--allow-old", action="store_true",
                    help="разрешить ручной перенос поста старше since (бэкфилл)")
    ap.add_argument("--check-max", action="store_true",
                    help="в dry-run сверить текст с сообщением MAX (сеть, только чтение)")
    ap.add_argument("--skip-max-check", action="store_true",
                    help="при публикации пропустить сверку с MAX (только по прямой команде)")
    ap.add_argument("--report-dir", default="", help="каталог отчётов (по умолчанию local/)")
    return ap


def main(argv: list[str] | None = None) -> int:
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(encoding="utf-8", errors="replace")
        except Exception:  # noqa: BLE001
            pass
    args = build_parser().parse_args(argv)
    try:
        return run(args)
    except (ToolError, vf.VkFormatError) as exc:
        msg = str(exc)
        if "unavailable with group auth" in msg:
            msg = (
                "VK не разрешает этот метод ключу сообщества (method is unavailable with group auth). "
                "Для wall.post проверьте owner_id=-group_id и from_group=1 (текст с ключом сообщества "
                "публикуется); photos.getWallUploadServer/saveWallPhoto ключу сообщества недоступны — "
                "нужен пользовательский токен с photos либо публикация без обложки (--no-image): "
                "fallback через getMessagesUploadServer загружает фото, но wall.post его не сохраняет "
                "(проверено 24.12.2026). Исходная ошибка: " + msg
            )
        print(f"ERROR: {msg}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
