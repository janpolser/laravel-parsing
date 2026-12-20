# Ключ мобильного API Avito: автодобыча и ротация

Документ описывает, как пайплайн `app.avito.ru/api/<version>/items` получает
публичный ключ клиента (`key`) автоматически, без ручного копирования из
DevTools и без официального OAuth-кабинета.

## Зачем это нужно

Мобильный публичный API Авито быстрее и полнее SSR-страниц, но требует два
меняющихся параметра:

1. `key` — публичный ключ клиента, зашитый в приложение/бандл;
2. версию API в пути (`/api/11/items`), которая растёт с обновлениями приложения.

Ключ не секретный, но живёт до обновления приложения. Раньше он задавался
вручную через `AVITO_APP_API_KEY`; теперь это только bootstrap-значение, а
рабочий ключ добывается, проверяется и хранится в `avito_client_keys`.

## Проверенное поведение API (2026-12-18)

Запрос: `GET https://app.avito.ru/api/11/items?key=<key>&query=test&limit=1`
с заголовками мобильного приложения.

| Ответ | Тело | Трактовка |
|---|---|---|
| `200` | `{"status":"ok","result":{…}}` | ключ рабочий |
| `403` | `{"error":{"code":403,"message":"Неизвестный ключ"}}` | ключ неверный или отозван |
| `400` | `{"error":…,"message":"Пожалуйста, обновите приложение…"}` | ключ верный, версия API устарела |
| `429` | `{"too-many-requests":{…}}` | IP упёрся в фаервол, ключ не проверить |
| `403` + HTML | страница «Доступ ограничен» | фаервол/Qrator, ключ не проверить |

`app.avito.ru` не закрыт Qrator-челленджем (в отличие от `m.avito.ru`), поэтому
проверка ключа работает даже без прокси. `429` — ограничение по IP, а не по
ключу: лечится паузой и шлюзом из `AVITO_GATEWAY_URL(S)`.

## Откуда берётся ключ

В сборке `2026.101.0` ключ лежит в `classes15.dex` как параметр служебного
запроса `api/1/onboarding/beduin?key=…`. Параллельно приложение умеет получать
его из remote config (`getMobileApiKey` → `com.avito.android.remote.config`),
поэтому источник не гарантирован от релиза к релизу. Источники идут по
возрастанию стоимости, и берётся первый валидный:

1. `AVITO_APP_API_KEY` — bootstrap-ключ на случай холодного старта;
2. последний активный ключ из `avito_client_keys`;
3. remote config приложения `GET /api/4/config/get` (перебор наборов параметров,
   берётся ответ, где есть `mobileApiKey`);
4. мобильная веб-версия `m.avito.ru` и её js-чанки (ключ как `?key=`);
5. APK: локальная папка `AVITO_APK_DIR` (ручная загрузка) или зеркало
   `AVITO_APK_URL` (по умолчанию APKPure). Архив распаковывается `ZipArchive`,
   строки ищутся в `classes*.dex`, `resources.arsc`, `assets/*.json|properties`,
   `lib/**/*.so`; вложенные `*.apk` внутри `.xapk/.apks` тоже просматриваются.

Кандидаты сортируются по весу: `?key=` (10) → `mobileApiKey/clientKey/apiKey` (8)
→ безымянные строки 32–80 символов (1). Дальше — только проверка живым запросом.
Полный скан `2026.101.0` (~377 МБ) занимает ~3 секунды, кандидатов с весом 10
в этой сборке ровно один.

### Почему не Frida/митапрокси

MITM-перехват приложения или Frida-хук `getMobileApiKey` дают гарантию, но
требуют эмулятор, отключение pinning и отдельный сервер. Для ротации раз в
сутки это избыточно: бандл и APK отдают тот же ключ обычным HTTPS.

## Компоненты

| Слой | Файл |
|---|---|
| Миграция | `database/migrations/avito/2026_12_18_000000_create_avito_client_keys_table.php` |
| Модель (`connection=avito`) | `app/Models/AvitoClientKey.php` |
| Оркестратор, кэш, отказы | `app/Services/Avito/ClientKeyManager.php` |
| Проверка ключа и версии API | `app/Services/Avito/ClientKeyValidator.php` |
| Извлечение кандидатов | `app/Services/Avito/ClientKeyExtractor.php` |
| Источники: config / web / APK | `app/Services/Avito/RemoteConfigProvider.php`, `MobileWebProvider.php`, `ApkProvider.php` |
| Шлюзы | `app/Services/Avito/ProxyPool.php` |
| Джоба | `app/Jobs/Avito/RefreshClientKey.php` (очередь `avito`) |
| Команда | `app/Console/Commands/Avito/ClientKey.php` |
| Потребитель | `app/Services/Avito/AvitoApi.php` + `SearchUrl.php` |

Ключ хранится в отдельной БД Avito (`avito_client_keys`). Таблицу создаёт
`php artisan avito:storage-init` вместе с остальными миграциями Avito.

