<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class ImportLocations extends Command
{
    protected $signature = 'avito:import-locations
        {--headless : Запустить Chromium без окна}';

    protected $description = 'Импортирует список городов Avito со страницы /regions в avito_locations';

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

        $args = [
            'xvfb-run',
            '-a',
            'python3',
            base_path('scripts/avito_locations.py'),
            '--from-regions',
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
                : 'Не удалось получить список городов Avito (код '.$process->getExitCode().').';
            $this->error($message);

            return self::FAILURE;
        }

        $locations = is_array($result['locations'] ?? null) ? $result['locations'] : [];
        $rows = [];
        $now = now();
        foreach ($locations as $location) {
            $slug = trim((string) ($location['slug'] ?? ''));
            $name = trim((string) ($location['name'] ?? ''));
            if ($slug === '' || $name === '') {
                continue;
            }
            $rows[] = [
                'slug' => $slug,
                'name' => $name,
                'is_active' => true,
                'depth' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows === []) {
            $this->error('Список городов пуст.');

            return self::FAILURE;
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::connection('avito')->table('avito_locations')->upsert(
                $chunk,
                ['slug'],
                ['name', 'is_active', 'updated_at']
            );
        }

        $this->info('Импортировано городов: '.count($rows).'.');

        return self::SUCCESS;
    }
}
