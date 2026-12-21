<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

test('WB publishes the vacancy from the recorded list contract', function () {
    Http::preventStrayRequests();
    config(['feed_request_pacing.enabled' => false]);
    $incident = json_decode(File::get(base_path('agent-loop-incident.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($incident['source'])->toBe('wb')
        ->and($incident['missing'])->toBeArray()
        ->and($incident['sample']['data'])->toBeArray();

    $list = 'https://career.wb.ru/crm-api/api/v1/pub/vacancies?';
    Http::fake([
        'https://career.wb.ru/' => Http::response('<html/>'),
        $list.'*' => Http::sequence()->push($incident['sample']),
        'https://career.wb.ru/crm-api/api/v1/pub/vacancies/1' => Http::response([
            'status' => 200,
            'data' => ['id' => 1, 'description' => 'Тестовое описание'],
        ]),
    ]);

    $original = storage_path();
    $temporary = sys_get_temp_dir().'/replay-wb-'.bin2hex(random_bytes(12));
    mkdir($temporary, 0700);
    app()->useStoragePath($temporary);
    try {
        $code = Artisan::call('wb:collect-wb-vacancies');
        $output = trim(Artisan::output());
        Http::assertSent(fn ($request) => str_starts_with($request->url(), $list));
        if ($code === 1 && str_ends_with($output, 'Сбор WB не завершён: Некорректный ответ списка на offset=0')) {
            $this->fail('AGENT_LOOP_'.'CONTRACT_MISMATCH');
        }

        $this->assertSame(0, $code, $output);
        $files = glob(storage_path('app/public/wb/*.xml'));
        expect($files)->toHaveCount(1);
        $vacancies = simplexml_load_file($files[0])->vacancies->vacancy;
        expect($vacancies)->toHaveCount(1)
            ->and((string) $vacancies[0]->url)->toBe('https://career.wb.ru/vacancies/1')
            ->and((string) $vacancies[0]->{'job-name'})->toBe('Тестовая вакансия')
            ->and((string) $vacancies[0]->description)->toBe('Тестовое описание');
    } finally {
        app()->useStoragePath($original);
        File::deleteDirectory($temporary);
    }
});
