<?php

namespace App\Jobs\Avito;

use App\Services\Avito\AvitoApi;
use App\Services\Avito\ClientKeyManager;
use App\Services\Avito\GatewayUnavailableException;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\SliceSplitter;
use App\Services\Avito\VacancyStorage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SyncSlice implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $timeout = 600;

    public function __construct(
        public int $sliceId,
        public string $mode = 'bootstrap',
        public int $page = 1,
        public int $maxPage = 0,
        public string $previousHash = '',
    ) {}

    public function handle(RequestGuard $guard, AvitoApi $api, VacancyStorage $storage, ClientKeyManager $keys): void
    {
        $remaining = $this->pausedRemaining();
        if ($remaining > 0) {
            if ($remaining > $this->maxInlinePauseWait()) {
                $this->deferOrThrow($remaining, sprintf('Avito приостановлен до %s.', now('UTC')->addSeconds($remaining)->toIso8601String()));

                return;
            }

            Log::info('Avito slice waits for pause', ['slice' => $this->sliceId, 'seconds' => $remaining]);
            $this->sleepSeconds($remaining + 1);
        }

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

        try {
            $response = $guard->withPermit(function (callable $record) use ($api, $slice) {
                $response = $api->fetch(
                    (int) $slice->location_id,
                    $this->page,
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
            });
        } catch (GatewayUnavailableException $e) {
            $guard->recordStatus(503, null, 'gateway');
            $remaining = $this->pausedRemaining();
            if ($remaining > 0 && $remaining <= $this->maxInlinePauseWait()) {
                $this->sleepSeconds($remaining + 1);
                $this->handle($guard, $api, $storage, $keys);

                return;
            }
            $this->deferOrThrow($this->pauseDelay(), $e->getMessage());

            return;
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $this->deferOrThrow(60, 'Не удалось подключиться к API Avito: '.$e->getMessage());

            return;
        } catch (\RuntimeException $e) {
            $remaining = $this->pausedRemaining();
            if ($remaining > 0 && $remaining <= $this->maxInlinePauseWait()) {
                $this->sleepSeconds($remaining + 1);
                $this->handle($guard, $api, $storage, $keys);

                return;
            }
            $this->deferOrThrow($this->pauseDelay(), $e->getMessage());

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
                ? $this->pauseDelay()
                : 60;
            $this->deferOrThrow($delay, sprintf(
                'API Avito вернул HTTP %d (%s).',
                $status,
                $kind,
            ));

            return;
        }

        $result = $response['result'];
        if (! is_array($result)) {
            throw new RuntimeException('API Avito вернул некорректный ответ.');
        }

        $items = is_array($response['items'] ?? null) ? $response['items'] : [];
        $rows = $api->mapItems($items);
        $inserted = $storage->insertNew($rows);
        $now = now('UTC');
        $db->table('avito_collection_slices')->where('id', $this->sliceId)->increment('pages_seen');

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
        $repeated = $this->page > 1
            && $this->previousHash !== ''
            && hash_equals($this->previousHash, $pageHash);
        $cap = max(1, (int) config('avito.collection.max_pages_per_slice', 30));

        $update = [
            'last_checked_at' => $now,
            'last_page' => $this->page,
            'updated_at' => $now,
        ];
        if ($this->page === 1) {
            $counts = AvitoApi::counts($result);
            $update['total_count'] = $counts['total_count'];
            $update['main_count'] = $counts['count'];
        }

        if (! $hasItems || ! $hasNextPage || $repeated) {
            $update['state'] = 'exhausted';
            $update['next_page'] = $this->page;
            $update['last_full_scan_at'] = $now;
            $db->table('avito_collection_slices')->where('id', $this->sliceId)->update($update);
            Log::info('Avito slice complete', [
                'slice' => $this->sliceId,
                'mode' => $this->mode,
                'page' => $this->page,
                'inserted' => $inserted,
                'reason' => ! $hasItems ? 'no_items' : (! $hasNextPage ? 'no_next_page' : 'repeated_page'),
            ]);

            return;
        }

        if ($this->page >= $cap) {
            $update['state'] = 'needs_split';
            $update['next_page'] = $this->page;
            $db->table('avito_collection_slices')->where('id', $this->sliceId)->update($update);
            Log::warning('Avito slice needs split', ['slice' => $this->sliceId, 'page' => $this->page]);
            app(SliceSplitter::class)->split($this->sliceId);

            return;
        }

        $update['state'] = 'active';
        $update['next_page'] = $this->page + 1;
        $db->table('avito_collection_slices')->where('id', $this->sliceId)->update($update);

        self::dispatch($this->sliceId, $this->mode, $this->page + 1, 0, $pageHash)->onConnection('avito');
    }

    private function pauseDelay(): int
    {
        $remaining = $this->pausedRemaining();

        return $remaining > 0 ? $remaining : 60;
    }

    private function pausedRemaining(): int
    {
        try {
            $state = DB::connection('avito')->table('request_state')->where('id', 1)->first();
            if ($state?->paused_until) {
                $seconds = (int) ceil(CarbonImmutable::now('UTC')->diffInSeconds(
                    CarbonImmutable::parse($state->paused_until),
                    false
                ));
                if ($seconds > 0) {
                    return $seconds;
                }
            }
        } catch (\Throwable) {
        }

        return 0;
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
