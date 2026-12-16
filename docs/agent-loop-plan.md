# План размещения agent loop для починки парсеров

Статус: **планирование**. На сервере пока ничего не изменено.

## Цель

Разместить на сервере автономный цикл, который находит сбои парсеров
`laravel-parsing`, анализирует их и готовит отчёт + патч. Парсер Avito и всё,
что связано с Avito, полностью исключены из области работы.

На первом этапе loop только обнаруживает сбой и создаёт ветку/патч/отчёт.
Применение исправлений в прод — вручную. Автоматическое применение возможно
позже, после накопления статистики и отдельного решения.

## Принятые решения

- Loop и агентский контейнер живут в этом же репозитории:
  - `agent-loop/` — сканер, оркестратор, промпты, конфиг источников;
  - `docker/agent/Dockerfile` — образ агента на базе PHP-образа проекта +
    `opencode`;
  - `docker-compose.agent.yml` — отдельный compose-файл агента, не входит в
    основной прод-стек;
  - `docs/agent-loop-plan.md` — этот план.
- Runtime-данные и секреты хранятся на сервере вне git:
  `/home/deploy/agent-loop/{state,runs,reports,secrets,workspace}`.
- Провайдер — существующий кастомный провайдер, ключ выносится только в
  серверный `secrets/agent.env` с правами `0600` и монтируется в контейнер
  read-only.
- Агент не запускается в основном `docker-compose.yml` и не имеет доступа к
  прод-контейнерам, `docker.sock`, sudo и другим проектам сервера.
- Сейчас включён режим **только отчёт и патч**: `AUTO_APPLY=false`,
  прод-репозиторий не изменяется.
- По каждой ветке создаётся отдельный markdown-отчёт с описанием причины,
  изменений, тестов и способа применения/отката.
- Диагностические HTTP-запросы: по умолчанию 0; максимум 1–2 запроса, только
  для источников без защитных маркеров и без признаков 403/429/captcha.
- Расписание цикла: раз в 20 минут, один активный запуск (`flock`), одна
  итерация = один источник, таймаут агента 30–45 минут.
- Для диагностики можно выдать отдельные ограниченные доступы:
  read-only пользователь БД `laravel_parsing` и отдельные диагностические
  прокси. Боевые прокси `HIREHI_PROXIES` и `GOSSLUZHBA_*` агенту не выдаются.

## Текущая картина на сервере

Сервер доступен как `deploy@80.93.187.99`.

- ОС: Ubuntu 24.04, 12 CPU, 64 GB RAM, свободно около 900 GB.
- Docker 29.8.1, пользователь `deploy` состоит в группах `docker` и `sudo`.
- На хосте нет php/node/opencode; есть python3, git, docker.
- Прод-репозиторий: `/home/deploy/apps/production/laravel-parsing`,
  ветка `master` (`531b36a`), remote `github.com/janpolser/laravel-parsing`.
- Прод-стек: `vacancies-parsing` (PHP 8.4 + supercronic, запускает
  `schedule:run` раз в час), `laravel-parsing-gossluzhba-runner-1`, отдельный
  compose-проект Avito `laravel-avito-server-2`.
- Фиды: `storage/app/public/<source>/latest/*.tar`.
- В прод-образе нет dev-зависимостей (`pest`, `pint`) — для агента нужен
  отдельный workspace с dev-vendor.
- В рабочем дереве сервера есть untracked-файлы `CollectVacancies.php` и
  `docker-compose.override.yml`; их нельзя затирать.

Примеры реальных сбоев для проверки сканера:

- `wb`: последний архив 28.11, 12.12 команда завершилась с exit code 1;
- `gossluzhba`: архив 10.11, 13.12 ошибка подключения к локальному прокси
  `127.0.0.1:19080` — это инфраструктурная проблема, не код;
- `magnit`: запуск 15.12 в 07:00 всё ещё выполняется более 9 часов, последний
  архив 08.11 — пока идёт работа, сбой не фиксировать;
