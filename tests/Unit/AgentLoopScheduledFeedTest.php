<?php

use App\Support\AgentLoop\RunHistory;
use App\Support\AgentLoop\ScheduledFeeds;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

uses(Tests\TestCase::class);

beforeEach(function () {
    $this->originalStorage = storage_path();
    $this->testStorage = sys_get_temp_dir().'/scheduled-feed-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->testStorage);
    Carbon::setTestNow('2026-12-19 07:04:00 Europe/Moscow');
    Log::spy();
});

afterEach(function () {
    Carbon::setTestNow();
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->testStorage);
});

test('only the 17 planned feeds use the wrapper and no periodic check is registered', function () {
    $events = collect(app(Schedule::class)->events());
    $scheduled = $events->filter(fn ($event) => str_contains($event->command, 'feeds:scheduled'));
    expect($scheduled)->toHaveCount(17)
        ->and($events->filter(fn ($event) => str_contains($event->command, 'agent-loop:')))->toBeEmpty()
        ->and($scheduled->filter(fn ($event) => str_contains($event->command, 'avito:')))->toBeEmpty()
        ->and($scheduled->every(fn ($event) => $event->withoutOverlapping))->toBeTrue()
        ->and($scheduled->filter(fn ($event) => $event->runInBackground))->toHaveCount(2)
        ->and(storage_path('app/private/agent-loop/state.sqlite'))->not->toBeFile();
});

test('commands outside the exact scheduled list never run or create history', function (string $command) {
    Process::fake();
    $this->artisan('feeds:scheduled', ['parser' => $command])->assertExitCode(2);
    Process::assertNothingRan();
    expect(storage_path('app/private/agent-loop/state.sqlite'))->not->toBeFile();
})->with(['avito:feed', 'avito:refresh', 'avito:client-key refresh', 'oez:collect-vacancies', 'wb:collect-wb-vacancies --limit=1']);

test('one completion follows all WB generators and a new archive, even with an older TAR left in latest', function () {
    $directory = storage_path('app/public/wb/latest');
    File::ensureDirectoryExists($directory);
    File::put($directory.'/old.tar', 'old');
    $steps = [];
    Process::fake(function ($process) use (&$steps, $directory) {
        $steps[] = implode(' ', array_slice($process->command, 2));
        if (end($steps) === 'xml:tar wb') {
            File::put($directory.'/new.tar', 'published');
        }

        return 0;
    });

    $this->artisan('feeds:scheduled', ['parser' => 'wb:collect-wb-vacancies'])->assertSuccessful();

    expect($steps)->toBe([
        'wb:collect-wb-vacancies', 'wb:generate-courier-vacancies', 'wb:generate-driver-ce-vacancies',
        'wb:generate-driver-b-vacancies', 'wb:generate-storage-vacancies', 'xml:tar wb',
    ]);
    $runs = (new RunHistory)->recent();
    expect($runs)->toHaveCount(1)
        ->and($runs[0])->toMatchArray([
            'source' => 'wb', 'scheduled_for' => '2026-12-19T07:00:00+03:00', 'stage' => 'archive',
            'status' => 'ok', 'exit_code' => 0, 'archive' => 'new.tar', 'archive_bytes' => 9,
        ]);
    Log::shouldNotHaveReceived('warning');
});

test('failure stops the chain, keeps its exit code and records exactly one incident', function (int $failure, string $stage, string $status) {
    $count = 0;
    Process::fake(function () use ($failure, &$count) {
        return ++$count === $failure ? 7 : 0;
    });
    $this->artisan('feeds:scheduled', ['parser' => 'wb:collect-wb-vacancies'])->assertExitCode(7);

    $runs = (new RunHistory)->recent();
    expect($count)->toBe($failure)
        ->and($runs)->toHaveCount(1)
        ->and($runs[0])->toMatchArray(['source' => 'wb', 'stage' => $stage, 'status' => $status, 'exit_code' => 7]);
    Log::shouldHaveReceived('warning')->once();
})->with([[1, 'collect', 'unknown'], [3, 'generate', 'generate_failed'], [6, 'archive', 'archive_failed']]);

