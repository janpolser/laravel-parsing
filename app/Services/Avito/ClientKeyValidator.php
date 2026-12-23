<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Проверяет кандидата живым запросом к мобильному API.
 *
 * Коды Авито (проверено 2026-12-18):
 *  - 200 + {"status":"ok"}          — ключ рабочий;
 *  - 403 + "Неизвестный ключ"        — ключ неверный/отозван;
 *  - 400 + "обновите приложение"     — ключ верный, но версия API устарела;
 *  - 429 / HTML-страница фаербола    — ключ не проверить, нужен другой шлюз/пауза.
 */
class ClientKeyValidator
{
    public const VALID = 'valid';

    public const INVALID = 'invalid';

    public const VERSION_EXPIRED = 'version_expired';

    public const BLOCKED = 'blocked';

    public const INCONCLUSIVE = 'inconclusive';

    public function __construct(private ProxyPool $proxies) {}

    /**
     * @return array{status: string, http: int, message: string}
     */
    public function validate(string $key, int $apiVersion, ?string $proxy = null): array
    {
        $url = $this->baseUrl().'/api/'.max(1, $apiVersion).'/items';
        $fixedProxy = $proxy !== null && trim($proxy) !== '' ? trim($proxy) : null;
        $configured = $fixedProxy === null && $this->proxies->configured();
        $attempts = $fixedProxy !== null ? 1 : ($configured ? max(1, count($this->proxies->all())) : 1);
        $tried = [];
        $last = ['status' => self::BLOCKED, 'http' => 0, 'message' => 'Все шлюзы Avito временно недоступны'];

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $proxy = $fixedProxy ?? ($configured ? $this->proxies->next() : null);
            if ($configured && $proxy === null) {
                return $last;
            }
            if ($proxy !== null && in_array($proxy, $tried, true)) {
                return $last;
            }
            $tried[] = $proxy;

            try {
                $response = $this->http($proxy)->get($url, [
                    'key' => $key,
                    'query' => 'avito',
                    'limit' => 1,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Проверка ключа Авито сорвалась', ['version' => $apiVersion, 'error' => $e->getMessage()]);
                if ($proxy !== null) {
                    $this->proxies->markBlocked($proxy, null, 'network');
                }
                $last = ['status' => self::INCONCLUSIVE, 'http' => 0, 'message' => $e->getMessage()];
                continue;
            }

            $http = $response->status();
            $body = $response->body();
            $json = $response->json();
            $jsonMessage = is_array($json) ? (string) ($json['error']['message'] ?? $json['message'] ?? '') : '';
            $message = mb_substr(trim(strip_tags($jsonMessage !== '' ? $jsonMessage : $body)), 0, 200);

            if (AvitoResponse::isBlocked($http, $body, $response->header('x-firewall-show-captcha'))) {
                if ($proxy !== null) {
                    $this->proxies->markBlocked($proxy, $response->header('Retry-After'), $http === 429 ? '429' : '403');
                }
                $last = ['status' => self::BLOCKED, 'http' => $http, 'message' => $message];

                continue;
            }

            if ($proxy !== null) {
                $this->proxies->markSuccess($proxy);
            }

            if (AvitoResponse::isUnknownKey($http, $body)) {
                return ['status' => self::INVALID, 'http' => $http, 'message' => 'Неизвестный ключ'];
            }

            if (AvitoResponse::isVersionExpired($http, $body)) {
                return ['status' => self::VERSION_EXPIRED, 'http' => $http, 'message' => 'Версия API устарела'];
            }

            if ($http === 200) {
                if (is_array($json) && (($json['status'] ?? null) === 'ok' || isset($json['result']))) {
                    return ['status' => self::VALID, 'http' => $http, 'message' => 'ok'];
                }

                return ['status' => self::INCONCLUSIVE, 'http' => $http, 'message' => $message];
            }

            return ['status' => self::INCONCLUSIVE, 'http' => $http, 'message' => $message];
        }

        return $last;
    }

    /**
     * @return array{status: string, version: ?int, http: int, message: string}
     */
    public function probeVersion(string $key, int $fromVersion, ?string $proxy = null): array
    {
        $maxVersion = min(
            (int) config('avito.mobile_api.max_api_version', 60),
            max(1, $fromVersion) + 20,
        );

        for ($version = max(1, $fromVersion); $version <= $maxVersion; $version++) {
            $result = $this->validate($key, $version, $proxy);

            if ($result['status'] === self::VALID) {
                return ['status' => self::VALID, 'version' => $version] + $result;
            }

            if ($result['status'] === self::BLOCKED) {
                return ['status' => self::BLOCKED, 'version' => null] + $result;
            }

            if ($result['status'] === self::INVALID) {
                return ['status' => self::INVALID, 'version' => null] + $result;
            }
        }

        return ['status' => self::INCONCLUSIVE, 'version' => null, 'http' => 0, 'message' => 'Рабочая версия не найдена'];
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('avito.mobile_api.host'), '/');
    }

    private function http(?string $proxy = null)
    {
        $appVersion = (string) config('avito.mobile_api.app_version');

        $http = Http::timeout((int) config('avito.mobile_api.timeout', 30))
            ->withHeaders([
                'User-Agent' => str_replace('{app_version}', $appVersion, 'Avito/{app_version} (Android 13; SM-G991B)'),
                'Accept' => 'application/json',
                'Accept-Language' => 'ru-RU,ru;q=0.9',
                'X-Mob-App' => 'avito',
                'X-Platform-Type' => 'android',
                'X-Mob-App-Ver' => $appVersion,
                'X-App-Info' => $appVersion.' ('.config('avito.mobile_api.app_build', '4686').')',
            ]);

        if ($proxy !== null) {
            $http = $http->withOptions(['proxy' => $proxy]);
        }

        return $http;
    }
}
