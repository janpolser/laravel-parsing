<?php

namespace App\Services\Avito;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class AvitoApi
{
    public const PAGE_SIZE = 35;

    public function __construct(
        private SearchUrl $searchUrl,
        private ClientKeyManager $keys,
        private ProxyPool $proxies,
        private ProxyIpTracker $ipTracker,
    ) {}

    /**
     * @return array{status: int, retry_after: ?string, result: ?array, items: array, failure_kind: string}
     */
    public function fetch(int $locationId, int $page, int $categoryId = 111, ?string $query = null, ?string $proxy = null, int $timeout = 30): array
    {
        $explicitProxy = $proxy !== null;
        $configured = $this->proxies->configured();

        if (! $explicitProxy) {
            if ($configured) {
                $proxy = $this->proxies->next();
                if ($proxy === null) {
                    throw new GatewayUnavailableException('Все шлюзы Avito временно недоступны.');
                }
            } else {
                $proxy = null;
            }
        }

        $filters = $this->categoryFilters($categoryId);
        $apiCategoryId = $filters === null ? $categoryId : 111;

        $triedProxies = [];
        $keyRetried = false;
        $keyModel = $this->proxyKey($proxy);
        if ($keyModel === null) {
            return $this->keyFailure($proxy);
        }
        $currentKey = $keyModel->key;
        $version = max(1, (int) $keyModel->api_version);

        while (true) {
            $triedProxies[] = $proxy;
            $url = $this->searchUrl->build($page, $locationId, $apiCategoryId, $query, $currentKey, $version, $filters);
            $options = ['allow_redirects' => false];
            if ($proxy !== null) {
                $this->assertProxy($proxy);
                $options['proxy'] = $proxy;
            }

            try {
                $response = $this->send($url, $options, $timeout);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                if ($proxy !== null) {
                    $this->proxies->markBlocked($proxy, null, 'network');
                }
                if (! $explicitProxy && $configured) {
                    $next = $this->proxies->next();
                    if ($next !== null && ! in_array($next, $triedProxies, true)) {
                        $proxy = $next;
                        $keyModel = $this->proxyKey($proxy);
                        if ($keyModel === null) {
                            return $this->keyFailure($proxy);
                        }
                        $currentKey = $keyModel->key;
                        $version = max(1, (int) $keyModel->api_version);

                        continue;
                    }
                }

                throw $e;
            } catch (\Illuminate\Http\Client\RequestException $e) {
                $failedResponse = $e->response;
                $failedStatus = $failedResponse->status();
                if ($proxy !== null) {
                    $this->proxies->markBlocked(
                        $proxy,
                        $failedResponse->header('Retry-After'),
                        $failedStatus === 429 ? '429' : ($failedStatus === 403 ? '403' : 'network')
                    );
                }
                if (! $explicitProxy && $configured) {
                    $next = $this->proxies->next();
                    if ($next !== null && ! in_array($next, $triedProxies, true)) {
                        $proxy = $next;
                        $keyModel = $this->proxyKey($proxy);
                        if ($keyModel === null) {
                            return $this->keyFailure($proxy);
                        }
                        $currentKey = $keyModel->key;
                        $version = max(1, (int) $keyModel->api_version);

                        continue;
                    }
                }

                return $this->result(
                    $failedResponse,
                    $failedStatus === 429 ? 'rate_limited' : ($failedStatus === 403 ? 'gateway' : 'http'),
                    $proxy
                );
            }

            $status = $response->status();
            $body = $response->body();

            if ($status === 200) {
                if ($proxy !== null) {
                    $this->proxies->markSuccess($proxy);
                }
                $this->keys->markUsed($currentKey, $proxy);

                return $this->result($response, 'ok', $proxy);
            }

            if (AvitoResponse::isUnknownKey($status, $body)) {
                if ($currentKey !== null && ! $keyRetried) {
                    $this->keys->markRejected($currentKey, true, $proxy);
                    $fresh = $this->keys->nextKeyExcluding($currentKey, $proxy);

                    if ($fresh !== null) {
                        $currentKey = $fresh->key;
                        $version = max(1, (int) $fresh->api_version);
                        $keyRetried = true;

                        continue;
                    }

                    if (! $explicitProxy && $configured) {
                        $next = $this->proxies->next();
                        if ($next !== null && ! in_array($next, $triedProxies, true)) {
                            $nextKey = $this->proxyKey($next);
                            if ($nextKey !== null) {
                                $proxy = $next;
                                $currentKey = $nextKey->key;
                                $version = max(1, (int) $nextKey->api_version);
                                $keyRetried = true;

                                continue;
                            }
                        }
                    }
                }

                return $this->result($response, 'key', $proxy);
            }

            if (AvitoResponse::isVersionExpired($status, $body)) {
                if ($proxy !== null) {
                    $this->proxies->markSuccess($proxy);
                }

                return $this->result($response, 'version', $proxy);
            }

            if (AvitoResponse::isBlocked($status, $body, $response->header('x-firewall-show-captcha'))) {
                if ($proxy !== null) {
                    $this->proxies->markBlocked($proxy, $response->header('Retry-After'), $status === 429 ? '429' : '403');
                }

                if (! $explicitProxy && $configured) {
                    $next = $this->proxies->next();
                    if ($next !== null && ! in_array($next, $triedProxies, true)) {
                        $proxy = $next;
                        $keyModel = $this->proxyKey($proxy);
                        if ($keyModel === null) {
                            return $this->keyFailure($proxy);
                        }
                        $currentKey = $keyModel->key;
                        $version = max(1, (int) $keyModel->api_version);

                        continue;
                    }
                }

                return $this->result($response, $status === 429 ? 'rate_limited' : 'gateway', $proxy);
            }

            if ($proxy !== null) {
                $this->proxies->markSuccess($proxy);
            }

            return $this->result($response, 'http', $proxy);
        }
    }

