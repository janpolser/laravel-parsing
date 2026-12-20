<?php

namespace App\Jobs\Avito;

use App\Services\Avito\AvitoApi;
use App\Services\Avito\ClientKeyManager;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\VacancyStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SyncSlice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $sliceId,
        public string $mode = 'bootstrap',
        public int $page = 1,
        public int $maxPage = 0,
    ) {}

    public function handle(RequestGuard $guard, AvitoApi $api, VacancyStorage $storage, ClientKeyManager $keys): void
    {
        $db = DB::connection('avito');
        $slice = $db->table('avito_collection_slices')->where('id', $this->sliceId)->first();
        if ($slice === null) {
            throw new RuntimeException('Срез Avito не найден.');
        }
        if (! in_array($this->mode, ['bootstrap', 'refresh'], true)) {
            throw new RuntimeException('Неизвестный режим среза Avito.');
        }

        // Первая страница открывает серию запросов среза: ключ перепроверяем
        // один раз, дальше страницы переиспользуют его из кэша.
        if ($this->page === 1 && config('avito.client_keys.check_per_batch', true)) {
            $key = $keys->prepareForBatch((bool) config('avito.client_keys.refresh_per_batch', false));
            if ($key === null) {
                throw new RuntimeException('Не удалось получить ключ мобильного API Avito.');
            }
        }

        $guard->withPermit(function (callable $record) use ($db, $slice, $api, $storage) {
            $response = $api->fetch(
                (int) $slice->location_id,
                $this->page,
                (int) $slice->category_id,
                is_string($slice->query) && $slice->query !== '' ? $slice->query : null
            );
            $record((int) $response['status'], $response['retry_after']);
            if ((int) $response['status'] !== 200) {
                throw new RuntimeException('API Avito вернул HTTP '.$response['status'].'.');
            }
            $result = $response['result'];
            if (! is_array($result)) {
                throw new RuntimeException('API Avito вернул некорректный ответ.');
            }

            $rows = $api->mapItems($response['items']);
            $counts = AvitoApi::counts($result);
            $hash = AvitoApi::firstPageHash($rows);
            $newest = $rows[0]['source_id'] ?? null;
            $inserted = $storage->insertNew($rows);
            $now = now('UTC');
            $db->table('avito_collection_slices')->where('id', $this->sliceId)->increment('pages_seen');

            if ($this->mode === 'bootstrap') {
                $lastPage = $this->page === 1
                    ? AvitoApi::pagesCount($counts['count'])
                    : max(1, (int) ($slice->last_page ?? 1));
                if ($this->page === 1) {
                    $db->table('avito_collection_slices')->where('id', $this->sliceId)->update([
                        'total_count' => $counts['total_count'],
                        'main_count' => $counts['count'],
                        'first_page_hash' => $hash,
                        'newest_source_id' => $newest,
                        'last_page' => $lastPage > 0 ? $lastPage : null,
                        'last_checked_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $db->table('avito_collection_slices')->where('id', $this->sliceId)->update([
                        'last_checked_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                if ($rows === [] || $this->page >= max(1, $lastPage)) {
                    $db->table('avito_collection_slices')->where('id', $this->sliceId)->update([
                        'state' => 'exhausted',
                        'last_full_scan_at' => $now,
                        'updated_at' => $now,
                    ]);
                    Log::info('Avito slice bootstrap complete', ['slice' => $this->sliceId, 'page' => $this->page, 'inserted' => $inserted]);
                } else {
                    $db->table('avito_collection_slices')->where('id', $this->sliceId)->update([
                        'state' => 'active',
                        'next_page' => $this->page + 1,
                        'updated_at' => $now,
                    ]);
                    self::dispatch($this->sliceId, 'bootstrap', $this->page + 1)->onConnection('avito');
                }

                return;
            }

            if ($this->page === 1) {
                $oldTotal = (int) $slice->total_count;
                $oldMain = (int) $slice->main_count;
                $oldHash = (string) ($slice->first_page_hash ?? '');
                $changed = $counts['total_count'] !== $oldTotal || $counts['count'] !== $oldMain || $hash !== $oldHash;
                $lastPage = max(1, (int) ($slice->last_page ?? AvitoApi::pagesCount($counts['count'])));
                $db->table('avito_collection_slices')->where('id', $this->sliceId)->update([
                    'total_count' => $counts['total_count'],
                    'main_count' => $counts['count'],
                    'first_page_hash' => $hash,
                    'newest_source_id' => $newest,
                    'last_page' => $lastPage,
                    'last_checked_at' => $now,
                    'updated_at' => $now,
                ]);
                if (! $changed) {
                    Log::info('Avito slice unchanged', ['slice' => $this->sliceId]);

                    return;
                }
                $delta = max(0, $counts['count'] - $oldMain);
                $this->maxPage = $delta > 0 ? min($lastPage, (int) ceil($delta / AvitoApi::PAGE_SIZE) + 1) : 1;
                if ($this->maxPage > 1) {
                    self::dispatch($this->sliceId, 'refresh', 2, $this->maxPage)->onConnection('avito');
                } else {
                    Log::info('Avito slice refreshed', ['slice' => $this->sliceId, 'page' => 1, 'inserted' => $inserted]);
                }

                return;
            }

            $db->table('avito_collection_slices')->where('id', $this->sliceId)->update([
                'last_checked_at' => $now,
                'updated_at' => $now,
            ]);
            if ($rows === [] || $inserted === 0 || $this->page >= $this->maxPage) {
                Log::info('Avito slice refreshed', ['slice' => $this->sliceId, 'page' => $this->page, 'inserted' => $inserted]);
            } else {
                self::dispatch($this->sliceId, 'refresh', $this->page + 1, $this->maxPage)->onConnection('avito');
            }
        });
    }
}
