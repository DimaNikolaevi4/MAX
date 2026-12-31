# Расписание публикаций (только хостинг)

> Состояние на 24.12.2026. Локальные задачи Планировщика Windows **полностью
> упразднены**: на машине их больше нет, в репозитории упоминаний и обёрток нет.
> Автоматическая публикация идёт **только через хостинг-крон**. Всё остальное —
> личная правка владельца или действие агента по его прямой просьбе.

Этот файл — единственный источник конкретных времён слотов. `publish_window`
в `roles/blogger/config/channels.json` — только окно догона
(`[start_hour,end_hour]` или `null`), **не** времена публикации.

> **Пауза с 31.12.2026 (до особого распоряжения владельца):** у канала `ainow` отключены утренний (07:00) и дневной (12:00) выпуски. Флаг на хостинге — `/0s3/blogger-data/na100/ainow_morning_noon_pause.json` (файл существует = пауза). `morning_prepare.php`, `morning_publish.php`, `noon_prepare.php` и `post_cron.php` (noonTryPublish и слот 12:00 ainow) при наличии флага выходят без подготовки/публикации. Слот 19:30, остальные каналы и зеркала продолжают работать. Для возобновления — удалить файл-флаг.

## Единая таблица слотов

| Канал / задача | Время (МСК) | Где | Примечание |
| --- | --- | --- | --- |
| na100 (подготовка) | 06:30 | хостинг, `morning_prepare.php` | RSS → ИИ → валидация → обложка → очередь |
| na100 (публикация) | 07:00 | хостинг, `morning_publish.php` | авто-отправка в `ainow`; гейты state/TTL/валидатор |
| ainow | 12:00 | хостинг, `post_cron.php` | кросс-пост Format 1, `publish_time` в посте |
| ainow | 19:30 | хостинг, `post_cron.php` | посты плана |
| ainow | 21:01 | хостинг, `post_cron.php` | серия «Локальные ИИ-инструменты»: отдельная задача крона `1 21 * * *`, `publish_time: 21:00` в посте; код `post_cron.php` не менялся |
| catden | 20:00 | хостинг, `post_cron.php` | единый слот; утренний 07:32 отменён |
| zabava | 19:30 | хостинг, `post_cron.php` | обычно 1 пост/сутки (D3); второй пост допустим; если approved-поста плана на дату нет — `zabava_autorepost.php` обходит пул всех постов канала от старых к новым (курсор в `state/zabava_pool.json`), переиспользование раз в 180 дней, добавляет CTA, публикует копию и удаляет исходник; на конце пула — сверка с каналом и второй проход, при отсутствии кандидатов — стоп |
| administrator | вт/чт 09:00 | хостинг, `post_cron.php` | через `publish_time` в посте |
| Статистика | 02:00 | хостинг, task `stats_cron` → `stats_cron.php` | 4 канала: ainow, na100, zabava, catden |
| Зеркало ainow → Telegram (бэкфилл) | 16:00 | хостинг, `tg_mirror_backfill.php` | 1 старый пост/день, без обложки; прогресс — в `telegram-mirror-state.json` |
| Зеркало ainow → VK (свежие) | 07:00, 12:00, 19:30, 21:01 | хостинг, хуки `morning_publish.php` / `post_cron.php` | сразу после публикации в MAX, только текст, без обложек; прогресс — в `vk-mirror-state.json` |
| Зеркало ainow → VK (бэкфилл) | 16:00 | хостинг, `tg_mirror_backfill.php` → `vkmBackfillRun()` | 1 старый пост/день (`timestamp < 24.12.2026 00:00 МСК`), только текст; прогресс — в `vk-mirror-state.json` |
| Зеркало na100 → VK (все посты) | 07:00, 12:00, 16:00, 19:30, 20:00, 21:01 | хостинг, хуки `morning_publish.php` / `post_cron.php` / `tg_mirror_backfill.php` → `vkmSyncAll('na100')` | ВСЕ посты na100 (решение владельца 27.12.2026): опубликованные — текстом сразу, отложенные из `GET /scheduled-messages` — записью VK с `publish_date = scheduled_at`; CTA `self`/`ainow`; прогресс — в `vk-mirror-state-na100.json` |

**Format 1** — кросс-пост `ainow` в 12:00 МСК: пост `ainow` с полем
`publish_time` во front matter, который хостинг публикует в дневной слот вместо
слота плана `19:30`. Это не особый формат текста: пост подчиняется
`AGENTS.md §0`; термин описывает только время и способ публикации.

## na100 — утренний выпуск