    /**
     * @return \App\Models\AvitoClientKey|null
     */
    private function proxyKey(?string $proxy): ?\App\Models\AvitoClientKey
    {
        if (! (bool) config('avito.client_keys.auto_refresh', false)) {
            return $this->keys->current($proxy);
        }

        if ($proxy !== null && $this->ipTracker->sync($proxy)) {
            $this->keys->markStaleForProxy($proxy);
            $recovered = $this->keys->recoverStaleForProxy($proxy);
            if ($recovered === null) {
                $this->keys->dispatchRefresh($proxy);

                return null;
            }

            return $recovered;
        }

        $current = $this->keys->current($proxy);
        if ($current === null && $proxy !== null) {
            $recovered = $this->keys->recoverStaleForProxy($proxy);
            if ($recovered !== null) {
                return $recovered;
            }
            $this->keys->dispatchRefresh($proxy);
        }

        return $current;
    }

    /**
     * @return array{status: int, retry_after: ?string, result: ?array, items: array, failure_kind: string, proxy: ?string}
     */
    private function keyFailure(?string $proxy): array
    {
        return [
            'status' => 0,
            'retry_after' => null,
            'result' => null,
            'items' => [],
            'failure_kind' => 'key',
            'proxy' => $proxy,
        ];
    }

    /**
     * @return array{status: int, retry_after: ?string, result: ?array, items: array, failure_kind: string, proxy: ?string}
     */
    private function result(\Illuminate\Http\Client\Response $response, string $failureKind, ?string $proxy = null): array
    {
        $data = $response->json();
        $result = is_array($data) && is_array($data['result'] ?? null) ? $data['result'] : null;

        return [
            'status' => $response->status(),
            'retry_after' => $response->header('Retry-After'),
            'result' => $result,
            'items' => is_array($result['items'] ?? null) ? $result['items'] : [],
            'failure_kind' => $failureKind,
            'proxy' => $proxy,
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
            $userKey = trim((string) ($seller['userKey'] ?? ''));
            if ($userKey === '' && is_string($seller['link'] ?? null)) {
                $query = parse_url($seller['link'], PHP_URL_QUERY);
                if (is_string($query)) {
                    parse_str($query, $linkParams);
                    $userKey = trim((string) ($linkParams['userKey'] ?? ''));
                }
            }
            $userKey = mb_substr($userKey, 0, 64);
            $companyUrl = $userKey !== ''
                ? 'https://www.avito.ru/user/'.rawurlencode($userKey).'/profile'
                : null;
            $reviewsCount = self::sellerReviewsCount($seller);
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
                'company_avito_id' => $userKey !== '' ? $userKey : null,
                'company_url' => $companyUrl,
                'company_employer_type' => $employerType !== '' ? $employerType : null,
                'company_reviews_count' => $reviewsCount,
                'location' => $location !== '' ? $location : null,
                'source_published_at' => $published,
            ];
        }

        return $rows;
    }

    private static function sellerReviewsCount(array $seller): ?int
    {
        $rating = is_array($seller['rating'] ?? null) ? $seller['rating'] : null;
        if ($rating === null) {
            return null;
        }

        if (isset($rating['reviewCount']) && is_numeric($rating['reviewCount'])) {
            return max(0, (int) $rating['reviewCount']);
        }

        foreach (['reviewCountText', 'text'] as $key) {
            $value = $rating[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }
            $compact = preg_replace('/\s+/u', '', $value) ?? $value;
            if (preg_match('/\d+/', $compact, $matches) === 1) {
                return (int) $matches[0];
            }
            if (mb_stripos($value, 'нет отзыв') !== false) {
                return 0;
            }
        }

        return null;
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
        return $this->proxies->all();
    }

    private function categoryFilters(int $categoryId): ?array
    {
        if ($categoryId === 111) {
            return null;
        }
        try {
            $raw = DB::connection('avito')->table('avito_categories')
                ->where('avito_category_id', $categoryId)
                ->value('filter_params');
        } catch (\Throwable) {
            return null;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        return $raw;
    }

    private function assertProxy(string $proxy): void
    {
        $this->proxies->assert($proxy);
    }

    private function send(string $url, array $options, int $timeout): \Illuminate\Http\Client\Response
    {
        $appVersion = (string) config('avito.mobile_api.app_version');

        return Http::accept('application/json')
            ->timeout($timeout)
            ->connectTimeout(min(10, $timeout))
            ->withHeaders([
                'User-Agent' => str_replace('{app_version}', $appVersion, 'Avito/{app_version} (Android 13; SM-G991B)'),
                'Accept-Language' => 'ru-RU,ru;q=0.9',
                'X-Mob-App' => 'avito',
                'X-Platform-Type' => 'android',
                'X-Mob-App-Ver' => $appVersion,
                'X-App-Info' => $appVersion.' ('.config('avito.mobile_api.app_build', '4686').')',
            ])
            ->withOptions($options)
            ->get($url);
    }
}