- `hirehi`: активны защитные маркеры `hirehi.pause_until` и
  `hirehi.probe_completed`, архив 12.11 — защиту автоматически не снимать.

## Источники и расписание

Loop обрабатывает все источники из `routes/console.php`, кроме Avito:

| Источник | Команда | Слот (МСК) | Фиды |
|---|---|---|---|
| Пятёрочка | `pyaterochka:vacancy-5ka` | Пн 07:00 | `5ka` |
| Перекрёсток | `perekrestok:collect-vacancies` | Пн 07:00 | `perekrestok` |
| Магнит | `magnit:collect-vacancy-magnit` | Вт 07:00 | `magnit` |
| ДИКСИ | `dixy:collect-vacancies` | Вт 07:00 | `dixy` |
| HireHi | `hirehi:parse-vacancies` | Ср 04:00 | `hirehi` |
| Яндекс | `yandex:vacancy-yandex` | Ср 07:00 | `yandex` |
| РЖД | `rzhd:collect-vacancies` | Чт 07:00 | `rzhd` |
| Лента | `lenta:collect-vacancies` | Чт 07:00 | `lenta` |
| Госслужба | `gossluzhba:collect-vacancies` (внешний runner) | Пт 07:00 | `gossluzhba` |
| Монетка | `monetka:collect-vacancies` | Пт 07:00 | `monetka` |
| Монетка-пекарни | `monetka:collect-vacancies --section=pekarni` | Пт 07:00 | `monetka-pekarni` |
| Wildberries | `wb:collect-wb-vacancies` + доп. команды + `xml:tar` | Сб 07:00 | `wb` |
| Ozon | `ozon:collect-vacancies` | Сб 07:00 | `ozon` |
| Красное&Белое | `krasnoeibeloe:collect-vacancies` | Вс 07:00 | `krasnoeibeloe` |
| ВкусВилл | `vkusvill:collect-vacancies` | Вс 07:00 | `vkusvill` |
| ВкусВилл все | `vkusvill:collect-vacancies --section=all` | Вс 07:00 | `vkusvill-all` |
| Купер | `kuper:collect-vacancies` | Вс 07:00 | `kuper` |
| Avito | `avito:feed` | последний день месяца | **исключён** |

`oez:collect-vacancies` и legacy-команды без расписания в loop не включаются,
если не будет отдельного решения.

## Архитектура

### Каталог в репозитории

```text
agent-loop/
  bin/
    loop.sh                 # точка входа: cron + flock
    health_scan.py          # анализ фидов, логов и маркеров
    run-agent.sh            # запуск opencode в sandbox-контейнере
    validate-fix.sh         # проверка diff, тестов, линтера
    apply-fix.sh            # контролируемое применение патча в прод (позже)
  config/
    sources.json            # источники, команды, расписание, grace-периоды
    loop.json               # лимиты, cooldown, попытки, бюджеты
  prompts/
    parser-fix.md           # системный промпт и ограничения агента
docker/agent/Dockerfile
docker-compose.agent.yml
docs/agent-loop-plan.md
```

### Runtime на сервере

```text
/home/deploy/agent-loop/
  state/state.sqlite        # слоты, ошибки, попытки, cooldown, ветки
  runs/<id>/                # inputs, transcript.jsonl, diff.patch, test.log, report.md
  reports/<source>/         # markdown-отчёты по веткам
  secrets/agent.env         # ключи провайдера, read-only БД, диагностические прокси
  workspace/laravel-parsing/ # отдельный clone с dev-vendor и sanitized .env.testing
  logs/                     # логи loop с logrotate
```

Код loop'а из репозитория деплоится на сервер копией или read-only
монтированием. Рабочая директория агента — отдельный clone, поэтому агент не
может изменить собственные скрипты и прод-репозиторий.

### Sandbox-контейнер агента

