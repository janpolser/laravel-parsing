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
        '2026_12_22_000000_create_avito_companies_table.php',
        '2026_12_22_000001_add_reviews_count_and_last_seen_at_to_avito_companies_table.php',
        '2026_12_23_000000_add_proxy_to_avito_client_keys_table.php',
        '2026_12_23_010000_create_avito_proxy_ips_table.php',
        '2026_12_24_000000_create_avito_proxy_states_table.php',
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
        'avito.proxy_ip.enabled' => false,
    ]);
    putenv('AVITO_GATEWAY_URL=');
    putenv('AVITO_GATEWAY_URLS=');
    putenv('SCRAPER_PROXY_URLS=');
    \App\Services\Avito\ProxyPool::reset();
}

beforeEach(function () {
    createAvitoTestSchema();
});

afterEach(function () {
    \App\Services\Avito\ProxyPool::reset();
    DB::purge('avito');
});

function fakeGuard(): RequestGuard
{
    return new class extends RequestGuard
    {
        public function withPermit(callable $request, ?string $proxy = null): mixed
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
            'sellerInfo' => [
                'name' => 'ООО Тест',
                'displayName' => 'ООО Тест',
                'employerType' => 'Прямой работодатель',
                'userKey' => '305ea035649074350d6937394f5bca42',
                'link' => 'ru.avito://1/user/profile?userKey=305ea035649074350d6937394f5bca42',
                'rating' => ['scoreFloat' => 4.8, 'text' => '39 отзывов', 'reviewCountText' => '(39)'],
            ],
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
        'company_avito_id' => '305ea035649074350d6937394f5bca42',
        'company_url' => 'https://www.avito.ru/user/305ea035649074350d6937394f5bca42/profile',
        'company_employer_type' => 'Прямой работодатель',
        'company_reviews_count' => 39,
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

test('companies are stored once and linked to vacancies', function () {
    $storage = app(VacancyStorage::class);
    $userId = '305ea035649074350d6937394f5bca42';
    $company = [
        'company' => 'Самокат',
        'company_avito_id' => $userId,
        'company_url' => 'https://www.avito.ru/user/'.$userId.'/profile',
        'company_employer_type' => 'Прямой работодатель',
        'company_reviews_count' => 39,
    ];

    $storage->insertNew([
        ['source_id' => '201', 'title' => 'Первая'] + $company,
        ['source_id' => '202', 'title' => 'Вторая'] + $company,
        ['source_id' => '203', 'title' => 'Частное лицо', 'company' => 'Частное лицо'],
    ]);

    $companyRow = DB::connection('avito')->table('avito_companies')->first();
    expect(DB::connection('avito')->table('avito_companies')->count())->toBe(1)
        ->and($companyRow->avito_user_id)->toBe($userId)
        ->and($companyRow->name)->toBe('Самокат')
        ->and($companyRow->url)->toBe('https://www.avito.ru/user/'.$userId.'/profile')
        ->and($companyRow->employer_type)->toBe('Прямой работодатель')
        ->and((int) $companyRow->reviews_count)->toBe(39)
        ->and($companyRow->last_seen_at)->not->toBeNull();
    expect(DB::connection('avito')->table('vacancies')->where('source_id', '201')->value('company_id'))->toBe((int) $companyRow->id)
        ->and(DB::connection('avito')->table('vacancies')->where('source_id', '202')->value('company_id'))->toBe((int) $companyRow->id)
        ->and(DB::connection('avito')->table('vacancies')->where('source_id', '203')->value('company_id'))->toBeNull();

    $storage->insertNew([
        ['source_id' => '204', 'title' => 'Третья', 'company' => 'Самокат Партнёр'] + $company,
    ]);

    expect(DB::connection('avito')->table('avito_companies')->count())->toBe(1)
        ->and(DB::connection('avito')->table('avito_companies')->value('name'))->toBe('Самокат Партнёр')
        ->and((int) DB::connection('avito')->table('avito_companies')->value('reviews_count'))->toBe(39)
        ->and(DB::connection('avito')->table('vacancies')->where('source_id', '204')->value('company_id'))->toBe((int) $companyRow->id);

    $storage->insertNew([
        [
            'source_id' => '205',
            'title' => 'Четвёртая',
            'company' => 'Самокат Партнёр',
            'company_avito_id' => $userId,
            'company_url' => 'https://www.avito.ru/user/'.$userId.'/profile',
            'company_employer_type' => 'Прямой работодатель',
            'company_reviews_count' => null,
        ],
    ]);

    expect((int) DB::connection('avito')->table('avito_companies')->value('reviews_count'))->toBe(39);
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
        'nextPageId' => '2',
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
        ->and($slice->last_page)->toBe(1)
        ->and($slice->state)->toBe('active')
        ->and($slice->next_page)->toBe(2)
        ->and($slice->pages_seen)->toBe(1);
    expect(DB::connection('avito')->table('vacancies')->count())->toBe(2);
    expect(DB::connection('avito')->table('vacancies')->where('source_id', '101')->value('url'))->toBe('https://www.avito.ru/101');
    Queue::assertPushed(SyncSlice::class, fn (SyncSlice $pushed) => $pushed->sliceId === 1 && $pushed->page === 2 && $pushed->mode === 'bootstrap');
    Http::assertSentCount(1);
});

test('срез завершается без nextPageId и не верит счётчикам', function () {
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
            ['type' => 'item', 'value' => ['id' => 101, 'category' => ['id' => 111], 'title' => 'Курьер']],
        ],
    ]])]);

    (new SyncSlice(1, 'bootstrap', 1))->handle(fakeGuard(), app(AvitoApi::class), app(VacancyStorage::class), app(ClientKeyManager::class));

    $slice = DB::connection('avito')->table('avito_collection_slices')->where('id', 1)->first();
    expect($slice->state)->toBe('exhausted')
        ->and($slice->last_page)->toBe(1)
        ->and($slice->last_full_scan_at)->not->toBeNull();
    Queue::assertNothingPushed();
});

