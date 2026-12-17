# Зеркало боевых PHP-скриптов хостинга

Каталог `hosting/` — **точная копия** файлов из `/0s3/blogger-cron/` на BeGet.
Это НЕ второй источник правды: правим на хостинге (или локально и сразу деплоим),
после чего синхронизируем копию здесь.

## Правила

1. Любая правка боевого скрипта — только **минимальным патчем**, без полной
   перезаписи файла: в боевых скриптах есть защита от галлюцинаций
   (`na100_load_patterns`, fail-closed), резервные модели, отчётность.
2. Перед загрузкой на хостинг — **бэкап**: `имя.backup-YYYY-MM-DD.php`.
3. После загрузки — сверка sha256 локальной и удалённой копии.
4. `morning_prepare.php` зависит от `morning_translate.php`
   (`mt_translate_sources`), `morning_image.php` (`mi_pick_image`),
   `morning_cover.php` (`mc_make_cover`). Эти файлы тоже должны быть
   в зеркале, если мы их меняем.
5. `noon_prepare.php` — дневной Deep Dive; вызывается из `post_cron.php` в 12:00.
6. `style-guard.json` — источник в `roles/blogger/config/style-guard.json`,
   копия на хостинге `/0s3/blogger-data/style-guard.json`. После правки —
   залить по FTP и проверить `sync_check.py`.

## Инцидент 13.12.2026

При внедрении «Главной темы дня» боевой `morning_prepare.php` был перезаписан
упрощённой версией. Потерялись: `na100_load_patterns` (fail-closed),
резервная модель/retry, `--model`, динамический `$minLen`, отчётность
ENRICHED/VOLUMES/THIN_DROPPED/BACKFILLED. Вызов несуществующей
`mt_translate_stories()` дал PHP Fatal error — выпуск 13.12 не вышел.
Скрипт восстановлен из копии, сломанная версия сохранена как
`morning_prepare.broken-2026-12-13.php`.

## Исправление 14.12.2026: статус публикации и обложка дня

- `morning_publish.php`: сбой после `status=publishing` больше не залипает.
  При сетевой ошибке очередь помечается `failed` (с `last_error`), повтор
  разрешён той же командой; если `mid` уже получен — статус чинится в
  `published`, state восстанавливается. `failed` не блокирует слот 12:00,
  поэтому резервный пост плана может выйти.
- `post_cron.php`: слот 12:00 теперь вызывает `morning_publish` и для
  `status=publishing`, чтобы тот под своим lock починил след упавшего запуска
  (иначе залипший `publishing` блокировал и дневной выпуск, и резерв).
- `morning_cover.php` / `noon_prepare.php`: надписи слота вынесены в опции.
  Утренний выпуск остаётся `7:00` / «Ежедневный утренний обзор» / «ФОРМАТ»,
  дневной Deep Dive получает `12:00` / «Дневной разбор главной темы» /
  «Р А З Б О Р». `morning_cover.php` и `noon_prepare.php` выкладывать вместе:
  старый `mc_make_cover` просто проигнорирует новые опции.
- Ручной повтор после `failed`:
  `php morning_publish.php --channel ainow` (утро) и
  `php morning_publish.php --label noon --channel ainow` (день).
  Перед повтором дня проверьте канал: если в 12:00 уже вышел резервный пост
  плана, повтор даст второй пост в тот же слот.
- Хвост дневного Deep Dive (CTA, реакция, вопрос) не обязателен — редакционное
  решение владельца 14.12.2026, см. `AGENTS.md` §0.11 и `ainow/style.md`.
- Дневной выпуск: транзиентная ошибка модели (HTTP 408/5xx, таймаут, пустой
  ответ) не роняет слот. `np_call_model` при таких ошибках пробует резервный
  аккаунт, `np_call_model_retry` делает до двух попыток с паузой. 14.12 выпуск
  не вышел из-за одиночного HTTP 408 (`AiError: Request timeout`, code 3046).

## Утренний отбор: строки отчёта

`report-<дата>.txt` содержит каждый выпавший сюжет: `DROP_TOPIC`, `DROP_NOT_TECH`,
`DROP_MARKET`, `DROP_NOT_NEWS`, `DROP_LOW_SCORE`, `DROP_SHORT`, `DROP_REPEAT`,
`THIN_REPLACE` и `QUOTA_SKIP` (с `total`, регионом и источником). В stdout `OK:`
уходят только агрегаты: `SAFETY_FILTER`, `TOPIC_FILTER`, `TECH_FILTER`,
`MARKET_FILTER`, `NEWS_FILTER`, `CLUSTERS merged=… max_sim=… pairs_ge_0.5=…`,
`REPEAT_FILTER`, `SCORE_FILTER`, `QUOTA_*`, `TRANSLATION_WARN_COUNT`,
`SOURCES_TOTAL`, `SELECTED`.

