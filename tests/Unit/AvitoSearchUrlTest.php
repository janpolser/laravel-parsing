<?php

use App\Services\Avito\SearchUrl;

uses(Tests\TestCase::class);

it('builds a vacancy search URL using configured key and selected page and region', function () {
    config(['avito.search_url' => null, 'avito.api_key' => 'example key', 'avito.context' => 'context', 'avito.location_id' => 648760, 'avito.page' => 1]);
    $url = app(SearchUrl::class)->build(2, 123);
    expect(parse_url($url, PHP_URL_HOST))->toBe('app.avito.ru');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['key'])->toBe('example key')->and($query['categoryId'])->toBe('111')
        ->and($query['page'])->toBe('2')->and($query['locationId'])->toBe('123');
});

it('appends category filter params without overriding base parameters', function () {
    config(['avito.search_url' => null, 'avito.api_key' => 'example key', 'avito.context' => 'context', 'avito.location_id' => 648760, 'avito.page' => 1]);
    $url = app(SearchUrl::class)->build(1, 650400, 111, null, null, 11, ['params' => ['711' => '3278332']]);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['categoryId'])->toBe('111')
        ->and($query['locationId'])->toBe('650400')
        ->and($query['params'])->toBe(['711' => '3278332']);
});

it('preserves a previously configured full URL and provides missing defaults', function () {
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example', 'avito.location_id' => 648760, 'avito.page' => 1]);
    parse_str((string) parse_url(app(SearchUrl::class)->build(), PHP_URL_QUERY), $query);
    expect($query['key'])->toBe('example')->and($query['page'])->toBe('1')->and($query['locationId'])->toBe('648760');
});

it('rejects invalid addresses and missing keys', function () {
    config(['avito.search_url' => 'https://example.com/api/11/items?key=x']);
    expect(fn () => app(SearchUrl::class)->build())->toThrow(InvalidArgumentException::class);
    config(['avito.search_url' => null, 'avito.api_key' => '']);
    expect(fn () => app(SearchUrl::class)->build())->toThrow(InvalidArgumentException::class);
});
