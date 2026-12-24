<?php

namespace App\Services\Avito;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class RequestGuard
{
    public const LOCK_ID = 565005371;

    public function get(string $url, string $accept = 'application/json'): Response
    {
        $isApi = parse_url($url, PHP_URL_HOST) === 'app.avito.ru';
        $headers = $isApi ? $this->mobileHeaders() : [];
        $proxies = app(ProxyPool::class);
        $configured = $isApi && $proxies->configured();
        $proxy = null;

        if ($configured) {
            $proxy = $proxies->next();
            if ($proxy === null) {
                throw new GatewayUnavailableException('Все шлюзы Avito временно недоступны.');
            }
        }

        return $this->withPermit(function (callable $record) use ($accept, $url, $isApi, $configured, $proxy, $proxies, $headers) {
            $tried = [];
            while (true) {
                $tried[] = $proxy;
                $options = ['allow_redirects' => false];
                if ($proxy !== null) {
                    $options['proxy'] = $proxy;
                }

                try {
                    $response = Http::accept($accept)->timeout(30)->connectTimeout(10)
                        ->withHeaders($headers)->withOptions($options)->get($url);
                } catch (\Illuminate\Http\Client\ConnectionException $e) {
                    if ($proxy !== null) {
                        $proxies->markBlocked($proxy, null, 'network');
                    }
                    if ($isApi && $configured) {
                        $next = $proxies->next();
                        if ($next !== null && ! in_array($next, $tried, true)) {
                            $proxy = $next;

                            continue;
                        }
                    }

                    throw $e;
                }

                $status = $response->status();
                $retryAfter = $response->header('Retry-After');

                if (! $isApi) {
                    $record($status, $retryAfter, 'http');

                    return $response;
                }

                $body = $response->body();

                if ($status === 200) {
                    if ($proxy !== null) {
                        $proxies->markSuccess($proxy);
                    }
                    $record($status, $retryAfter, 'ok');

                    return $response;
                }

                if (AvitoResponse::isUnknownKey($status, $body)) {
                    $record($status, $retryAfter, 'key');

                    return $response;
                }

                if (AvitoResponse::isVersionExpired($status, $body)) {
                    $record($status, $retryAfter, 'version');

                    return $response;
                }

                if (AvitoResponse::isBlocked($status, $body, $response->header('x-firewall-show-captcha'))) {
                    if ($proxy !== null) {
                        $proxies->markBlocked($proxy, $retryAfter, $status === 429 ? '429' : '403');
                    }
                    if ($configured) {
                        $next = $proxies->next();
                        if ($next !== null && ! in_array($next, $tried, true)) {
                            $proxy = $next;

                            continue;
                        }
                    }
                    $record($status, $retryAfter, 'blocked');

                    return $response;
                }

                if ($proxy !== null) {
                    $proxies->markSuccess($proxy);
                }
                $record($status, $retryAfter, 'http');

                return $response;
            }
        }, $proxy);
    }

    public function withPermit(callable $request, ?string $proxy = null): mixed
    {
        $db = DB::connection('avito');
        $scope = $this->scope($proxy);
        $lockKey = $this->lockKey($scope);
        $locked = $db->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [$lockKey]);
        if (! filter_var($locked->locked ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new \RuntimeException('Другой запрос к Avito уже выполняется.');
        }

        try {
            $state = $this->ensureState($db, $scope);
            if ($state === null) {
                throw new \RuntimeException('Не настроено состояние ограничителя Avito.');
            }
            if ($state->blocked) {
                throw new \RuntimeException('Avito остановлен после HTTP 403; повторные запросы запрещены до ручного снятия блокировки.');
            }
            $now = CarbonImmutable::now('UTC');
            if ($state->paused_until && CarbonImmutable::parse($state->paused_until)->greaterThan($now)) {
                throw new \RuntimeException('Avito приостановлен до '.CarbonImmutable::parse($state->paused_until)->toIso8601String().'.');
            }
            if ($state->next_allowed_at) {
                $wait = CarbonImmutable::parse($state->next_allowed_at)->getPreciseTimestamp(6) - $now->getPreciseTimestamp(6);
                if ($wait > 0) {
                    usleep((int) $wait);
                }
            }

            $min = max(0, (int) config('avito.request_delay_min_ms', 6000));
            $max = max($min, (int) config('avito.request_delay_max_ms', 12000));
            $delay = random_int($min, $max);
            $reserve = fn () => CarbonImmutable::now('UTC')->addMilliseconds($delay)->format('Y-m-d H:i:s.uP');
            $this->updateState($db, $scope, ['next_allowed_at' => $reserve()]);

            try {
                return $request(function (int $status, ?string $retryAfter, string $kind = 'http') use ($scope): void {
                    $this->recordStatus($status, $retryAfter, $kind, $scope === '' ? null : $scope);
                });
            } finally {
                $this->updateState($db, $scope, ['next_allowed_at' => $reserve()]);
            }
        } finally {
            $db->selectOne('SELECT pg_advisory_unlock(?) AS unlocked', [$lockKey]);
        }
    }

