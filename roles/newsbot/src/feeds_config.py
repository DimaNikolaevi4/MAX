# feeds_config.py — источники с весами и словарь отбора новостей (AI & Tech)

FEEDS = {
    "habr_ai":    {"url": "https://habr.com/ru/rss/hubs/artificial_intelligence/articles/?fl=ru", "weight": 1.5},
    "habr_news":  {"url": "https://habr.com/ru/rss/news/?fl=ru",                                  "weight": 1.0},
    "habr_best":  {"url": "https://habr.com/ru/rss/best/daily/?fl=ru",                            "weight": 1.0},
    "vc_all":     {"url": "https://vc.ru/rss/all",                                                "weight": 0.8},
    "opennet":    {"url": "https://www.opennet.ru/opennews/opennews_all_utf.rss",                 "weight": 0.9},
    "opennet_sw": {"url": "https://www.opennet.ru/opennews/opennews_prog.rss",                    "weight": 0.7},
    "lenta":      {"url": "https://lenta.ru/rss/",                                                "weight": 0.4},
}

# Ключевые слова: вес — насколько сильно тему поднимает.
KEYWORDS = {
    3.0: ["gpt", "gemini", "claude", "llama", "deepseek", "qwen", "gigachat",
          "yandexgpt", "мистраль", "openai", "anthropic"],
    2.0: ["нейросет", "искусственн", "llm", "модель", "агент", "чип",
          "gpu", "nvidia", "законопроект", "запрет", "санкции"],
    1.0: ["стартап", "инвест", "патент", "робот", "дрон", "сервер", 
          "data center", "дата-центр", "релиз", "бета", "open source"],
}

# Слова-шум: минус-вес, чтобы отсекать проходные новости
NEGATIVE_KEYWORDS = {
    -2.0: ["акции компании выросли", "купил картину", "шоу", "звезда", "скандал", "гороскоп"],
}

SCORE_THRESHOLD = 3.0        # порог отсечения
DEDUP_FILE = "pnews_seen.json"
FEED_HEALTH_FILE = "pnews_health.json"
