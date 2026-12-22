<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\ClientKeyManager;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\SearchUrl;
use App\Services\Avito\VacancyStorage;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Schema;

class CollectSample extends Command
{
    protected $signature = 'avito:collect-sample {--limit=10 : Максимум вакансий, не более 20} {--page= : Номер страницы} {--location= : ID региона Avito} {--fresh-key : Заново добыть ключ перед запросом}';

    protected $description = 'Пробный сбор одной страницы вакансий Avito';

    public function handle(VacancyStorage $storage, RequestGuard $guard, ClientKeyManager $keys): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 20) {
            $this->error('Лимит должен быть от 1 до 20.');

            return self::INVALID;
        }

        foreach (['page', 'location'] as $option) {
            $value = $this->option($option);
            if ($value !== null && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $this->error('Номер страницы и ID региона должны быть положительными числами.');

                return self::INVALID;
            }
        }
        $current = $keys->current();
        if ($this->option('fresh-key')
            || $current === null
            || config('avito.client_keys.check_per_batch', false)) {
            $key = $keys->prepareForBatch((bool) $this->option('fresh-key') || (bool) config('avito.client_keys.refresh_per_batch', false));
            if ($key === null) {
                $this->error('Не удалось получить ключ мобильного API Avito.');

                return self::FAILURE;
            }
            $current = $keys->current() ?? $key;
        }

        try {
            $url = app(SearchUrl::class)->build(
                $this->option('page') === null ? null : (int) $this->option('page'),
                $this->option('location') === null ? null : (int) $this->option('location'),
                null,
                null,
                $current?->key,
                $current?->api_version,
            );
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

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
