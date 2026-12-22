# План сбора вакансий Avito по городам

## Цель

Собирать вакансии Avito не одним срезом `/rossiya/vakansii` с лимитом ~30
страниц, а по локациям и категориям, чтобы покрыть всю Россию. Первичный обход
выполняется один раз вручную; далее раз в месяц выполняется сверка и добавление
только новых вакансий.

## Принятые решения

- Источник данных — API `app.avito.ru/api/11/items` с ключом из приватного env.
- Дерево локаций импортируется через `app.avito.ru`:
  `avito:import-locations` рекурсивно обходит
  `/api/3/locations/{id}/children` начиная с `621540` и сохраняет
  `avito_location_id`, `parent_avito_location_id`, имя и `depth` в
  `avito_locations`. Верхний уровень (`depth=0`) — регионы и крупные города;
  дочерние города создаются лениво при дроблении срезов.
- `avito_location_id` для старых строк без ID резолвится через
  `app.avito.ru/web/1/slocations` отдельной командой
  `avito:resolve-locations` и кэшируется в `avito_locations`.
- Категории вакансий импортируются через `app.avito.ru/web/1/category/tree`
  (`categoryId=111`) в `avito_categories` (числовой `avito_category_id`,
  url/slug). Срезы по категориям нужны в первую очередь для крупных городов,
  где базовый срез упирается в лимит страниц; для маленьких городов достаточно
  категории 111.
- Для импорта справочников браузер и cookies не нужны: запросы идут через те же
  шлюзы `AVITO_GATEWAY_URLS`, что и сбор вакансий, без Playwright и PoW-страниц.
  Прямой доступ к `www.avito.ru` с серверных IP закрыт фаерволом Авито.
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

### `avito_companies`

- `id` — внутренний ID компании
- `avito_user_id` — стабильный `sellerInfo.userKey` из API (уникальный)
- `name` — название работодателя
- `url` — ссылка на профиль `https://www.avito.ru/user/{userKey}/profile`
- `employer_type` — тип из API `sellerInfo.employerType` (например, «Прямой работодатель»)
- `reviews_count` — количество отзывов из `sellerInfo.rating` (nullable)
- `last_seen_at` — когда компания последний раз встречалась в выдаче (индекс)
- `created_at`, `updated_at`

Логотип и рейтинг компании в таблицу не сохраняем. План дальнейшего
наполнения профилей компаний — в
[avito-company-profiles-plan.md](avito-company-profiles-plan.md).

В `vacancies` добавлено поле `company_id` (nullable, индекс) — связь с
`avito_companies.id`. Если у продавца нет `userKey` (например, «Частное лицо»),
компания не создаётся и `company_id` остаётся пустым.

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

`probe-slices` остаётся только ручной диагностикой и в рабочем цикле не
используется: список локаций уже известен, а сбор сам сохраняет `count` и
`totalCount` из ответов.

Актуальный алгоритм обхода, ротации двух шлюзов и ленивого дробления срезов
описан в [avito-mobile-proxy-plan.md](avito-mobile-proxy-plan.md).
`avito:refresh` ставит в очередь только завершённые срезы (`state=exhausted`),
проверенные более 28 дней назад, и проходит их заново по страницам без опоры
на хеши и счётчики. Полный повторный обход — только ручной запуск после сброса
состояния срезов:

```bash
php artisan avito:reset-slices
php artisan avito:queue-bootstrap
```

## Статус реализации

- [x] Миграция `avito_locations` и `avito_collection_slices`.
- [x] Команда `avito:import-locations` — рекурсивный импорт дерева локаций
  через `app.avito.ru/api/3/locations/{id}/children` (84 запроса, 9602 записи).
- [x] Команда `avito:resolve-locations` — ленивый резолв `avito_location_id`
  через `app.avito.ru/web/1/slocations` без браузера.
- [x] Команда `avito:import-categories` — импорт 54 категорий вакансий через
  `app.avito.ru/web/1/category/tree?categoryId=111`.
- [x] API-клиент `AvitoApi` для `app.avito.ru/api/11/items` через шлюз.
- [x] Задание `SyncSlice` с режимами первичного обхода и месячной сверки.
- [x] Команды `avito:plan-slices`, `avito:queue-bootstrap`, `avito:refresh`.
- [x] Месячный планировщик `avito:refresh` (1-го числа, 03:00 МСК);
  первичный обход в расписание не входит.
- [x] Команда `avito:probe-slices` и таблица `avito_probe_results` для оценки
  объёма по первой странице API без записи вакансий.
- [ ] Тесты импорта локаций и месячной сверки.

## Открытые проверки

- Категории из `web/1/category/tree` имеют id навигационного дерева сайта
  (`117205…117261`); мобильный API `app.avito.ru/api/11/items` отклоняет их как
  `categoryId` (`incorrect-data`). Для дробления крупных срезов по категориям
  нужно передавать `f`/`params` из `url` выбранной категории или использовать
  фильтр «Профессия» (`params[144170]`).
- Максимальный номер страницы API при большом `count`.
- Редирект `https://www.avito.ru/{id}` без авторизованных кук.
- Какие поля использовать для пагинации: `count` или `totalCount`; оба
  сохраняются, для обхода страниц ориентир — `count`.
