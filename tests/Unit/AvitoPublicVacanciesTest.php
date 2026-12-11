<?php

use App\Services\Avito\PublicVacancies;

it('extracts distinct public vacancies without tracking parameters', function () {
    $html = '<a data-marker="item-title" href="https://other.invalid/city/vakansii/test_1">Чужая</a>
        <a data-marker="item-title" href="/city/rezume/other_2">Резюме</a>
        <a data-marker="item-title" href="/moskva/vakansii/operator_42?tracking=xyz"><h2>Оператор</h2></a>
        <a data-marker="item-title" href="/moskva/vakansii/operator_42">Оператор</a>';
    expect((new PublicVacancies)->extract($html, 10))->toBe([
        ['source_id' => '42', 'title' => 'Оператор', 'url' => 'https://www.avito.ru/moskva/vakansii/operator_42'],
    ]);
    expect((new PublicVacancies)->extract('<title>Проверка доступа</title>', 10))->toBe([]);
});
