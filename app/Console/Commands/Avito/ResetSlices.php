<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResetSlices extends Command
{
    protected $signature = 'avito:reset-slices
        {--location=* : Только указанные ID локаций}
        {--category= : Только указанная категория}';

    protected $description = 'Сбрасывает состояние срезов Avito для ручного повторного первичного обхода';

    public function handle(): int
    {
        try {
            if (! Schema::connection('avito')->hasTable('avito_collection_slices')) {
                $this->error('Сначала выполните avito:storage-init.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        $query = DB::connection('avito')->table('avito_collection_slices');
        $locations = array_values(array_filter(array_map('intval', (array) $this->option('location'))));
        if ($locations !== []) {
            $query->whereIn('location_id', $locations);
        }
        $category = $this->option('category');
        if ($category !== null && $category !== '') {
            $categoryValue = filter_var($category, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($categoryValue === false) {
                $this->error('ID категории должен быть положительным числом.');

                return self::INVALID;
            }
            $query->where('category_id', $categoryValue);
        }

        $updated = $query->update([
            'state' => 'planned',
            'total_count' => 0,
            'main_count' => 0,
            'pages_seen' => 0,
            'next_page' => 1,
            'last_page' => null,
            'first_page_hash' => null,
            'newest_source_id' => null,
            'last_checked_at' => null,
            'last_full_scan_at' => null,
            'updated_at' => now(),
        ]);

        $this->info('Сброшено срезов: '.$updated.'.');

        return self::SUCCESS;
    }
}
