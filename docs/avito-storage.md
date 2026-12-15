# Локальный контейнер для вакансий Avito

Хранилище запускается отдельно от других сервисов: PostgreSQL в контейнере с собственным Docker-томом. Порт `127.0.0.1:55432` доступен только на локальном компьютере. Данные в томе сохраняются при перезапуске контейнера.

Локальные параметры подключения лежат в игнорируемом Git файле `storage/app/private/avito/docker.env`. Для запуска и остановки:

```bash
docker compose --project-name laravel-avito-local --env-file storage/app/private/avito/docker.env -f docker-compose.avito.yml up -d
docker compose --project-name laravel-avito-local --env-file storage/app/private/avito/docker.env -f docker-compose.avito.yml stop
```

Для Laravel нужен PDO PostgreSQL. После передачи параметров из этого файла в окружение команда `php artisan avito:storage-init` создаёт таблицы. Контейнер приложения должен иметь доступ к контейнеру БД по сети; адрес `127.0.0.1` подходит для PHP, запущенного непосредственно на компьютере.

Для пробной загрузки задайте `AVITO_APP_API_KEY` в закрытом файле окружения. Базовый адрес и параметры поиска находятся в коде; `AVITO_APP_LOCATION_ID`, `AVITO_APP_PAGE` и `AVITO_APP_CONTEXT` можно настроить отдельно. Команда поддерживает `--page=2` и `--location=648760`. Прежний `AVITO_APP_SEARCH_URL` поддерживается для совместимости и имеет приоритет; удалите его из окружения, чтобы использовать отдельный ключ. Ключ и полный URL не должны попадать в Git, журналы или отчёты. `php artisan avito:collect-sample --limit=10` делает один запрос и сохраняет не более 20 ID и названий. При HTTP 403 или 429 команда останавливается без повторов. Мобильные ссылки не сохраняются как публичные, описания и контакты не импортируются. Команда не включена в расписание и не публикует фид.

В командах сбора Artisan действует `RequestGuard`. Между запросами
выдерживается случайная пауза 15–30 секунд (`AVITO_REQUEST_DELAY_MIN_MS` и
`AVITO_REQUEST_DELAY_MAX_MS`), параллельные запросы запрещены.
Состояние хранится в PostgreSQL. После HTTP 403 запросы блокируются до ручной
команды `php artisan avito:resume-requests`, которая не обращается к Avito.
После HTTP 429 сбор приостанавливается минимум на сутки или до более
позднего срока из `Retry-After`. Команда снятия блокировки учитывает эту паузу.
Сетевые ошибки не повторяются автоматически. На соединение
отводится до 10 секунд, на весь запрос — до 30 секунд.

После обновления кода выполните `php artisan avito:storage-init`, чтобы создать
таблицу состояния ограничителя, очередь `jobs` и таблицу `failed_jobs` в базе
Avito.

### Очередь и воркер

Сервис `avito-worker` берёт задания из очереди `avito` в PostgreSQL-контейнере,
загружает публичную страницу вакансий в Chromium под Xvfb через шлюз и сохраняет
карточки в `vacancies`. Задание выполняется под общим `RequestGuard`, поэтому
пауза и остановки при 403/429 действуют и для очереди.

```bash
docker compose --project-name laravel-avito-local \
  --env-file storage/app/private/avito/docker.env \
  -f docker-compose.avito.yml up -d

docker compose --project-name laravel-avito-local \
  --env-file storage/app/private/avito/docker.env \
  -f docker-compose.avito.yml exec avito-worker \
  php artisan avito:queue-pages --from=1 --to=30 --chain
```

`--chain` ставит следующую страницу только после успешной обработки текущей;
без него в очередь добавляется весь диапазон сразу. Для шлюза Univac добавьте
`-f docker-compose.avito-gateway.yml`; либо задайте `AVITO_GATEWAY_URL` в
окружении Compose. Для локальной проверки через шлюз на интерфейсе ISP можно
использовать адрес хоста `http://172.17.0.1:18085`, доступный из контейнера.
При 429 цепочка останавливается, а `paused_until` сохраняется в `request_state`;
продолжайте только после окончания паузы.

