# Конфиг tg-relay для backfill 55

- channel: tg_neuro («Избранное | AI Практик»)
- schedule: 1 пост/день, 16:00 MSK
- buttons:
  - { label: "Мы в Telegram", url: "https://t.me/Neuro_Animation_Studio" }   # ⚠ подтвердить
  - { label: "Мы в MAX",      url: "https://max.ru/channel_ainow" }
- cover: брать cover_url из JSON; если null — публиковать без обложки
- model: Cloudflare gpt-oss-120b (fallback: любая доступная LLM)