- База: образ приложения `laravel-parsing-app` или `docker/Dockerfile.php`.
- Внутрь добавляется зафиксированная версия `opencode`.
- Запуск от непривилегированного пользователя (UID 1001 / `deploy`).
- Нет `docker.sock`, sudo, host PID/network, опубликованных портов.
- `--cap-drop ALL`, `--no-new-privileges`, read-only rootfs, tmpfs `/tmp`.
- Лимиты CPU/RAM/PID, таймаут 30–45 минут, один контейнер на запуск.
- Монтирование:
  - `/workspace` — writable clone проекта;
  - `/runs/<id>` — read-only входные данные и writable выходные артефакты;
  - `/secrets/agent.env` — read-only диагностические доступы.
- Прод-репозиторий и `storage/app` прода в контейнер не монтируются. Сканер
  на хосте сам кладёт в `runs/<id>/inputs` обрезанные и очищенные от секретов
  логи и метаданные.

## Детектор сбоев

`health_scan.py` читает:

- расписание и mapping источников из `config/sources.json`;
- mtime/размер `storage/app/public/<source>/latest/*.tar`;
- `docker logs vacancies-parsing --since ...` и
  `docker logs laravel-parsing-gossluzhba-runner-1`;
- `storage/logs/laravel.log`;
- защитные маркеры `storage/app/private/hirehi.*`, `gossluzhba.*`;
- untracked/активные запуски, чтобы не трогать выполняющийся парсер.

Классификация:

1. **OK** — архив обновился после последнего слота расписания.
2. **Running** — команда ещё выполняется; ждём, агента не запускаем. Для
   `magnit` отдельный увеличенный grace-период.
3. **Code failure** — команда завершилась ошибкой парсинга/схемы/пустого
   результата без признаков защиты; кандидат для агента.
4. **Blocked/protected** — 403/429/captcha, активный pause/disabled-маркер,
   проблема прокси/туннеля; агент не обходит защиту и не меняет прокси, только
   фиксирует инцидент.
5. **Infra** — DNS, сеть, диск, БД, контейнеры, внешний runner; только отчёт.

Повторные запуски ограничиваются ключом
`source + scheduled_slot + failure_signature`: cooldown, максимум 1–2 попытки,
один активный агент на весь loop.

## Цикл работы

Cron пользователя `deploy`:

```cron
*/20 * * * * flock -n /home/deploy/agent-loop/loop.lock \
  /home/deploy/agent-loop/bin/loop.sh >> /home/deploy/agent-loop/logs/loop.log 2>&1
```

Итерация:

1. `health_scan.py` находит один подходящий сбой (не более одного за итерацию).
2. Workspace обновляется до прод-`master`, создаётся ветка
   `agent-fix/<source>-<slot>`.
3. Агент получает промпт: источник, команда, очищенные логи, ссылки на
   `docs/feed-repair-plan.md`, `docs/feed-schedule.md`, ограничения.
4. Агент диагностирует проблему, делает минимальный патч, добавляет или
   обновляет unit-тест.
5. Запускает:
   - `php -l` по изменённым файлам;
   - целевые Pest-тесты источника и `tests/Unit`;
   - `vendor/bin/pint --test` по изменённым файлам;
   - при необходимости — 1–2 диагностических HTTP-запроса, только если нет
     защитных маркеров и нет 403/429/captcha.
6. Сохраняет `diff.patch`, `transcript.jsonl`, `test.log`, `report.md` в
   `runs/<id>/` и ветку в workspace.
7. `validate-fix.sh` проверяет область diff, запрещённые пути/паттерны и
   результаты тестов.
8. Прод не изменяется; `apply-fix.sh` на текущем этапе запускается только
   вручную.

## Отчёт по ветке

Для каждой ветки создаётся markdown-файл:

```text
reports/<source>/<YYYY-MM-DD_HHMM>_<branch>.md
```

Дополнительно он может коммититься в саму ветку как
`docs/agent-fixes/<branch>.md`.

Содержимое отчёта:

- источник, слот расписания, классификация сбоя;
- краткая причина и evidence из логов/API;
- список изменённых файлов и diffstat;
- какие тесты и проверки выполнены, результат;
- путь к `diff.patch` и имя ветки/коммита;
- риски и что не проверялось;
- команды применения и отката.

## Ограничения и безопасность

