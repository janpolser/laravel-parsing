<?php

namespace App\Services\Avito;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Illuminate\Support\Facades\Http;

class AvitoApi
{
    public const PAGE_SIZE = 35;

    public function __construct(private SearchUrl $searchUrl)
    {
    }

    public function fetch(int $locationId, int $page, int $categoryId = 111, ?string $query = null, ?string $proxy = null, int $timeout = 30): array
    {
        $url = $this->searchUrl->build($page, $locationId, $categoryId, $query);
        $options = ['allow_redirects' => false];
        $proxy = $proxy ?? $this->proxy();
        if ($proxy !== null) {
            $this->assertProxy($proxy);
            $options['proxy'] = $proxy;
        }
        $response = Http::accept('application/json')
            ->timeout($timeout)
            ->connectTimeout(min(10, $timeout))
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'])
            ->withOptions($options)
            ->get($url);
        $data = $response->json();
        $result = is_array($data) && is_array($data['result'] ?? null) ? $data['result'] : null;

        return [
            'status' => $response->status(),
            'retry_after' => $response->header('Retry-After'),
            'result' => $result,
            'items' => is_array($result['items'] ?? null) ? $result['items'] : [],
        ];
    }

    public function mapItems(array $items): array
    {
        $rows = [];
        foreach ($items as $entry) {
            if (! is_array($entry) || ($entry['type'] ?? null) !== 'item' || ! is_array($entry['value'] ?? null)) {
                continue;
            }
            $value = $entry['value'];
            $rawId = $value['id'] ?? null;
            if ((! is_int($rawId) && ! is_string($rawId)) || ! ctype_digit((string) $rawId) || (int) $rawId < 1) {
                continue;
            }
            if ((int) ($value['category']['id'] ?? 0) !== 111) {
                continue;
            }
            $title = trim((string) ($value['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $id = (string) $rawId;
            $seller = is_array($value['sellerInfo'] ?? null) ? $value['sellerInfo'] : [];
            $employerType = trim((string) ($seller['employerType'] ?? ''));
            if ($employerType !== '') {
                $skipTypes = array_map(
                    static fn ($type): string => mb_strtolower(trim((string) $type)),
                    (array) config('avito.skip_employer_types', ['Посредник'])
                );
                if (in_array(mb_strtolower($employerType), $skipTypes, true)) {
                    continue;
                }
            }
            $company = trim((string) ($seller['displayName'] ?? $seller['name'] ?? ''));
            $address = trim((string) ($value['address'] ?? ''));
            $location = $address !== '' ? $address : trim((string) ($value['location'] ?? ''));
            $time = $value['time'] ?? null;
            $published = is_int($time) || (is_string($time) && ctype_digit($time))
                ? CarbonImmutable::createFromTimestampUTC((int) $time)->format('Y-m-d H:i:s')
                : null;
            $description = trim((string) ($value['description'] ?? ''));

            $rows[] = [
                'source_id' => $id,
                'url' => 'https://www.avito.ru/'.$id,
                'title' => $title,
                'description' => $description !== '' ? $description : null,
                'company' => $company !== '' ? $company : null,
                'location' => $location !== '' ? $location : null,
                'source_published_at' => $published,
            ];
        }

        return $rows;
    }

    public static function counts(?array $result): array
    {
        $count = max(0, (int) ($result['count'] ?? $result['mainCount'] ?? 0));
        $total = max(0, (int) ($result['totalCount'] ?? $count));

        return ['count' => $count, 'total_count' => $total];
    }

    public static function pagesCount(int $count): int
    {
        return $count > 0 ? (int) ceil($count / self::PAGE_SIZE) : 0;
    }

    public static function firstPageHash(array $rows): string
    {
        return hash('sha256', implode(',', array_column($rows, 'source_id')));
    }

    public function proxies(): array
    {
        $raw = trim((string) getenv('AVITO_GATEWAY_URLS'));
        if ($raw === '') {
            $raw = trim((string) getenv('SCRAPER_PROXY_URLS'));
        }
        if ($raw === '') {
            $single = trim((string) getenv('AVITO_GATEWAY_URL'));
            $raw = $single;
        }
        $result = [];
        foreach (preg_split('/[,\n]/', $raw) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '' || in_array($entry, $result, true)) {
                continue;
            }
            $this->assertProxy($entry);
            $result[] = $entry;
        }

        return $result;
    }

    private function proxy(): ?string
    {
        return $this->proxies()[0] ?? null;
    }

    private function assertProxy(string $proxy): void
    {
        $parts = parse_url($proxy);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https', 'socks5', 'socks5h'], true)
            || empty($parts['host']) || empty($parts['port'])) {
            throw new InvalidArgumentException('Некорректный адрес шлюза Avito.');
        }
    }
}