`DROP_MARKET` режет по заголовку биржевые сводки (индексы, `stocks/shares +
движение`, русские «акции/биржа/котировки + движение»), не трогая funding/IPO/
продуктовые новости. Число предложений перевода вне ±20 % — предупреждение
(`TRANSLATION_WARN`), а не отбраковка: жёсткими остаются русский язык и длина
≥ 75 %.

`DROP_NOT_NEWS` режет личный опыт/туториалы/гайды по заголовку (`как я`, `как мы`,
`привет, хабр`, `мой/личный опыт`, `туториал`, `инструкция`, `гайд`, `пошагово`,
`своими руками`). Подтверждение источниками (`source_count`) считается по
уникальным доменам, а не по именам фидов.

16.12.2026 `Habr news` убран из активных фидов (как ранее `Habr AI Hub`):
Хабр структурно смешивает новости со статьями и обзорами, а ловить обзоры
новыми regex-паттернами — бесконечная гонка. Российская выборка — 7 новостных
фидов: Opennet, CNews, iXBT AI, ServerNews, 3DNews, Gazeta.Ru Tech, ComNews.

Обогащение: `min_story_facts_chars=700` (было 300). Выбранные сюжеты с `facts`
короче порога (главный — всегда) и кандидаты в `THIN_REPLACE`/доборе добираются
статьёй через `mp_enrich_item`; кандидат, принятый в `THIN_REPLACE`, обязательно
проходит обогащение, даже если RSS-факты формально длиннее порога.
`mp_extract_article_facts` берёт сначала абзацы статьи (до 18, без служебных
блоков), а meta description — только если абзацев меньше 3. `ENRICHED` в отчёте
считается после всех замен и доборов. Проверка на статье TechRadar от 16.12:
`full_text=4696`, `facts=2620`, в фактах есть Tracebit, семь моделей, шесть игр,
57,5 минуты, 43%, Stockfish, 21% и 27,6 → 74,2.

Квоты: цель 5 (1 РФ + 1 Китай + 3 мира), допустимый минимум 4; добор по дырам
РФ → мир → Китай, затем общий добор; не больше 2 сюжетов на `primary_source`.
При `THIN_REPLACE` слот другого региона заменяется только если старый регион в
избытке сверх квоты; иначе замена ищется в том же регионе, а при отсутствии
подходящего кандидата тонкий слот сохраняется (`THIN_KEEP`). После замен работает
`mp_restore_quotas`: недостающий регион добирается из оставшихся кандидатов
заменой переполненного слота (`QUOTA_BACKFILL`, `QUOTA_RESTORED`). Строки
`QUOTA_TOTAL`/`QUOTA_RU`/`QUOTA_CN`/`QUOTA_WORLD` в отчёте — финальные, после
всех замен и доборов. При пустой РФ-квоте в отчёте есть `QUOTA_RU_EMPTY`, при
недоборе — `QUOTA_*_SHORT`, при сработавшем лимите — `QUOTA_SOURCE_CAP`.

Язык: основной путь — `LANGUAGE_MODE=direct`: генератору отдаются оригинальные
`title`/`facts` (+ `full_text`, если есть) на английском/китайском/русском с
явным контрактом «весь пост только на русском». Отдельный перевод перед
генерацией не выполняется (`TRANSLATED=0`, `TRANSLATION_TOKENS=0`). Если
генератор вернул не-русский текст (`LANGUAGE_NOT_RUSSIAN`), включается резерв:
`mt_translate_sources` переводит `title`/`facts` (JSON-пара; 70b для фактов
>1500 знаков, 8b для коротких; NMT — последний резерв), в отчёте
`LANGUAGE_MODE=translation_fallback` и `LANGUAGE_FALLBACK=translation`.
Промпт утренней генерации — v5 (`prompt_version=5` в очереди).
Число предложений вне ±20 % — предупреждение, не отбраковка. TechNode читается
до 24 item (`mp_http_get(..., 24)`), полный 12-МБ фид больше не скачивается.

Утренняя генерация: транзиентная ошибка модели (HTTP 408/5xx, таймаут, пустой
ответ) не роняет выпуск. `mp_call_model` пробует резервный аккаунт,
`mp_call_model_retry` делает до двух проходов; в отчёте — `MODEL_RETRY=`.
Цепочка моделей: `@cf/qwen/qwen3.8-27b` → `@cf/openai/gpt-oss-120b` →
`@cf/meta/llama-3.3-70b-instruct-fp8-fast`; удачная резервная запоминается для
повторов после валидатора, в отчёте — `MODEL_FALLBACK=`. Для не-qwen моделей
`max_tokens=4000` (gpt-oss reasoning не съедает ответ). 16.12 выпуск не вышел
из-за одиночного HTTP 408 (`AiError: Request timeout`, code 3046) на вызове qwen.

