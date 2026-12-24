# -*- coding: utf-8 -*-
"""Адаптер поста MAX (markdown) в HTML стены VK и проверка результата.

Правила — `docs/methodology/vk-mirror.md` §6:
  * экранируем HTML до разметки, пропускаем только <b>, <i>, <s>, <a>;
  * CTA-цитата MAX заменяется на строку с ДВУМЯ ссылками: VK-сообщество и MAX;
  * blockquote в стене VK не используется — `>` снимается;
  * ссылки на уже зеркалированные посты MAX можно переписать через link_rewriter.

Модуль чистый (без сети и файлов), чтобы его можно было тестировать отдельно.
"""
from __future__ import annotations

from dataclasses import dataclass
import html
import re
from typing import Callable

ALLOWED_TAGS = {"b", "i", "s", "a"}
VK_TEXT_MAX = 20000  # рабочий предел прототипа; при превышении — ошибка, не обрезка

CTA_LINE_RE = re.compile(
    r"^\s*(?:>\s*)?\*\*Подписывайтесь на \[([^\]]+)\]\(([^)\s]+)\)\*\*"
    r"\s*[—–-]\s*(.+?)\s*$"
)
CTA_URL_RE = re.compile(r"^https?://(?:www\.)?max\.ru/channel_([A-Za-z0-9_-]+)(?:/)?$")
_LINK_MD_RE = re.compile(r"\[([^\]]+)\]\(([^)\s]+)\)")
_BOLD_RE = re.compile(r"\*\*([^*\n]+)\*\*")
_STRIKE_RE = re.compile(r"~~([^~\n]+)~~")
_ITALIC_STAR_RE = re.compile(r"(?<![\w*])\*([^*\n]+)\*(?![\w*])")
_ITALIC_UNDER_RE = re.compile(r"(?<![\w_])_([^_\n]+)_(?![\w_])")
_TAG_RE = re.compile(r"</?([A-Za-z][A-Za-z0-9]*)")


class VkFormatError(ValueError):
    """Пост нельзя корректно преобразовать в VK HTML."""


@dataclass(frozen=True)
class CtaTarget:
    """Куда ведут две ссылки CTA в VK-версии."""

    slug: str
    vk_url: str
    vk_label: str
    max_url: str
    max_label: str


def esc(text: str) -> str:
    return html.escape(text, quote=False)


def attr(text: str) -> str:
    return html.escape(text, quote=True)


def _basic_markup(text: str) -> str:
    """Разметка без ссылок (ссылки уже вынуты в плейсхолдеры)."""
    text = _BOLD_RE.sub(r"<b>\1</b>", text)
    text = _STRIKE_RE.sub(r"<s>\1</s>", text)
    text = _ITALIC_STAR_RE.sub(r"<i>\1</i>", text)
    text = _ITALIC_UNDER_RE.sub(r"<i>\1</i>", text)
    return text


def render_inline(text: str,
                  link_rewriter: Callable[[str], str | None] | None = None) -> str:
    """Инлайн-markdown -> HTML VK. Ссылки вынимаются до курсива, чтобы не портить URL."""
    text = esc(text)
    links: list[str] = []

    def stash(match: re.Match) -> str:
        label, raw_url = match.group(1), match.group(2)
        url = html.unescape(raw_url)
        if not re.match(r"^https?://", url, re.I):
            raise VkFormatError(f"ссылка с недопустимой схемой: {url!r}")
        if link_rewriter is not None:
            url = link_rewriter(url) or url
        label_html = _basic_markup(label)
        token = f"\ue000{len(links)}\ue001"
        links.append(f'<a href="{attr(url)}">{label_html}</a>')
        return token

    out = _LINK_MD_RE.sub(stash, text)
    out = _basic_markup(out)
    for i, fragment in enumerate(links):
        out = out.replace(f"\ue000{i}\ue001", fragment)
    if "\ue000" in out or "\ue001" in out:
        raise VkFormatError("не удалось собрать ссылки (внутренняя ошибка плейсхолдеров)")
    return out


def parse_max_channel_url(url: str) -> str | None:
    """https://max.ru/channel_ainow -> 'ainow' (или None)."""
    m = CTA_URL_RE.match(url.strip())
    return m.group(1) if m else None


