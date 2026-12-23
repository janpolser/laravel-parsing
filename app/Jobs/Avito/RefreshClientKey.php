<?php

namespace App\Jobs\Avito;

use App\Services\Avito\ClientKeyManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Фоновое обновление ключа мобильного API Avito в очереди avito.
 */
class RefreshClientKey implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1200;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(
        private readonly string $source = 'auto',
        private readonly ?string $apkPath = null,
        private readonly ?string $proxy = null,
    ) {
        $this->onConnection('avito');
    }

    public function handle(ClientKeyManager $manager): void
    {
        if (! (bool) config('avito.client_keys.auto_refresh', false)) {
            Log::info('Автообновление ключа Avito отключено', ['proxy' => $this->proxy]);

            return;
        }

        $result = $manager->refresh($this->source, $this->apkPath, proxy: $this->proxy);

        if (! $result['ok']) {
            Log::warning('Фоновое обновление ключа Avito не удалось', [
                'source' => $this->source,
                'proxy' => $this->proxy,
                'tried' => $result['tried'],
                'message' => $result['message'],
            ]);

            return;
        }

        Log::info('Фоновое обновление ключа Avito завершено', [
            'source' => $result['source'],
            'proxy' => $this->proxy,
            'api_version' => $result['api_version'],
        ]);
    }

    public function uniqueId(): string
    {
        return 'avito-client-key-refresh'.($this->proxy !== null ? ':'.substr(hash('sha256', $this->proxy), 0, 16) : '');
    }
}