### Запрещено агенту

- трогать Avito: `app/**/Avito*`, `docker-compose.avito*`, `scripts/avito*`,
  Avito-БД и контейнеры;
- менять `.env`, секреты, `*.pem`, `docker-compose*.yml`,
  `agent-loop/**`, `docker/agent/**`, `.github/**`, `routes/console.php`,
  `composer.lock`, `vendor/**`;
- менять `HIREHI_PROXIES`, `GOSSLUZHBA_*`, прокси, туннели и расписание;
- снимать/удалять `hirehi.pause_until`, `hirehi.disabled`,
  `hirehi.probe_completed`, `gossluzhba.disabled`;
- обходить 403/429/captcha, перебирать прокси, запускать полный сбор фида,
  делать массовые реальные запросы;
- останавливать работающие парсеры/контейнеры, делать `git push`,
  `composer update`, менять зависимости без ручного решения;
- писать в прод-репозиторий или `storage/app` прода;
- сохранять историю/память между запусками и менять конфиг opencode.

### Валидация патча

- Разрешённые пути: `app/Console/Commands/<Source>/**`, `tests/Unit/**`,
  при необходимости `app/Services/<Source>/**`, `docs/agent-fixes/**`.
- Всё остальное отклоняется.
- Дополнительно блокируются: удаление тестов, симлинки, path traversal,
  бинарные файлы, большие несвязанные diff, изменения с чтением секретов,
  `eval/exec`, подозрительные сетевые вызовы и большие base64-блоки.
- Тесты и линтер обязательны; при падении патч не считается готовым.

### Защита от prompt injection

Внешние данные (ответы сайтов, тексты вакансий, HTML, ошибки, логи) считаются
недоверенными, даже если домен доверенный:

- весь внешний текст оборачивается в явные маркеры и передаётся как данные;
- логи обрезаются и очищаются от секретов/прокси-URL;
- каждый запуск — свежий контейнер без сохранённой сессии и памяти;
- агенту не выдаются прод-секреты, только отдельные ограниченные доступы;
- обязательное ручное ревью патчей на текущем этапе;
- ограничение egress и мониторинг расходов ключа/прокси.

## Диагностические доступы

### Read-only пользователь БД

Создать отдельную роль только для базы `laravel_parsing`, без доступа к
Avito-БД и другим базам:

```sql
CREATE ROLE agent_ro LOGIN PASSWORD '<отдельный_пароль>';
GRANT CONNECT ON DATABASE laravel_parsing TO agent_ro;
GRANT USAGE ON SCHEMA public TO agent_ro;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO agent_ro;
ALTER DEFAULT PRIVILEGES IN SCHEMA public
  GRANT SELECT ON TABLES TO agent_ro;

REVOKE CREATE ON SCHEMA public FROM agent_ro;
REVOKE TEMP ON DATABASE laravel_parsing FROM agent_ro;

ALTER ROLE agent_ro SET default_transaction_read_only = on;
ALTER ROLE agent_ro SET statement_timeout = '5s';
ALTER ROLE agent_ro SET idle_in_transaction_session_timeout = '30s';
```

Дополнительно:

- доступ только из доверенной сети/контейнера агента;
- пароль только в `secrets/agent.env` (`0600`), монтируется read-only;
- переменные `AGENT_DB_*`, не прод-`.env`;
- миграции, `db:wipe`, `migrate:fresh` и запись в прод-БД запрещены;
- для тестов используется sqlite in-memory из `phpunit.xml`.

### Диагностические прокси

- Не выдавать `HIREHI_PROXIES` и `GOSSLUZHBA_*` без отдельного решения.
- Завести отдельный `AGENT_DIAGNOSTIC_PROXIES` с отдельными логином/паролем,
  лимитом запросов/трафика и возможностью отзыва.
- Прокси использовать только для 1–2 проверочных запросов.
- При 403/429/captcha агент останавливается и пишет отчёт, не перебирает
  прокси и не обходит защиту.
