<?php

use App\Services\Avito\ClientKeyExtractor;

uses(Tests\TestCase::class);

function makeAvitoKeyArchive(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'avito-apk-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();

    return $path;
}

it('ставит ключ из query-параметра выше безымянных совпадений', function (): void {
    $valid = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    $noise = '00b97f6db4bc762418eec75e317a1df01d683d4cde';

    $path = makeAvitoKeyArchive([
        'classes.dex' => "https://app.avito.ru/api/11/items?key={$valid}&query=test\x00{$noise}\x00",
        'res/drawable/icon.png' => str_repeat("\x89PNG", 20),
        'assets/config.json' => '{"mobileApiKey":"00951fa3477c61043aadfa858627823442"}',
    ]);

    try {
        $candidates = (new ClientKeyExtractor)->extractFromApk($path);

        expect(array_key_first($candidates))->toBe($valid)
            ->and($candidates)->toHaveKey('00951fa3477c61043aadfa858627823442')
            ->and($candidates)->toHaveKey($noise)
            ->and($candidates[$valid])->toBeGreaterThan($candidates[$noise]);
    } finally {
        @unlink($path);
    }
});

it('заглядывает во вложенный apk внутри xapk', function (): void {
    $key = 'af0deccbgcgidddjgnvljitntccdduijhdinfgjgfjir';
    $inner = makeAvitoKeyArchive(['classes2.dex' => "?key={$key}"]);
    $outer = makeAvitoKeyArchive(['base.apk' => (string) file_get_contents($inner)]);

    try {
        $candidates = (new ClientKeyExtractor)->extractFromApk($outer);

        expect($candidates)->toHaveKey($key);
    } finally {
        @unlink($inner);
        @unlink($outer);
    }
});

it('не считает ключом чистые цифры', function (): void {
    $candidates = (new ClientKeyExtractor)->extractFromHtml(
        '<a href="/api/9/items?key=123456789012345678901234567890123">1</a>',
    );

    expect($candidates)->not->toHaveKey('123456789012345678901234567890123');
});
