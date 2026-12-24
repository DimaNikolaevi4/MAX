# -*- coding: utf-8 -*-
"""VK-адаптер: unit-tests for shared/vk_format.py (docs/methodology/vk-mirror.md)."""
from __future__ import annotations

import re
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from shared import vk_format as vf  # noqa: E402


def target(slug="ainow", **over):
    values = dict(
        slug=slug,
        vk_url="https://vk.ru/ai_community",
        vk_label="AI во ВКонтакте",
        max_url="https://max.ru/channel_ainow",
        max_label="AI в MAX",
    )
    values.update(over)
    return vf.CtaTarget(**values)


class RenderInlineTest(unittest.TestCase):
    def test_bold_link_strike_italic(self):
        out = vf.render_inline("**Жирный** и [ссылка](https://example.ru/a?x=1&y=2), ~~зачёркнуто~~, *курсив*")
        self.assertIn("<b>Жирный</b>", out)
        self.assertIn('<a href="https://example.ru/a?x=1&amp;y=2">ссылка</a>', out)
        self.assertIn("<s>зачёркнуто</s>", out)
        self.assertIn("<i>курсив</i>", out)

    def test_html_is_escaped(self):
        out = vf.render_inline("a < b & c > d <script>alert(1)</script>")
        self.assertNotIn("<script>", out)
        self.assertIn("&lt;script&gt;", out)
        self.assertIn("a &lt; b &amp; c &gt; d", out)

    def test_link_url_underscores_not_corrupted(self):
        url = "https://example.ru/a_b_c/d_e"
        out = vf.render_inline(f"[текст]({url})")
        self.assertIn(f'href="{url}"', out)
        self.assertNotIn("<i>", out)

    def test_bold_wrapping_link(self):
        out = vf.render_inline("**[AI](https://max.ru/channel_ainow)**")
        self.assertIn('<b><a href="https://max.ru/channel_ainow">AI</a></b>', out)

    def test_link_rewriter(self):
        def rw(url):
            return "https://vk.ru/wall-1_2" if "max.ru/channel_ainow/" in url else None
        out = vf.render_inline("[пост](https://max.ru/channel_ainow/abc)", rw)
        self.assertIn('href="https://vk.ru/wall-1_2"', out)

    def test_bad_scheme_rejected(self):
        with self.assertRaises(vf.VkFormatError):
            vf.render_inline("[x](javascript:alert(1))")


class AdaptPostTest(unittest.TestCase):
    SAMPLE = (
        "**Заголовок**\n\n"
        "Абзац с [сайтом](https://example.ru) и <угловыми> скобками.\n\n"
        "> **Подписывайтесь на [AI](https://max.ru/channel_ainow)** — про руки агента!\n\n"
        "Поставьте 🔥, если полезно.\n\n"
        "Какой вопрос?"
    )

    def test_dual_cta_and_no_blockquote(self):
        calls = []

        def resolve(label, url):
            calls.append((label, url))
            return target()

        html, meta = vf.adapt_post(self.SAMPLE, resolve)
        self.assertEqual(calls, [("AI", "https://max.ru/channel_ainow")])
        self.assertIn(
            '<b>Подписывайтесь на <a href="https://vk.ru/ai_community">AI во ВКонтакте</a>'
            ' и на <a href="https://max.ru/channel_ainow">AI в MAX</a></b>',
            html,
        )
        self.assertIn("— про руки агента!", html)
        self.assertIsNone(re.search(r"(?m)^\s*>", html))
        self.assertNotIn("**", html)
        self.assertIn("&lt;угловыми&gt;", html)
        self.assertEqual(meta["cta"]["target"], "ainow")
        self.assertEqual(meta["cta"]["vk_url"], "https://vk.ru/ai_community")
        self.assertEqual(meta["cta"]["max_url"], "https://max.ru/channel_ainow")
        self.assertEqual(vf.validate_vk_html(html), [])

    def test_cta_target_resolved_by_callback(self):
        def resolve(label, url):
            self.assertIn("channel_ainow", url)
            return target(slug="ainow")

        html, meta = vf.adapt_post(self.SAMPLE, resolve)
        self.assertEqual(meta["cta"]["target"], "ainow")
        self.assertIn("https://vk.ru/ai_community", html)

    def test_missing_cta_fails(self):
        body = "**Заголовок**\n\nТекст без призыва."
        with self.assertRaises(vf.VkFormatError):
            vf.adapt_post(body, lambda label, url: target())

    def test_second_cta_fails(self):
        cta = "> **Подписывайтесь на [AI](https://max.ru/channel_ainow)** — раз!"
        with self.assertRaises(vf.VkFormatError):
            vf.adapt_post(f"{cta}\n\nТекст.\n\n{cta}", lambda label, url: target())

    def test_blank_lines_collapsed(self):
        body = "**Заголовок**\n\n\n\nТекст.\n\n> **Подписывайтесь на [AI](https://max.ru/channel_ainow)** — раз!"
        html, _ = vf.adapt_post(body, lambda label, url: target())
        self.assertNotIn("\n\n\n", html)
        self.assertIn("<b>Заголовок</b>", html)

    def test_link_rewriter_used(self):
        body = (
            "**Заголовок**\n\n"
            "Старый [пост](https://max.ru/channel_ainow/AaJwPWrUdFo).\n\n"
            "> **Подписывайтесь на [AI](https://max.ru/channel_ainow)** — раз!"
        )
        html, _ = vf.adapt_post(
            body, lambda label, url: target(),
            link_rewriter=lambda u: "https://vk.ru/wall-1_2" if "AaJwPWrUdFo" in u else None,
        )
        self.assertIn('href="https://vk.ru/wall-1_2"', html)
        self.assertIn('href="https://max.ru/channel_ainow"', html)


class ValidateTest(unittest.TestCase):
    def test_leftover_markdown_reported(self):
        errors = vf.validate_vk_html("**не закрыто** и [ссылка](https://x.ru)")
        self.assertTrue(any("**" in e for e in errors))
        self.assertTrue(any("markdown-ссылка" in e for e in errors))

    def test_disallowed_tag_reported(self):
        errors = vf.validate_vk_html("<b>ок</b> <script>x</script>")
        self.assertTrue(any("недопустимые HTML-теги" in e for e in errors))

    def test_unquoted_angle_reported(self):
        errors = vf.validate_vk_html("a < b без экранирования")
        self.assertTrue(any("неэкранированные" in e for e in errors))

    def test_good_html_passes(self):
        html = '<b>Заголовок</b>\n\nТекст &amp; <a href="https://vk.ru/x">ссылка</a>'
        self.assertEqual(vf.validate_vk_html(html), [])

    def test_max_channel_url(self):
        self.assertEqual(vf.parse_max_channel_url("https://max.ru/channel_ainow"), "ainow")
        self.assertEqual(vf.parse_max_channel_url("https://max.ru/channel_na100/"), "na100")
        self.assertIsNone(vf.parse_max_channel_url("https://example.ru/x"))


if __name__ == "__main__":
    unittest.main()
