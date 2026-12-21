<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

test('Perekrestok publishes the vacancy from the recorded list contract', function () {
    Http::preventStrayRequests();
    config(['feed_request_pacing.enabled' => false]);
    $incident = json_decode(File::get(base_path('agent-loop-incident.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($incident['source'])->toBe('perekrestok')
        ->and($incident['missing'])->toBeArray()
        ->and($incident['sample'])->toBeArray();

    $list = 'https://rabota5ka.ru/gw/api/vacancy/hire-request?';
    Http::fake([$list.'*' => Http::sequence()->push($incident['sample'])]);

    $original = storage_path();
    $temporary = sys_get_temp_dir().'/replay-perekrestok-'.bin2hex(random_bytes(12));
    mkdir($temporary, 0700);
    app()->useStoragePath($temporary);
    try {
        $code = Artisan::call('perekrestok:collect-vacancies');
        $output = trim(Artisan::output());
        Http::assertSent(fn ($request) => str_starts_with($request->url(), $list));
        $reason = 'Сбор Перекрёстка не завершён; предыдущий фид сохранён: ';
        if ($code === 1 && in_array($output, [
            $reason.'В ответе API нет массива items',
            $reason.'Некорректное поле API total',
            $reason.'Некорректное поле API totalPages',
            $reason.'API вернуло противоречивую пагинацию на первой странице',
        ], true)) {
            $this->fail('AGENT_LOOP_'.'CONTRACT_MISMATCH');
        }

        $this->assertSame(0, $code, $output);
        $files = glob(storage_path('app/public/perekrestok/*.xml'));
        expect($files)->toHaveCount(1);
        $vacancies = simplexml_load_file($files[0])->vacancies->vacancy;
        expect($vacancies)->toHaveCount(1)
            ->and((string) $vacancies[0]->url)->toBe('https://rabota.perekrestok.ru/vacancies/test-1')
            ->and((string) $vacancies[0]->{'job-name'})->toBe('Тестовая вакансия')
            ->and((string) $vacancies[0]->description)->toBe('Тестовое описание');
    } finally {
        app()->useStoragePath($original);
        File::deleteDirectory($temporary);
    }
});
