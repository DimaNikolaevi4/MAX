# Контент-план ainow: 13.12–21.12.2026

> Сверено с репозиторием, логом `post_cron.log` и API MAX 16.12.2026, 06:45 МСК.
> Статусы — фактические: у каждого поста проверены `status`, `published_at`, `url`,
> наличие в state хостинга. Темы и даты — от владельца.

> **Важно про слоты.** План закрывает только вечерний слот `19:30`. Помимо него ежедневно
> работает 07:00 (`na100` → `morning_publish.php`) и 12:00 (Format 1 — пост с
> `publish_time: 12:00`). На 14–18.12 файлов с `publish_time: 12:00` нет.

## План

| дата | слот | тема | файл | статус | примечание |
| --- | --- | --- | --- | --- | --- |
| 13.12 (вс) | 19:30 | OpenCode Go — платный канал без квот | `posts/2026-12-13-opencode-go-platnyy-kanal-bez-kvot.md` | **published** | `published_at` 2026-12-13T19:30:02, https://max.ru/channel_ainow/AaJwPWrUdFo, TG-зеркало OK |
| 14.12 (пн) | 19:30 | OpenCode Go: где экономия, а где вы платите данными | `posts/2026-12-14-opencode-go-ekonomiya-i-dannye.md` | **published** | `published_at` 2026-12-14T19:30:04, https://max.ru/channel_ainow/AaJ1Y8qvDT4, TG-зеркало OK |
| 15.12 (вт) | 19:30 | GigaChat Сбера — русский без теста на русский | `posts/2026-12-15-gigachat-russkiy-bez-testa.md` | **published** | `published_at` 2026-12-15T19:30:02, https://max.ru/channel_ainow/AaJ6iiEfd6k, TG-зеркало OK |
| 16.12 (ср) | 19:30 | Технический разбор: шлюз GigaChat по шагам | `posts/2026-12-16-gigachat-shlyuz-razbor.md`, 3361 зн. | **published** | `published_at` 2026-12-16T19:30:02, https://max.ru/channel_ainow/AaJ_sH5UM_I; TG-зеркало FAIL (ссылка `http://127.0.0.1:8090/v1` в тексте) |
| 17.12 (чт) | 19:30 | Российские ИИ-агрегаторы — витрина в рублях | `posts/2026-12-17-rossiyskie-agregatory-vitrina-v-rublyah.md`, 3466 зн. | **published** | `published_at` 2026-12-17T19:30:03, https://max.ru/channel_ainow/AaKE1tvSHx8 |
| 18.12 (пт) | 19:30 | Локальный ИИ — 0 ₽ в месяц, 0 запросов в облако | нет | **текста нет** | материалы `materials/local-ai` на месте |
| 19.12 (сб) | 19:00 | Внутри Go: fast против стандартного - замер в бою | `posts/2026-12-19-vnutri-go-fast-protiv-standartnogo-zamer-v-boyu.md`, 3205 зн. | **published** | `published_at` 2026-12-19T19:30:05, https://max.ru/channel_ainow/AaKPI5tTGSo (крон выпустил в 19:30, не в 19:00) |
| 20.12 (вс) | 19:30 | Beget: я смотрел, как утекают деньги - и остановился | `posts/2026-12-20-beget-kak-utekayut-dengi.md`, 2992 зн. | **approved** | утверждён владельцем 19.12; ссылки на 13.12 (`AaJwPWrUdFo`) и 19.12 (`AaKPI5tTGSo`); выйдет 20.12 в 19:30; обложка 1980×1016 (1,949) |
| 21.12 (пн) | 19:30 | Месяц на Go - вся экономика в одном посте | `posts/2026-12-21-mesyac-na-go-vsya-ekonomika.md`, 3590 зн. | **approved** | утверждён владельцем 19.12; ссылки на 13.12 (`AaJwPWrUdFo`) и 14.12 (`AaJ1Y8qvDT4`); обложка 1980×1012 (1,957) |

## Открытый дефект: битые ссылки в опубликованных 14.12 и 15.12

