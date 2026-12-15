<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class ImportLocations extends Command
{
    protected $signature = 'avito:import-locations
        {--query=* : Поисковые запросы для slocations}
        {--location-id=621540 : Корневой ID локации}
        {--limit=100 : Лимит локаций на запрос}
        {--discover-regions : Собрать запросы со страницы /regions}
        {--max-queries=300 : Максимум запросов при автообнаружении}
        {--headless : Запустить Chromium без окна}';

    protected $description = 'Импортирует регионы и города Avito в avito_locations';

    public function handle(): int
    {
        try {
            if (! Schema::connection('avito')->hasTable('avito_locations')) {
                $this->error('Сначала выполните avito:storage-init.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        $queries = array_values(array_filter(array_map('strval', (array) $this->option('query'))));
        $args = [
            'xvfb-run',
            '-a',
            'python3',
            base_path('scripts/avito_locations.py'),
            '--location-id',
            (string) $this->option('location-id'),
            '--limit',
            (string) $this->option('limit'),
            '--max-queries',
            (string) $this->option('max-queries'),
        ];
        if ($this->option('discover-regions') || $queries === []) {
            $args[] = '--discover-regions';
        } else {
            foreach ($queries as $query) {
                $args[] = '--query';
                $args[] = $query;
            }
        }
        if ($this->option('headless')) {
            $args[] = '--headless';
        }

        $process = new Process($args, base_path(), null, null, 180);
        $process->run();
        $result = json_decode(trim($process->getOutput()), true);
        if (! is_array($result) || ! ($result['ok'] ?? false)) {
            $message = is_array($result) && is_string($result['message'] ?? null)
                ? $result['message']
                : 'Не удалось получить список локаций Avito (код '.$process->getExitCode().').';
            $this->error($message);

            return self::FAILURE;
        }

        $locations = is_array($result['locations'] ?? null) ? $result['locations'] : [];
        if ($locations === []) {
            $this->error('Список локаций пуст.');

            return self::FAILURE;
        }

        $byId = [];
        foreach ($locations as $location) {
            $id = $location['avito_location_id'] ?? null;
            if (! is_int($id) || $id < 1 || ! isset($location['name'])) {
                continue;
            }
            $byId[$id] = $location;
        }
        if ($byId === []) {
            $this->error('В ответе нет корректных локаций.');

            return self::FAILURE;
        }

        $depths = [];
        $resolveDepth = function (int $id, array $stack = []) use (&$resolveDepth, &$depths, $byId): int {
            if (isset($depths[$id])) {
                return $depths[$id];
            }
            if (isset($stack[$id])) {
                return 0;
            }
            $parentId = $byId[$id]['parent_avito_location_id'] ?? null;
            if (! is_int($parentId) || $parentId === $id || ! isset($byId[$parentId])) {
                return $depths[$id] = 0;
            }
            $stack[$id] = true;

            return $depths[$id] = $resolveDepth($parentId, $stack) + 1;
        };

        $now = now();
        $rows = [];
        foreach ($byId as $id => $location) {
            $rows[] = [
                'avito_location_id' => $id,
                'parent_avito_location_id' => $location['parent_avito_location_id'] ?? null,
                'name' => (string) $location['name'],
                'depth' => $resolveDepth($id),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::connection('avito')->table('avito_locations')->upsert(
            $rows,
            ['avito_location_id'],
            ['parent_avito_location_id', 'name', 'depth', 'is_active', 'updated_at']
        );

        $this->info(sprintf(
            'Импортировано локаций: %d (запросов: %d).',
            count($rows),
            (int) ($result['queries'] ?? 0)
        ));

        return self::SUCCESS;
    }
}