test('stale or empty archives are not successful publications and duplicate alerts are suppressed', function () {
    $directory = storage_path('app/public/monetka-pekarni/latest');
    File::ensureDirectoryExists($directory);
    File::put($directory.'/old.tar', 'old');
    Process::fake(function ($process) use ($directory) {
        if ($process->command[2] === 'xml:tar') {
            File::put($directory.'/empty.tar', '');
        }

        return 0;
    });
    for ($i = 0; $i < 2; $i++) {
        $this->artisan('feeds:scheduled', ['parser' => 'monetka:collect-vacancies --section=pekarni'])->assertSuccessful();
    }
    Process::assertRan(fn ($process) => array_slice($process->command, 2) === ['xml:tar', 'monetka-pekarni']);
    $runs = (new RunHistory)->recent();
    expect($runs)->toHaveCount(1)->and($runs[0]['status'])->toBe('archive_missing');
    Log::shouldHaveReceived('warning')->once();
});

test('the external runner uses the same completion check with its own flags', function () {
    $feed = ScheduledFeeds::all()['gossluzhba'];
    expect(trim(File::get(base_path('docker/gossluzhba-tunnel/crontab'))))
        ->toBe($feed['cron']." cd /var/www && php artisan feeds:scheduled '".$feed['external_command']."'");

    Process::fake(fn () => 1);
    $this->artisan('feeds:scheduled', ['parser' => $feed['external_command']])->assertFailed();
    Process::assertRanTimes(fn ($process) => implode(' ', array_slice($process->command, 2)) === $feed['external_command'], 1);
    expect((new RunHistory)->recent()[0]['source'])->toBe('gossluzhba');
});

test('a broken monitor cannot change the collector exit code or prevent publication', function () {
    File::ensureDirectoryExists(storage_path('app/private/agent-loop'));
    File::put(storage_path('app/private/agent-loop/state.sqlite'), 'broken database');
    Process::fake();
    $this->artisan('feeds:scheduled', ['parser' => 'ozon:collect-vacancies'])->assertSuccessful();
    Process::assertRan(fn ($process) => array_slice($process->command, 2) === ['xml:tar', 'ozon']);
});

test('status shows missing completion on demand without launching a parser', function () {
    Process::fake();
    $this->artisan('agent-loop:status')->expectsOutputToContain('no_completion')->assertSuccessful();
    $this->artisan('agent-loop:status', ['--history' => true])->assertSuccessful();
    Process::assertNothingRan();
});

test('a real child process streams failures, persists no raw output and skips publication', function () {
    $root = $this->testStorage.'/sandbox';
    File::ensureDirectoryExists($root.'/agent-loop/config');
    File::copy(base_path('agent-loop/config/sources.json'), $root.'/agent-loop/config/sources.json');
    File::put($root.'/artisan', <<<'PHP'
        <?php
        file_put_contents(__DIR__.'/calls', implode(' ', array_slice($argv, 1)).PHP_EOL, FILE_APPEND);
        fwrite(STDERR, "Сбор WB не завершён: HTTP 498 при запросе offset=0 (sensitive-fixture)\n");
        exit(7);
        PHP);

    $original = base_path();
    try {
        app()->setBasePath($root);
        $this->artisan('feeds:scheduled', ['parser' => 'wb:collect-wb-vacancies'])
            ->expectsOutputToContain('HTTP 498')->assertExitCode(7);
    } finally {
        app()->setBasePath($original);
    }

    expect(trim(File::get($root.'/calls')))->toBe('wb:collect-wb-vacancies')
        ->and((new RunHistory)->recent()[0]['status'])->toBe('protected')
        ->and(File::get(storage_path('app/private/agent-loop/state.sqlite')))->not->toContain('sensitive-fixture');
});

test('a long collection keeps the original scheduled slot after crossing midnight', function () {
    Carbon::setTestNow('2026-12-15 07:00:02 Europe/Moscow');
    Process::fake(function () {
        Carbon::setTestNow('2026-12-16 09:09:00 Europe/Moscow');

        return 1;
    });
    $this->artisan('feeds:scheduled', ['parser' => 'magnit:collect-vacancy-magnit'])->assertFailed();
    expect((new RunHistory)->recent()[0])->toMatchArray([
        'scheduled_for' => '2026-12-15T07:00:00+03:00',
        'started_at' => '2026-12-15T07:00:02+03:00',
        'finished_at' => '2026-12-16T09:09:00+03:00',
    ]);
});
