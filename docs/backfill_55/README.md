# Backfill ainow → tg_neuro — «Избранное | AI Практик»

## Задача
Автоматический зеркал постов ainow (MAX) в Telegram-канал tg_neuro: fresh — сразу после публикации в MAX (синхронный хук), backfill — 1 пост/день в 16:00 MSK (cron → tg_mirror_backfill.php).

## Зачем
Поддержание канала «Избранное | AI Практик» — зеркало свежести и архива.

## Источник кандидатов
`candidates_list.txt`: https://raw.githubusercontent.com/DimaNikolaevi4/MAX/main/docs/backfill_55/candidates_list.txt

## Карта файлов
- `README.md` — этот файл.
- `how_to_fetch.md` — как брать тексты (шаблон ссылки, предупреждения).
- `system_prompt.md` — чистый системный промпт LLM.
- `relay_config.md` — кнопки, CTA-паттерн, обложка, модель.
- `candidates_list.txt` — чистый список имён.
- `checklist_55.md` — главный рабочий чек-лист 55 постов (таблица).

## Статус
Готово к запуску / есть блокеры (требует решения владельца по двум deepseek-файлам).
