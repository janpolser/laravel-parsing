<?php

use App\Jobs\Avito\SyncSlice;
use App\Services\Avito\AvitoApi;
use App\Services\Avito\ClientKeyManager;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\VacancyStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(Tests\TestCase::class);

function createAvitoTestSchema(): void
{
    config(['database.connections.avito' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => false,
    ]]);
    DB::purge('avito');
    foreach ([
        '2026_12_08_161326_create_avito_vacancies_table.php',
        '2026_12_08_165247_create_avito_request_state_table.php',
        '2026_12_15_000001_create_avito_locations_and_slices_tables.php',
        '2026_12_15_000002_create_avito_categories_table.php',
        '2026_12_15_000003_create_avito_probe_results_table.php',
        '2026_12_15_000000_create_avito_queue_tables.php',
        '2026_12_18_000000_create_avito_client_keys_table.php',
    ] as $file) {
        $migration = require database_path('migrations/avito/'.$file);
        $migration->up();
    }
    config([
        'avito.search_url' => null,
        'avito.api_key' => 'test-key',
        'avito.context' => 'test-context',
        'avito.location_id' => 621540,
        'avito.page' => 1,
        'avito.mobile_api.validation_delay_ms' => 0,
    ]);
    putenv('AVITO_GATEWAY_URL=');
    putenv('SCRAPER_PROXY_URLS=');
}

beforeEach(function () {
    createAvitoTestSchema();
});

afterEach(function () {
    DB::purge('avito');
});

function fakeGuard(): RequestGuard
{
    return new class extends RequestGuard
    {
        public function withPermit(callable $request): mixed
        {
            return $request(static function (): void {});
        }
    };
}

test('avito api maps item fields and skips banners', function () {
    $api = app(AvitoApi::class);
    $rows = $api->mapItems([
        ['type' => 'banner', 'value' => ['id' => 1, 'title' => 'Баннер']],
        ['type' => 'item', 'value' => [
            'id' => 101,
            'category' => ['id' => 111],
            'time' => 1700000000,
            'title' => 'Курьер',
            'description' => 'Описание',
            'address' => 'Москва',
            'sellerInfo' => ['name' => 'ООО Тест', 'employerType' => 'Прямой работодатель'],
        ]],
        ['type' => 'item', 'value' => [
            'id' => 103,
            'category' => ['id' => 111],
            'title' => 'Сборка дронов',
            'sellerInfo' => ['name' => 'Отдел кадров', 'employerType' => 'Посредник'],
        ]],
        ['type' => 'item', 'value' => ['id' => 102, 'category' => ['id' => 1], 'title' => 'Товар']],
    ]);

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray([
        'source_id' => '101',
        'url' => 'https://www.avito.ru/101',
        'title' => 'Курьер',
        'description' => 'Описание',
        'company' => 'ООО Тест',
        'location' => 'Москва',
        'source_published_at' => '2023-11-14 22:13:20',
    ]);
    expect(AvitoApi::pagesCount(70))->toBe(2)
        ->and(AvitoApi::counts(['count' => 70, 'totalCount' => 150]))->toBe(['count' => 70, 'total_count' => 150]);
});

test('vacancy storage inserts only new rows without overwriting existing', function () {
    $storage = app(VacancyStorage::class);
    $storage->save(['source_id' => '1', 'title' => 'Старое']);

    $inserted = $storage->insertNew([
        ['source_id' => '1', 'title' => 'Новое', 'url' => 'https://www.avito.ru/1'],
        ['source_id' => '2', 'title' => 'Второе', 'url' => 'https://www.avito.ru/2'],
    ]);

    expect($inserted)->toBe(1);
    expect(DB::connection('avito')->table('vacancies')->where('source_id', '1')->value('title'))->toBe('Старое');
    expect(DB::connection('avito')->table('vacancies')->count())->toBe(2);
});