def adapt_post(body: str,
               resolve_cta_target: Callable[[str, str], CtaTarget],
               *,
               link_rewriter: Callable[[str], str | None] | None = None
               ) -> tuple[str, dict]:
    """Собрать VK HTML из тела поста MAX.

    resolve_cta_target(label, max_url) -> CtaTarget (решает вызывающий код:
    какой slug, заполнен ли vk_url, плейсхолдер для dry-run и т.п.).
    Возвращает (html, meta): meta['cta'] — сведения о CTA, meta['links'] — число <a>.
    """
    lines = body.strip("\n").splitlines()
    out: list[str] = []
    cta: dict | None = None

    for raw in lines:
        line = raw.rstrip()
        m = CTA_LINE_RE.match(line)
        if m:
            if cta is not None:
                raise VkFormatError("в посте больше одной CTA-строки «Подписывайтесь…»")
            label, url, phrase = m.group(1), m.group(2), m.group(3)
            target = resolve_cta_target(label, url)
            for name, value in (("vk_url", target.vk_url),
                                ("max_url", target.max_url),
                                ("vk_label", target.vk_label),
                                ("max_label", target.max_label)):
                if not (value or "").strip():
                    raise VkFormatError(f"для CTA не заполнено поле {name} (цель {target.slug})")
            phrase_html = render_inline(phrase, link_rewriter)
            out.append(
                f'<b>Подписывайтесь на <a href="{attr(target.vk_url)}">'
                f'{esc(target.vk_label)}</a> и на '
                f'<a href="{attr(target.max_url)}">{esc(target.max_label)}</a></b>'
                f" — {phrase_html}"
            )
            cta = {
                "label": label,
                "url": url,
                "target": target.slug,
                "vk_url": target.vk_url,
                "max_url": target.max_url,
                "vk_label": target.vk_label,
                "max_label": target.max_label,
            }
            continue

        # прочие blockquote-строки: в VK цитат нет, снимаем только префикс
        if line.lstrip().startswith(">"):
            line = re.sub(r"^\s*>\s?", "", line)
        out.append(render_inline(line, link_rewriter) if line.strip() else "")

    if cta is None:
        raise VkFormatError(
            "CTA не найден: ожидается строка вида "
            "«> **Подписывайтесь на [метка](https://max.ru/channel_…) — фраза**»"
        )

    text = "\n".join(out)
    text = re.sub(r"\n{3,}", "\n\n", text).strip("\n")
    meta = {
        "cta": cta,
        "links": len(re.findall(r"<a\s", text)),
        "chars": len(text),
    }
    return text, meta


def validate_vk_html(html_text: str) -> list[str]:
    """Механические проверки VK HTML. Пустой список — ошибок нет."""
    errors: list[str] = []
    if not html_text.strip():
        errors.append("пустой HTML")
    if len(html_text) > VK_TEXT_MAX:
        errors.append(f"длина HTML {len(html_text)} > {VK_TEXT_MAX}")
    if "**" in html_text:
        errors.append("осталась markdown-разметка **")
    if re.search(r"(?m)^\s*>", html_text):
        errors.append("осталась строка-цитата с >")
    if re.search(r"\[[^\]]+\]\([^)]*\)", html_text):
        errors.append("осталась markdown-ссылка [..](..)")
    if "`" in html_text:
        errors.append("остался backtick (запрещён §0.9)")
    tags = {m.group(1).lower() for m in _TAG_RE.finditer(html_text)}
    bad = sorted(tags - ALLOWED_TAGS)
    if bad:
        errors.append("недопустимые HTML-теги: " + ", ".join(bad))
    # баланс парных тегов (простые теги без вложенных одноимённых)
    for tag in sorted(ALLOWED_TAGS):
        opens = len(re.findall(rf"<{tag}(?:\s|>)", html_text))
        closes = len(re.findall(rf"</{tag}>", html_text))
        if opens != closes:
            errors.append(f"несбалансированные <{tag}>: {opens} открывающих, {closes} закрывающих")
    # незакрытые/битые угловые скобки, не являющиеся нашими тегами
    stripped = re.sub(r"</?(?:b|i|s|a)(?:\s[^>]*)?>", "", html_text)
    if "<" in stripped or ">" in stripped:
        errors.append("в тексте остались неэкранированные < или >")
    if re.search(r"<a\s+href=\"[^\"]*\">", html_text) is None and "<a " in html_text:
        errors.append("битый тег ссылки")
    return errors


def html_to_plain(html_text: str) -> str:
    """HTML -> читаемый текст для отчёта/сверки."""
    text = re.sub(r"</?[A-Za-z][^>]*>", "", html_text)
    return html.unescape(text)


def normalize_plain(text: str) -> str:
    """Нормализация для сверки md ↔ MAX: пробелы, NBSP, дефисы."""
    text = (text or "").replace("\u00a0", " ").replace("\u2011", "-")
    text = re.sub(r"\s+", " ", text)
    return text.strip()