- В промпт и логи не передавать URL прокси с логинами/паролями.
- Опционально: локальный diagnostic-proxy на хосте, который считает запросы
  и скрывает реальные креды от агента.

## Бюджет токенов

Сканирование и cron токенов не расходуют; LLM вызывается только при найденном
подходящем сбое.

Оценка одной попытки исправления:

- стартовый контекст: ~15–30k input;
- 10–15 шагов агента: ~200–500k input суммарно;
- ответы агента: ~5–15k output;
- вторая попытка: ещё ~200–500k input, ~5–15k output.

Ориентир: **250–500k input и 5–15k output на попытку**; для тяжёлых файлов
(`Gossluzhba`, `HireHi`) возможен верхний край ~700–900k input.

Лимиты:

- одна попытка на слот по умолчанию, вторая — только при новом характере
  ошибки;
- на запуск: 600k input / 20k output;
- в день: 2M input / 60k output;
- usage парсить из `opencode run --format json` и хранить в state.

Прогноз:

- обычная неделя без сбоев: 0 токенов;
- 1–3 сбоя: ~0.3–1.5M input, ~5–45k output;
- проблемная неделя: ~2–3M input, ~30–100k output;
- worst-case по всем источникам с повторами: до ~15–20M input и
  ~150–300k output; дневной лимит остановит loop раньше.

## Этапы внедрения

### Этап 0. Подготовка

- Сделать backup/bundle прод-репозитория, зафиксировать `master`.
- Зафиксировать судьбу untracked `CollectVacancies.php` и
  `docker-compose.override.yml` (не удалять).
- Добавить в репозиторий `agent-loop/`, `docker/agent/Dockerfile`,
  `docker-compose.agent.yml`, документацию (без секретов).
- Создать отдельный workspace-clone с `composer install` dev-зависимостями и
  sanitized `.env.testing`.
- Собрать sandbox-образ, положить на сервер `opencode` и ключ провайдера в
  `secrets/agent.env`.
- Создать read-only роль БД и отдельные диагностические прокси при согласии.
- Проверить, что контейнер не видит прод-репозиторий, другие проекты и
  `docker.sock`.

### Этап 1. Наблюдение (без записи в прод)

- Включить только `health_scan.py` и агента в workspace.
- Прогнать на текущих кейсах `wb`, `gossluzhba`, `magnit`, `hirehi`.
- Проверить классификацию:
  - `gossluzhba` и `hirehi` — infra/protected;
  - `magnit` — running;
  - `wb` — code failure.
- Проверить 3–5 сгенерированных патчей и отчётов вручную.

### Этап 2. Патчи с ручным применением

- Агент создаёт ветку, коммит, тесты, `diff.patch` и markdown-отчёт.
- Человек смотрит отчёт и патч, затем запускает `apply-fix.sh`.
- `apply-fix.sh` делает fast-forward/merge в прод-`master`, сохраняет
  pre-fix ref для отката, при необходимости очищает кеши.
- Прод-изменения не происходят без явного запуска человеком.

### Этап 3. Ограниченный авто-применение (позже)

- Только для низкорисковых изменений в рамках одного источника.
- Только при пройденных тестах, линтере и валидаторе diff.
- Per-source kill switch в конфиге.
- Откат: `git revert` или возврат на сохранённый pre-fix commit; ветка
  агента остаётся для разбора.

### Этап 4. Эксплуатация

- logrotate для `logs/`, retention для `runs/` и старых веток.
- Мониторинг расхода токенов, запросов через прокси и ошибок loop.
- Обновление runbook `docs/agent-loop.md`.
- Периодический ревью качества патчей и корректировка промптов/лимитов.

## Критерии готовности этапа 1

- loop запускается по cron, не создаёт параллельных запусков;
- сканер корректно различает running/protected/infra/code failure на реальных
  кейсах сервера;
- агент не может прочитать другие проекты, прод-секреты и `docker.sock`;
- при сбое создаётся ветка, `diff.patch` и markdown-отчёт;
- прод-репозиторий и прод-БД остаются неизменными;
- расход токенов фиксируется и не превышает лимиты.
