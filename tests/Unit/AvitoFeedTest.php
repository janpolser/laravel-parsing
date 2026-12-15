<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

test('avito feed publishes gzip shards, manifest and latest link', function () {
    $directory = storage_path('framework/testing/avito-feed-'.bin2hex(random_bytes(8)));
    config(['database.connections.avito' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => false,
    ]]);
    DB::purge('avito');

    try {
        Schema::connection('avito')->create('vacancies', function (Blueprint $table) {
            $table->string('source_id')->primary();
            $table->text('url')->nullable();
            $table->text('title')->nullable();
            $table->text('description')->nullable();
            $table->text('company')->nullable();
            $table->text('location')->nullable();
            $table->timestamp('source_published_at')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
        });

        DB::connection('avito')->table('vacancies')->insert([
            ['source_id' => '1', 'url' => 'https://www.avito.ru/moskva/vakansii/one_1', 'title' => 'Первая', 'description' => 'Описание', 'company' => 'ООО Тест', 'location' => 'Москва', 'source_published_at' => null, 'first_seen_at' => '2026-12-31 05:00:00', 'last_seen_at' => '2026-12-31 06:00:00'],
            ['source_id' => '2', 'url' => 'https://www.avito.ru/moskva/vakansii/two_2', 'title' => 'Вторая', 'description' => null, 'company' => null, 'location' => null, 'source_published_at' => null, 'first_seen_at' => '2026-12-31 05:01:00', 'last_seen_at' => '2026-12-31 06:01:00'],
            ['source_id' => '3', 'url' => '', 'title' => 'Без ссылки', 'description' => null, 'company' => null, 'location' => null, 'source_published_at' => null, 'first_seen_at' => '2026-12-31 05:02:00', 'last_seen_at' => '2026-12-31 06:02:00'],
            ['source_id' => '4', 'url' => 'https://www.avito.ru/moskva/vakansii/three_4', 'title' => 'Третья', 'description' => null, 'company' => null, 'location' => null, 'source_published_at' => null, 'first_seen_at' => '2026-12-31 05:03:00', 'last_seen_at' => '2026-12-31 06:03:00'],
        ]);

        $this->artisan('avito:feed', [
            '--output' => $directory,
            '--shard-size' => 2,
            '--limit' => 4,
        ])->assertSuccessful();

        expect(is_link($directory.'/latest'))->toBeTrue();
        $manifest = json_decode(file_get_contents($directory.'/latest/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($manifest['records'])->toBe(3)
            ->and($manifest['skipped'])->toBe(1)
            ->and($manifest['shards'])->toHaveCount(2);

        $files = glob($directory.'/latest/part-*.xml.gz');
        sort($files);
        expect($files)->toHaveCount(2);
        expect($manifest['shards'][0]['bytes'])->toBe(filesize($files[0]))
            ->and($manifest['shards'][0]['sha256'])->toBe(hash_file('sha256', $files[0]));

        $first = simplexml_load_string(gzdecode(file_get_contents($files[0])));
        expect($first)->not->toBeFalse()
            ->and($first->vacancies->vacancy)->toHaveCount(2)
            ->and((string) $first->vacancies->vacancy[0]->{'job-name'})->toBe('Первая')
            ->and((string) $first->vacancies->vacancy[0]->{'creation-date'})->toBe('2026-12-31 08:00:00 GMT+3');

        $index = simplexml_load_file($directory.'/latest/index.xml');
        expect($index)->not->toBeFalse()
            ->and($index->shards->shard)->toHaveCount(2)
            ->and((string) $index->shards->shard[0]['records'])->toBe('2');
    } finally {
        DB::purge('avito');
        if (is_link($directory.'/latest')) {
            unlink($directory.'/latest');
        }
        if (is_dir($directory)) {
            File::deleteDirectory($directory);
        }
    }
});