### Фид

Для больших объёмов фид не пишется одним XML. Команда `avito:feed` читает
`vacancies` потоково, режет на шарды и сжимает их gzip:

```bash
php artisan avito:feed --shard-size=50000 --keep=2
```

Публикация атомарно обновляет `storage/app/public/avito/latest` (символическая
ссылка на версию в `releases`). В версии лежат `part-00001.xml.gz`,
`manifest.json` с количеством записей, размерами и sha256 и `index.xml` со
списком шардов. Предыдущие версии хранятся согласно `--keep`. Команда включена
в расписание на последний день месяца в 07:00 Europe/Moscow.

### Разовая браузерная проверка

Команда `--live` открывает страницу один раз через Playwright. Оба режима
работают без PHP и PostgreSQL. Проверка не читает и не изменяет `request_state`.
По умолчанию Chromium использует прямое подключение.

```bash
python /var/www/scripts/avito_pipeline_test.py --live --route direct
```

Автоматическую проверку браузера (HTTP 439 и страницу proof-of-work) команда
ожидает до 20 секунд, не считая её отказом. Если для её прохождения нужен
видимый Chromium, добавьте `--headful`; на сервере без дисплея запускайте через
`xvfb-run`. Отказом считаются HTTP 403 или 429 основной страницы или списка
`/api/11/items`.

В режиме шлюза runner берёт первый непустой адрес из `SCRAPER_PROXY_URLS`
(разделитель — запятая или перевод строки). При наличии `AVITO_GATEWAY_URL`
используется этот явно заданный адрес. Передайте переменную через окружение
Compose или его `--env-file`. Параметры из окружения другого проекта
автоматически в runner не попадают.

```bash
python /var/www/scripts/avito_pipeline_test.py --live --route gateway
```

Адрес должен быть доступен из контейнера. Режим поддерживает HTTP и SOCKS5 без
аутентификации. При изменении файла окружения Compose пересоздайте только
`avito-runner` или передайте переменную на один запуск через `docker exec -e`.
При HTTP 403 или 429 команда завершает проверку с кодом 1 и выводит
маршрут, источник отказа и значение `Retry-After` для диагностики.
Автоматических повторов и смены маршрута нет.

Для общего шлюза Univac добавьте к запуску Compose файл
`-f docker-compose.avito-gateway.yml` после `-f docker-compose.avito.yml`.
Внешняя сеть `univac-avito-gateways` должна существовать, а шлюзы Univac
должны быть подключены к ней с именами `proxy_gateway_1` и `proxy_gateway_2`.
Например, для контейнеров локального стенда Univac:

```bash
docker network create univac-avito-gateways
docker network connect --alias proxy_gateway_1 univac-avito-gateways univac-proxy-gateway-proxy_gateway_1-1
docker network connect --alias proxy_gateway_2 univac-avito-gateways univac-proxy-gateway-proxy_gateway_2-1
```

Если `docker` по умолчанию обращается к недоступному Docker Desktop, укажите
`--context default` или `DOCKER_HOST=unix:///var/run/docker.sock`. После
подключения проверьте, что из `avito-runner` резолвятся оба имени шлюзов.
По умолчанию этот файл выбирает первый шлюз. Для разовой проверки через
второй передайте `docker exec -e AVITO_GATEWAY_URL=http://proxy_gateway_2:8080`.
Перед обращением к Avito проверьте `blocked` и `paused_until` в `request_state`.
Во время паузы не запускайте `--live` ни через один маршрут. Если IP шлюза уже
заблокирован, Avito вернёт HTTP 429 на основную страницу; это не ошибка
подключения шлюза, а отказ конкретного исходящего адреса.

При отказе или проверке доступа команда ищет
известные фразы в заголовке и тексте, проверяет наличие элементов CAPTCHA
и сохраняет снимок видимой области в `storage/app/private/avito/denial-*.png`.
Снимок может содержать данные страницы. В консоль попадает только путь к нему.
