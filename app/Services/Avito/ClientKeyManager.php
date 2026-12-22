<?php

namespace App\Services\Avito;

use App\Jobs\Avito\RefreshClientKey;
use App\Models\AvitoClientKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Жизненный цикл публичного ключа мобильного API Avito.
 *
 * Источники: bootstrap-ключ из AVITO_APP_API_KEY, последний активный ключ в БД,
 * remote config приложения, мобильная веб-версия, APK. Каждый кандидат
 * проверяется живым запросом, сохраняется только рабочий, прежний помечается
 * stale. Потребители берут ключ только через current()/currentKey().
 */
class ClientKeyManager
{
    public const SOURCE_ENV = 'env';

    public const SOURCE_DB = 'db';

    public const SOURCE_CONFIG = 'config';

    public const SOURCE_WEB = 'web';

    public const SOURCE_APK = 'apk';

    public const SOURCE_MANUAL = 'manual';

    private const CACHE_KEY = 'avito:client-key';

    private const REFRESH_GUARD_KEY = 'avito:client-key:refresh-dispatched';

    private ?AvitoClientKey $memo = null;

    private ?bool $tableExists = null;

    public function __construct(
        private readonly ClientKeyExtractor $extractor,
        private readonly ClientKeyValidator $validator,
        private readonly ApkProvider $apkProvider,
        private readonly MobileWebProvider $webProvider,
        private readonly RemoteConfigProvider $remoteConfigProvider,
    ) {}

    public function current(): ?AvitoClientKey
    {
        if ($this->memo !== null && $this->memo->status === AvitoClientKey::STATUS_ACTIVE) {
            return $this->memo;
        }

        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && isset($cached['key'], $cached['api_version'])) {
            $this->memo = (new AvitoClientKey)->forceFill($cached);

            return $this->memo;
        }

        $active = $this->hasKeyTable()
            ? AvitoClientKey::query()
                ->active()
                ->orderByDesc('last_ok_at')
                ->first()
            : null;

        if ($active !== null) {
            $this->memo = $active;
            $this->cache($active);
            $this->scheduleRefreshIfStale($active);

            return $active;
        }

        $bootstrap = $this->bootstrapKey();

        if ($bootstrap !== null) {
            $this->memo = (new AvitoClientKey)->forceFill([
                'key' => $bootstrap,
                'api_version' => $this->defaultVersion(),
                'source' => self::SOURCE_ENV,
                'status' => AvitoClientKey::STATUS_ACTIVE,
                'failures' => 0,
            ]);

            return $this->memo;
        }

        $this->dispatchRefresh();

