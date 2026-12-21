<?php

use App\Support\AgentLoop\RunHistory;
use Illuminate\Support\Facades\File;

uses(Tests\TestCase::class);

beforeEach(function () {
    $this->originalStorage = storage_path();
    $this->temporaryStorage = sys_get_temp_dir().'/agent-loop-history-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->temporaryStorage);
    $this->run = [
        'source' => 'wb',
        'scheduled_for' => '2026-12-19T07:00:00+03:00',
        'started_at' => '2026-12-19T07:01:00+03:00',
        'finished_at' => '2026-12-19T07:02:00+03:00',
        'stage' => 'collect',
        'status' => 'failed',
        'exit_code' => 1,
        'archive' => null,
        'archive_bytes' => null,
    ];
});

afterEach(function () {
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->temporaryStorage);
});

test('run history persists privately and deduplicates retries across instances', function () {
    $history = new RunHistory;
    $retry = array_replace($this->run, ['finished_at' => '2026-12-19T07:05:00+03:00', 'exit_code' => 2]);

    expect($history->recent())->toBeEmpty()
        ->and($history->latestBySource())->toBeEmpty()
        ->and($history->record($this->run))->toBeTrue()
        ->and(storage_path('app/private/agent-loop/state.sqlite'))->toBeFile()
        ->and((new RunHistory)->record($retry))->toBeFalse()
        ->and((new RunHistory)->recent())->toBe([$retry + ['occurrences' => 2]]);
});

test('distinct sources, slots, stages and statuses remain visible in completion order', function () {
    $history = new RunHistory;
    $published = array_replace($this->run, [
        'finished_at' => '2026-12-19T04:05:00+00:00',
        'stage' => 'archive',
        'status' => 'ok',
        'exit_code' => 0,
        'archive' => 'wb.tar',
        'archive_bytes' => 12345,
    ]);

    expect($history->record($published))->toBeTrue();
    foreach ([
        [],
        ['source' => 'ozon'],
        ['scheduled_for' => '2026-12-12T07:00:00+03:00'],
        ['stage' => 'generate'],
        ['status' => 'protected'],
    ] as $changes) {
        expect($history->record(array_replace($this->run, $changes)))->toBeTrue();
    }

    expect($history->recent())->toHaveCount(6)
        ->and($history->recent(1))->toBe([$published + ['occurrences' => 1]])
        ->and($history->recent(0))->toBeEmpty()
        ->and($history->latestBySource())->toEqual([
            'wb' => $published + ['occurrences' => 1],
            'ozon' => array_replace($this->run, ['source' => 'ozon', 'occurrences' => 1]),
        ]);
});

test('a broken history database raises an error instead of reporting a duplicate', function () {
    File::ensureDirectoryExists(storage_path('app/private/agent-loop'));
    File::put(storage_path('app/private/agent-loop/state.sqlite'), 'broken database');

    expect(fn () => (new RunHistory)->record($this->run))->toThrow(PDOException::class);
});

test('a repeated failure after recovery is visible without sending the same alert twice', function () {
    $history = new RunHistory;
    $history->record($this->run);
    $history->record(array_replace($this->run, ['status' => 'ok', 'stage' => 'archive', 'finished_at' => '2026-12-19T07:03:00+03:00']));
    expect($history->latestBySource()['wb']['status'])->toBe('ok');
    $retry = array_replace($this->run, ['finished_at' => '2026-12-19T07:04:00+03:00']);
    expect($history->record($retry))->toBeFalse()
        ->and($history->latestBySource()['wb']['status'])->toBe('failed')
        ->and($history->recent())->toHaveCount(2);
});

test('a failed handoff rolls back the reservation and a successful one is not repeated', function () {
    $history = new RunHistory;
    expect(fn () => $history->publishOnce('wb', 'slot', fn () => throw new RuntimeException('failed')))
        ->toThrow(RuntimeException::class, 'failed');
    $sent = 0;
    $publish = function () use (&$sent) {
        $sent++;
    };
    $history->publishOnce('wb', 'slot', $publish);
    (new RunHistory)->publishOnce('wb', 'slot', $publish);
    expect($sent)->toBe(1);
});
