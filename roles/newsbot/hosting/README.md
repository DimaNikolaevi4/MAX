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

## Инцидент 13.12.2026

При внедрении «Главной темы дня» боевой `morning_prepare.php` был перезаписан
упрощённой версией. Потерялись: `na100_load_patterns` (fail-closed),
резервная модель/retry, `--model`, динамический `$minLen`, отчётность
ENRICHED/VOLUMES/THIN_DROPPED/BACKFILLED. Вызов несуществующей
`mt_translate_stories()` дал PHP Fatal error — выпуск 13.12 не вышел.
Скрипт восстановлен из копии, сломанная версия сохранена как
`morning_prepare.broken-2026-12-13.php`.

## Сверка зеркала

```bash
python roles/newsbot/hosting/sync_check.py
```

Скрипт сверяет sha256 локальных файлов с `/0s3/blogger-cron/`,
показывает `SAME / DIFF / ONLY-LOCAL / ONLY-HOSTING`.
`noon_prepare.php` помечен как `DRAFT` и в сверке не считается расхождением.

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
