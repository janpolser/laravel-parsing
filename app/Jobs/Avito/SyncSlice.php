<?php

namespace App\Jobs\Avito;

use App\Services\Avito\AvitoApi;
use App\Services\Avito\ClientKeyManager;
use App\Services\Avito\GatewayUnavailableException;
use App\Services\Avito\ProxyPool;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\SliceSplitter;
use App\Services\Avito\VacancyStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SyncSlice implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $timeout = 900;

    public function __construct(
        public int $sliceId,
        public string $mode = 'bootstrap',
        public int $page = 1,
        public int $maxPage = 0,
        public string $previousHash = '',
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

        // Ключ не проверяем отдельным запросом на каждый срез: берём активный
        // из БД/кэша. Ответ самого API (200/403/400) служит проверкой.
        $key = $keys->current();
        if ($key === null) {
            $key = $keys->prepareForBatch((bool) config('avito.client_keys.refresh_per_batch', false));
            if ($key === null) {
                $this->deferOrThrow(60, 'Не удалось получить ключ мобильного API Avito.');

                return;
            }
        }

        $scope = $this->requestScope();
        $pagesPerJob = max(1, (int) config('avito.collection.pages_per_job', 5));
        $currentPage = $this->page;
        $currentPreviousHash = $this->previousHash;
        $pagesDone = 0;
        $batchRows = [];
        $firstPageCounts = null;

        while (true) {
            $remaining = $guard->pauseRemaining($scope);
            if ($remaining > 0) {
                if ($remaining > $this->maxInlinePauseWait()) {
                    $this->flushAndDefer(
                        $storage,
                        $batchRows,
                        $pagesDone,
                        $currentPage,
                        $currentPreviousHash,
                        $firstPageCounts,
                        $remaining,
                        sprintf('Avito приостановлен до %s.', now('UTC')->addSeconds($remaining)->toIso8601String()),
                    );

                    return;
                }

                Log::info('Avito slice waits for pause', ['slice' => $this->sliceId, 'proxy' => $scope, 'seconds' => $remaining]);
                $this->sleepSeconds($remaining + 1);

                continue;
            }

            try {
                $response = $guard->withPermit(function (callable $record) use ($api, $slice, $currentPage) {
                    $response = $api->fetch(
                        (int) $slice->location_id,
                        $currentPage,
                        (int) $slice->category_id,
                        is_string($slice->query) && $slice->query !== '' ? $slice->query : null
                    );

                    $status = (int) $response['status'];
                    $kind = (string) ($response['failure_kind'] ?? ($status === 200 ? 'ok' : 'http'));
                    $record(
                        $status,
                        $response['retry_after'] ?? null,
                        $kind === 'rate_limited' ? '429' : $kind,
                    );

                    return $response;
                }, $scope);
            } catch (GatewayUnavailableException $e) {
                $guard->recordStatus(503, null, 'gateway', $scope);
                $remaining = $guard->pauseRemaining($scope);
                if ($remaining > 0 && $remaining <= $this->maxInlinePauseWait()) {
                    $this->sleepSeconds($remaining + 1);

                    continue;
                }
                $this->flushAndDefer(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $currentPage,
                    $currentPreviousHash,
                    $firstPageCounts,
                    $guard->pauseDelay($scope),
                    $e->getMessage(),
                );

                return;
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $this->flushAndDefer(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $currentPage,
                    $currentPreviousHash,
                    $firstPageCounts,
                    60,
                    'Не удалось подключиться к API Avito: '.$e->getMessage(),
                );

                return;
            } catch (\RuntimeException $e) {
                $remaining = $guard->pauseRemaining($scope);
                if ($remaining > 0 && $remaining <= $this->maxInlinePauseWait()) {
                    $this->sleepSeconds($remaining + 1);

                    continue;
                }
                $this->flushAndDefer(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $currentPage,
                    $currentPreviousHash,
                    $firstPageCounts,
                    $guard->pauseDelay($scope),
                    $e->getMessage(),
                );

                return;
            }

            $status = (int) $response['status'];
            if ($status !== 200) {
                $kind = (string) ($response['failure_kind'] ?? 'http');
                if ($kind === 'key' || $kind === 'version') {
                    $failedProxy = isset($response['proxy']) && is_string($response['proxy']) && $response['proxy'] !== ''
                        ? $response['proxy']
                        : null;
                    $keys->dispatchRefresh($failedProxy);
                }
                $delay = in_array($kind, ['rate_limited', 'gateway', 'blocked', 'http'], true)
                    ? $guard->pauseDelay($scope)
                    : 60;
                $this->flushAndDefer(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $currentPage,
                    $currentPreviousHash,
                    $firstPageCounts,
                    $delay,
                    sprintf('API Avito вернул HTTP %d (%s).', $status, $kind),
                );

                return;
            }

            $result = $response['result'];
            if (! is_array($result)) {
                throw new RuntimeException('API Avito вернул некорректный ответ.');
            }

            $items = is_array($response['items'] ?? null) ? $response['items'] : [];
            foreach ($api->mapItems($items) as $row) {
                $batchRows[] = $row;
            }
            if ($currentPage === 1) {
                $firstPageCounts = AvitoApi::counts($result);
            }

            $hasItems = false;
            $ids = [];
            foreach ($items as $entry) {
                if (! is_array($entry) || ($entry['type'] ?? null) !== 'item') {
                    continue;
                }
                $hasItems = true;
                $value = is_array($entry['value'] ?? null) ? $entry['value'] : [];
                $id = $value['id'] ?? null;
                if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                    $ids[] = (string) $id;
                }
            }

            $pageHash = hash('sha256', implode(',', $ids));
            $nextPageId = $result['nextPageId'] ?? null;
            $hasNextPage = array_key_exists('nextPageId', $result)
                && $nextPageId !== null
                && $nextPageId !== ''
                && $nextPageId !== 0
                && $nextPageId !== '0';
            $repeated = $currentPage > 1
                && $currentPreviousHash !== ''
                && hash_equals($currentPreviousHash, $pageHash);
            $cap = max(1, (int) config('avito.collection.max_pages_per_slice', 30));

            $pagesDone++;
            $completedPage = $currentPage;
            $currentPreviousHash = $pageHash;
            $currentPage++;

            if (! $hasItems || ! $hasNextPage || $repeated) {
                $inserted = $this->commitBatch(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $completedPage,
                    $completedPage,
                    'exhausted',
                    $firstPageCounts,
                );
                Log::info('Avito slice complete', [
                    'slice' => $this->sliceId,
                    'mode' => $this->mode,
                    'page' => $completedPage,
                    'inserted' => $inserted,
                    'pages_batch' => $pagesDone,
                    'reason' => ! $hasItems ? 'no_items' : (! $hasNextPage ? 'no_next_page' : 'repeated_page'),
                ]);

                return;
            }

            if ($completedPage >= $cap) {
                $inserted = $this->commitBatch(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $completedPage,
                    $completedPage,
                    'needs_split',
                    $firstPageCounts,
                );
                Log::warning('Avito slice needs split', [
                    'slice' => $this->sliceId,
                    'page' => $completedPage,
                    'inserted' => $inserted,
                    'pages_batch' => $pagesDone,
                ]);
                app(SliceSplitter::class)->split($this->sliceId);

                return;
            }

            if ($pagesDone >= $pagesPerJob) {
                $inserted = $this->commitBatch(
                    $storage,
                    $batchRows,
                    $pagesDone,
                    $completedPage,
                    $currentPage,
                    'active',
                    $firstPageCounts,
                );
                Log::info('Avito slice batch flushed', [
                    'slice' => $this->sliceId,
                    'pages' => $pagesDone,
                    'last_page' => $completedPage,
                    'next_page' => $currentPage,
                    'inserted' => $inserted,
                ]);
                $this->dispatchNextPage($currentPage, $currentPreviousHash);

                return;
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{count: int, total_count: int}|null  $firstPageCounts
     */
    private function commitBatch(
        VacancyStorage $storage,
        array $rows,
        int $pagesDone,
        int $lastCompletedPage,
        int $nextPage,
        string $state,
        ?array $firstPageCounts,
    ): int {
        $now = now('UTC');
        $update = [
            'last_checked_at' => $now,
            'last_page' => $lastCompletedPage,
            'next_page' => $nextPage,
            'updated_at' => $now,
        ];
        if ($pagesDone > 0) {
            $update['pages_seen'] = DB::raw('pages_seen + '.(int) $pagesDone);
        }
        if ($firstPageCounts !== null) {
            $update['total_count'] = $firstPageCounts['total_count'];
            $update['main_count'] = $firstPageCounts['count'];
        }
        if ($state === 'exhausted') {
            $update['state'] = 'exhausted';
            $update['last_full_scan_at'] = $now;
        } elseif ($state === 'needs_split') {
            $update['state'] = 'needs_split';
        } else {
            $update['state'] = 'active';
        }

        $deduped = [];
        foreach ($rows as $row) {
            $id = trim((string) ($row['source_id'] ?? ''));
            if ($id !== '') {
                $deduped[$id] = $row;
            }
        }
        $rows = array_values($deduped);

        return DB::connection('avito')->transaction(function () use ($storage, $rows, $update): int {
            $inserted = $rows === [] ? 0 : $storage->insertNew($rows);
            DB::connection('avito')->table('avito_collection_slices')
                ->where('id', $this->sliceId)
                ->update($update);

            return $inserted;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $batchRows
     * @param  array{count: int, total_count: int}|null  $firstPageCounts
     */
    private function flushAndDefer(
        VacancyStorage $storage,
        array $batchRows,
        int $pagesDone,
        int $currentPage,
        string $currentPreviousHash,
        ?array $firstPageCounts,
        int $delay,
        string $message,
    ): void {
        $delay = max(1, $delay);
        if ($pagesDone === 0) {
            $this->deferOrThrow($delay, $message);

            return;
        }

        $inserted = $this->commitBatch(
            $storage,
            $batchRows,
            $pagesDone,
            $currentPage - 1,
            $currentPage,
            'active',
            $firstPageCounts,
        );
        $this->dispatchNextPage($currentPage, $currentPreviousHash, $delay);
        Log::warning('Avito slice deferred', [
            'slice' => $this->sliceId,
            'mode' => $this->mode,
            'page' => $currentPage,
            'seconds' => $delay,
            'pages_batch' => $pagesDone,
            'inserted' => $inserted,
            'message' => $message,
        ]);
    }

    private function dispatchNextPage(int $page, string $previousHash, int $delay = 0): void
    {
        $pending = self::dispatch($this->sliceId, $this->mode, $page, 0, $previousHash)->onConnection('avito');
        if ($delay > 0) {
            $pending->delay($delay);
        }
    }

    private function requestScope(): ?string
    {
        try {
            $all = app(ProxyPool::class)->all();

            return count($all) === 1 ? $all[0] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function maxInlinePauseWait(): int
    {
        return max(0, (int) config('avito.gateways.pause_max_inline_wait_seconds', 330));
    }

    private function sleepSeconds(int $seconds): void
    {
        $deadline = microtime(true) + max(1, $seconds);
        while (($left = $deadline - microtime(true)) > 0) {
            sleep(max(1, min(30, (int) ceil($left))));
        }
    }

    private function deferOrThrow(int $seconds, string $message): void
    {
        $seconds = max(1, $seconds);
        Log::warning('Avito slice deferred', [
            'slice' => $this->sliceId,
            'mode' => $this->mode,
            'page' => $this->page,
            'seconds' => $seconds,
            'message' => $message,
        ]);

        if ($this->job !== null) {
            $this->release($seconds);

            return;
        }

        throw new RuntimeException($message);
    }
}
