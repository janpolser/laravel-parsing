<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Достаёт APK приложения Авито: из локальной папки (ручная загрузка)
 * или с зеркала AVITO_APK_URL.
 */
class ApkProvider
{
    public function __construct(private ProxyPool $proxies) {}

    /**
     * @return array{path: string, temporary: bool}|null
     */
    public function locate(?string $explicitPath = null, bool $forceDownload = false): ?array
    {
        if ($explicitPath !== null && is_readable($explicitPath)) {
            return ['path' => $explicitPath, 'temporary' => false];
        }

        if (! $forceDownload) {
            $local = $this->newestLocalArchive();
            if ($local !== null) {
                return ['path' => $local, 'temporary' => false];
            }
        }

        $downloaded = $this->download();
        if ($downloaded !== null) {
            return $downloaded;
        }

        $local = $this->newestLocalArchive();

        return $local !== null ? ['path' => $local, 'temporary' => false] : null;
    }

    public function newestLocalTimestamp(): int
    {
        $directory = (string) config('avito.client_keys.apk_dir');

        if (! is_dir($directory)) {
            return 0;
        }

        $files = array_merge(
            glob($directory.'/*.apk') ?: [],
            glob($directory.'/*.apks') ?: [],
            glob($directory.'/*.xapk') ?: [],
        );

        $newest = 0;
        foreach ($files as $file) {
            if (is_file($file)) {
                $newest = max($newest, (int) filemtime($file));
            }
        }

        return $newest;
    }

    private function newestLocalArchive(): ?string
    {
        $directory = (string) config('avito.client_keys.apk_dir');

        if (! is_dir($directory)) {
            return null;
        }

        $files = array_merge(
            glob($directory.'/*.apk') ?: [],
            glob($directory.'/*.apks') ?: [],
            glob($directory.'/*.xapk') ?: [],
        );
        $files = array_filter($files, static fn (string $file): bool => is_readable($file));

        if ($files === []) {
            return null;
        }

        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $files[0];
    }

    /**
     * @return array{path: string, temporary: bool}|null
     */
    private function download(): ?array
    {
        $url = (string) config('avito.client_keys.apk_url');

        if ($url === '') {
            return null;
        }

        $keep = (bool) config('avito.client_keys.keep_downloaded_apk', true);
        $directory = $keep
            ? (string) config('avito.client_keys.apk_dir', storage_path('app/private/avito/apk'))
            : storage_path('framework/cache/avito');
        if ($directory === '') {
            $directory = storage_path('app/private/avito/apk');
        }
        File::ensureDirectoryExists($directory);

        $target = $directory.'/avito-latest-'.now()->format('YmdHis').'-'.getmypid().'.apk';
        $maxBytes = (int) config('avito.client_keys.max_download_mb', 500) * 1024 * 1024;

        try {
            $response = $this->http()
                ->timeout((int) config('avito.client_keys.download_timeout', 300))
                ->withOptions(['sink' => $target])
                ->get($url);
        } catch (\Throwable $e) {
            Log::warning('Не удалось скачать APK Авито', ['url' => $url, 'error' => $e->getMessage()]);
            @unlink($target);

            return null;
        }

        if (! $response->successful() || ! is_file($target)) {
            Log::warning('APK Авито не скачался', ['url' => $url, 'status' => $response->status()]);
            @unlink($target);

            return null;
        }

        $size = filesize($target) ?: 0;
        $handle = @fopen($target, 'rb');
        $magic = $handle ? (string) fread($handle, 2) : '';
        if ($handle) {
            fclose($handle);
        }

        if ($size < 1024 * 1024 || $size > $maxBytes || $magic !== 'PK') {
            Log::warning('Скачанный APK Авито подозрительного размера', ['url' => $url, 'size' => $size]);
            @unlink($target);

            return null;
        }

        $this->prune($directory);

        return ['path' => $target, 'temporary' => ! $keep];
    }

    private function prune(string $directory): void
    {
        $files = glob($directory.'/*.apk') ?: [];

        if (count($files) <= 2) {
            return;
        }

        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        foreach (array_slice($files, 2) as $stale) {
            if (filemtime($stale) < now()->subDays(3)->getTimestamp()) {
                @unlink($stale);
            }
        }
    }

    private function http()
    {
        $http = Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Accept' => 'application/vnd.android.package-archive,*/*',
        ]);

        $proxy = config('avito.client_keys.apk_via_proxy', false) ? $this->proxies->next() : null;
        if ($proxy !== null) {
            $http = $http->withOptions(['proxy' => $proxy]);
        }

        return $http;
    }
}
