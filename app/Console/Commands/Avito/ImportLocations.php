<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\CatalogClient;
use App\Services\Avito\ClientKeyManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ImportLocations extends Command
{
    protected $signature = 'avito:import-locations
        {--headless : Оставлено для совместимости, браузер больше не используется}';

    protected $description = 'Импортирует дерево локаций Avito в avito_locations через app.avito.ru';

    public function handle(CatalogClient $client, ClientKeyManager $keys): int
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

        $key = $keys->currentKey();
        if ($key === null || $key === '') {
            $this->error('Нет активного ключа мобильного API Avito. Выполните avito:client-key refresh.');

            return self::FAILURE;
        }

        $now = now();
        $rows = [
            [
                'avito_location_id' => 621540,
                'slug' => 'all',
                'parent_avito_location_id' => null,
                'name' => 'Все регионы',
                'depth' => 0,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];
        $seen = [621540 => true];
        $stack = [[621540, 0]];
        $requests = 0;

        while ($stack !== []) {
            [$parentId, $childDepth] = array_pop($stack);

            try {
                $children = $client->get('/api/3/locations/'.$parentId.'/children', ['key' => $key]);
            } catch (\Throwable $e) {
                $this->error(sprintf('Не удалось получить локации для %d: %s', $parentId, $e->getMessage()));

                return self::FAILURE;
            }

            $requests++;
            if (! is_array($children)) {
                continue;
            }

            foreach ($children as $child) {
                if (! is_array($child)) {
                    continue;
                }

                $id = (int) ($child['id'] ?? 0);
                if ($id < 1 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;

                $names = is_array($child['names'] ?? null) ? $child['names'] : [];
                $name = trim((string) ($names['1'] ?? $names[1] ?? ''));
                if ($name === '') {
                    $name = 'Локация '.$id;
                }

                $rows[] = [
                    'avito_location_id' => $id,
                    'slug' => null,
                    'parent_avito_location_id' => $parentId,
                    'name' => $name,
                    'depth' => min(255, $childDepth),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (! empty($child['hasChildren'])) {
                    $stack[] = [$id, min(255, $childDepth + 1)];
                }
            }

            usleep(50000);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::connection('avito')->table('avito_locations')->upsert(
                $chunk,
                ['avito_location_id'],
                ['parent_avito_location_id', 'name', 'depth', 'is_active', 'updated_at']
            );
        }

        $this->info(sprintf(
            'Импортировано локаций: %d (запросов к API: %d).',
            count($rows),
            $requests
        ));

        return self::SUCCESS;
    }
}
