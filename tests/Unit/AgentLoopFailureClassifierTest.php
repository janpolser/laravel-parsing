<?php

use App\Support\AgentLoop\FailureClassifier;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->originalStorage = storage_path();
    $this->testStorage = sys_get_temp_dir().'/agent-loop-classifier-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->testStorage);
});

afterEach(function () {
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->testStorage);
});

test('protection markers take precedence only for their own collector and remain untouched', function (string $source, string $marker) {
    File::ensureDirectoryExists(storage_path('app/private'));
    $path = storage_path('app/private/'.$marker);
    File::put($path, '1');
    $classifier = new FailureClassifier;
    $output = 'Некорректный ответ от API';

    expect($classifier->classify($source, $output))->toBe('protected')
        ->and($classifier->classify('wb', $output))->toBe('schema_suspected')
        ->and(File::get($path))->toBe('1');
})->with([
    ['hirehi', 'hirehi.disabled'],
    ['hirehi', 'hirehi.pause_until'],
    ['hirehi', 'hirehi.probe_completed'],
    ['gossluzhba', 'gossluzhba.disabled'],
]);

test('collector failures use explicit signals before suggesting an API change', function (string $source, string $output, string $expected) {
    expect((new FailureClassifier)->classify($source, $output))->toBe($expected);
})->with([
    ['wb', 'HTTP 403 при запросе offset=0', 'protected'],
    ['magnit', 'Ошибка HTTP (429) на попытке 1', 'protected'],
    ['wb', "Warmup status: 498\nНекорректный ответ списка на offset=0", 'protected'],
    ['hirehi', 'Ошибка при запросе страницы 3: 429', 'protected'],
    ['yandex', 'SmartCaptcha. API вернул невалидный JSON.', 'protected'],
    ['gossluzhba', 'Cannot fetch list page 1: cURL error 7: Failed to connect to 127.0.0.1 port 19080', 'infra'],
    ['wb', "Could not resolve host: example.test\nНекорректный JSON", 'infra'],
    ['hirehi', 'Таймаут при подключении к API', 'infra'],
    ['gossluzhba', 'Proxy connection failed: connection timeout', 'infra'],
    ['gossluzhba', 'DNS resolution failed', 'infra'],
    ['lenta', 'HTTP 503 для города 403, страницы 1', 'infra'],
    ['gossluzhba', 'Gossluzhba уже собирается другим процессом.', 'running'],
    ['hirehi', 'Сбор с такими параметрами уже выполняется', 'running'],
    ['wb', 'Сбор WB не завершён: Некорректный ответ списка на offset=429', 'schema_suspected'],
    ['gossluzhba', 'Invalid vacancies payload on page 403', 'schema_suspected'],
    ['perekrestok', 'В ответе API нет массива items', 'schema_suspected'],
    ['yandex', 'Остановлено: в ответе нет массива results.', 'schema_suspected'],
    ['wb', 'Страница: offset=403, получено: 429, всего: 498', 'unknown'],
    ['wb', 'HTTP 404 при запросе вакансии ID=429', 'unknown'],
    ['wb', 'HTTP 200 при запросе offset=403', 'unknown'],
    ['wb', 'ID=498: заблокирован доступ к файлу', 'unknown'],
    ['wb', 'Каталог пуст — предыдущий XML сохранён.', 'unknown'],
    ['dixy', 'Некорректные параметры запуска', 'unknown'],
    ['yandex', '', 'unknown'],
]);
