<?php

use App\Services\Avito\VacancyStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

beforeEach(function () {
    if (! extension_loaded('pdo_pgsql') || ! getenv('AVITO_TEST_DATABASE')) {
        $this->markTestSkipped('Для теста требуется PostgreSQL и AVITO_TEST_DATABASE');
    }
    $this->testSchema = 'avito_test_'.bin2hex(random_bytes(8));
    config(['database.connections.avito.database' => getenv('AVITO_TEST_DATABASE')]);
    config(['avito.request_delay_min_ms' => 0, 'avito.request_delay_max_ms' => 0]);
    DB::purge('avito');
    DB::connection('avito')->statement('CREATE SCHEMA "'.$this->testSchema.'"');
    config(['database.connections.avito.search_path' => $this->testSchema]);
    DB::purge('avito');
});

afterEach(function () {
    DB::purge('avito');
    if (isset($this->testSchema)) {
        config(['database.connections.avito.search_path' => 'public']);
        DB::connection('avito')->statement('DROP SCHEMA "'.$this->testSchema.'" CASCADE');
    }
});

test('создание базы повторно не удаляет данные и обновляет вакансию по ID', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    $store = app(VacancyStorage::class);
    $store->save(['source_id' => '123', 'url' => 'https://example.test/123', 'title' => 'Первое', 'description' => 'Описание']);
    $firstSeen = DB::connection('avito')->table('vacancies')->value('first_seen_at');
    $store->save(['source_id' => '123', 'url' => 'https://example.test/123', 'title' => 'Обновлённое']);
    $this->artisan('avito:storage-init')->assertSuccessful();

    $rows = DB::connection('avito')->table('vacancies')->get();
    expect($rows)->toHaveCount(1)->and($rows[0]->title)->toBe('Обновлённое')
        ->and($rows[0]->first_seen_at)->toBe($firstSeen)
        ->and($rows[0]->description)->toBe('Описание');
});

test('для записи обязателен ID', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    expect(fn () => app(VacancyStorage::class)->save(['source_id' => '']))->toThrow(InvalidArgumentException::class);
});

test('пробный сбор сохраняет только вакансии и выполняет один запрос', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    Http::fake(['app.avito.ru/*' => Http::response(['result' => ['items' => [
        ['type' => 'item', 'value' => ['id' => 999, 'title' => 'Вакансия', 'category' => ['id' => 111]]],
        ['type' => 'item', 'value' => ['id' => 888, 'title' => 'Товар', 'category' => ['id' => 1]]],
    ]]])]);

    $this->artisan('avito:collect-sample')->assertSuccessful();
    expect(DB::connection('avito')->table('vacancies')->count())->toBe(1);
    Http::assertSentCount(1);
});

test('ограничение 429 останавливает пробный сбор без повтора', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    Http::fake(['app.avito.ru/*' => Http::response([], 429)]);
    $this->artisan('avito:collect-sample')->assertFailed();
    $this->artisan('avito:collect-sample')->assertFailed();
    expect(DB::connection('avito')->table('vacancies')->count())->toBe(0);
    Http::assertSentCount(1);
});

test('HTTP 403 сохраняет блокировку до ручного снятия без новых запросов', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    Http::fake(['app.avito.ru/*' => Http::response([], 403)]);
    $this->artisan('avito:collect-sample')->assertFailed();
    $this->artisan('avito:collect-sample')->assertFailed();
    expect(DB::connection('avito')->table('request_state')->value('blocked'))->toBeTrue();
    Http::assertSentCount(1);
    $this->artisan('avito:resume-requests')->assertSuccessful();
    expect(DB::connection('avito')->table('request_state')->value('blocked'))->toBeFalse();
    Http::assertSentCount(1);
});

test('HTTP 429 сохраняет паузу с учётом Retry-After', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    Http::fake(['app.avito.ru/*' => Http::response([], 429, ['Retry-After' => '172800'])]);
    $this->artisan('avito:collect-sample')->assertFailed();
    $state = DB::connection('avito')->table('request_state')->first();
    expect(\Carbon\CarbonImmutable::parse($state->paused_until)->diffInSeconds(now('UTC')->addHours(47), false))->toBeLessThan(0);
    $this->artisan('avito:resume-requests')->assertFailed();
    $this->artisan('avito:collect-sample')->assertFailed();
    Http::assertSentCount(1);
});

test('HTTP 429 учитывает Retry-After в формате даты', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    $retryAt = now('UTC')->addDays(3)->startOfSecond();
    Http::fake(['app.avito.ru/*' => Http::response([], 429, ['Retry-After' => $retryAt->format('D, d M Y H:i:s').' GMT'])]);
    $this->artisan('avito:collect-sample')->assertFailed();
    $state = DB::connection('avito')->table('request_state')->first();
    expect(\Carbon\CarbonImmutable::parse($state->paused_until)->equalTo($retryAt))->toBeTrue();
    Http::assertSentCount(1);
});

test('следующий запрос ожидает сохранённый интервал', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    Http::fake(['app.avito.ru/*' => Http::response([], 403)]);
    DB::connection('avito')->table('request_state')->where('id', 1)->update([
        'next_allowed_at' => now('UTC')->addMilliseconds(700)->format('Y-m-d H:i:s.uP'),
    ]);
    $start = microtime(true);
    $this->artisan('avito:collect-sample')->assertFailed();
    expect(microtime(true) - $start)->toBeGreaterThanOrEqual(0.40);
    Http::assertSentCount(1);
});

test('параллельный запрос не начинается пока занят общий замок', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    config(['database.connections.avito_other' => config('database.connections.avito')]);
    $other = DB::connection('avito_other');
    $other->selectOne('SELECT pg_advisory_lock(?)', [\App\Services\Avito\RequestGuard::LOCK_ID]);
    Http::preventStrayRequests();
    Http::fake();
    try {
        $this->artisan('avito:collect-sample')->assertFailed();
        Http::assertNothingSent();
    } finally {
        $other->selectOne('SELECT pg_advisory_unlock(?)', [\App\Services\Avito\RequestGuard::LOCK_ID]);
        DB::purge('avito_other');
    }
});

test('ошибка соединения не вызывает повторного запроса', function () {
    $this->artisan('avito:storage-init')->assertSuccessful();
    config(['avito.search_url' => 'https://app.avito.ru/api/11/items?key=example']);
    Http::preventStrayRequests();
    Http::fake(['app.avito.ru/*' => Http::failedConnection()]);
    $this->artisan('avito:collect-sample')->assertFailed();
    Http::assertSentCount(1);
    expect(DB::connection('avito')->table('request_state')->value('next_allowed_at'))->not->toBeNull();
});
