<?php

use App\Models\AvitoClientKey;
use App\Services\Avito\ClientKeyManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    config([
        'database.connections.avito' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ],
        'avito.api_key' => null,
        'avito.api_version' => 11,
        'avito.mobile_api.validation_delay_ms' => 0,
        'avito.client_keys.max_validation_attempts' => 5,
    ]);
    DB::purge('avito');

    $migration = require database_path('migrations/avito/2026_12_18_000000_create_avito_client_keys_table.php');
    $migration->up();
    $migration = require database_path('migrations/avito/2026_12_23_000000_add_proxy_to_avito_client_keys_table.php');
    $migration->up();

    Schema::connection('avito')->create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
});

afterEach(function (): void {
    DB::purge('avito');
});

function makeAvitoKeyApk(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'avito-apk-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('classes.dex', $contents);
    $zip->close();

    return $path;
}

function fakeAvitoKeyApi(string $validKey, int $version = 11, bool $expireVersion = false): void
{
    Http::fake(function ($request) use ($validKey, $version, $expireVersion) {
        if (! str_contains($request->url(), '/api/')) {
            return Http::response('', 404);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        preg_match('~/api/(\d+)/~', $request->url(), $matches);
        $requestVersion = (int) ($matches[1] ?? 0);

        if ($expireVersion && $requestVersion < $version) {
            return Http::response(['error' => ['code' => 400, 'message' => 'Пожалуйста, обновите приложение']], 400);
        }

        if (($query['key'] ?? null) === $validKey) {
            return Http::response(['status' => 'ok', 'result' => []], 200);
        }

        return Http::response(['error' => ['code' => 403, 'message' => 'Неизвестный ключ']], 403);
    });
}

it('находит, проверяет и сохраняет рабочий ключ из apk', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    $invalid = '00b97f6db4bc762418eec75e317a1df01d683d4cde';
    fakeAvitoKeyApi($valid);

    $apk = makeAvitoKeyApk("?key={$valid}\x00{$invalid}");

    try {
        $manager = app(ClientKeyManager::class);
        $result = $manager->refresh('apk', $apk);

        expect($result['ok'])->toBeTrue()
            ->and($result['source'])->toBe('apk')
            ->and($result['api_version'])->toBe(11)
            ->and(AvitoClientKey::query()->active()->value('key'))->toBe($valid)
            ->and($manager->currentKey())->toBe($valid);
    } finally {
        @unlink($apk);
    }
});

it('поднимает версию api, если ключ признан устаревшим', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    fakeAvitoKeyApi($valid, version: 12, expireVersion: true);

    $apk = makeAvitoKeyApk("?key={$valid}");

    try {
        $result = app(ClientKeyManager::class)->refresh('apk', $apk);

        expect($result['ok'])->toBeTrue()
            ->and($result['api_version'])->toBe(12)
            ->and(AvitoClientKey::query()->value('api_version'))->toBe(12);
    } finally {
        @unlink($apk);
    }
});

it('после серии отказов помечает ключ rejected и отдаёт null', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    fakeAvitoKeyApi($valid);

    $manager = app(ClientKeyManager::class);
    $manager->import($valid);

    $manager->markRejected($valid);
    $manager->markRejected($valid);

    expect($manager->currentKey())->toBe($valid);
    expect($manager->markRejected($valid))->toBeTrue()
        ->and(AvitoClientKey::query()->value('status'))->toBe(AvitoClientKey::STATUS_REJECTED)
        ->and($manager->currentKey())->toBeNull();
});

it('на старте батча только перепроверяет ключ и не скачивает apk', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    fakeAvitoKeyApi($valid);

    $manager = app(ClientKeyManager::class);
    $manager->import($valid);
    fakeAvitoKeyApi($valid);

    $key = $manager->prepareForBatch();

    expect($key?->key)->toBe($valid);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'apkpure'));
});

it('при успешном батче переиспользует ключ и не ходит в источники', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    fakeAvitoKeyApi($valid);

    $manager = app(ClientKeyManager::class);
    $manager->import($valid);
    $manager->prepareForBatch();
    $manager->prepareForBatch();

    // Импорт и две проверки — источники не дёргались.
    Http::assertSentCount(3);
});

it('по --fresh-key заново собирает ключ из apk, если текущий отозван', function (): void {
    $dead = '00b97f6db4bc762418eec75e317a1df01d683d4cde';
    $live = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';

    $dir = sys_get_temp_dir().'/avito-apk-'.uniqid();
    mkdir($dir);
    $apk = makeAvitoKeyApk("?key={$live}");
    rename($apk, $dir.'/app.apk');
    config(['avito.client_keys.apk_dir' => $dir]);

    fakeAvitoKeyApi($live);
    AvitoClientKey::query()->create([
        'key' => $dead,
        'api_version' => 11,
        'source' => 'db',
        'status' => AvitoClientKey::STATUS_ACTIVE,
        'last_ok_at' => now(),
    ]);

    try {
        $key = app(ClientKeyManager::class)->prepareForBatch(true);

        expect($key?->key)->toBe($live)
            ->and(AvitoClientKey::query()->active()->value('key'))->toBe($live);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});

it('в режиме auto использует только APK и не ходит в remote config и мобильный сайт', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    fakeAvitoKeyApi($valid);

    $dir = sys_get_temp_dir().'/avito-apk-'.uniqid();
    mkdir($dir);
    $apk = makeAvitoKeyApk("?key={$valid}");
    rename($apk, $dir.'/app.apk');
    config(['avito.client_keys.apk_dir' => $dir, 'avito.client_keys.keep_downloaded_apk' => true]);

    try {
        $result = app(ClientKeyManager::class)->refresh('auto');

        expect($result['ok'])->toBeTrue()
            ->and($result['source'])->toBe('apk')
            ->and($result['key'])->toBe($valid);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/config/get')
            || str_contains($request->url(), 'm.avito.ru'));
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});
