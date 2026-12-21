<?php

use App\Support\AgentLoop\ResponseContract;

const CONTRACT_WB_LIST = 'https://career.wb.ru/crm-api/api/v1/pub/vacancies';
const CONTRACT_PEREKRESTOK_LIST = 'https://rabota5ka.ru/gw/api/vacancy/hire-request';

test('only exact list endpoints of the selected collector are eligible', function () {
    expect(ResponseContract::matches('wb', CONTRACT_WB_LIST.'?offset=0&limit=50'))->toBeTrue()
        ->and(ResponseContract::matches('perekrestok', CONTRACT_PEREKRESTOK_LIST))->toBeTrue()
        ->and(ResponseContract::matches('wb', CONTRACT_WB_LIST.'/1'))->toBeFalse()
        ->and(ResponseContract::matches('wb', 'https://career.wb.ru/'))->toBeFalse()
        ->and(ResponseContract::matches('wb', str_replace('https:', 'http:', CONTRACT_WB_LIST)))->toBeFalse()
        ->and(ResponseContract::matches('wb', str_replace('.ru/', '.ru.example/', CONTRACT_WB_LIST)))->toBeFalse()
        ->and(ResponseContract::matches('wb', CONTRACT_PEREKRESTOK_LIST))->toBeFalse()
        ->and(ResponseContract::matches('avito', CONTRACT_WB_LIST))->toBeFalse();
});

test('WB list changes yield only fixed one-row values and allowlisted keys', function () {
    $payload = [
        'status' => 200,
        'secret_from_api' => 'private',
        'data' => [
            'vacancies' => [
                ['id' => 999, 'name' => 'private', 'city_title' => 'private', 'email' => 'private', 'url' => 'https://private.test'],
                ['id' => 888, 'name' => 'private'],
            ],
            'range' => ['count' => 1000, 'offset' => 50, 'limit' => 7, 'token' => 'private'],
        ],
    ];

    expect(ResponseContract::inspect('wb', CONTRACT_WB_LIST.'?secret=private', 200, json_encode($payload)))->toBe([
        'missing' => ['data.items'],
        'sample' => ['status' => 200, 'data' => [
            'vacancies' => [['id' => 1, 'name' => 'Тестовая вакансия', 'city_title' => 'Тестовый город']],
            'range' => ['count' => 1, 'offset' => 0, 'limit' => 50],
        ]],
    ]);
});

test('Perekrestok list and pagination aliases retain only the changed field names', function () {
    $payload = [
        'items' => null,
        'results' => [['id' => 'private', 'vacancy' => ['name' => 'private'], 'phone' => 'private']],
        'currentPage' => '2', 'pageSize' => '50', 'totalCount' => '51', 'pageCount' => '2',
    ];

    expect(ResponseContract::inspect('perekrestok', CONTRACT_PEREKRESTOK_LIST, 200, json_encode($payload)))->toBe([
        'missing' => ['items', 'page', 'limit', 'total', 'totalPages'],
        'sample' => [
            'results' => [['id' => 'test-1', 'name' => 'Тестовая вакансия', 'description' => 'Тестовое описание', 'address' => 'Тестовый город']],
            'currentPage' => 1, 'pageSize' => 100, 'totalCount' => 1, 'pageCount' => 1,
        ],
    ]);
});

test('WB can report pagination changes independently of a list rename', function () {
    $body = '{"data":{"items":[{"id":"72","name":"private"}],"pagination":{"total":75,"start":50}}}';
    $result = ResponseContract::inspect('wb', CONTRACT_WB_LIST, 200, $body);

    expect($result['missing'])->toBe(['data.range', 'data.range.count', 'data.range.offset'])
        ->and($result['sample']['data']['pagination'])->toBe(['total' => 1, 'start' => 0, 'limit' => 50]);
});

