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

    /** @var array<string, AvitoClientKey> */
    private array $memo = [];

    private ?bool $tableExists = null;

    public function __construct(
        private readonly ClientKeyExtractor $extractor,
        private readonly ClientKeyValidator $validator,
        private readonly ApkProvider $apkProvider,
        private readonly MobileWebProvider $webProvider,
        private readonly RemoteConfigProvider $remoteConfigProvider,
        private readonly ProxyPool $proxies,
    ) {}

    public function current(?string $proxy = null): ?AvitoClientKey
    {
        if ($proxy === null) {
            $proxies = $this->proxies->all();
            if ($proxies !== []) {
                foreach ($proxies as $candidate) {
                    $key = $this->current($candidate);
                    if ($key !== null) {
                        return $key;
                    }
                }

                return null;
            }
        }

        $scope = $this->resolveProxy($proxy);

        if (isset($this->memo[$scope]) && $this->memo[$scope]->status === AvitoClientKey::STATUS_ACTIVE) {
            return $this->memo[$scope];
        }

        $cached = Cache::get($this->cacheKey($scope));

        if (is_array($cached) && isset($cached['key'], $cached['api_version'])) {
            $this->memo[$scope] = (new AvitoClientKey)->forceFill($cached + ['proxy' => $scope]);

            return $this->memo[$scope];
        }

        $active = $this->hasKeyTable()
            ? AvitoClientKey::query()
                ->active()
                ->where('proxy', $scope)
                ->orderByDesc('last_ok_at')
                ->first()
            : null;

        $hasScopedRows = $this->hasKeyTable()
            && AvitoClientKey::query()->where('proxy', $scope)->exists();

        if ($active === null && $scope !== '' && ! $hasScopedRows) {
            $active = $this->adoptLegacyKey($scope);
        }

        if ($active !== null) {
            $this->memo[$scope] = $active;
            $this->cache($active);
            $this->scheduleRefreshIfStale($active);

            return $active;
        }

        $bootstrap = ($scope === '' || ! $hasScopedRows) ? $this->bootstrapKey() : null;

        if ($bootstrap !== null) {
            $this->memo[$scope] = (new AvitoClientKey)->forceFill([
                'key' => $bootstrap,
                'proxy' => $scope,
                'api_version' => $this->defaultVersion(),
                'source' => self::SOURCE_ENV,
                'status' => AvitoClientKey::STATUS_ACTIVE,
                'failures' => 0,
            ]);

            return $this->memo[$scope];
        }

        $this->dispatchRefresh($scope === '' ? null : $scope);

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
    public function prepareForBatch(bool $forceRefresh = false, ?string $proxy = null): ?AvitoClientKey
    {
        if ($proxy === null) {
            $proxies = $this->proxies->all();
            if ($proxies !== []) {
                $first = null;
                foreach ($proxies as $candidate) {
                    $key = $this->prepareForBatch($forceRefresh, $candidate);
                    $first ??= $key;
                }

                return $first;
            }
        }

        $scope = $this->resolveProxy($proxy);
        $validationProxy = $scope === '' ? null : $scope;
        $lock = Cache::lock('avito:client-key:batch:'.sha1($scope), 120);

        try {
            $lock->block(60);
        } catch (\Throwable) {
            // Не смогли взять лок — работаем без него, ключ общий.
        }

        try {
            if ($forceRefresh) {
                $this->refresh('auto', force: true, proxy: $proxy);

                return $this->current($proxy);
            }

            $current = $this->current($proxy);

            if ($current === null) {
                $this->refresh('auto', proxy: $proxy);

                return $this->current($proxy);
            }

            $this->pace();
            $result = $this->validator->validate($current->key, max(1, (int) $current->api_version), $validationProxy);

            if ($result['status'] === ClientKeyValidator::VALID) {
                return $current;
            }

            if ($result['status'] === ClientKeyValidator::BLOCKED) {
                Log::warning('Ключ не перепроверен: API Avito отвечает 429/фаерволом, использую текущий', [
                    'source' => $current->source,
                    'proxy' => $scope,
                ]);

                return $current;
            }

            $this->refresh('auto', force: true, proxy: $proxy);

            return $this->current($proxy);
        } finally {
            optional($lock)->release();
        }
    }

    public function currentKey(?string $proxy = null): ?string
    {
        return $this->current($proxy)?->key;
    }

    public function currentVersion(?string $proxy = null): int
    {
        return max(1, (int) ($this->current($proxy)?->api_version ?? $this->defaultVersion()));
    }

    /**
     * Другой активный ключ — для однократного повтора после отказа.
     */
    public function nextKeyExcluding(string $key, ?string $proxy = null): ?AvitoClientKey
    {
        if (! $this->hasKeyTable()) {
            return null;
        }

        $scope = $this->resolveProxy($proxy);
        $next = AvitoClientKey::query()
            ->active()
            ->where('proxy', $scope)
            ->where('key', '!=', $key)
            ->orderByDesc('last_ok_at')
            ->first();

        if ($next !== null) {
            $this->memo[$scope] = $next;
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
        ?string $proxy = null,
    ): array {
        $maxAttempts = $maxAttempts > 0
            ? $maxAttempts
            : (int) config('avito.client_keys.max_validation_attempts', 40);
        $maxAttempts = max(1, $maxAttempts);

        if ($proxy === null) {
            $proxies = $this->proxies->all();
            if ($proxies !== []) {
                return $this->refreshAcrossProxies($source, $apkPath, $dryRun, $maxAttempts, $force, $proxies);
            }
        }

        $scope = $this->resolveProxy($proxy);

        // Дешёвый путь: свежий ключ перепроверяем, не скачивая APK.
        $skipShortcut = $force || $dryRun || ($source === self::SOURCE_MANUAL && $apkPath !== null);
        if (! $skipShortcut) {
            $shortcut = $this->tryCurrentKey($proxy);
            if ($shortcut !== null) {
                return $shortcut;
            }
        }

        $candidates = [];
        $origins = $this->collectCandidates($source, $apkPath, $candidates, $proxy);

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
            $proxy,
        );

        if ($state['result'] !== null) {
            return $state['result'];
        }

        // Локальный APK мог устареть: один раз скачиваем свежий и проверяем
        // только новые кандидаты. Повторно 377 МБ не тянем.
        if (($source === 'auto' || $source === self::SOURCE_APK) && $apkPath === null && ! $dryRun && $this->shouldDownloadFreshApk()) {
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
                    $proxy,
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
            'proxy' => $scope,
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
        ?string $proxy = null,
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
            $result = $this->validator->validate($key, $version, $proxy);

            if ($result['status'] === ClientKeyValidator::VERSION_EXPIRED) {
                $probe = $this->validator->probeVersion($key, $version + 1, $proxy);

                if ($probe['status'] === ClientKeyValidator::VALID && $probe['version'] !== null) {
                    return [
                        'result' => $this->finish($key, (int) $probe['version'], $origins[$key] ?? $source, $dryRun, $tried, $candidates, $proxy),
                        'tried' => $tried,
                        'blocked' => $blocked,
                        'last_message' => $lastMessage,
                    ];
                }

                $result = ['status' => $probe['status']] + $result;
            }

            if ($result['status'] === ClientKeyValidator::VALID) {
                return [
                    'result' => $this->finish($key, $version, $origins[$key] ?? $source, $dryRun, $tried, $candidates, $proxy),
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
    private function tryCurrentKey(?string $proxy = null): ?array
    {
        $current = $this->current($proxy);

        if ($current === null || $current->last_ok_at === null || $current->isStale($this->ttl())) {
            return null;
        }

        $this->pace();

        $version = max(1, (int) $current->api_version);
        $result = $this->validator->validate($current->key, $version, $proxy);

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
            $probe = $this->validator->probeVersion($current->key, $version + 1, $proxy);

            if ($probe['status'] === ClientKeyValidator::VALID && $probe['version'] !== null) {
                return $this->finish($current->key, (int) $probe['version'], $current->source, false, 1, [], $proxy);
            }

            return null;
        }

        if ($result['status'] !== ClientKeyValidator::VALID) {
            return null;
        }

        return $this->finish($current->key, $version, $current->source, false, 1, [], $proxy);
    }

    public function import(string $key, ?string $proxy = null): AvitoClientKey
    {
        $key = trim($key);

        if (! preg_match('~^[A-Za-z0-9_\-]{16,80}$~', $key)) {
            throw new ClientKeyException('Ключ не похож на ключ мобильного API Avito.');
        }

        $version = $this->defaultVersion();
        $result = $this->validator->validate($key, $version, $proxy);

        if ($result['status'] === ClientKeyValidator::VERSION_EXPIRED) {
            $probe = $this->validator->probeVersion($key, $version + 1, $proxy);

            if ($probe['status'] !== ClientKeyValidator::VALID || $probe['version'] === null) {
                throw new ClientKeyException('Ключ верный, но рабочую версию API подобрать не удалось: '.$probe['message']);
            }

            $version = (int) $probe['version'];
            $result = $probe;
        }

        if ($result['status'] !== ClientKeyValidator::VALID) {
            throw new ClientKeyException('Ключ не прошёл проверку: '.$result['message']);
        }

        return $this->store($key, $version, self::SOURCE_MANUAL, ['imported_at' => now()->toIso8601String()], $proxy);
    }

    public function markRejected(string $key, bool $immediate = false, ?string $proxy = null): bool
    {
        $scope = $this->resolveProxy($proxy);
        $cacheKey = $this->cacheKey($scope);

        if (! $this->hasKeyTable()) {
            Cache::forget($cacheKey);
            unset($this->memo[$scope]);

            return false;
        }

        $model = AvitoClientKey::query()
            ->where('proxy', $scope)
            ->where('key', $key)
            ->first();

        if ($model === null) {
            Cache::forget($cacheKey);
            unset($this->memo[$scope]);

            return false;
        }

        $model->failures++;
        $model->checked_at = now();

        if ($immediate || $model->failures >= (int) config('avito.client_keys.reject_after_failures', 3)) {
            $model->status = AvitoClientKey::STATUS_REJECTED;
        }

        $model->save();

        Cache::forget($cacheKey);
        unset($this->memo[$scope]);

        if ($model->status === AvitoClientKey::STATUS_REJECTED) {
            $this->dispatchRefresh($scope === '' ? null : $scope);
        }

        Log::warning('Ключ мобильного API Avito отклонён API', [
            'proxy' => $scope,
            'key' => $model->maskedKey(),
            'failures' => $model->failures,
            'status' => $model->status,
        ]);

        return $model->status === AvitoClientKey::STATUS_REJECTED;
    }

    /**
     * Помечает активный ключ прокси устаревшим (например, при смене IP шлюза).
     */
    public function markStaleForProxy(?string $proxy = null): int
    {
        $scope = $this->resolveProxy($proxy);
        if ($scope === '' || ! $this->hasKeyTable()) {
            return 0;
        }

        $updated = AvitoClientKey::query()
            ->where('proxy', $scope)
            ->where('status', AvitoClientKey::STATUS_ACTIVE)
            ->update([
                'status' => AvitoClientKey::STATUS_STALE,
                'checked_at' => now(),
            ]);

        if ($updated > 0) {
            Cache::forget($this->cacheKey($scope));
            unset($this->memo[$scope]);
            Log::warning('Ключ мобильного API Avito помечен stale для прокси', [
                'proxy' => $scope,
                'updated' => $updated,
            ]);
        }

        return $updated;
    }

    /**
     * Перепроверяет ключи прокси после смены IP без скачивания APK.
     */
    public function recoverStaleForProxy(?string $proxy = null): ?AvitoClientKey
    {
        $scope = $this->resolveProxy($proxy);
        if ($scope === '' || ! $this->hasKeyTable()) {
            return null;
        }

        $candidates = AvitoClientKey::query()
            ->where('proxy', $scope)
            ->whereIn('status', [AvitoClientKey::STATUS_ACTIVE, AvitoClientKey::STATUS_STALE])
            ->orderByDesc('last_ok_at')
            ->get();

        foreach ($candidates as $candidate) {
            $this->pace();
            $version = max(1, (int) $candidate->api_version);
            $result = $this->validator->validate($candidate->key, $version, $scope);

            if ($result['status'] === ClientKeyValidator::VERSION_EXPIRED) {
                $probe = $this->validator->probeVersion($candidate->key, $version + 1, $scope);
                if ($probe['status'] === ClientKeyValidator::VALID && $probe['version'] !== null) {
                    return $this->store($candidate->key, (int) $probe['version'], $candidate->source, [], $scope);
                }

                continue;
            }

            if ($result['status'] === ClientKeyValidator::VALID) {
                return $this->store($candidate->key, $version, $candidate->source, [], $scope);
            }

            if ($result['status'] === ClientKeyValidator::INVALID) {
                $candidate->failures++;
                $candidate->checked_at = now();
                $candidate->status = AvitoClientKey::STATUS_REJECTED;
                $candidate->save();
                Cache::forget($this->cacheKey($scope));

                continue;
            }

            if ($result['status'] === ClientKeyValidator::BLOCKED) {
                break;
            }
        }

        return null;
    }

    /**
     * Отмечает успешное использование ключа без отдельного проверочного запроса.
     */
    public function markUsed(?string $key, ?string $proxy = null): void
    {
        if ($key === null || trim($key) === '' || ! $this->hasKeyTable()) {
            return;
        }

        $scope = $this->resolveProxy($proxy);
        $threshold = now()->subMinute();
        $updated = AvitoClientKey::query()
            ->where('proxy', $scope)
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
            Cache::forget($this->cacheKey($scope));
            unset($this->memo[$scope]);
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
    private function collectCandidates(string $source, ?string $apkPath, array &$candidates, ?string $proxy = null): array
    {
        $origins = [];
        $scope = $this->resolveProxy($proxy);

        $bootstrap = $this->bootstrapKey();
        if ($bootstrap !== null) {
            $this->addCandidate($candidates, $origins, $bootstrap, 90, self::SOURCE_ENV);
        }

        $candidateKeys = $this->hasKeyTable()
            ? AvitoClientKey::query()
                ->where('proxy', $scope)
                ->whereIn('status', [AvitoClientKey::STATUS_ACTIVE, AvitoClientKey::STATUS_STALE])
                ->orderByDesc('last_ok_at')
                ->get()
            : [];
        foreach ($candidateKeys as $candidateKey) {
            $weight = $candidateKey->status === AvitoClientKey::STATUS_ACTIVE ? 100 : 15;
            $this->addCandidate($candidates, $origins, $candidateKey->key, $weight, self::SOURCE_DB);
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

        // При наличии нескольких прокси сначала пробуем ключи, которые ещё
        // не заняты другим прокси: так у каждого шлюза появляется свой ключ.
        if ($this->hasKeyTable() && $scope !== '' && $candidates !== []) {
            $usedByOthers = AvitoClientKey::query()
                ->where('proxy', '!=', $scope)
                ->whereIn('status', [AvitoClientKey::STATUS_ACTIVE, AvitoClientKey::STATUS_STALE])
                ->pluck('key')
                ->all();
            foreach ($usedByOthers as $usedKey) {
                if (isset($candidates[$usedKey])) {
                    $candidates[$usedKey] = max(1, $candidates[$usedKey] - 5);
                }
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
        if (! class_exists(\ZipArchive::class)) {
            Log::error('Ошибка разбора APK Avito', ['error' => 'Class "ZipArchive" not found']);

            return;
        }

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
    private function finish(string $key, int $version, string $source, bool $dryRun, int $tried, array $candidates, ?string $proxy = null): array
    {
        if (! $dryRun) {
            $this->store($key, $version, $source, [], $proxy);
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
    private function store(string $key, int $version, string $source, array $meta = [], ?string $proxy = null): AvitoClientKey
    {
        $scope = $this->resolveProxy($proxy);

        if (! $this->hasKeyTable()) {
            $model = (new AvitoClientKey)->forceFill([
                'key' => $key,
                'proxy' => $scope,
                'api_version' => $version,
                'source' => $source,
                'status' => AvitoClientKey::STATUS_ACTIVE,
                'failures' => 0,
                'last_ok_at' => now(),
            ]);

            $this->memo[$scope] = $model;
            $this->cache($model);
            Log::warning('Таблица avito_client_keys не создана: ключ не сохранён в БД', ['source' => $source, 'proxy' => $scope]);

            return $model;
        }

        $model = AvitoClientKey::query()->updateOrCreate(
            ['proxy' => $scope, 'key' => $key],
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
            ->where('proxy', $scope)
            ->whereKeyNot($model->getKey())
            ->whereIn('status', [AvitoClientKey::STATUS_ACTIVE, AvitoClientKey::STATUS_STALE])
            ->update(['status' => AvitoClientKey::STATUS_STALE]);

        $this->memo[$scope] = $model;
        $this->cache($model);

        Log::info('Ключ мобильного API Avito обновлён', [
            'source' => $source,
            'proxy' => $scope,
            'api_version' => $version,
            'key' => $model->maskedKey(),
        ]);

        return $model;
    }

    private function adoptLegacyKey(string $scope): ?AvitoClientKey
    {
        if (! $this->hasKeyTable()) {
            return null;
        }

        $legacy = AvitoClientKey::query()
            ->active()
            ->where('proxy', '')
            ->orderByDesc('last_ok_at')
            ->first();

        if ($legacy === null) {
            return null;
        }

        $model = AvitoClientKey::query()->updateOrCreate(
            ['proxy' => $scope, 'key' => $legacy->key],
            [
                'api_version' => $legacy->api_version,
                'source' => $legacy->source,
                'status' => AvitoClientKey::STATUS_ACTIVE,
                'failures' => 0,
                'meta' => $legacy->meta,
                'checked_at' => $legacy->checked_at ?? now(),
                'last_ok_at' => $legacy->last_ok_at,
            ],
        );

        Log::info('Ключ Avito закреплён за прокси', [
            'proxy' => $scope,
            'key' => $model->maskedKey(),
        ]);

        return $model;
    }

    private function cache(AvitoClientKey $model): void
    {
        $scope = (string) ($model->proxy ?? '');

        Cache::forever($this->cacheKey($scope), [
            'id' => $model->getKey(),
            'proxy' => $scope,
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

        $proxy = (string) ($model->proxy ?? '');
        $this->dispatchRefresh($proxy === '' ? null : $proxy);
    }

    public function dispatchRefresh(?string $proxy = null): void
    {
        if (! (bool) config('avito.client_keys.auto_refresh', false)) {
            return;
        }

        $scope = $proxy === null ? '' : trim($proxy);
        $guardKey = $scope === ''
            ? self::REFRESH_GUARD_KEY
            : self::REFRESH_GUARD_KEY.':'.substr(hash('sha256', $scope), 0, 16);

        if (! Cache::add($guardKey, 1, 300)) {
            return;
        }

        RefreshClientKey::dispatch('auto', null, $proxy)->onConnection('avito');
    }

    private function refreshAcrossProxies(
        string $source,
        ?string $apkPath,
        bool $dryRun,
        int $maxAttempts,
        bool $force,
        array $proxies,
    ): array {
        $last = null;
        $success = null;
        foreach ($proxies as $proxy) {
            $result = $this->refresh($source, $apkPath, $dryRun, $maxAttempts, $force, $proxy);
            if (($result['ok'] ?? false) === true) {
                $success ??= $result;
            }
            $last = $result;
        }

        return $success ?? $last ?? [
            'ok' => false,
            'source' => null,
            'key' => null,
            'api_version' => null,
            'tried' => 0,
            'message' => 'Ключ не найден',
            'candidates' => [],
        ];
    }

    private function resolveProxy(?string $proxy): string
    {
        return $proxy === null ? '' : trim($proxy);
    }

    private function shouldDownloadFreshApk(): bool
    {
        if (! class_exists(\ZipArchive::class)) {
            return false;
        }

        $interval = max(0, (int) config('avito.client_keys.apk_download_interval', 21600));
        if ($interval === 0) {
            return true;
        }

        $newest = $this->apkProvider->newestLocalTimestamp();

        return $newest === 0 || (time() - $newest) >= $interval;
    }

    private function cacheKey(string $scope): string
    {
        return $scope === ''
            ? self::CACHE_KEY
            : self::CACHE_KEY.':'.substr(hash('sha256', $scope), 0, 16);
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