- С 03.12.2026 слот сдвинут на 07:00 (решение владельца; раньше было
  07:30/07:35). На хостинге стоят две ежедневные задачи
  (панель Beget → Планировщик заданий):
  `30 6 * * *` — подготовка:
  `/usr/local/bin/php8.3 /home/m/mitiba/0s3/blogger-cron/morning_prepare.php >> /home/m/mitiba/0s3/blogger-data/na100/morning_cron.log 2>&1`.
  Она готовит выпуск: RSS → факты → перевод → модель → валидатор → обложка →
  очередь `<дата>.json`.
- Вторая задача `0 7 * * *` — публикация:
  `/usr/local/bin/php8.3 /home/m/mitiba/0s3/blogger-cron/morning_publish.php --channel ainow >> /home/m/mitiba/0s3/blogger-data/na100/morning_publish_cron.log 2>&1`.
  Она публикует подготовленный пост автоматически в 07:00 МСК; перед отправкой
  проверяются lock, `status=prepared`, отсутствие записи в state, TTL 36 ч,
  валидатор и наличие обложки. Повторная публикация того же `post_id` блокируется
  через state. Ручная публикация по-прежнему возможна той же командой с `--dry`.
- Результат сборки и отправки смотрится в `blogger-data/na100/`:
  `report-<дата>.txt`, `<дата>.json`, `publish-report-<дата>.txt`,
  `translation-usage-<дата>.json`, логи `morning_cron.log` и
  `morning_publish_cron.log`.
- Старая схема с локальным таймером и ручным дайджестом из `digests/` упразднена.

## VK-зеркало ainow и na100

С 24.12.2026 текстовое зеркало `ainow → VK` (сообщество `AI`, `group_id 244506301`)
работает на хостинге: свежие посты уходят в VK сразу после успешной публикации в
MAX в окнах 07:00, 12:00, 19:30 и 21:01 (хуки в `morning_publish.php` и
`post_cron.php`); старые — по одному в сутки в окне 16:00 через
`tg_mirror_backfill.php` → `vkmBackfillRun()`. Только plain text, CTA с двумя
ссылками (VK + MAX), обложки не используются. Токен —
`/0s3/blogger-data/vk_ainow_token.txt`, состояние —
`/0s3/blogger-data/vk-mirror-state.json`.

С 27.12.2026 на хостинге работает текстовое зеркало `na100 → VK` (новое
сообщество `club244523269`, `group_id 244523269`) — **все посты**. Функция
`vkmSyncAll('na100', ...)` вызывается в окнах 07:00, 12:00, 16:00, 19:30,
20:00, 21:01 (хуки в `morning_publish.php`, `post_cron.php`,
`tg_mirror_backfill.php`; новых cron-записей нет): зеркалит все неотзеркаленные
опубликованные сообщения MAX и планирует отложенные записи VK (`wall.post` с
`publish_date = scheduled_at`) для сообщений из `GET /scheduled-messages`.
CTA определяется по `markup` MAX: `self` → VK/MAX `na100`, `ainow` → VK/MAX
`ainow`. Токен — `/0s3/blogger-data/vk_na100_token.txt`, состояние —
`/0s3/blogger-data/vk-mirror-state-na100.json` (отдельные lock и логи
`vk-mirror-na100-*`). Ручной запуск: `php vk_mirror_na100_sync.php` (DRY),
`--run`, `--limit=N`. Бэкфилл 27.12.2026: 14 опубликованных + 6 отложенных
постов (все 20 на тот момент) — `/wall-244523269_2…21`.

## Календарь блогера

`docs/blogger-calendar.md` обновляется агентом по просьбе владельца:
`py roles/blogger/tools/build_calendar.py --push`. Никаких фоновых задач нет.

## Хостинг-скрипты

Рабочие копии лежат в `roles/blogger/hosting/`: `post_cron.php`, `stats_cron.php`,
`tg-relay.php` (подробности — `roles/blogger/hosting/README.md`). Скрипты читают посты из
`main`, состояние — из `/0s3/blogger-data/state/`, токены — с хостинга вне
webroot. Web-обёртка `post_web.php?s=<secret>` работает в DRY без `go=1`;
реальный запуск — `go=1` либо вызов из cron.

Правила формата в PHP-кропе — подмножество `shared/format_core.py`; при
расхождении источник истины — `AGENTS.md §0`.

## История

Раньше часть публикаций и статистика выполнялись локальными задачами Windows;
они удалены. Старые протоколы перенесены в `docs/archive/` и не нормативны.
