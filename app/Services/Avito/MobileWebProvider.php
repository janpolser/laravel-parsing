<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Фолбэк-источник: ключ в SSR/JS мобильной веб-версии Авито.
 */
class MobileWebProvider
{
    public function __construct(private ProxyPool $proxies) {}

    public function fetch(): ?string
    {
        $base = (string) config('avito.client_keys.mobile_web_url');

        if ($base === '') {
            return null;
        }

        try {
            $page = $this->request($base);

            if ($page === null) {
                return null;
            }

            foreach (array_slice($this->extractScriptUrls($page, $base), 0, 5) as $chunk) {
                $js = $this->request($chunk);
                if ($js !== null) {
                    $page .= "\n".$js;
                }
            }

            return $page;
        } catch (\Throwable $e) {
            Log::warning('Не удалось получить мобильную веб-версию Авито', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function request(string $url): ?string
    {
        $http = Http::timeout(25)->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 13; SM-G991B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'ru-RU,ru;q=0.9',
        ]);

        $proxy = $this->proxies->first();
        if ($proxy !== null) {
            $http = $http->withOptions(['proxy' => $proxy]);
        }

        $response = $http->get($url);

        return $response->successful() ? $response->body() : null;
    }

    /**
     * @return list<string>
     */
    private function extractScriptUrls(string $html, string $base): array
    {
        if (! preg_match_all('~<script[^>]+src=["\']([^"\']+\.js[^"\']*)["\']~i', $html, $matches)) {
            return [];
        }

        $urls = [];

        foreach ($matches[1] as $src) {
            if (str_starts_with($src, '//')) {
                $src = 'https:'.$src;
            } elseif (str_starts_with($src, '/')) {
                $src = rtrim($base, '/').$src;
            } elseif (! str_starts_with($src, 'http')) {
                continue;
            }

            $host = parse_url($src, PHP_URL_HOST);
            if ($host !== null && ! str_ends_with($host, 'avito.ru') && ! str_ends_with($host, 'avito.st')) {
                continue;
            }

            $urls[] = $src;
        }

        return array_values(array_unique($urls));
    }
}
