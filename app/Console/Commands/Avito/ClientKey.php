<?php

namespace App\Console\Commands\Avito;

use App\Jobs\Avito\RefreshClientKey;
use App\Models\AvitoClientKey;
use App\Services\Avito\ClientKeyException;
use App\Services\Avito\ClientKeyManager;
use Illuminate\Console\Command;

class ClientKey extends Command
{
    protected $signature = 'avito:client-key
        {action=status : status | refresh | import}
        {--source=auto : config | web | apk | manual | auto}
        {--apk= : путь к APK/XAPK для --source=manual}
        {--key= : ключ для action=import}
        {--proxy= : адрес шлюза/прокси для ключа (по умолчанию все шлюзы)}
        {--dry-run : только найти и проверить, без записи в БД}
        {--async : поставить обновление в очередь avito}';

    protected $description = 'Показывает, обновляет и импортирует ключ мобильного API Avito';

    public function handle(ClientKeyManager $manager): int
    {
        return match ($this->argument('action')) {
            'status' => $this->showStatus($manager),
            'refresh' => $this->refresh($manager),
            'import' => $this->import($manager),
            default => $this->unknownAction(),
        };
    }

    private function showStatus(ClientKeyManager $manager): int
    {
        $keys = $manager->all();

        if ($keys->isEmpty()) {
            $this->warn('Ключей мобильного API Avito в базе нет.');
            $this->line('Запустите: php artisan avito:client-key refresh');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'прокси', 'ключ', 'версия API', 'источник', 'статус', 'ошибок', 'проверен', 'успешен'],
            $keys->map(static fn (AvitoClientKey $key): array => [
                $key->id,
                ($key->proxy ?? '') === '' ? 'direct' : $key->proxy,
                $key->maskedKey(),
                $key->api_version,
                $key->source,
                $key->status,
                $key->failures,
                $key->checked_at?->format('Y-m-d H:i'),
                $key->last_ok_at?->format('Y-m-d H:i'),
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function refresh(ClientKeyManager $manager): int
    {
        $source = (string) $this->option('source');
        $apk = $this->option('apk') !== null ? (string) $this->option('apk') : null;
        $proxyOption = $this->option('proxy');
        $proxy = is_string($proxyOption) && trim($proxyOption) !== '' ? trim($proxyOption) : null;

        if ($apk !== null && $source === 'auto') {
            $source = ClientKeyManager::SOURCE_MANUAL;
        }

        if ($this->option('async') && ! $this->option('dry-run')) {
            RefreshClientKey::dispatch($source, $apk, $proxy);
            $this->info("Обновление ключа поставлено в очередь avito (source={$source}, proxy=".($proxy ?? 'all').').');

            return self::SUCCESS;
        }

        $this->info("Ищу ключ (source={$source}, proxy=".($proxy ?? 'all').')…');
        $result = $manager->refresh($source, $apk, (bool) $this->option('dry-run'), proxy: $proxy);

        if ($this->option('dry-run')) {
            $this->line('Кандидаты (кандидат — вес):');
            $this->table(
                ['кандидат', 'вес'],
                collect($result['candidates'])->take(20)->map(
                    static fn (int $weight, string $key): array => [
                        strlen($key) > 20 ? substr($key, 0, 10).'…'.substr($key, -6) : $key,
                        $weight,
                    ],
                )->values()->all(),
            );
        }

        if (! $result['ok']) {
            $this->error('Ключ не обновлён: '.$result['message']);
            $this->line("Проверено кандидатов: {$result['tried']}");

            return self::FAILURE;
        }

        $this->info("Ключ обновлён: {$result['key']}");
        $this->line("Версия API: {$result['api_version']}, источник: {$result['source']}, проверено: {$result['tried']}");

        return self::SUCCESS;
    }

    private function import(ClientKeyManager $manager): int
    {
        $key = (string) ($this->option('key') ?: $this->secret('Ключ мобильного API Avito'));
        $proxyOption = $this->option('proxy');
        $proxy = is_string($proxyOption) && trim($proxyOption) !== '' ? trim($proxyOption) : null;

        try {
            $model = $manager->import($key, $proxy);
        } catch (ClientKeyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Ключ сохранён (версия API {$model->api_version}, ключ {$model->maskedKey()}).");

        return self::SUCCESS;
    }

    private function unknownAction(): int
    {
        $this->error('Неизвестное действие. Доступно: status, refresh, import.');

        return self::FAILURE;
    }
}
