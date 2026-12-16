# План сбора вакансий Avito по городам

## Цель

Собирать вакансии Avito не одним срезом `/rossiya/vakansii` с лимитом ~30
страниц, а по локациям и категориям, чтобы покрыть всю Россию. Первичный обход
выполняется один раз вручную; далее раз в месяц выполняется сверка и добавление
только новых вакансий.

## Принятые решения

- Источник данных — API `app.avito.ru/api/11/items` с ключом из приватного env.
- Список городов берётся со страницы `/regions`: элементы
  `a[data-marker^="city("]` содержат `slug` и название. Это один запрос вместо
  обхода `slocations` по всем городам.
- `avito_location_id` резолвится лениво через `web/1/slocations` отдельной
  командой `avito:resolve-locations` и кэшируется в `avito_locations`.
- Категории вакансий импортируются со страницы `/rossiya/vakansii` в
  `avito_categories` (числовой `avito_category_id`, `filter_params`, url/slug).
  Срезы по категориям нужны в первую очередь для крупных городов, где базовый
  срез упирается в лимит страниц; для маленьких городов достаточно категории 111.
- Куки для `slocations` не храним в env и Git: Playwright-сессия сама получает их
  при открытии страницы Авито, затем вызывает `slocations` из контекста страницы.
- Браузерная сессия привязана к выходному IP шлюза: если IP меняется внутри
  сессии, команда останавливается и не отправляет старые cookies с новым IP.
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
php artisan avito:import-locations
php artisan avito:resolve-locations --limit=50
php artisan avito:plan-slices
php artisan avito:queue-bootstrap
```

Ежемесячная сверка (или вручную, если нужно запустить вне расписания):

```bash
php artisan avito:refresh
```

Оценка объёма без сбора страниц (только первая страница API на локацию):

```bash
php artisan avito:probe-slices --limit=50 --delay-ms=500
```

`probe-slices` ротирует шлюзы из `AVITO_GATEWAY_URLS` или `--gateway`,
переключается на следующий при 429/403, а если все шлюзы недоступны — ждёт
`--wait-seconds` (по умолчанию 120 с) и повторяет до `--cycles` (по умолчанию 5) попыток.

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
- [x] Команда `avito:import-locations` — импорт городов со страницы `/regions`
  (`slug` + имя) без хранения кук.
- [x] Команда `avito:resolve-locations` — ленивый резолв `avito_location_id`
  через `slocations`.
- [x] API-клиент `AvitoApi` для `app.avito.ru/api/11/items` через шлюз.
- [x] Задание `SyncSlice` с режимами первичного обхода и месячной сверки.
- [x] Команды `avito:plan-slices`, `avito:queue-bootstrap`, `avito:refresh`.
- [x] Месячный планировщик `avito:refresh` (1-го числа, 03:00 МСК);
  первичный обход в расписание не входит.
- [x] Команда `avito:probe-slices` и таблица `avito_probe_results` для оценки
  объёма по первой странице API без записи вакансий.
- [ ] Тесты импорта локаций и месячной сверки.

## Открытые проверки

- Ответ `slocations` с пустым `q` после решения PoW-проверки.
- Максимальный номер страницы API при большом `count`.
- Редирект `https://www.avito.ru/{id}` без авторизованных кук.
- Какие поля использовать для пагинации: `count` или `totalCount`; оба
  сохраняются, для обхода страниц ориентир — `count`.
