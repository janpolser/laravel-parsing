<?php

use App\Models\AvitoClientKey;
use App\Services\Avito\AvitoApi;
use App\Services\Avito\SearchUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

function createAvitoKeyIntegrationSchema(): void
{
    config([
        'database.connections.avito' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ],
    ]);
    DB::purge('avito');
    $migration = require database_path('migrations/avito/2026_12_18_000000_create_avito_client_keys_table.php');
    $migration->up();
    $migration = require database_path('migrations/avito/2026_12_23_000000_add_proxy_to_avito_client_keys_table.php');
    $migration->up();
    $migration = require database_path('migrations/avito/2026_12_23_010000_create_avito_proxy_ips_table.php');
    $migration->up();
    $migration = require database_path('migrations/avito/2026_12_24_000000_create_avito_proxy_states_table.php');
    $migration->up();
    \Illuminate\Support\Facades\Schema::connection('avito')->create('jobs', function (\Illuminate\Database\Schema\Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
}

beforeEach(function (): void {
    createAvitoKeyIntegrationSchema();
    putenv('AVITO_GATEWAY_URL=');
    putenv('AVITO_GATEWAY_URLS=');
    putenv('SCRAPER_PROXY_URLS=');
    \App\Services\Avito\ProxyPool::reset();
    config([
        'avito.search_url' => null,
        'avito.api_key' => 'env-key-000000000000000000',
        'avito.api_version' => 11,
        'avito.context' => 'test-context',
        'avito.location_id' => 648760,
        'avito.page' => 1,
        'avito.mobile_api.validation_delay_ms' => 0,
        'avito.proxy_ip.enabled' => false,
    ]);
});

afterEach(function (): void {
    putenv('AVITO_GATEWAY_URL=');
    putenv('AVITO_GATEWAY_URLS=');
    putenv('SCRAPER_PROXY_URLS=');
    \App\Services\Avito\ProxyPool::reset();
    DB::purge('avito');
});

it('подставляет явный ключ и версию api в адрес поиска', function (): void {
    $url = app(SearchUrl::class)->build(2, 648760, 111, null, 'fresh-key', 13);

    parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

    expect((string) parse_url($url, PHP_URL_PATH))->toBe('/api/13/items')
        ->and($params['key'])->toBe('fresh-key')
        ->and($params['page'])->toBe('2');
});

it('при неизвестном ключе меняет его и повторяет запрос один раз', function (): void {
    AvitoClientKey::query()->create([
        'key' => 'dead-key-000000000000000000',
        'api_version' => 11,
        'source' => 'db',
        'status' => AvitoClientKey::STATUS_ACTIVE,
        'last_ok_at' => now(),
    ]);
    AvitoClientKey::query()->create([
        'key' => 'live-key-000000000000000000',
        'api_version' => 12,
        'source' => 'db',
        'status' => AvitoClientKey::STATUS_ACTIVE,
        'last_ok_at' => now()->subMinute(),
    ]);

    Http::fake(function ($request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if (($query['key'] ?? null) === 'live-key-000000000000000000') {
            return Http::response(['status' => 'ok', 'result' => ['items' => []]], 200);
        }

        return Http::response(['error' => ['code' => 403, 'message' => 'Неизвестный ключ']], 403);
    });

    $result = app(AvitoApi::class)->fetch(648760, 1);

    expect($result['status'])->toBe(200)
        ->and(AvitoClientKey::query()->where('key', 'dead-key-000000000000000000')->value('failures'))->toBe(1)
        ->and(AvitoClientKey::query()->where('key', 'live-key-000000000000000000')->value('failures'))->toBe(0);

    Http::assertSentCount(2);
});

it('переключается на второй шлюз при 429 и не блокирует ключ', function (): void {
    putenv('AVITO_GATEWAY_URLS=http://gw1:8080,http://gw2:8080');
    \App\Services\Avito\ProxyPool::reset();

    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        if ($calls === 1) {
            return Http::response(['error' => ['message' => 'Too many requests']], 429, ['Retry-After' => '60']);
        }

        return Http::response(['status' => 'ok', 'result' => ['items' => []]], 200);
    });

    $result = app(AvitoApi::class)->fetch(648760, 1);

    expect($result['status'])->toBe(200)
        ->and($result['failure_kind'])->toBe('ok');
    Http::assertSentCount(2);
    expect(app(\App\Services\Avito\ProxyPool::class)->cooldownRemaining('http://gw1:8080'))->toBeGreaterThan(0);
});

it('хранит отдельный ключ и отдельные отказы для каждого прокси', function (): void {
    putenv('AVITO_GATEWAY_URLS=http://gw1:8080,http://gw2:8080');
    \App\Services\Avito\ProxyPool::reset();

    AvitoClientKey::query()->create([
        'proxy' => 'http://gw1:8080',
        'key' => 'gw1-key-000000000000000000',
        'api_version' => 11,
        'source' => 'db',
        'status' => AvitoClientKey::STATUS_ACTIVE,
        'last_ok_at' => now(),
    ]);
    AvitoClientKey::query()->create([
        'proxy' => 'http://gw2:8080',
        'key' => 'gw2-key-000000000000000000',
        'api_version' => 11,
        'source' => 'db',
        'status' => AvitoClientKey::STATUS_ACTIVE,
        'last_ok_at' => now(),
    ]);

    $manager = app(\App\Services\Avito\ClientKeyManager::class);

    expect($manager->currentKey('http://gw1:8080'))->toBe('gw1-key-000000000000000000')
        ->and($manager->currentKey('http://gw2:8080'))->toBe('gw2-key-000000000000000000');

    $manager->markRejected('gw1-key-000000000000000000', true, 'http://gw1:8080');

    expect($manager->currentKey('http://gw1:8080'))->toBeNull()
        ->and($manager->currentKey('http://gw2:8080'))->toBe('gw2-key-000000000000000000');
});

it('не уходит напрямую, если все шлюзы в cooldown', function (): void {
    putenv('AVITO_GATEWAY_URLS=http://gw1:8080,http://gw2:8080');
    \App\Services\Avito\ProxyPool::reset();
    $proxies = app(\App\Services\Avito\ProxyPool::class);
    $proxies->markBlocked('http://gw1:8080', null, '429');
    $proxies->markBlocked('http://gw2:8080', null, '429');

    expect(fn () => app(AvitoApi::class)->fetch(648760, 1))
        ->toThrow(\App\Services\Avito\GatewayUnavailableException::class);
    Http::assertNothingSent();
});
