# Локальный контейнер для вакансий Avito

Хранилище запускается отдельно от других сервисов: PostgreSQL в контейнере с собственным Docker-томом. Порт `127.0.0.1:55432` доступен только на локальном компьютере. Данные в томе сохраняются при перезапуске контейнера.

Локальные параметры подключения лежат в игнорируемом Git файле `storage/app/private/avito/docker.env`. Для запуска и остановки:

```bash
docker compose --project-name laravel-avito-local --env-file storage/app/private/avito/docker.env -f docker-compose.avito.yml up -d
docker compose --project-name laravel-avito-local --env-file storage/app/private/avito/docker.env -f docker-compose.avito.yml stop
```

Для Laravel нужен PDO PostgreSQL. После передачи параметров из этого файла в окружение команда `php artisan avito:storage-init` создаёт таблицы. Контейнер приложения должен иметь доступ к контейнеру БД по сети; адрес `127.0.0.1` подходит для PHP, запущенного непосредственно на компьютере.

Для пробной загрузки дополнительно задайте `AVITO_APP_SEARCH_URL` полным адресом списка. Адрес может содержать ключ и не должен попадать в Git, журналы или отчёты. `php artisan avito:collect-sample --limit=10` делает один запрос и сохраняет не более 20 ID и названий. При HTTP 403 или 429 команда останавливается без повторов. Мобильные ссылки не сохраняются как публичные, описания и контакты не импортируются. Команда не включена в расписание и не публикует фид.
