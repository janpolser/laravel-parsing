<?php

namespace App\Services\Avito;

use DOMDocument;
use DOMXPath;

class PublicVacancies
{
    public function extract(string $html, int $limit): array
    {
        if (trim($html) === '') {
            return [];
        }

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $rows = [];
        foreach ($xpath->query('//a[@href and @data-marker="item-title"]') as $link) {
            $parts = parse_url($link->getAttribute('href'));
            if ($parts === false || ! in_array(strtolower($parts['host'] ?? 'www.avito.ru'), ['avito.ru', 'www.avito.ru'], true)
                || ($parts['scheme'] ?? 'https') !== 'https') {
                continue;
            }
            $path = $parts['path'] ?? '';
            if (! preg_match('~^/[^/]+/vakansii/[^/]+_([1-9][0-9]*)/?$~uD', $path, $match)) {
                continue;
            }
            $title = trim($link->textContent);
            if ($title === '') {
                continue;
            }
            $rows[$match[1]] = ['source_id' => $match[1], 'title' => $title, 'url' => 'https://www.avito.ru'.$path];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return array_values($rows);
    }
}
