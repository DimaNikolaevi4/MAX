---
channel: ainow
status: published
format: markdown
notify: true
format_core: 1
tail_mode: free
publish_time: 19:30
topic: Gemini через Cloudflare AI Gateway из России — рабочий маршрут, логи и лимиты
image_file: 2026-12-12-1930-cover.png
media_note: 12.12.2026: изображение предоставлено владельцем (Загрузки/36212f44b7b0a188825a04729d5bb655.png), уменьшено до 1280x551 (соотношение 2,323 ≥1,50), сохранено PNG; на хостинге covers/ainow/2026-12-12-1930-cover.png.
cta_target: self
published_at: 2026-12-12T21:25:28+03:00
message_id: mid.ffffba0066fb9aa301a26b80ba1620fe
channel_id: -76964086179165
url: https://max.ru/channel_ainow/AaJrgLoWIP4
image: https://i.oneme.ru/i?r=B0xHQN0Qr3SEKX3_pN0TWCSC1802pkm2srmFS0SHjneKeYMWjVyDsp3v-3KC2cY73y85szw8LQmtQ-87RegnrNJxZ9r0gIWOlYsR77s
edited_at: 2026-12-12T21:25:28+03:00
edit_note: синхронизировано с каналом
---

Подключаем Gemini: шлюз, который обошёл гео-блок 🌉

В [прошлом посте](https://max.ru/channel_ainow/AaJrFxZcGP4) обещали: пропустим ключ Gemini через Cloudflare — заработает ли из России. Проверили. Работает.

Маршрут 🗺️

OpenCode → Cloudflare AI Gateway → Google AI Studio. Не свой Worker, не VPN, не «хитрый прокси». Официальный продукт Cloudflare, который стоит перед чужими API и умеет авторизацию, лимиты и логи. Ключ из поста про Авито, ветка 2 — тот самый, который «мёртв в моём регионе» — здесь ожил.

Как настроено 🔧

В конфиге OpenCode (opencode.json) — три шлюза: default, gw2, gw3. Два канала:

• Native (Google provider): baseURL = [https://gateway.ai](https://gateway.ai).cloudflare.com/v1/<account>/default/google-ai-studio/v1beta, пакет @opencode/ai/providers/google, модель gemini-flash-lite-latest, запасная gemini-3.5-flash-lite.
• OpenAI-compatible (через compat): baseURL = .../{default|gw2|gw3}/compat, пакет @opencode/ai/providers/openai-compatible, модели с префиксом google-ai-studio/.

Авторизация — ключ Google плюс заголовок cf-aig-authorization со своим токеном на каждый шлюз. Никаких «серых» схем: оба конца официальные, Cloudflare просто пересылает запрос.

Проверка ✅

10.12.2026, 06:27 UTC: команда opencode run -m gemini-native/gemini-flash-lite-latest «Reply with exactly one word: pong» — ответ пришёл. Из России, без VPN, обычный интернет. Это не гипотеза из анонса, а зафиксированный запуск.

Но «работает» ≠ «без проблем» ⚠️

Честно про логи — там три типа ошибок, и причины разные:

• Квоты Free Tier. Упёрлись в минутный лимит входных токенов: 250 000 на gemini-3.5-flash-lite. Ошибка Quota exceeded ... Please retry in 23s / 51s. Это ограничение Google Free, не Cloudflare.
• Model is unavailable. Upstream request failed — временная недоступность на стороне апстрима.
• Function call is missing a thought_signature. HTTP 400 на агентных вызовах: Gemini требует подпись thought_signature в functionCall. Вылезает на shell-вызовах — то есть именно там, где агент работает руками.

Про дневные лимиты 📊

Цифру в посте не зашиваем: Google их меняет. Актуальное — на [aistudio.google.com/docs/rate-limits](aistudio.google.com/docs/rate-limits), usage — на [ai.dev/rate-limit](ai.dev/rate-limit). Фиксируем «на момент проверки», без вечных чисел. Из наших данных безопасно утверждать только минутный лимит 250k input tokens на 3.5-flash-lite.

Вердикт 🧾

Маршрут рабочий и легальный — в отличие от перепродажи ключей с Авито, здесь оба конца официальные. Бонус — единая точка учёта: видно запросы, ошибки, модели. Как обходной путь и резерв для free-тарифа — отлично. Как основа для агентной работы с инструментами — пока с оговорками: минутные квоты и thought_signature бьют по стабильности.

Что дальше ➡️

OpenCode Go — платный канал, где этих квот нет. Сравним цену, скорость и стабильность с бесплатным маршрутом.

Подписывайтесь на AI — проверяем обходные маршруты на своих ключах!
🔥 Поставьте реакцию, если держите такой шлюз.

Кто уже гоняет Gemini через Cloudflare AI Gateway — как часто ловите thought_signature?
