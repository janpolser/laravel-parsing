<?php

use App\Support\AgentLoop\FeedMonitor;
use App\Support\AgentLoop\IncidentCapture;
use App\Support\AgentLoop\RunHistory;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(Tests\TestCase::class);

const INCIDENT_WB_URL = 'https://career.wb.ru/crm-api/api/v1/pub/vacancies';
const INCIDENT_WB_PAYLOAD = ['data' => [
    'vacancies' => [['id' => 999, 'name' => 'private-title', 'token' => 'private-token']],
    'range' => ['count' => 1, 'offset' => 0],
]];

beforeEach(function () {
    Http::preventStrayRequests();
    Log::spy();
    Carbon::setTestNow('2026-12-19 07:04:00 Europe/Moscow');
    $this->originalStorage = storage_path();
    $this->testStorage = sys_get_temp_dir().'/agent-loop-capture-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->testStorage);
    $this->outbox = storage_path('test-outbox');
    config(['agent_loop.outbox' => $this->outbox, 'feed_request_pacing.enabled' => false]);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->testStorage);
});

// Bootstrap a real child collector under the wrapper's environment. Every request is local to Http::fake.
function incidentCollectorSandbox(string $scenario = 'schema'): string
{
    $root = storage_path('sandbox');
    File::ensureDirectoryExists($root.'/agent-loop/config');
    File::copy(base_path('agent-loop/config/sources.json'), $root.'/agent-loop/config/sources.json');
    File::put($root.'/scenario', $scenario);
    File::put($root.'/artisan', '<?php $project = '.var_export(base_path(), true).';'.PHP_EOL.<<<'PHP'
        use Illuminate\Contracts\Console\Kernel;
        use Illuminate\Support\Facades\Http;
        use Symfony\Component\Console\Input\ArgvInput;
        use Symfony\Component\Console\Output\ConsoleOutput;

        define('LARAVEL_START', microtime(true));
        require $project.'/vendor/autoload.php';
        $app = require $project.'/bootstrap/app.php';
        $app->useStoragePath(dirname(__DIR__));
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
        $kernel->rerouteSymfonyCommandEvents();
        config(['feed_request_pacing.enabled' => false, 'logging.default' => 'stderr']);
        Http::preventStrayRequests();
        $scenario = file_get_contents(__DIR__.'/scenario');
        $list = Http::sequence();
        if ($scenario === 'connection') {
            $list->pushFailedConnection();
        }
        Http::fake([
            'https://career.wb.ru/' => Http::response($scenario === 'captcha' ? '<html>SmartCaptcha</html>' : '<html/>'),
            'https://career.wb.ru/crm-api/api/v1/pub/vacancies?*' => Http::response(['data' => [
                'vacancies' => [['id' => 999, 'name' => 'private-title', 'token' => 'private-token']],
                'range' => ['count' => 1, 'offset' => 0],
            ]]),
            'https://rabota5ka.ru/gw/api/vacancy/hire-request?*' => $list->push([
                'jobs' => [['id' => 'private-id', 'name' => 'private-title', 'email' => 'private-email']],
                'page' => 1, 'limit' => 100, 'total' => 1, 'totalPages' => 1,
            ]),
        ]);
        exit($kernel->handle(new ArgvInput, new ConsoleOutput));
        PHP);

    return $root;
}

test('the scheduled collector hands only synthetic data to the monitor and deduplicates a claimed job', function (string $command, string $source, string $slot, string $key) {
    $project = base_path();
    $root = incidentCollectorSandbox();
    try {
        app()->setBasePath($root);
        $this->artisan('feeds:scheduled', ['parser' => $command])->assertFailed();
        $files = glob($this->outbox.'/*.json');
        expect($files)->toHaveCount(1);
        $json = File::get($files[0]);
        $job = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        expect(array_keys($job))->toBe(['source', 'scheduled_for', 'parser_sha256', 'missing', 'sample'])
            ->and($job['parser_sha256'])->toMatch('/^[a-f0-9]{64}$/')
            ->and($job)->toMatchArray(['source' => $source, 'scheduled_for' => $slot, 'missing' => [$key]])
            ->and($json)->not->toContain('private-')
            ->and($job['sample']['data']['vacancies'][0]['id'] ?? $job['sample']['jobs'][0]['id'])->toBe($source === 'wb' ? 1 : 'test-1')
            ->and(glob(storage_path('app/private/agent-loop/capture/*.json')))->toBe([]);
        File::delete($files[0]);
        $this->artisan('feeds:scheduled', ['parser' => $command])->assertFailed();
        $runs = (new RunHistory)->recent();
        expect($runs)->toHaveCount(1)
            ->and($runs[0]['status'])->toBe('schema_suspected')
            ->and(glob($this->outbox.'/*.json'))->toBe([])
            ->and(glob(storage_path('app/private/agent-loop/capture/*.json')))->toBe([]);
    } finally {
        app()->setBasePath($project);
    }
})->with([
    ['wb:collect-wb-vacancies', 'wb', '2026-12-19T07:00:00+03:00', 'data.items'],
    ['perekrestok:collect-vacancies', 'perekrestok', '2026-12-14T07:00:00+03:00', 'items'],
]);