test('bootstrap slice inserts vacancies, updates counters and queues next page', function () {
    Queue::fake();
    DB::connection('avito')->table('avito_collection_slices')->insert([
        'id' => 1,
        'location_id' => 637640,
        'category_id' => 111,
        'slice_key' => hash('sha256', 'test'),
        'state' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake(['app.avito.ru/*' => Http::response(['status' => 'ok', 'result' => [
        'count' => 70,
        'totalCount' => 150,
        'mainCount' => 70,
        'items' => [
            ['type' => 'banner', 'value' => ['id' => 0]],
            ['type' => 'item', 'value' => [
                'id' => 101,
                'category' => ['id' => 111],
                'time' => 1700000000,
                'title' => 'Курьер',
                'description' => 'Описание',
                'address' => 'Москва',
                'sellerInfo' => ['name' => 'ООО Тест'],
            ]],
            ['type' => 'item', 'value' => ['id' => 102, 'category' => ['id' => 111], 'title' => 'Вторая']],
        ],
    ]])]);

    $job = new SyncSlice(1, 'bootstrap', 1);
    $job->handle(fakeGuard(), app(AvitoApi::class), app(VacancyStorage::class), app(ClientKeyManager::class));

    $slice = DB::connection('avito')->table('avito_collection_slices')->where('id', 1)->first();
    expect($slice->total_count)->toBe(150)
        ->and($slice->main_count)->toBe(70)
        ->and($slice->last_page)->toBe(2)
        ->and($slice->state)->toBe('active')
        ->and($slice->next_page)->toBe(2)
        ->and($slice->pages_seen)->toBe(1);
    expect(DB::connection('avito')->table('vacancies')->count())->toBe(2);
    expect(DB::connection('avito')->table('vacancies')->where('source_id', '101')->value('url'))->toBe('https://www.avito.ru/101');
    Queue::assertPushed(SyncSlice::class, fn (SyncSlice $pushed) => $pushed->sliceId === 1 && $pushed->page === 2 && $pushed->mode === 'bootstrap');
});

test('monthly refresh skips deeper pages when counters and first page are unchanged', function () {
    Queue::fake();
    $hash = AvitoApi::firstPageHash([['source_id' => '101']]);
    DB::connection('avito')->table('avito_collection_slices')->insert([
        'id' => 1,
        'location_id' => 637640,
        'category_id' => 111,
        'slice_key' => hash('sha256', 'test'),
        'state' => 'exhausted',
        'total_count' => 150,
        'main_count' => 70,
        'last_page' => 2,
        'first_page_hash' => $hash,
        'last_checked_at' => now('UTC')->subDays(40),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::connection('avito')->table('vacancies')->insert([
        'source_id' => '101', 'title' => 'Старая', 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);

    Http::fake(['app.avito.ru/*' => Http::response(['status' => 'ok', 'result' => [
        'count' => 70,
        'totalCount' => 150,
        'mainCount' => 70,
        'items' => [['type' => 'item', 'value' => ['id' => 101, 'category' => ['id' => 111], 'title' => 'Новая']]],
    ]])]);

    (new SyncSlice(1, 'refresh', 1))->handle(fakeGuard(), app(AvitoApi::class), app(VacancyStorage::class), app(ClientKeyManager::class));

    expect(DB::connection('avito')->table('vacancies')->where('source_id', '101')->value('title'))->toBe('Старая');
    expect(DB::connection('avito')->table('avito_collection_slices')->where('id', 1)->value('last_checked_at'))->not->toBeNull();
    Queue::assertNothingPushed();
});

test('plan slices creates slices for active locations and skips root by default', function () {
    DB::connection('avito')->table('avito_locations')->insert([
        ['slug' => 'all', 'avito_location_id' => 621540, 'name' => 'Все регионы', 'depth' => 0, 'is_active' => true],
        ['slug' => 'moskva', 'avito_location_id' => 637640, 'name' => 'Москва', 'depth' => 0, 'is_active' => true],
        ['slug' => 'moskovskaya_oblast', 'avito_location_id' => 637680, 'name' => 'Московская область', 'depth' => 0, 'is_active' => false],
        ['slug' => 'kazan', 'avito_location_id' => null, 'name' => 'Казань', 'depth' => 0, 'is_active' => true],
    ]);

    $this->artisan('avito:plan-slices')->assertSuccessful();

    $slices = DB::connection('avito')->table('avito_collection_slices')->get();
    expect($slices)->toHaveCount(1)->and($slices[0]->location_id)->toBe(637640);
});