    public function pauseRemaining(?string $proxy = null): int
    {
        try {
            $state = $this->readState(DB::connection('avito'), $this->scope($proxy));
            if ($state?->paused_until) {
                $seconds = (int) ceil(CarbonImmutable::now('UTC')->diffInSeconds(
                    CarbonImmutable::parse($state->paused_until),
                    false
                ));
                if ($seconds > 0) {
                    return $seconds;
                }
            }
        } catch (\Throwable) {
        }

        return 0;
    }

    public function pauseDelay(?string $proxy = null): int
    {
        $remaining = $this->pauseRemaining($proxy);

        return $remaining > 0 ? $remaining : 60;
    }

    public function recordStatus(int $status, ?string $retryAfter, string $kind = 'http', ?string $proxy = null): void
    {
        if ($kind === 'key' || $kind === 'version' || $kind === 'ok') {
            return;
        }

        $db = DB::connection('avito');
        $scope = $this->scope($proxy);

        if ($kind === 'gateway') {
            $until = CarbonImmutable::now('UTC')->addSeconds(
                max(30, (int) config('avito.gateways.all_blocked_pause_seconds', 300))
            );
            $this->extendPause($db, $scope, $until);

            return;
        }

        if ($status === 403) {
            if ($kind === 'blocked') {
                // Капча на всех шлюзах: это временная проблема IP, а не ключа.
                $until = CarbonImmutable::now('UTC')->addSeconds(
                    max(60, (int) config('avito.gateways.cooldown_403_seconds', 1800))
                );
                $this->extendPause($db, $scope, $until);

                return;
            }

            $this->updateState($db, $scope, ['blocked' => true]);

            return;
        }

        if ($status === 429) {
            $now = CarbonImmutable::now('UTC');
            $until = $now->addSeconds(max(60, (int) config('avito.gateways.rate_limit_pause_seconds', 300)));
            if (is_string($retryAfter) && ctype_digit($retryAfter)) {
                $candidate = $now->addSeconds((int) $retryAfter);
                if ($candidate->greaterThan($until)) {
                    $until = $candidate;
                }
            } elseif (is_string($retryAfter) && $retryAfter !== '') {
                try {
                    $candidate = CarbonImmutable::parse($retryAfter)->utc();
                    if ($candidate->greaterThan($until)) {
                        $until = $candidate;
                    }
                } catch (\Exception) {
                }
            }
            $this->extendPause($db, $scope, $until);
        }
    }

    private function extendPause(\Illuminate\Database\Connection $db, string $scope, CarbonImmutable $until): void
    {
        $state = $this->ensureState($db, $scope);
        $current = $state?->paused_until ? CarbonImmutable::parse($state->paused_until) : null;
        if ($current !== null && $current->greaterThanOrEqualTo($until)) {
            return;
        }

        $this->updateState($db, $scope, [
            'paused_until' => $until->format('Y-m-d H:i:s.uP'),
        ]);
    }

    private function scope(?string $proxy): string
    {
        return $proxy === null ? '' : trim($proxy);
    }

    private function lockKey(string $scope): int
    {
        return $scope === ''
            ? self::LOCK_ID
            : self::LOCK_ID + (crc32($scope) % 1000000);
    }

    private function readState(\Illuminate\Database\Connection $db, string $scope): ?object
    {
        if ($scope === '') {
            return $db->table('request_state')->where('id', 1)->first();
        }

        return $db->table('avito_proxy_states')->where('proxy', $scope)->first();
    }

    private function ensureState(\Illuminate\Database\Connection $db, string $scope): ?object
    {
        $state = $this->readState($db, $scope);
        if ($state !== null || $scope === '') {
            return $state;
        }

        $db->table('avito_proxy_states')->insertOrIgnore([
            'proxy' => $scope,
            'blocked' => false,
        ]);

        return $this->readState($db, $scope);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function updateState(\Illuminate\Database\Connection $db, string $scope, array $values): void
    {
        if ($scope === '') {
            $db->table('request_state')->where('id', 1)->update($values);

            return;
        }

        $this->ensureState($db, $scope);
        $db->table('avito_proxy_states')->where('proxy', $scope)->update($values);
    }

    /**
     * @return array<string, string>
     */
    private function mobileHeaders(): array
    {
        $appVersion = (string) config('avito.mobile_api.app_version');

        return [
            'User-Agent' => str_replace('{app_version}', $appVersion, 'Avito/{app_version} (Android 13; SM-G991B)'),
            'Accept-Language' => 'ru-RU,ru;q=0.9',
            'X-Mob-App' => 'avito',
            'X-Platform-Type' => 'android',
            'X-Mob-App-Ver' => $appVersion,
            'X-App-Info' => $appVersion.' ('.config('avito.mobile_api.app_build', '4686').')',
        ];
    }
}
