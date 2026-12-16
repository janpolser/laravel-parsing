<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class ResolveLocations extends Command
{
    protected $signature = 'avito:resolve-locations
        {--limit=50 : Сколько городов резолвить за запуск}
        {--delay-ms=1000 : Пауза между запросами slocations}
        {--headless : Запустить Chromium без окна}';

    protected $description = 'Резолвит avito_location_id для городов через slocations';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('Лимит должен быть положительным числом.');

            return self::INVALID;
        }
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

        $queries = $locations->pluck('name')->map(static fn ($name): string => (string) $name)->unique()->values()->all();
        $file = tempnam(sys_get_temp_dir(), 'avito-locations-');
        if ($file === false) {
            $this->error('Не удалось создать временный файл.');

            return self::FAILURE;
        }
        file_put_contents($file, json_encode($queries, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        try {
            $args = [
                'xvfb-run',
                '-a',
                'python3',
                base_path('scripts/avito_locations.py'),
                '--queries-file',
                $file,
                '--delay-ms',
                (string) $this->option('delay-ms'),
            ];
            if ($this->option('headless')) {
                $args[] = '--headless';
            }
            $process = new Process($args, base_path(), null, null, 300);
            $process->run();
            $result = json_decode(trim($process->getOutput()), true);
            if (! is_array($result) || ! ($result['ok'] ?? false)) {
                $message = is_array($result) && is_string($result['message'] ?? null)
                    ? $result['message']
                    : 'Не удалось получить локации Avito (код '.$process->getExitCode().').';
                $this->error($message);

                return self::FAILURE;
            }

            $resolved = 0;
            foreach ((array) ($result['results'] ?? []) as $entry) {
                if (! is_array($entry) || ! is_string($entry['query'] ?? null)) {
                    continue;
                }
                $candidates = is_array($entry['locations'] ?? null) ? $entry['locations'] : [];
                $matched = null;
                foreach ($candidates as $candidate) {
                    if (! is_array($candidate) || ! isset($candidate['id'], $candidate['name'])) {
                        continue;
                    }
                    if ((string) $candidate['name'] === $entry['query']) {
                        $matched = (int) $candidate['id'];
                        break;
                    }
                }
                if ($matched === null || $matched < 1) {
                    continue;
                }
                $exists = DB::connection('avito')->table('avito_locations')
                    ->where('avito_location_id', $matched)
                    ->where('name', '!=', $entry['query'])
                    ->exists();
                if ($exists) {
                    continue;
                }
                $row = DB::connection('avito')->table('avito_locations')
                    ->whereNull('avito_location_id')
                    ->where('name', $entry['query'])
                    ->orderBy('id')
                    ->first();
                if ($row === null) {
                    continue;
                }
                $updated = DB::connection('avito')->table('avito_locations')
                    ->where('id', $row->id)
                    ->update(['avito_location_id' => $matched, 'updated_at' => now()]);
                $resolved += $updated;
            }

            $remaining = DB::connection('avito')->table('avito_locations')->whereNull('avito_location_id')->whereNotNull('slug')->count();
            $this->info(sprintf('Разрезолвлено городов: %d, осталось: %d.', $resolved, $remaining));
            if (is_string($result['message'] ?? null) && $result['message'] !== '') {
                $this->warn('Резолв остановлен: '.$result['message']);
            }

            return self::SUCCESS;
        } finally {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
