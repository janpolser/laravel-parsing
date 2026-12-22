<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\CatalogClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResolveLocations extends Command
{
    protected $signature = 'avito:resolve-locations
        {--limit=50 : Сколько городов резолвить за запуск}
        {--delay-ms=1000 : Пауза между запросами slocations}
        {--headless : Оставлено для совместимости, браузер больше не используется}';

    protected $description = 'Резолвит avito_location_id для городов через slocations';

    public function handle(CatalogClient $client): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('Лимит должен быть положительным числом.');

            return self::INVALID;
        }
        $delayMs = max(0, (int) $this->option('delay-ms'));

        try {
            if (! Schema::connection('avito')->hasTable('avito_locations')) {
                $this->error('Сначала выполните avito:storage-init.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        $locations = DB::connection('avito')->table('avito_locations')
            ->whereNull('avito_location_id')
            ->whereNotNull('slug')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name']);
        if ($locations->isEmpty()) {
            $this->info('Нет городов для резолва.');

            return self::SUCCESS;
        }

        $resolved = 0;
        $processed = 0;
        $message = null;

        foreach ($locations as $location) {
            $query = trim((string) $location->name);
            if ($query === '') {
                continue;
            }
            if ($processed > 0 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }

            try {
                $payload = $client->get('/web/1/slocations', [
                    'locationId' => 621540,
                    'limit' => 100,
                    'q' => $query,
                ]);
            } catch (\Throwable $e) {
                $message = $e->getMessage();

                break;
            }

            $processed++;
            $candidates = $payload['result']['locations'] ?? [];
            if (! is_array($candidates)) {
                continue;
            }

            $matched = null;
            $matchedParent = null;
            foreach ($candidates as $candidate) {
                if (! is_array($candidate) || ! isset($candidate['id'])) {
                    continue;
                }
                $names = is_array($candidate['names'] ?? null) ? $candidate['names'] : [];
                $name = (string) ($names['1'] ?? $names[1] ?? '');
                if ($name !== $query) {
                    continue;
                }
                $matched = (int) $candidate['id'];
                $parent = $candidate['parent']['id'] ?? null;
                $matchedParent = is_int($parent) && $parent > 0 ? $parent : null;
                break;
            }

            if ($matched === null || $matched < 1) {
                continue;
            }

            $exists = DB::connection('avito')->table('avito_locations')
                ->where('avito_location_id', $matched)
                ->where('name', '!=', $query)
                ->exists();
            if ($exists) {
                continue;
            }

            $update = ['avito_location_id' => $matched, 'updated_at' => now()];
            if ($matchedParent !== null) {
                $update['parent_avito_location_id'] = $matchedParent;
            }
            $updated = DB::connection('avito')->table('avito_locations')
                ->where('id', $location->id)
                ->update($update);
            $resolved += $updated;
        }

        $remaining = DB::connection('avito')->table('avito_locations')
            ->whereNull('avito_location_id')
            ->whereNotNull('slug')
            ->count();
        $this->info(sprintf('Разрезолвлено городов: %d, осталось: %d.', $resolved, $remaining));
        if ($message !== null && $message !== '') {
            $this->warn('Резолв остановлен: '.$message);
        }

        return self::SUCCESS;
    }
}
