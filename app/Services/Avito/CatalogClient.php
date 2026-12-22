<?php

namespace App\Services\Avito;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP-клиент служебных разделов app.avito.ru (локации и дерево категорий).
 *
 * Это не мобильный поиск вакансий, поэтому ключ передаётся вызывающим кодом
 * только для эндпоинтов, которые его требуют. Запросы идут через те же
 * шлюзы, что и сбор вакансий; при ошибке шлюза клиент пробует следующий.
 */
class CatalogClient
{
    public function __construct(private ProxyPool $proxies) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array<int|string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        $base = rtrim((string) config('avito.mobile_api.host', 'https://app.avito.ru'), '/');
        $url = $base.'/'.ltrim($path, '/');

        $gateways = array_values(array_filter(array_map('trim', preg_split('/[,\n]/', $this->gatewayList()) ?: [])));
        $attempts = max(3, count($gateways) * 2);
        $lastError = 'неизвестная ошибка';

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $proxy = $gateways !== [] ? $gateways[$attempt % count($gateways)] : null;

            try {
                $http = Http::acceptJson()
                    ->timeout((int) config('avito.mobile_api.timeout', 30))
                    ->connectTimeout(10)
                    ->withHeaders([
                        'Accept-Language' => 'ru-RU,ru;q=0.9',
                        'X-Requested-With' => 'XMLHttpRequest',
                        'X-Source' => 'client-browser',
                    ]);

                if ($proxy !== null) {
                    $http = $http->withOptions(['proxy' => $proxy]);
                }

                $response = $http->get($url, $query);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();

                if ($proxy !== null && method_exists($this->proxies, 'markBlocked')) {
                    $this->proxies->markBlocked($proxy, null, 'network');
                }
                usleep(200000);

                continue;
            }

            if ($this->shouldRetry($response)) {
                $lastError = 'HTTP '.$response->status();

                if ($proxy !== null && method_exists($this->proxies, 'markBlocked')) {
                    $this->proxies->markBlocked(
                        $proxy,
                        $response->header('Retry-After'),
                        $response->status() === 429 ? '429' : '403'
                    );
                }
                usleep(200000);

                continue;
            }

            if (! $response->successful()) {
                throw new \RuntimeException(sprintf(
                    'Avito вернул HTTP %d для %s: %s',
                    $response->status(),
                    $path,
                    mb_substr(trim(strip_tags($response->body())), 0, 200)
                ));
            }

            if ($proxy !== null && method_exists($this->proxies, 'markSuccess')) {
                $this->proxies->markSuccess($proxy);
            }

            $json = $response->json();
            if (! is_array($json)) {
                throw new \RuntimeException('Avito вернул некорректный JSON для '.$path);
            }

            return $json;
        }

        throw new \RuntimeException(sprintf('Не удалось получить %s: %s', $path, $lastError));
    }

    private function gatewayList(): string
    {
        $raw = trim((string) getenv('AVITO_GATEWAY_URLS'));
        if ($raw === '') {
            $raw = trim((string) getenv('AVITO_GATEWAY_URL'));
        }
        if ($raw === '') {
            $raw = trim((string) getenv('SCRAPER_PROXY_URLS'));
        }

        return $raw;
    }

    private function shouldRetry(Response $response): bool
    {
        $status = $response->status();

        return in_array($status, [403, 429, 500, 502, 503, 504], true);
    }
}