Ручная проверка текста: `php na100_validator.php <файл> --free --digest
--story-count=N` (N — число сюжетов в очереди). `morning_publish.php` передаёт
`story_count` из `sources` автоматически.

## Сверка зеркала

```bash
python roles/blogger/hosting/sync_check.py
```

Скрипт сверяет sha256 локальных файлов с `/0s3/blogger-cron/`,
показывает `SAME / DIFF / ONLY-LOCAL / ONLY-HOSTING`.
## Ручной дозапуск (без SSH)

Штатный путь — кнопка «Запустить скрипт» в планировщике BeGet.
Резервный путь (использован 13.12.2026): временный PHP-триггер в webroot
с секретом в query, который запускает `/usr/bin/php <скрипт>` через
`nohup ... &` (лог — `/0s3/blogger-data/manual-<шаг>-<время>.log`).
Триггер удаляется сразу после запуска; секрет в репозиторий не попадает.

## Дневной Deep Dive (слот 12:00)

Поток целиком на хостинге, без отдельной cron-задачи:

1. `06:30` `morning_prepare.php` — вместе с утренним выпуском выбирает главную
   тему дня (макс. `total`), докачивает статью (`mp_enrich_item` с
   `$keepFullText=true`) и пишет `<дата>-noon.json` со `status=draft`
   и полем `main_story.full_text`.
2. `12:00` `post_cron.php` — хук `noonTryPublish()`:
   - `draft` → запускает `noon_prepare.php` (публицистический промпт,
     2500–3900 знаков, валидатор, обложка 16:9), статус становится `prepared`;
   - `prepared` → `morning_publish.php --label noon --channel ainow`;
   - `published` → повторно не отправляется; слот 12:00 у ainow занят.

Fallback: если файла нет или генерация не удалась, статус остаётся `draft`
и в 12:00 выходит обычный пост плана (если он есть).

## Состав

| Файл | Назначение |
| --- | --- |
| `morning_prepare.php` | сбор, фильтры, скоринг, перевод, генерация, обложка, очередь `<дата>.json` и `<дата>-noon.json` |
| `morning_publish.php` | публикация утреннего слота (07:00) и дневного (`--label noon`) |
| `morning_translate.php` | перевод сюжетов, LLM-цепочка, проверки качества, `mt_image_titles` |
| `morning_cover.php` | обложка PHP/GD, авто-кегль по `imagettfbbox` |
| `morning_image.php` | подбор фонового изображения |
| `morning_telegram_mirror.php` | ручной/служебный проход зеркала |
| `noon_prepare.php` | дневной Deep Dive (12:00) из `main_story.full_text` |
| `post_cron.php` | автопилот плана (12:00 / 19:30 / 20:00, administrator), хук noon |
| `stats_cron.php` | снимки статистики 4 каналов (02:00) |
| `tg_mirror_lib.php` / `tg_mirror_backfill.php` | зеркало ainow → Telegram (текст, до 4000); fresh — по событию, backfill — 16:00, 1 пост/день |
| `tg-relay.php` | релей Telegram, живёт на `0s3.ru/tg-relay/` |
| `na100_config.php` / `na100_validator.php` | конфиг и валидатор (digest/free-режимы) |
| `bot1_webhook_template.php` | шаблон webhook бота `@se14808890_bot` (эксперимент newsbot) |
| `sync_check.py` | сверка sha256 с `/0s3/blogger-cron/` |

## Расписание (МСК)

| Время | Задача |
| --- | --- |
| 02:00 | `stats_cron.php` |
| 06:30 | `morning_prepare.php` |
| 07:00 | `morning_publish.php --channel ainow` |
| 12:00 | `post_cron.php` (Format 1 + хук дневного Deep Dive) |
| 19:30 | `post_cron.php` (посты плана ainow, zabava) |
| 20:00 | `post_cron.php` (catden) |
| вт/чт 09:00 | `post_cron.php` (administrator) |

Таблица времён — `docs/scheduled-tasks.md`.

## История

До 13.12.2026 копии боевых скриптов лежали в каталоге deploy. Каталог удалён:
он был заморожен на 04.12 и содержал устаревшую логику (включая
`mp_noon_prompt()`), что создавало риск откатить боевой конвейер.
Актуальное и единственное зеркало — этот каталог.

## Промпты — только здесь

Тексты промптов (утро, день, перевод, заголовки обложки) не дублируются
в `channels/<slug>/`. Источник истины — PHP в этом каталоге; при правке
меняйте `prompt_version` в очереди. Читаемые копии, если нужны, генерируются
из кода, а не пишутся руками.
