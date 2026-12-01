# WB Sync

Приложение для синхронизации данных (продажи, заказы, остатки, поставки) с Wildberries через API.

Стек: PHP 8.2, Laravel 12, MySQL 5.7 (порт 3308), Docker.

## Быстрый старт

### 1. Запуск

```bash
docker-compose up -d --build
docker-compose logs -f app   # дождаться строки "fpm is running" (первый запуск ~1 мин)
```

При старте контейнер `app` сам ([docker/entrypoint.sh](docker/entrypoint.sh)):
создаёт `.env` из `.env.example` (если его нет), выполняет `composer install`, генерирует `APP_KEY`,
дожидается MySQL и применяет миграции. Контейнер `scheduler` запускается после этого.

Приложение: http://localhost:8080, MySQL: `localhost:3308` (`wb_user` / `1111`, БД `wb_sync`).

### 2. Создание базовых сущностей

Порядок важен: тип токена → API-сервис → компания → аккаунт → токен.

```bash
docker-compose exec app php artisan token-type:create "WB API Token" "wb_api_token"
docker-compose exec app php artisan api-service:create "Wildberries API" "wildberries" "http://109.73.206.144:6969" --active
docker-compose exec app php artisan company:create "Моя Компания" "Wildberries интеграция"
docker-compose exec app php artisan account:create 1 1 "Основной аккаунт" --active
docker-compose exec app php artisan token:create 1 "Основной токен" "ВАШ_ТОКЕН" --token_type=wb_api_token --active
```

Аргументы:
- `account:create {company_id} {api_service_id} {name} [--active]`;
- `token:create {account_id} {name} {token_value} [--token_type=wb_api_token] [--active]`.
  При `--active` остальные токены этого типа у аккаунта деактивируются.

Посмотреть созданное: `account:list`, `token:list`, `token-type:list`.

### 3. Синхронизация

```bash
# Все типы данных для аккаунта за период
docker-compose exec app php artisan wb:sync all --account_id=1 --dateFrom=2025-09-24 --dateTo=2025-09-24

# Один тип данных
docker-compose exec app php artisan wb:sync sales --account_id=1 --dateFrom=2025-09-24 --dateTo=2025-09-24

# Все активные аккаунты (без --account_id)
docker-compose exec app php artisan wb:sync-all all
```

Проверить результат:

```bash
docker-compose exec db mysql -P3308 -uwb_user -p1111 wb_sync \
  -e "select 'sales', count(*) from sales union all select 'orders', count(*) from orders union all select 'stocks', count(*) from stocks union all select 'incomes', count(*) from incomes;"
```

## Ежедневное обновление (Scheduler)

`wb:update-daily` запускается автоматически **в 01:00 и 13:00 по МСК** контейнером `scheduler`
(`php artisan schedule:work`). Расписание описано в [routes/console.php](routes/console.php).

```bash
# Проверить расписание
docker-compose exec app php artisan schedule:list

# Запустить вручную
docker-compose exec app php artisan wb:update-daily                 # все активные аккаунты
docker-compose exec app php artisan wb:update-daily --account_id=1  # один аккаунт
```

Глубина обновления: продажи и заказы — 7 дней, поставки — 30 дней, остатки — на текущий день.
Лог планировщика: `storage/logs/wb-update.log`.

## Сырые данные: выгрузка и повторная обработка

Помимо `wb:sync` (выгрузка + сохранение за один шаг), можно разделить этапы:

```bash
# 1. Только выгрузить ответы API в raw_responses
docker-compose exec app php artisan wb:fetch-all --account_id=1 --dateFrom=2025-09-24 --dateTo=2025-09-24

# 2. Разобрать raw_responses в таблицы sales/orders/stocks/incomes
docker-compose exec app php artisan wb:process-raw --account_id=1 --fresh
```

Параметры `wb:process-raw` (период относится к дате выгрузки):

```bash
wb:process-raw --account_id=1                                          # выгрузки за последние 7 дней
wb:process-raw --account_id=1 --dateFrom=3                             # за последние 3 дня
wb:process-raw --account_id=1 --dateFrom=2025-01-15 --dateTo=2025-01-20
wb:process-raw --account_id=1 --chunk=50                               # размер батча
```

