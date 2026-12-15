# План сбора вакансий Avito по городам

## Цель

Собирать вакансии Avito не одним срезом `/rossiya/vakansii` с лимитом ~30
страниц, а по локациям и категориям, чтобы покрыть всю Россию. Первичный обход
выполняется один раз вручную; далее раз в месяц выполняется сверка и добавление
только новых вакансий.

## Принятые решения

- Источник данных — API `app.avito.ru/api/11/items` с ключом из приватного env.
- Локации импортируются через `www.avito.ru/web/1/slocations`; список городов
  вручную не ведётся. Это поисковый endpoint: запросы формируются по названиям
  регионов/городов со страницы `/regions` либо передаются через `--query`.
- Куки для `slocations` не храним в env и Git: Playwright-сессия сама получает их
  при открытии страницы Авито, затем вызывает `slocations` из контекста страницы.
- Публичный URL вакансии храним как `https://www.avito.ru/{id}`; он отдаёт 301
  на канонический адрес и не требует дополнительного запроса при сборе.
- Первичный полный обход — только вручную, не в расписании.
- Месячная сверка — по расписанию; полный пересбор — только ручной командой
  в крайнем случае.
- Существующие вакансии не обновляем и не делаем лишних запросов; добавляем
  только новые.
- Вакансии посредников пропускаем: признак в API —
  `item.value.sellerInfo.employerType == "Посредник"`. Список типов
  настраивается через `AVITO_SKIP_EMPLOYER_TYPES` (по умолчанию `Посредник`).
- Для каждого среза храним `totalCount`, `count`, хеш первой страницы и
  `newest_id`.
- В API одна страница содержит 35 вакансий + баннеры; в ответе есть `count`,
  `totalCount`, `mainCount`, `nextPageId`.
- В API нет публичного URL; есть `id`, `title`, `description`, `price`,
  `address`, `coords`, `time`, `sellerInfo.name`, внутренний `uri`.

## Схема БД

### `avito_locations`

- `avito_location_id` — primary key, ID Авито
- `parent_avito_location_id` — nullable, ссылка на родителя
- `name`
- `depth`
- `is_active`
- timestamps

### `avito_collection_slices`

- `id`
- `location_id` — ссылка на `avito_locations.avito_location_id`
- `category_id` — по умолчанию 111
- `query` — nullable
- `slice_key` — unique
- `state` — `planned|active|exhausted|paused|needs_split`
- `total_count`
- `main_count`
- `pages_seen`
- `next_page`
- `last_page`
- `first_page_hash`
- `newest_source_id`
- `last_checked_at`
- `last_full_scan_at`
- timestamps

## Этапы

1. Миграции локаций и срезов.
2. Playwright-скрипт импорта локаций через `slocations` (без сохранения кук).
3. Команда `avito:import-locations` с рекурсивным обходом по `locationId`.
4. API-клиент `AvitoApi`, задание `SyncSlice`, команды `avito:plan-slices`,
   `avito:queue-bootstrap` и `avito:refresh`.
5. Месячная сверка: первая страница + сравнение счётчиков/хеша, добор только
   новых вакансий; существующие записи не обновляются.
6. Планировщик `avito:refresh` 1-го числа в 03:00 МСК; первичный обход только
   вручную.
7. Тесты: импорт локаций, пагинация API, вставка только новых, расчёт срезов.

## Команды

Первичный запуск (вручную, один раз):

```bash
php artisan avito:import-locations --discover-regions
php artisan avito:plan-slices
php artisan avito:queue-bootstrap
```

Ежемесячная сверка (или вручную, если нужно запустить вне расписания):

```bash
php artisan avito:refresh
```

`avito:refresh` ставит в очередь только завершённые срезы (`state=exhausted`),
проверенные более 28 дней назад. Полный повторный обход — только ручной запуск
после сброса состояния срезов:

```bash
php artisan avito:reset-slices
php artisan avito:queue-bootstrap
```

## Статус реализации

- [x] Миграция `avito_locations` и `avito_collection_slices`.
- [x] Playwright-скрипт `scripts/avito_locations.py` для `slocations` без
  сохранения кук.
- [x] Команда `avito:import-locations` с режимами `--query` и
  `--discover-regions`.
- [x] API-клиент `AvitoApi` для `app.avito.ru/api/11/items` через шлюз.
- [x] Задание `SyncSlice` с режимами первичного обхода и месячной сверки.
- [x] Команды `avito:plan-slices`, `avito:queue-bootstrap`, `avito:refresh`.
- [x] Месячный планировщик `avito:refresh` (1-го числа, 03:00 МСК);
  первичный обход в расписание не входит.
- [ ] Тесты импорта локаций и месячной сверки.

## Открытые проверки

- Ответ `slocations` с пустым `q` после решения PoW-проверки.
- Максимальный номер страницы API при большом `count`.
- Редирект `https://www.avito.ru/{id}` без авторизованных кук.
- Какие поля использовать для пагинации: `count` или `totalCount`; оба
  сохраняются, для обхода страниц ориентир — `count`.