test('повторный обход идёт по страницам и не опирается на count и хеш', function () {
    Queue::fake();
    $hash = AvitoApi::firstPageHash([['source_id' => '101']]);
    DB::connection('avito')->table('avito_collection_slices')->insert([
        'id' => 1,
        'location_id' => 637640,
        'category_id' => 111,
        'slice_key' => hash('sha256', 'test'),
        'state' => 'active',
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
        'nextPageId' => '2',
        'items' => [
            ['type' => 'item', 'value' => ['id' => 103, 'category' => ['id' => 111], 'title' => 'Новая']],
            ['type' => 'item', 'value' => ['id' => 101, 'category' => ['id' => 111], 'title' => 'Новая']],
        ],
    ]])]);

    (new SyncSlice(1, 'refresh', 1))->handle(fakeGuard(), app(AvitoApi::class), app(VacancyStorage::class), app(ClientKeyManager::class));

    expect(DB::connection('avito')->table('vacancies')->where('source_id', '101')->value('title'))->toBe('Старая');
    expect(DB::connection('avito')->table('vacancies')->where('source_id', '103')->value('title'))->toBe('Новая');
    $slice = DB::connection('avito')->table('avito_collection_slices')->where('id', 1)->first();
    expect($slice->state)->toBe('active')
        ->and($slice->next_page)->toBe(2)
        ->and($slice->last_page)->toBe(1);
    Queue::assertPushed(SyncSlice::class, fn (SyncSlice $pushed) => $pushed->sliceId === 1 && $pushed->page === 2 && $pushed->mode === 'refresh');
});

test('предохранитель страниц переводит срез в needs_split и дробит по категориям', function () {
    Queue::fake();
    config(['avito.collection.max_pages_per_slice' => 1]);
    DB::connection('avito')->table('avito_categories')->insert([
        ['avito_category_id' => 1101, 'parent_avito_category_id' => 111, 'name' => 'IT', 'is_active' => true],
        ['avito_category_id' => 1102, 'parent_avito_category_id' => 111, 'name' => 'Продажи', 'is_active' => true],
    ]);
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
        'nextPageId' => '2',
        'items' => [['type' => 'item', 'value' => ['id' => 101, 'category' => ['id' => 111], 'title' => 'Курьер']]],
    ]])]);

    (new SyncSlice(1, 'bootstrap', 1))->handle(fakeGuard(), app(AvitoApi::class), app(VacancyStorage::class), app(ClientKeyManager::class));

    expect(DB::connection('avito')->table('avito_collection_slices')->where('id', 1)->value('state'))->toBe('needs_split');
    $children = DB::connection('avito')->table('avito_collection_slices')->where('id', '!=', 1)->orderBy('category_id')->get();
    expect($children)->toHaveCount(2)
        ->and((int) $children[0]->category_id)->toBe(1101)
        ->and((int) $children[1]->category_id)->toBe(1102)
        ->and((int) $children[0]->location_id)->toBe(637640);
    Queue::assertPushed(SyncSlice::class, 2);
});

test('при отсутствии дочерних категорий срез дробится по локациям', function () {
    Queue::fake();
    config(['avito.collection.max_pages_per_slice' => 1]);
    DB::connection('avito')->table('avito_locations')->insert([
        ['avito_location_id' => 637640, 'parent_avito_location_id' => null, 'name' => 'Москва', 'depth' => 0, 'is_active' => true],
        ['avito_location_id' => 637650, 'parent_avito_location_id' => 637640, 'name' => 'Зеленоград', 'depth' => 1, 'is_active' => true],
    ]);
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
        'nextPageId' => '2',
        'items' => [['type' => 'item', 'value' => ['id' => 101, 'category' => ['id' => 111], 'title' => 'Курьер']]],
    ]])]);

    (new SyncSlice(1, 'bootstrap', 1))->handle(fakeGuard(), app(AvitoApi::class), app(VacancyStorage::class), app(ClientKeyManager::class));

    $child = DB::connection('avito')->table('avito_collection_slices')->where('id', '!=', 1)->first();
    expect($child)->not->toBeNull()
        ->and((int) $child->location_id)->toBe(637650)
        ->and((int) $child->category_id)->toBe(111);
    Queue::assertPushed(SyncSlice::class, 1);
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