Обработка идемпотентна: повторный запуск обновляет записи, а не создаёт дубли.

## Команды

| Команда | Описание | Параметры |
|---------|----------|-----------|
| `wb:sync` | Выгрузка и сохранение данных | `type` (sales, orders, stocks, incomes, all), `--account_id`, `--all-accounts`, `--dateFrom`, `--dateTo` |
| `wb:sync-all` | То же, по умолчанию для всех активных аккаунтов | `type`, `--account_id`, `--dateFrom`, `--dateTo` |
| `wb:update-daily` | Регулярное обновление (планировщик) | `--account_id`, `--all-accounts` |
| `wb:fetch-sales` | Инкрементальная выгрузка продаж (с даты последней продажи в БД) | `--account_id`, `--dateFrom`, `--dateTo` |
| `wb:fetch-all` | Выгрузка всех типов в `raw_responses` | `--account_id`, `--dateFrom`, `--dateTo` |
| `wb:process-raw` | Разбор `raw_responses` | `--account_id`, `--dateFrom`, `--dateTo`, `--fresh`, `--chunk` |

Даты — в формате `YYYY-MM-DD`. По умолчанию `dateFrom` — вчера, `dateTo` — сегодня.
При ошибке команды возвращают ненулевой код выхода.

## Тесты

```bash
docker-compose exec app php artisan test
```

Тесты используют SQLite в памяти (принудительно, см. `phpunit.xml`) и подменённый HTTP-слой:
рабочая база MySQL и реальный API не затрагиваются.
Покрыто: пагинация, повторы запросов (429/5xx/сетевые ошибки, `Retry-After`), отсутствие повторов на 4xx,
маскирование токена в логах, сохранение всех типов данных, идемпотентность, изоляция аккаунтов,
команды `wb:*`, расписание планировщика.

## Особенности

- **Хранение данных**
  - Ключевые поля вынесены в колонки, полная запись API сохраняется в `payload` (JSON).
  - Уникальность: продажи — `sale_id`; заказы — `g_number` + `odid`; остатки — дата + баркод + склад;
    поставки — `income_id` + баркод + склад (все ключи — в рамках аккаунта).
  - Сохранение через upsert: повторная синхронизация не создаёт дублей.
- **Обработка ошибок API**
  - 429 и 5xx, таймауты и сетевые ошибки повторяются с экспоненциальной задержкой и джиттером
    (до 6 попыток, учитывается заголовок `Retry-After`).
  - Остальные 4xx (неверный токен, неверные параметры) не повторяются.
  - Если попытки исчерпаны, синхронизация завершается ошибкой, а не сохраняет неполные данные.
- **Логирование**: `INFO`/`WARN`/`ERROR` в консоль и `storage/logs/laravel.log`, `DEBUG` — только при `APP_DEBUG=true`.
  Токен в логах маскируется.
- **Архитектура**: компании → аккаунты → токены / API-сервисы; клиент API создаётся под аккаунт
  через `WbApiClientFactory`; преобразование записей API — в `WbRecordMapper`.

## Настройки (.env)

| Переменная | По умолчанию | Описание |
|------------|--------------|----------|
| `WB_API_HOST` | `http://109.73.206.144:6969` | Запасной хост, если у аккаунта не задан API-сервис |
| `WB_API_KEY` | — | Запасной токен, если у аккаунта нет активного |
| `WB_API_TIMEOUT` | 30 | Таймаут запроса, сек |
| `WB_API_MAX_ATTEMPTS` | 6 | Максимум попыток на запрос |
| `WB_API_PAGE_LIMIT` | 500 | Записей на страницу |

## Структура проекта

```
app/
├── Console/Commands/     # Artisan-команды (wb:*, account:*, token:*, ...)
├── Models/               # Eloquent-модели (Account, Token, Sale, Order, Stock, Income, ...)
├── Repositories/         # SaleRepository
└── Services/             # WbApiClient, WbApiClientFactory, WbSyncService, WbRecordMapper
routes/console.php        # Расписание планировщика
tests/                    # Unit- и Feature-тесты
```