При замене `PLACEHOLDER1312` 14.12 в 15:18 была допущена ошибка: к адресу, который уже
содержал `https://max.ru/channel_ainow/`, приписан ещё один полный URL. В результат
в канал и TG-зеркало 14.12 и 15.12 ушла ссылка вида
`https://max.ru/channel_ainow/https://max.ru/channel_ainow/AaJwPWrUdFo` (двойной префикс).

- В репозитории исправлено: 14.12, 15.12 и ещё не вышедший 17.12 (там та же ссылка).
- В канале текст постов 14.12 (`mid.ffffba0066fb9aa301a27563caaf0d3e`) и 15.12
  (`mid.ffffba0066fb9aa301a27a8a211f77a9`) **остаётся с битой ссылкой**: по D1 п.2
  агентский `PUT` опубликованного — только по прямой команде владельца.
- Правильная ссылка: `https://max.ru/channel_ainow/AaJwPWrUdFo`.
- Пост 16.12 не пострадал: ссылка на 15.12 (`AaJ6iiEfd6k`) вставлена до публикации.

## Примечания по файлам

- 14.12 и 15.12: front matter переведён в `published` вручную (status, published_at,
  message_id, url), остальные поля (topic, media_note, spell_ignore) сохранены.
  Синхронизация архива с каналом после 15.12 ещё не запускалась.
- 16.12: в тексте ссылка на 15.12 живая; `spell_ignore` на месте; обложка 1980×1012.
- 17.12: `approved` (утверждён владельцем 17.12); ссылка на 16.12 (`AaJ_sH5UM_I`) подставлена 16.12 в 19:50, заглушек в `posts/` не осталось.
  Проверки `check_post --core` и `ainow_polish --check`: 0 ошибок; обложка 1980×949 (2,086).
- 16.12 вышел в 19:30; TG-зеркало не отправилось (`FAIL LINK=http://127.0.0.1:8090/v1` — ссылка
  из схемы в тексте); в MAX пост на месте.
- 18.12: текста нет; `materials/local-ai` (research-1..3, drafts 00–09, rewrite 07–10).
- 19.12: `approved` (утверждён владельцем 19.12, слот 19:00); CTA-фраза «меряем на своих логах, а не на рекламных страницах!» внесена в `cta-phrases.json`. Проверки: `check_post --core` и `ainow_polish --check` — 0 ошибок (WARN слоёв читаемости и лексики не блокируют); обложка 1980×1010 (1,960).
- 20.12: `approved` (утверждён владельцем 19.12, слот 19:30); CTA-фраза «считаем кэш-долю, пока баланс не растаял!» внесена в `cta-phrases.json`. Проверки: `check_post --core` и `ainow_polish --check` — 0 ошибок; обложка 1980×1016 (1,949). Ссылка на 19.12 подставлена 20.12: `AaKPI5tTGSo`.
- 21.12: `approved` (утверждён владельцем 19.12, слот 19:30); CTA-фраза «считаем экономику подписки до последнего токена!» внесена в `cta-phrases.json`. Проверки: `check_post --core` и `ainow_polish --check` — 0 ошибок; длина 3590 знаков (комфорт); обложка 1980×1012 (1,957).

## Технические требования (не менялись)

- Обложка: PNG, 16:9 или шире, соотношение ≥ 1,50, имя `YYYY-MM-DD-1930-cover.png`,
  в `/0s3/public_html/blogger/covers/ainow/`.
- CTA: `> **Подписывайтесь на [AI](https://max.ru/channel_ainow)** — <фраза>`, фраза
  не из `cta-phrases.json`, после approve вносится туда.
- Перелинковка 1–2 ссылки. Длина: комфорт 3600, жёсткий предел 4000.
- Перед показом: `check_post.py --core`, `ainow_polish.py --check`,
  `media_aspect.py`, `plan_rhythm.py --channel ainow`.
- `status: approved` — только после прямого «публикуй» владельца.
- При замене заглушек: в тексте перед заглушкой уже стоит `https://max.ru/channel_ainow/`,
  подставлять только ID (например `AaJ6iiEfd6k`), а не полный URL.
