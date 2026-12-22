<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\CatalogClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ImportCategories extends Command
{
    protected $signature = 'avito:import-categories
        {--headless : Оставлено для совместимости, браузер больше не используется}';

    protected $description = 'Импортирует категории вакансий Avito в avito_categories через app.avito.ru';

    public function handle(CatalogClient $client): int
    {
        try {
            if (! Schema::connection('avito')->hasTable('avito_categories')) {
                $this->error('Сначала выполните avito:storage-init.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        try {
            $payload = $client->get('/web/1/category/tree', ['categoryId' => 111]);
        } catch (\Throwable $e) {
            $this->error('Не удалось получить категории Avito: '.$e->getMessage());

            return self::FAILURE;
        }

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $categories = [];
        $this->collectCategories($items, $categories);

        $now = now();
        $rows = [];
        foreach ($categories as $category) {
            $id = (int) ($category['id'] ?? 0);
            $name = trim((string) ($category['name'] ?? ''));
            if ($id < 1 || $name === '' || (int) ($category['categoryId'] ?? 0) !== 111) {
                continue;
            }
            if (mb_strtolower($name) === 'ищу работу') {
                continue;
            }

            $urlPath = is_string($category['url'] ?? null) ? $category['url'] : null;
            $slug = null;
            if ($urlPath !== null) {
                if (preg_match('/\/vakansii\/([a-z0-9_~-]+?)(?:-[A-Za-z0-9_~-]+)?(?:[\/?]|$)/', $urlPath, $matches) === 1) {
                    $slug = $matches[1];
                }
            }

            $rows[] = [
                'avito_category_id' => $id,
                'parent_avito_category_id' => 111,
                'name' => $name,
                'slug' => $slug,
                'url_path' => $urlPath,
                'filter_params' => null,
                'level' => 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows === []) {
            $this->error('Список категорий пуст.');

            return self::FAILURE;
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::connection('avito')->table('avito_categories')->upsert(
                $chunk,
                ['avito_category_id'],
                ['parent_avito_category_id', 'name', 'slug', 'url_path', 'filter_params', 'level', 'is_active', 'updated_at']
            );
        }

        $this->info('Импортировано категорий: '.count($rows).'.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, mixed>  $items
     * @param  array<int, array<string, mixed>>  $categories
     */
    private function collectCategories(array $items, array &$categories): void
    {
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $categories[] = $item;
            if (is_array($item['subs'] ?? null)) {
                $this->collectCategories($item['subs'], $categories);
            }
        }
    }
}
