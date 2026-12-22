<?php

namespace App\Console\Commands\Avito;

use App\Jobs\Avito\SyncSlice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RefreshSlices extends Command
{
    protected $signature = 'avito:refresh
        {--location=* : Только указанные ID локаций}
        {--limit=0 : Максимум срезов за запуск, 0 — все}
        {--days=28 : Не проверять срезы, проверенные раньше этого числа дней}';

    protected $description = 'Ставит месячную сверку завершённых срезов Avito в очередь';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false || $days === false) {
            $this->error('Проверьте --limit и --days.');

            return self::INVALID;
        }
        try {
            if (! Schema::connection('avito')->hasTable('avito_collection_slices')
                || ! Schema::connection('avito')->hasTable('jobs')) {
                $this->error('Сначала выполните avito:storage-init.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        $threshold = now('UTC')->subDays($days);
        $slices = DB::connection('avito')->table('avito_collection_slices')
            ->where('state', 'exhausted')
            ->where(function ($query) use ($threshold) {
                $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', $threshold);
            });
        $locations = array_values(array_filter(array_map('intval', (array) $this->option('location'))));
        if ($locations !== []) {
            $slices->whereIn('location_id', $locations);
        }
        if ($limit > 0) {
            $slices->limit($limit);
        }
        $ids = $slices->orderBy('id')->pluck('id');
        if ($ids->isEmpty()) {
            $this->info('Нет срезов для месячной сверки.');

            return self::SUCCESS;
        }

        foreach ($ids as $id) {
            DB::connection('avito')->table('avito_collection_slices')->where('id', $id)->update([
                'state' => 'active',
                'next_page' => 1,
                'updated_at' => now(),
            ]);
            SyncSlice::dispatch((int) $id, 'refresh', 1)->onConnection('avito');
        }
        $this->info('Поставлено срезов на сверку: '.$ids->count().'.');

        return self::SUCCESS;
    }
}