## Эксплуатация

```bash
# посмотреть ключи (ключ маскируется)
php artisan avito:client-key status

# найти и проверить, без записи
php artisan avito:client-key refresh --dry-run --source=apk

# проверить конкретный APK/XAPK
php artisan avito:client-key refresh --source=manual --apk=/path/app.xapk

# импортировать известный ключ (проверяется перед записью)
php artisan avito:client-key import --key=...

# фоном, в очередь avito
php artisan avito:client-key refresh --async
```

Расписание: ежедневно в `04:10` Europe/Moscow, с `withoutOverlapping(180)`.
Раз в сутки достаточно: ключ меняется только с релизом приложения.
Ручной `--apk` и `--dry-run` всегда собирают кандидатов заново; обычный
`refresh` свежего активного ключа только перепроверяет его (~1 секунда)
и не скачивает APK.

`AvitoApi::fetch()` сам подставляет текущий ключ и версию из
`ClientKeyManager`, а на `403 «Неизвестный ключ»` один раз меняет ключ
и повторяет запрос. `AVITO_APP_SEARCH_URL` по-прежнему имеет приоритет
и используется как есть.

## Отказы и деградация

- `403 Неизвестный ключ` → `markRejected()`: +1 к `failures`, после
  `AVITO_CLIENT_KEY_REJECT_AFTER` (3) статус `rejected`, кэш сбрасывается,
  ставится джоба обновления.
- `429`/фаервол на проверке → после трёх блокировок подряд обновление
  прекращается с сообщением «нужен шлюз».
- Все источники пусты → остаётся прежний ключ в БД/env, в лог уходит warning;
  сбор продолжается до фактического отказа API.
- Ключ считается свежим `AVITO_CLIENT_KEY_TTL` (6 часов); устаревший активный
  ключ провоцирует фоновое обновление, но не блокирует сбор.
- Один ключ активен всегда: при сохранении нового прежние помечаются `stale`.

## Настройки

| Переменная | Смысл |
|---|---|
| `AVITO_APP_API_KEY` | bootstrap-ключ (необязательно) |
| `AVITO_APP_API_VERSION` | стартовая версия API (11) |
| `AVITO_MOBILE_API_MAX_VERSION` | верхняя граница перебора версий (60) |
| `AVITO_MOBILE_APP_VERSION`, `AVITO_MOBILE_APP_BUILD` | заголовки клиента |
| `AVITO_GATEWAY_URL(S)`, `SCRAPER_PROXY_URLS` | шлюзы для проверок (уже используются сбором) |
| `AVITO_MOBILE_API_VALIDATION_DELAY_MS` | пауза между проверками (3000) |
| `AVITO_APK_URL`, `AVITO_APK_DIR` | зеркало и локальная папка APK |
| `AVITO_APK_VIA_PROXY` | качать APK через шлюз (по умолчанию нет) |
| `AVITO_APK_MAX_DOWNLOAD_MB`, `AVITO_APK_MAX_SCAN_MB` | лимиты скачивания/распаковки |
| `AVITO_CLIENT_KEY_TTL` | срок свежести ключа (21600) |
| `AVITO_CLIENT_KEY_REJECT_AFTER` | отказов до `rejected` (3) |
| `AVITO_CLIENT_KEY_VALIDATION_ATTEMPTS` | лимит проверок за прогон (40) |

## Ограничения и риски

- Контракт `/api/4/config/get` не документирован; перебор параметров может
  перестать работать. Тогда остаются бандл и APK — их диагностируют
  `--dry-run` и лог.
- APK весит ~380 МБ. Напрямую с APKPure датацентровый IP проходит; через
  мобильный шлюз скачивание тратит трафик, поэтому `AVITO_APK_VIA_PROXY=false`
  по умолчанию.
- Официальный API (OAuth `client_id/client_secret`) и мобильный ключ — разные
  вещи: этот контур не заменяет доступ к кабинету продавца.
- Ключ публичный, но не вечный: менять версию API приходится вместе с ключом,
  иначе API отвечает `400`.
- Avito может менять заголовки/эндпоинты. Диагностика: `--dry-run` показывает
  кандидатов и веса, `status` — историю проверок.

## Что проверено

- Ответы `200/400/403/429` на `app.avito.ru/api/11/items`.
- Из APK `2026.101.0` извлечён ключ (`classes15.dex`,
  `api/1/onboarding/beduin?key=…`), запрос с ним вернул `200` и JSON поиска.
- Полный скан APK `ZipArchive`-ом: ~3 секунды, один кандидат с весом 10.
- Скачивание APK с APKPure потоком в файл.
- Тесты: извлечение из dex/вложенного apk, отсев цифровых строк и заливок,
  сохранение ключа, повышение версии API, перевод ключа в `rejected`,
  подстановка ключа в `SearchUrl` и повтор запроса в `AvitoApi`.