test('a protected warmup or a failed connection vetoes a subsequent changed list', function (string $command, string $scenario) {
    $project = base_path();
    $root = incidentCollectorSandbox($scenario);
    try {
        app()->setBasePath($root);
        $this->artisan('feeds:scheduled', ['parser' => $command])
            ->expectsOutputToContain($scenario === 'captcha' ? 'Некорректный ответ списка' : 'В ответе API нет массива items')
            ->assertExitCode(1);
        expect(glob($this->outbox.'/*.json'))->toBe([])
            ->and(glob(storage_path('app/private/agent-loop/capture/*.json')))->toBe([]);
    } finally {
        app()->setBasePath($project);
    }
})->with([
    ['wb:collect-wb-vacancies', 'captcha'],
    ['perekrestok:collect-vacancies', 'connection'],
]);

test('manual invocations and unsupported sources produce no capture', function () {
    Http::fake([
        'https://career.wb.ru/' => Http::response('<html/>'),
        INCIDENT_WB_URL.'?*' => Http::response(INCIDENT_WB_PAYLOAD),
    ]);
    $this->artisan('wb:collect-wb-vacancies')->assertFailed();
    Http::assertSentCount(2);
    expect(IncidentCapture::start('avito'))->toBeNull()
        ->and(IncidentCapture::start('magnit'))->toBeNull()
        ->and(storage_path('app/private/agent-loop'))->not->toBeDirectory()
        ->and($this->outbox)->not->toBeDirectory();
});

test('a protection response invalidates earlier and later samples from the same run', function () {
    $capture = IncidentCapture::start('wb');
    Event::listen(ResponseReceived::class, $capture->observe(...));
    Http::fakeSequence()->push(INCIDENT_WB_PAYLOAD)->push([], 403)->push(INCIDENT_WB_PAYLOAD);
    $response = Http::get(INCIDENT_WB_URL);
    expect($response->json())->toBe(INCIDENT_WB_PAYLOAD)
        ->and(glob(storage_path('app/private/agent-loop/capture/*.json')))->toHaveCount(1);
    Http::get(INCIDENT_WB_URL);
    Http::get(INCIDENT_WB_URL);
    app(FeedMonitor::class)->finished('wb', '0 7 * * 6', now(), 'collect', 1, 'Некорректный ответ списка', [], $capture);
    expect(glob(storage_path('app/private/agent-loop/capture/*.json')))->toBe([])
        ->and(glob($this->outbox.'/*.json'))->toBe([]);
});

test('non-schema outcomes cancel only pending work for the same source up to the affected slot', function (string $stage, int $code, string $output, string $expected) {
    $capture = IncidentCapture::start('wb');
    Event::listen(ResponseReceived::class, $capture->observe(...));
    Http::fake([INCIDENT_WB_URL => Http::response(INCIDENT_WB_PAYLOAD)]);
    Http::get(INCIDENT_WB_URL);
    File::ensureDirectoryExists($this->outbox);
    foreach (['wb-20261212-0700', 'wb-20261219-0700', 'wb-20261226-0700', 'perekrestok-20261214-0700'] as $name) {
        File::put($this->outbox.'/'.$name.'.json', '{}');
    }
    if ($code === 0) {
        File::ensureDirectoryExists(storage_path('app/public/wb/latest'));
        File::put(storage_path('app/public/wb/latest/new.tar'), 'published');
    }

    app(FeedMonitor::class)->finished('wb', '0 7 * * 6', now(), $stage, $code, $output, [], $capture);
    expect((new RunHistory)->recent()[0]['status'])->toBe($expected)
        ->and(array_map('basename', glob($this->outbox.'/*.json')))->toBe(['perekrestok-20261214-0700.json', 'wb-20261226-0700.json']);
})->with([
    ['collect', 1, 'HTTP 429', 'protected'],
    ['collect', 1, 'Could not resolve host', 'infra'],
    ['collect', 1, 'unknown', 'unknown'],
    ['generate', 1, 'Некорректный ответ списка', 'generate_failed'],
    ['archive', 1, 'Некорректный ответ списка', 'archive_failed'],
    ['archive', 0, '', 'ok'],
]);

test('an unwritable outbox preserves the real collector failure and cleans transient data', function () {
    $project = base_path();
    $root = incidentCollectorSandbox();
    File::put($this->outbox, 'not a directory');
    try {
        app()->setBasePath($root);
        $this->artisan('feeds:scheduled', ['parser' => 'wb:collect-wb-vacancies'])
            ->expectsOutputToContain('Некорректный ответ списка')->assertExitCode(1);
        expect((new RunHistory)->recent()[0]['status'])->toBe('schema_suspected')
            ->and(File::get($this->outbox))->toBe('not a directory')
            ->and(glob(storage_path('app/private/agent-loop/capture/*.json')))->toBe([]);
    } finally {
        app()->setBasePath($project);
    }
});
