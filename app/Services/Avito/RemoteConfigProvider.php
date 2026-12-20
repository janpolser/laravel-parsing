<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Пробует забрать remote config приложения, где лежит mobileApiKey.
 *
 * Контракт `/api/4/config/get` не документирован, поэтому перебираем
 * несколько наборов параметров и берём первый ответ с полем ключа.
 */
class RemoteConfigProvider
{
    private const PATHS = [
        '/api/4/config/get',
    ];

    public function __construct(private ProxyPool $proxies) {}

    public function fetch(): ?string
    {
        $host = rtrim((string) config('avito.mobile_api.host'), '/');
        $appVersion = (string) config('avito.mobile_api.app_version');

        foreach (self::PATHS as $path) {
            foreach ($this->parameterSets($appVersion) as $parameters) {
                $body = $this->request($host.$path, $parameters);

                if ($body !== null && (str_contains($body, 'mobileApiKey') || str_contains($body, 'mobile_api_key'))) {
                    return $body;
                }
            }
        }

        return null;
    }

    /**
     * @return list<array<string, string|int>>
     */
    private function parameterSets(string $appVersion): array
    {
        return [
            ['appId' => 1, 'appVersion' => $appVersion, 'platform' => 'android'],
            ['appId' => 1, 'version' => $appVersion, 'platform' => 'android'],
            ['appId' => 1, 'appVersion' => $appVersion],
            ['appId' => 1],
            [],
        ];
    }

    /**
     * @param  array<string, string|int>  $parameters
     */
    private function request(string $url, array $parameters): ?string
    {
        try {
            $appVersion = (string) config('avito.mobile_api.app_version');

            $http = Http::timeout(15)->withHeaders([
                'User-Agent' => str_replace('{app_version}', $appVersion, 'Avito/{app_version} (Android 13; SM-G991B)'),
                'Accept' => 'application/json',
                'X-Mob-App' => 'avito',
                'X-Platform-Type' => 'android',
                'X-Mob-App-Ver' => $appVersion,
            ]);

            $key = trim((string) config('avito.api_key', ''));
            if ($key !== '') {
                $parameters['key'] = $key;
            }

            $proxy = $this->proxies->first();
            if ($proxy !== null) {
                $http = $http->withOptions(['proxy' => $proxy]);
            }

            $response = $http->get($url, $parameters);

            return $response->successful() ? $response->body() : null;
        } catch (\Throwable $e) {
            Log::debug('Remote config Авито недоступен', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
