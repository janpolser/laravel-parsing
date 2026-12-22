<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\AvitoApi;
use App\Services\Avito\ClientKeyManager;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProbeSlices extends Command
{
    protected $signature = 'avito:probe-slices
        {--limit=0 : Максимум локаций за запуск, 0 — все разрешённые}
        {--location=* : Только указанные ID локаций}
        {--category=111 : ID категории}
        {--delay-ms=0 : Фиксированная пауза между запросами, 0 — случайная}
        {--delay-min-ms=300 : Минимальная случайная пауза}
        {--delay-max-ms=1200 : Максимальная случайная пауза}
        {--gateway=* : Шлюзы для ротации}
        {--wait-seconds=120 : Пауза, если все шлюзы вернули 429}
        {--cycles=5 : Сколько циклов ожидания при 429}
        {--timeout-seconds=12 : Таймаут одного запроса к шлюзу}
        {--gateway-cooldown=120 : Сколько секунд не использовать проблемный шлюз}
        {--fresh-key : Заново добыть ключ перед серией запросов}';

    protected $description = 'Запрашивает только первую страницу API по срезам и сохраняет count/totalCount без записи вакансий';

    public function handle(AvitoApi $api, ClientKeyManager $keys): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $category = filter_var($this->option('category'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $delay = filter_var($this->option('delay-ms'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $delayMin = filter_var($this->option('delay-min-ms'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $delayMax = filter_var($this->option('delay-max-ms'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $waitSeconds = filter_var($this->option('wait-seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $cycles = filter_var($this->option('cycles'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $timeoutSeconds = filter_var($this->option('timeout-seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $gatewayCooldown = filter_var($this->option('gateway-cooldown'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false || $category === false || $delay === false || $delayMin === false || $delayMax === false || $waitSeconds === false || $cycles === false || $timeoutSeconds === false || $gatewayCooldown === false || ($delay === 0 && $delayMin > $delayMax)) {
            $this->error('Проверьте --limit, --category, паузы, --wait-seconds, --cycles, --timeout-seconds и --gateway-cooldown.');

            return self::INVALID;
        }
        try {
            foreach (['avito_locations', 'avito_probe_results'] as $table) {
                if (! Schema::connection('avito')->hasTable($table)) {
                    $this->error('Сначала выполните avito:storage-init.');

                    return self::FAILURE;
                }
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        $query = DB::connection('avito')->table('avito_locations')
            ->where('is_active', true)
            ->whereNotNull('avito_location_id');
        $filter = array_values(array_filter(array_map('intval', (array) $this->option('location'))));
        if ($filter !== []) {
            $query->whereIn('avito_location_id', $filter);
        }
        if ($limit > 0) {
            $query->limit($limit);
        }
        $locations = $query->orderBy('id')->get(['avito_location_id', 'name']);
        if ($locations->isEmpty()) {
            $this->error('Нет разрешённых локаций для проверки.');

            return self::FAILURE;
        }

        if ($this->option('fresh-key')
            || $keys->current() === null
            || config('avito.client_keys.check_per_batch', false)) {
            $key = $keys->prepareForBatch((bool) $this->option('fresh-key') || (bool) config('avito.client_keys.refresh_per_batch', false));
            if ($key === null) {
                $this->error('Не удалось получить ключ мобильного API Avito.');

                return self::FAILURE;
            }
        }

        $gateways = array_values(array_filter(array_map('strval', (array) $this->option('gateway'))));
        if ($gateways === []) {
            $gateways = $api->proxies();
        }
        if ($gateways === []) {
            $gateways = [null];
        }

        $total = $locations->count();
        $gatewayLabels = array_map(static fn ($gateway): string => $gateway ?? 'direct', $gateways);
        $this->line(sprintf(
            '[%s] Старт probe: локаций %d, шлюзов %d (%s), пауза %s, ожидание %d с × %d, таймаут %d с, пауза шлюза %d с.',
            date('H:i:s'),
            $total,
            count($gateways),
            implode(', ', $gatewayLabels),
            $delay > 0 ? $delay.' мс (фикс.)' : $delayMin.'–'.$delayMax.' мс (случайно)',
            $waitSeconds,
            $cycles,
            $timeoutSeconds,
            $gatewayCooldown
        ));

        $probed = 0;
        $sumCount = 0;
        $sumTotal = 0;
        $sumPages = 0;
        $withItems = 0;
        $sampleIds = [];
        $started = microtime(true);
        $failure = null;
        $gatewayIndex = 0;
        $gatewayCooldownUntil = [];

        foreach ($locations as $position => $location) {
            $number = $position + 1;
            if ($probed > 0) {
                $sleepMs = $delay > 0 ? $delay : random_int($delayMin, $delayMax);
                if ($sleepMs > 0) {
                    $this->line(sprintf('[%s]   пауза %d мс', date('H:i:s'), $sleepMs));
                    usleep($sleepMs * 1000);
                }
            }
            $this->line(sprintf(
                '[%s] [%d/%d] %s (locationId=%d)',
                date('H:i:s'),
                $number,
                $total,
                $location->name,
                $location->avito_location_id
            ));

            $response = null;
            $lastError = null;
            for ($cycle = 1; $cycle <= $cycles && $response === null; $cycle++) {
                $allFailed = true;
                for ($attempt = 0; $attempt < count($gateways); $attempt++) {
                    $index = ($gatewayIndex + $attempt) % count($gateways);
                    if (! empty($gatewayCooldownUntil[$index]) && $gatewayCooldownUntil[$index] > time()) {
                        continue;
                    }
                    $gateway = $gateways[$index];
                    $this->line(sprintf(
                        '[%s]   цикл %d/%d, шлюз %s...',
                        date('H:i:s'),
                        $cycle,
                        $cycles,
                        $gateway ?? 'direct'
                    ));
                    $attemptStarted = microtime(true);
                    try {
                        $candidate = $api->fetch((int) $location->avito_location_id, 1, $category, null, $gateway, $timeoutSeconds);
                    } catch (ConnectionException $e) {
                        $lastError = 'Ошибка соединения с API Avito.';
                        $gatewayCooldownUntil[$index] = time() + $gatewayCooldown;
                        $this->warn(sprintf(
                            '[%s]   ошибка/таймаут шлюза (%.2f с), пауза шлюза %d с',
                            date('H:i:s'),
                            microtime(true) - $attemptStarted,
                            $gatewayCooldown
                        ));

                        continue;
                    }
                    $status = (int) $candidate['status'];
                    if ($status === 200) {
                        $response = $candidate;
                        $gatewayIndex = $index;
                        $gatewayCooldownUntil[$index] = 0;
                        $allFailed = false;
                        $this->line(sprintf(
                            '[%s]   HTTP 200 за %.2f с',
                            date('H:i:s'),
                            microtime(true) - $attemptStarted
                        ));
                        break;
                    }
                    $lastError = 'API Avito вернул HTTP '.$status.' для локации '.$location->avito_location_id;
                    $gatewayCooldownUntil[$index] = time() + $gatewayCooldown;
                    $this->warn(sprintf(
                        '[%s]   HTTP %d за %.2f с, переключаю шлюз (пауза %d с)',
                        date('H:i:s'),
                        $status,
                        microtime(true) - $attemptStarted,
                        $gatewayCooldown
                    ));
                }
                if ($response === null && $allFailed && $cycle < $cycles && $waitSeconds > 0) {
                    $this->warn(sprintf(
                        '[%s]   все шлюзы недоступны, пауза %d с перед циклом %d',
                        date('H:i:s'),
                        $waitSeconds,
                        $cycle + 1
                    ));
                    $remaining = $waitSeconds;
                    while ($remaining > 0) {
                        $chunk = min(30, $remaining);
                        sleep($chunk);
                        $remaining -= $chunk;
                        if ($remaining > 0) {
                            $this->line(sprintf('[%s]   ожидание, осталось %d с', date('H:i:s'), $remaining));
                        }
                    }
                }
                if ($response === null && $cycle >= $cycles) {
                    $failure = $lastError ?? 'Не удалось получить ответ API Avito.';
                }
            }
            if ($response === null) {
                $this->error(sprintf('[%s] Остановка: %s', date('H:i:s'), $failure));

                break;
            }

            $result = $response['result'];
            if (! is_array($result)) {
                $this->warn(sprintf('[%s]   некорректный ответ API, пропускаю локацию', date('H:i:s')));

                continue;
            }
            $counts = AvitoApi::counts($result);
            $items = is_array($result['items'] ?? null) ? $result['items'] : [];
            $ids = [];
            foreach ($items as $entry) {
                if (! is_array($entry) || ($entry['type'] ?? null) !== 'item' || ! is_array($entry['value'] ?? null)) {
                    continue;
                }
                $id = $entry['value']['id'] ?? null;
                if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                    $ids[] = (string) $id;
                }
            }
            $pages = AvitoApi::pagesCount($counts['count']);
            $mainCount = (int) ($result['mainCount'] ?? 0);
            $expandedCount = (int) ($result['expanded_count'] ?? 0);
            $hasNextPage = ! empty($result['nextPageId']);
            $sumCount += $counts['count'];
            $sumTotal += $counts['total_count'];
            $sumPages += $pages;
            if ($counts['count'] > 0) {
                $withItems++;
            }
            foreach ($ids as $id) {
                $sampleIds[$id] = true;
            }
            $now = now();
            DB::connection('avito')->table('avito_probe_results')->upsert([[
                'location_id' => (int) $location->avito_location_id,
                'category_id' => $category,
                'count' => $counts['count'],
                'total_count' => $counts['total_count'],
                'items_count' => count($ids),
                'estimated_pages' => $pages,
                'sample_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'sample_hash' => AvitoApi::firstPageHash(array_map(static fn ($id): array => ['source_id' => $id], $ids)),
                'probed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['location_id', 'category_id'], ['count', 'total_count', 'items_count', 'estimated_pages', 'sample_ids', 'sample_hash', 'probed_at', 'updated_at']);
            $probed++;
            $this->line(sprintf(
                '[%s]   count=%d, totalCount=%d, mainCount=%d, expanded=%d, nextPageId=%s, страниц≈%d, ID на первой странице=%d',
                date('H:i:s'),
                $counts['count'],
                $counts['total_count'],
                $mainCount,
                $expandedCount,
                $hasNextPage ? 'да' : 'нет',
                $pages,
                count($ids)
            ));
        }

        $elapsed = max(0.001, microtime(true) - $started);
        $this->info(sprintf(
            '[%s] Итог: проверено %d/%d; с вакансиями %d; сумма count %d; сумма totalCount %d; оценка страниц %d; уникальных ID в первых страницах %d; время %.1f с (%.2f зап/с).',
            date('H:i:s'),
            $probed,
            $total,
            $withItems,
            $sumCount,
            $sumTotal,
            $sumPages,
            count($sampleIds),
            $elapsed,
            $probed / $elapsed
        ));
        if ($failure !== null) {
            $this->warn('Проверка остановлена: '.$failure);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