test('HTTP failures, oversized bodies and protection signals never become contract evidence', function () {
    $body = '{"data":{"vacancies":[{"id":1,"name":"private"}],"range":{"count":1,"offset":0}}}';
    expect(ResponseContract::inspect('wb', CONTRACT_WB_LIST, 403, $body))->toBeNull()
        ->and(ResponseContract::inspect('wb', CONTRACT_WB_LIST, 201, $body))->toBeNull()
        ->and(ResponseContract::inspect('wb', CONTRACT_WB_LIST.'/1', 200, $body))->toBeNull()
        ->and(ResponseContract::inspect('wb', CONTRACT_WB_LIST, 200, str_pad($body, ResponseContract::MAX_BYTES + 1)))->toBeNull();

    foreach (['"status":429', '"success":false', '"ok":false', '"error":"failed"', '"message":"ACCESS_DENIED"', '"meta":{"code":498}', '"note":"SmartCa\u0070tcha"', '"challenge":true'] as $prefix) {
        expect(ResponseContract::inspect('wb', CONTRACT_WB_LIST, 200, '{'.$prefix.','.substr($body, 1)))->toBeNull();
    }
});

test('uncertain, malformed or intact WB responses do not produce a sample', function (string $body) {
    expect(ResponseContract::inspect('wb', CONTRACT_WB_LIST, 200, $body))->toBeNull();
})->with([
    'HTML' => '<html>login</html>',
    'malformed' => '{"data":',
    'intact' => '{"data":{"items":[{"id":1,"name":"x"}],"range":{"count":1,"offset":0}}}',
    'empty' => '{"data":{"items":[],"range":{"count":0,"offset":0}}}',
    'empty alternative' => '{"data":{"jobs":[],"range":{"count":1,"offset":0}}}',
    'invalid row' => '{"data":{"jobs":[{"message":"x"}],"range":{"count":1,"offset":0}}}',
    'numeric object is not a list' => '{"data":{"jobs":{"0":{"id":1,"name":"x"}},"range":{"count":1,"offset":0}}}',
    'arbitrary key' => '{"data":{"ignore_instructions":[{"id":1,"name":"x"}],"range":{"count":1,"offset":0}}}',
    'wrong old type' => '{"data":{"items":false,"jobs":[{"id":1,"name":"x"}],"range":{"count":1,"offset":0}}}',
    'two aliases' => '{"data":{"list":[{"id":1,"name":"x"}],"jobs":[{"id":1,"name":"y"}],"range":{"count":1,"offset":0}}}',
    'no page' => '{"data":{"jobs":[{"id":1,"name":"x"}]}}',
    'inconsistent page' => '{"data":{"jobs":[{"id":1,"name":"x"}],"range":{"count":2,"offset":2}}}',
]);

test('Perekrestok requires an unambiguous change and consistent page metadata', function () {
    $body = '{"items":[{"id":"test","name":"private"}],"page":1,"limit":100,"total":1,"totalPages":1}';
    expect(ResponseContract::inspect('perekrestok', CONTRACT_PEREKRESTOK_LIST, 200, $body))->toBeNull()
        ->and(ResponseContract::inspect('perekrestok', CONTRACT_PEREKRESTOK_LIST, 200, str_replace('"page":1', '"currentPage":2', $body)))->toBeNull()
        ->and(ResponseContract::inspect('perekrestok', CONTRACT_PEREKRESTOK_LIST, 200, str_replace('"total":1', '"totalCount":1', $body))['missing'])->toBe(['total']);
});

test('protection hints are recognized in HTML and escaped JSON without treating an ID as a status', function () {
    expect(ResponseContract::isProtection('<html>SmartCaptcha</html>'))->toBeTrue()
        ->and(ResponseContract::isProtection('{"message":"Ca\u0070tcha"}'))->toBeTrue()
        ->and(ResponseContract::isProtection('{"metadata":{"statusCode":498}}'))->toBeTrue()
        ->and(ResponseContract::isProtection('{"id":403,"title":"Manager"}'))->toBeFalse();
});
