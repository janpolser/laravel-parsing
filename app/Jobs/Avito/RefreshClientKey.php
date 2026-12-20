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
    ) {
        $this->onConnection('avito');
    }

    public function handle(ClientKeyManager $manager): void
    {
        $result = $manager->refresh($this->source, $this->apkPath);

        if (! $result['ok']) {
            Log::warning('Фоновое обновление ключа Avito не удалось', [
                'source' => $this->source,
                'tried' => $result['tried'],
                'message' => $result['message'],
            ]);

            return;
        }

        Log::info('Фоновое обновление ключа Avito завершено', [
            'source' => $result['source'],
            'api_version' => $result['api_version'],
        ]);
    }

    public function uniqueId(): string
    {
        return 'avito-client-key-refresh';
    }
}
