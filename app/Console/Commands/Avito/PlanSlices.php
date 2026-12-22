<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PlanSlices extends Command
{
    protected $signature = 'avito:plan-slices
        {--location=* : ID локаций Авито}
        {--category=111 : ID категории}
        {--include-root : Включить локацию «Все регионы» (621540)}';

    protected $description = 'Создаёт срезы сбора вакансий по активным локациям Avito';

    public function handle(): int
    {
        $category = filter_var($this->option('category'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($category === false) {
            $this->error('ID категории должен быть положительным числом.');

            return self::INVALID;
        }

        try {
            foreach (['avito_locations', 'avito_collection_slices'] as $table) {
                if (! Schema::connection('avito')->hasTable($table)) {
                    $this->error('Сначала выполните avito:storage-init.');

                    return self::FAILURE;
                }
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        $locations = DB::connection('avito')->table('avito_locations')
            ->where('is_active', true)
            ->whereNotNull('avito_location_id');
        $filter = array_values(array_filter(array_map('intval', (array) $this->option('location'))));
        if ($filter !== []) {
            $locations->whereIn('avito_location_id', $filter);
        }
        if (! $this->option('include-root')) {
            $locations->where('avito_location_id', '!=', 621540);
        }

        if ($filter === []) {
            // Дочерние локации создаются лениво только при дроблении
            // переполненного среза. В дереве API верхний уровень имеет depth=0,
            // а старые строки из /regions — depth=0 и parent=null.
            $topLevel = (clone $locations)->where('depth', 0)
                ->orderBy('avito_location_id')
                ->pluck('avito_location_id');
            if ($topLevel->isEmpty()) {
                $topLevel = $locations->orderBy('avito_location_id')->pluck('avito_location_id');
            }
            $ids = $topLevel;
        } else {
            $ids = $locations->orderBy('avito_location_id')->pluck('avito_location_id');
        }

        if ($ids->isEmpty()) {
            $this->error('Нет активных локаций для планирования.');

            return self::FAILURE;
        }

        $now = now();
        $rows = [];
        foreach ($ids as $locationId) {
            $rows[] = [
                'location_id' => (int) $locationId,
                'category_id' => $category,
                'query' => null,
                'slice_key' => hash('sha256', $locationId.':'.$category.':'),
                'state' => 'planned',
                'total_count' => 0,
                'main_count' => 0,
                'pages_seen' => 0,
                'next_page' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $inserted = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $inserted += DB::connection('avito')->table('avito_collection_slices')->insertOrIgnore($chunk);
        }

        $this->info(sprintf('Локаций: %d, создано новых срезов: %d.', count($rows), $inserted));

        return self::SUCCESS;
    }
}