        return null;
    }

    /**
     * Подготовка ключа к новой серии запросов (батчу).
     *
     * По умолчанию только перепроверяет текущий ключ: это один запрос вместо
     * скачивания 377 МБ APK. Полный поиск источников — если ключа нет, он
     * отклонён или задан $forceRefresh. Внутри батча ключ переиспользуется
     * из кэша, поэтому вызывать метод нужно на старте серии, а не на каждой
     * странице.
     */
    public function prepareForBatch(bool $forceRefresh = false): ?AvitoClientKey
    {
        $lock = Cache::lock('avito:client-key:batch', 120);

        try {
            $lock->block(60);
        } catch (\Throwable) {
            // Не смогли взять лок — работаем без него, ключ общий.
        }

        try {
            if ($forceRefresh) {
                $this->refresh('auto', force: true);

                return $this->current();
            }

            $current = $this->current();

            if ($current === null) {
                $this->refresh('auto');

                return $this->current();
            }

            $this->pace();
            $result = $this->validator->validate($current->key, max(1, (int) $current->api_version));

            if ($result['status'] === ClientKeyValidator::VALID) {
                return $current;
            }

            if ($result['status'] === ClientKeyValidator::BLOCKED) {
                Log::warning('Ключ не перепроверен: API Avito отвечает 429/фаерволом, использую текущий', [
                    'source' => $current->source,
                ]);

                return $current;
            }

            $this->refresh('auto', force: true);

            return $this->current();
        } finally {
            optional($lock)->release();
        }
    }

    public function currentKey(): ?string
    {
        return $this->current()?->key;
    }

    public function currentVersion(): int
    {
        return max(1, (int) ($this->current()?->api_version ?? $this->defaultVersion()));
    }

    /**
     * Другой активный ключ — для однократного повтора после отказа.
     */
    public function nextKeyExcluding(string $key): ?AvitoClientKey
    {
        if (! $this->hasKeyTable()) {
            return null;
        }

        $next = AvitoClientKey::query()
            ->active()
            ->where('key', '!=', $key)
            ->orderByDesc('last_ok_at')
            ->first();

        if ($next !== null) {
            $this->memo = $next;
            $this->cache($next);
        }

        return $next;
    }

    /**
     * @return array{ok: bool, source: ?string, key: ?string, api_version: ?int, tried: int, message: string, candidates: array<string, int>}
     */
    public function refresh(
        string $source = 'auto',
        ?string $apkPath = null,
        bool $dryRun = false,
        int $maxAttempts = 0,
        bool $force = false,
    ): array {
        $maxAttempts = $maxAttempts > 0
            ? $maxAttempts
            : (int) config('avito.client_keys.max_validation_attempts', 40);
        $maxAttempts = max(1, $maxAttempts);

        // Дешёвый путь: свежий ключ перепроверяем, не скачивая APK.
        $skipShortcut = $force || $dryRun || ($source === self::SOURCE_MANUAL && $apkPath !== null);
        if (! $skipShortcut) {
            $shortcut = $this->tryCurrentKey();
            if ($shortcut !== null) {
                return $shortcut;
            }
        }

        $candidates = [];
        $origins = $this->collectCandidates($source, $apkPath, $candidates);

        $attempted = [];
        $state = $this->validateCandidates(
            $source,
            $dryRun,
            $maxAttempts,
            $candidates,
            $origins,
            $attempted,
            0,
            0,
            $candidates === [] ? 'Источники не дали кандидатов' : 'Ключ не найден',
        );

        if ($state['result'] !== null) {
            return $state['result'];
        }

        // Локальный APK мог устареть: один раз скачиваем свежий и проверяем
        // только новые кандидаты. Повторно 377 МБ не тянем.
        if (($source === 'auto' || $source === self::SOURCE_APK) && $apkPath === null && ! $dryRun) {
            $before = array_keys($candidates);
            $this->collectFromApk(null, $candidates, $origins, true);
            $freshCandidates = array_diff_key($candidates, array_flip($before));

            if ($freshCandidates !== []) {
                arsort($candidates);
                $state = $this->validateCandidates(
                    $source,
                    $dryRun,
                    $maxAttempts,
                    $candidates,
                    $origins,
                    $attempted,
                    $state['tried'],
                    $state['blocked'],
                    $state['last_message'],
                );

                if ($state['result'] !== null) {
                    return $state['result'];
                }
            }
        }

        $tried = $state['tried'];
        $lastMessage = $state['last_message'];

        Log::warning('Ключ мобильного API Avito не обновлён', [
            'source' => $source,
            'tried' => $tried,
            'message' => $lastMessage,
        ]);

        return [
            'ok' => false,
            'source' => null,
            'key' => null,
            'api_version' => null,
            'tried' => $tried,
            'message' => $lastMessage,
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  array<string, int>  $candidates
     * @param  array<string, string>  $origins
     * @param  array<string, bool>  $attempted
     * @return array{result: ?array, tried: int, blocked: int, last_message: string}
     */
    private function validateCandidates(
        string $source,
        bool $dryRun,
        int $maxAttempts,
        array $candidates,
        array $origins,
        array &$attempted,
        int $tried,
        int $blocked,
        string $lastMessage,
    ): array {
        foreach ($candidates as $key => $weight) {
            if (isset($attempted[$key])) {
                continue;
            }
            if ($tried >= $maxAttempts) {
                $lastMessage = 'Достигнут лимит проверок';
                break;
            }

            $attempted[$key] = true;
            $tried++;
            $this->pace();

            $version = $this->defaultVersion();
            $result = $this->validator->validate($key, $version);

            if ($result['status'] === ClientKeyValidator::VERSION_EXPIRED) {
                $probe = $this->validator->probeVersion($key, $version + 1);

                if ($probe['status'] === ClientKeyValidator::VALID && $probe['version'] !== null) {
                    return [
                        'result' => $this->finish($key, (int) $probe['version'], $origins[$key] ?? $source, $dryRun, $tried, $candidates),
                        'tried' => $tried,
                        'blocked' => $blocked,
                        'last_message' => $lastMessage,
                    ];
                }

                $result = ['status' => $probe['status']] + $result;
            }

            if ($result['status'] === ClientKeyValidator::VALID) {
                return [
                    'result' => $this->finish($key, $version, $origins[$key] ?? $source, $dryRun, $tried, $candidates),
                    'tried' => $tried,
                    'blocked' => $blocked,
                    'last_message' => $lastMessage,
                ];
            }

            if ($result['status'] === ClientKeyValidator::BLOCKED) {
                $blocked++;

                if ($blocked >= 3) {
                    $lastMessage = 'API отвечает 429/фаерволом, проверка остановлена. Нужен шлюз (AVITO_GATEWAY_URL).';
                    break;
                }
            }

            $lastMessage = $result['message'] !== '' ? $result['message'] : $lastMessage;
        }

        return [
            'result' => null,
            'tried' => $tried,
            'blocked' => $blocked,
            'last_message' => $lastMessage,
        ];
    }

    /**
     * @return array{ok: bool, source: ?string, key: ?string, api_version: ?int, tried: int, message: string, candidates: array<string, int>}|null
     */
    private function tryCurrentKey(): ?array
    {
        $current = $this->current();

        if ($current === null || $current->last_ok_at === null || $current->isStale($this->ttl())) {
            return null;
        }

        $this->pace();

        $version = max(1, (int) $current->api_version);
        $result = $this->validator->validate($current->key, $version);

        if ($result['status'] === ClientKeyValidator::BLOCKED) {
            return [
                'ok' => false,
                'source' => $current->source,
                'key' => null,
                'api_version' => null,
                'tried' => 1,
                'message' => 'API отвечает 429/фаерволом, нужен шлюз (AVITO_GATEWAY_URL).',
                'candidates' => [],
            ];
        }

        if ($result['status'] === ClientKeyValidator::VERSION_EXPIRED) {
            $probe = $this->validator->probeVersion($current->key, $version + 1);

            if ($probe['status'] === ClientKeyValidator::VALID && $probe['version'] !== null) {
                return $this->finish($current->key, (int) $probe['version'], $current->source, false, 1, []);
            }

            return null;
        }

        if ($result['status'] !== ClientKeyValidator::VALID) {
            return null;
        }

        return $this->finish($current->key, $version, $current->source, false, 1, []);
    }

    public function import(string $key): AvitoClientKey
    {
        $key = trim($key);

        if (! preg_match('~^[A-Za-z0-9_\-]{16,80}$~', $key)) {
            throw new ClientKeyException('Ключ не похож на ключ мобильного API Avito.');
        }

        $version = $this->defaultVersion();
        $result = $this->validator->validate($key, $version);

        if ($result['status'] === ClientKeyValidator::VERSION_EXPIRED) {
            $probe = $this->validator->probeVersion($key, $version + 1);

            if ($probe['status'] !== ClientKeyValidator::VALID || $probe['version'] === null) {
                throw new ClientKeyException('Ключ верный, но рабочую версию API подобрать не удалось: '.$probe['message']);
            }

            $version = (int) $probe['version'];
            $result = $probe;
        }

        if ($result['status'] !== ClientKeyValidator::VALID) {
            throw new ClientKeyException('Ключ не прошёл проверку: '.$result['message']);
        }

        return $this->store($key, $version, self::SOURCE_MANUAL, ['imported_at' => now()->toIso8601String()]);
    }

    public function markRejected(string $key, bool $immediate = false): bool
    {
        if (! $this->hasKeyTable()) {
            Cache::forget(self::CACHE_KEY);
            $this->memo = null;

            return false;
        }

        $model = AvitoClientKey::query()->where('key', $key)->first();

        if ($model === null) {
            Cache::forget(self::CACHE_KEY);
            $this->memo = null;

            return false;
        }

        $model->failures++;
        $model->checked_at = now();

        if ($immediate || $model->failures >= (int) config('avito.client_keys.reject_after_failures', 3)) {
            $model->status = AvitoClientKey::STATUS_REJECTED;
        }

        $model->save();

        Cache::forget(self::CACHE_KEY);
        $this->memo = null;

        if ($model->status === AvitoClientKey::STATUS_REJECTED) {
            $this->dispatchRefresh();
        }

        Log::warning('Ключ мобильного API Avito отклонён API', [
            'key' => $model->maskedKey(),
            'failures' => $model->failures,
            'status' => $model->status,
        ]);

        return $model->status === AvitoClientKey::STATUS_REJECTED;
    }

    /**
     * Отмечает успешное использование ключа без отдельного проверочного запроса.
     */
    public function markUsed(?string $key): void
    {
        if ($key === null || trim($key) === '' || ! $this->hasKeyTable()) {
            return;
        }

        $threshold = now()->subMinute();
        $updated = AvitoClientKey::query()
            ->where('key', $key)
            ->where('status', AvitoClientKey::STATUS_ACTIVE)
            ->where(function ($query) use ($threshold): void {
                $query->whereNull('last_ok_at')->orWhere('last_ok_at', '<', $threshold);
            })
            ->update([
                'checked_at' => now(),
                'last_ok_at' => now(),
                'failures' => 0,
            ]);

        if ($updated > 0) {
            Cache::forget(self::CACHE_KEY);
            $this->memo = null;
        }
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, AvitoClientKey>
     */
    public function all()
    {
        if (! $this->hasKeyTable()) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return AvitoClientKey::query()->orderByDesc('last_ok_at')->orderByDesc('id')->get();
    }

    /**
     * @param  array<string, int>  $candidates
     * @return array<string, string>
     */
    private function collectCandidates(string $source, ?string $apkPath, array &$candidates): array
    {
        $origins = [];

        $bootstrap = $this->bootstrapKey();
        if ($bootstrap !== null) {
            $this->addCandidate($candidates, $origins, $bootstrap, 90, self::SOURCE_ENV);
        }

        foreach ($this->hasKeyTable() ? AvitoClientKey::query()->active()->get() : [] as $active) {
            $this->addCandidate($candidates, $origins, $active->key, 100, self::SOURCE_DB);
        }

        // Автоматически используем только извлечение из APK: remote config и
        // мобильный сайт остаются только для ручных --source=config|web.
        $order = $source === 'auto'
            ? [self::SOURCE_APK]
            : [$source];

        foreach ($order as $step) {
            if ($step === self::SOURCE_CONFIG) {
                $json = $this->remoteConfigProvider->fetch();
                if ($json !== null) {
                    $this->merge($candidates, $origins, $this->extractor->extractFromJson($json, $this->maxCandidates()), self::SOURCE_CONFIG, 60);
                }

                continue;
            }

            if ($step === self::SOURCE_WEB) {
                $html = $this->webProvider->fetch();
                if ($html !== null) {
                    $this->merge($candidates, $origins, $this->extractor->extractFromHtml($html, $this->maxCandidates()), self::SOURCE_WEB, 40);
                }

                continue;
            }

            if ($step === self::SOURCE_APK || $step === self::SOURCE_MANUAL) {
                $this->collectFromApk($apkPath, $candidates, $origins);
            }
        }

        arsort($candidates);

        return $origins;
    }

    /**
     * @param  array<string, int>  $candidates
     * @param  array<string, string>  $origins
     */
    private function collectFromApk(?string $apkPath, array &$candidates, array &$origins, bool $forceDownload = false): void
    {
        $archive = $this->apkProvider->locate($apkPath, $forceDownload);

        if ($archive === null) {
            Log::warning('APK Avito не найден ни локально, ни на зеркале');

            return;
        }

        try {
            $extracted = $this->extractor->extractFromApk(
                $archive['path'],
                (int) config('avito.client_keys.max_scan_mb', 384) * 1024 * 1024,
                $this->maxCandidates(),
            );

            $this->merge($candidates, $origins, $extracted, self::SOURCE_APK, 20);
        } catch (\Throwable $e) {
            Log::error('Ошибка разбора APK Avito', ['path' => $archive['path'], 'error' => $e->getMessage()]);
        } finally {
            if ($archive['temporary'] && ! config('avito.client_keys.keep_downloaded_apk', false)) {
                @unlink($archive['path']);
            }
        }
    }

    /**
     * @param  array<string, int>  $candidates
     * @param  array<string, int>  $extracted
     * @param  array<string, string>  $origins
     */
    private function merge(array &$candidates, array &$origins, array $extracted, string $origin, int $bonus): void
    {
        foreach ($extracted as $key => $weight) {
            $this->addCandidate($candidates, $origins, $key, $weight + $bonus, $origin);
        }
    }

    /**
     * @param  array<string, int>  $candidates
     * @param  array<string, string>  $origins
     */
    private function addCandidate(array &$candidates, array &$origins, string $key, int $weight, string $origin): void
    {
        if (! isset($candidates[$key])) {
            $candidates[$key] = $weight;
            $origins[$key] = $origin;

            return;
        }

        $candidates[$key] = max($candidates[$key], $weight);
    }

    /**
     * @param  array<string, int>  $candidates
     * @return array{ok: bool, source: ?string, key: ?string, api_version: ?int, tried: int, message: string, candidates: array<string, int>}
     */
    private function finish(string $key, int $version, string $source, bool $dryRun, int $tried, array $candidates): array
    {
        if (! $dryRun) {
            $this->store($key, $version, $source);
        }

        return [
            'ok' => true,
            'source' => $source,
            'key' => $key,
            'api_version' => $version,
            'tried' => $tried,
            'message' => "Рабочий ключ, версия API {$version}",
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function store(string $key, int $version, string $source, array $meta = []): AvitoClientKey
    {
        if (! $this->hasKeyTable()) {
            $model = (new AvitoClientKey)->forceFill([
                'key' => $key,
                'api_version' => $version,
                'source' => $source,
                'status' => AvitoClientKey::STATUS_ACTIVE,
                'failures' => 0,
                'last_ok_at' => now(),
            ]);

            $this->memo = $model;
            $this->cache($model);
            Log::warning('Таблица avito_client_keys не создана: ключ не сохранён в БД', ['source' => $source]);

            return $model;
        }

        $model = AvitoClientKey::query()->updateOrCreate(
            ['key' => $key],
            [
                'api_version' => $version,
                'source' => $source,
                'status' => AvitoClientKey::STATUS_ACTIVE,
                'failures' => 0,
                'checked_at' => now(),
                'last_ok_at' => now(),
                'meta' => $meta + ['checked_at' => now()->toIso8601String()],
            ],
        );

        AvitoClientKey::query()
            ->whereKeyNot($model->getKey())
            ->whereIn('status', [AvitoClientKey::STATUS_ACTIVE, AvitoClientKey::STATUS_STALE])
            ->update(['status' => AvitoClientKey::STATUS_STALE]);

        $this->memo = $model;
        $this->cache($model);

        Log::info('Ключ мобильного API Avito обновлён', [
            'source' => $source,
            'api_version' => $version,
            'key' => $model->maskedKey(),
        ]);

        return $model;
    }

    private function cache(AvitoClientKey $model): void
    {
        Cache::forever(self::CACHE_KEY, [
            'id' => $model->getKey(),
            'key' => $model->key,
            'api_version' => $model->api_version,
            'source' => $model->source,
            'status' => $model->status,
            'failures' => $model->failures,
        ]);
    }

    private function scheduleRefreshIfStale(AvitoClientKey $model): void
    {
        if (! $model->isStale($this->ttl())) {
            return;
        }

        $this->dispatchRefresh();
    }

    public function dispatchRefresh(): void
    {
        if (! Cache::add(self::REFRESH_GUARD_KEY, 1, 300)) {
            return;
        }

        RefreshClientKey::dispatch()->onConnection('avito');
    }

    private function bootstrapKey(): ?string
    {
        $key = config('avito.api_key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    private function defaultVersion(): int
    {
        return max(1, (int) config('avito.api_version', 11));
    }

    private function pace(): void
    {
        $delayMs = max(0, (int) config('avito.mobile_api.validation_delay_ms', 3000));

        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    private function ttl(): int
    {
        return max(60, (int) config('avito.client_keys.cache_ttl', 21600));
    }

    private function hasKeyTable(): bool
    {
        return $this->tableExists ??= Schema::connection('avito')->hasTable('avito_client_keys');
    }

    private function maxCandidates(): int
    {
        return max(1, (int) config('avito.client_keys.max_candidates', 300));
    }
}
