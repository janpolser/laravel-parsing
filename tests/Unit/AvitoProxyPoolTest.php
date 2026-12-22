<?php

use App\Services\Avito\ProxyPool;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    putenv('AVITO_GATEWAY_URL=');
    putenv('AVITO_GATEWAY_URLS=http://gw1:8080,http://gw2:8080');
    putenv('SCRAPER_PROXY_URLS=');
    ProxyPool::reset();
    config([
        'avito.gateways.cooldown_403_seconds' => 1800,
        'avito.gateways.cooldown_429_seconds' => 3600,
        'avito.gateways.cooldown_network_seconds' => 120,
    ]);
});

afterEach(function (): void {
    putenv('AVITO_GATEWAY_URLS=');
    ProxyPool::reset();
});

it('ротирует два шлюза по кругу и исключает остывающий', function (): void {
    $pool = app(ProxyPool::class);

    expect($pool->next())->toBe('http://gw1:8080')
        ->and($pool->next())->toBe('http://gw2:8080')
        ->and($pool->next())->toBe('http://gw1:8080');

    $pool->markBlocked('http://gw1:8080', null, '403');

    expect($pool->next())->toBe('http://gw2:8080')
        ->and($pool->next())->toBe('http://gw2:8080');

    $pool->markBlocked('http://gw2:8080', '120', '429');

    expect($pool->next())->toBeNull()
        ->and($pool->availableCount())->toBe(0);

    $pool->markSuccess('http://gw1:8080');

    expect($pool->next())->toBe('http://gw1:8080');
});
