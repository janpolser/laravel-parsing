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
    expect(DB::connection('avito')->table('vacancies')->count())->toBe(0);
    Http::assertSentCount(1);
});
