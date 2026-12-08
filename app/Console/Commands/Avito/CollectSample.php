<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\RequestGuard;
use App\Services\Avito\VacancyStorage;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Schema;

class CollectSample extends Command
{
    protected $signature = 'avito:collect-sample {--limit=10 : Максимум вакансий, не более 20}';

    protected $description = 'Пробный сбор одной страницы вакансий Avito';

    public function handle(VacancyStorage $storage, RequestGuard $guard): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 20) {
            $this->error('Лимит должен быть от 1 до 20.');

            return self::INVALID;
        }

        $url = (string) config('avito.search_url');
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== 'app.avito.ru' || ($parts['path'] ?? '') !== '/api/11/items') {
            $this->error('Настройте AVITO_APP_SEARCH_URL для API списка Avito.');

            return self::FAILURE;
        }

        try {
            if (! Schema::connection('avito')->hasTable('vacancies') || ! Schema::connection('avito')->hasTable('request_state')) {
                $this->error('Сначала выполните avito:storage-init.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        try {
            $response = $guard->get($url);
        } catch (ConnectionException) {
            $this->error('Не удалось подключиться к API Avito.');

            return self::FAILURE;
        } catch (\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $response->ok()) {
            $this->error('API Avito вернул HTTP '.$response->status().'; запросы остановлены.');

            return self::FAILURE;
        }

        $payload = $response->json();
        $items = is_array($payload) ? ($payload['result']['items'] ?? null) : null;
        if (! is_array($items) || ! array_is_list($items)) {
            $this->error('API вернул некорректный список.');

            return self::FAILURE;
        }

        $saved = 0;
        foreach ($items as $item) {
            $value = is_array($item) && ($item['type'] ?? null) === 'item' ? ($item['value'] ?? null) : null;
            $id = is_array($value) ? ($value['id'] ?? null) : null;
            $title = is_array($value) ? ($value['title'] ?? null) : null;
            if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
                || (int) $id < 1 || ! is_string($title) || trim($title) === ''
                || (int) ($value['category']['id'] ?? 0) !== 111) {
                continue;
            }

            $storage->save(['source_id' => (string) $id, 'title' => trim($title)]);
            if (++$saved >= $limit) {
                break;
            }
        }

        if ($saved === 0) {
            $this->error('В ответе не найдено вакансий с ID и названием.');

            return self::FAILURE;
        }
        $this->info("Сохранено вакансий: {$saved}. Описания и публичные ссылки пока не получены.");

        return self::SUCCESS;
    }
}
