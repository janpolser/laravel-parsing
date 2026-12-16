<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class ImportCategories extends Command
{
    protected $signature = 'avito:import-categories
        {--headless : Запустить Chromium без окна}';

    protected $description = 'Импортирует категории вакансий Avito в avito_categories';

    public function handle(): int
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

        $args = [
            'xvfb-run',
            '-a',
            'python3',
            base_path('scripts/avito_categories.py'),
        ];
        if ($this->option('headless')) {
            $args[] = '--headless';
        }
        $process = new Process($args, base_path(), null, null, 180);
        $process->run();
        $result = json_decode(trim($process->getOutput()), true);
        if (! is_array($result) || ! ($result['ok'] ?? false)) {
            $message = is_array($result) && is_string($result['message'] ?? null)
                ? $result['message']
                : 'Не удалось получить категории Avito (код '.$process->getExitCode().').';
            $this->error($message);

            return self::FAILURE;
        }

        $categories = is_array($result['categories'] ?? null) ? $result['categories'] : [];
        $now = now();
        $rows = [];
        foreach ($categories as $category) {
            $id = $category['avito_category_id'] ?? null;
            $name = trim((string) ($category['name'] ?? ''));
            if (! is_int($id) || $id < 1 || $name === '') {
                continue;
            }
            $rows[] = [
                'avito_category_id' => $id,
                'parent_avito_category_id' => is_int($category['parent_avito_category_id'] ?? null)
                    ? $category['parent_avito_category_id']
                    : null,
                'name' => $name,
                'slug' => is_string($category['slug'] ?? null) ? $category['slug'] : null,
                'url_path' => is_string($category['url_path'] ?? null) ? $category['url_path'] : null,
                'filter_params' => is_array($category['filter_params'] ?? null)
                    ? json_encode($category['filter_params'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                    : null,
                'level' => is_int($category['level'] ?? null) ? $category['level'] : null,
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
}
