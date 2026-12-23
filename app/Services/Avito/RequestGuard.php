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
        });
    }

    public function withPermit(callable $request): mixed
    {
        $db = DB::connection('avito');
        $locked = $db->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [self::LOCK_ID]);
        if (! filter_var($locked->locked ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new \RuntimeException('Другой запрос к Avito уже выполняется.');
        }

        try {
            $state = $db->table('request_state')->where('id', 1)->first();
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
            $db->table('request_state')->where('id', 1)->update(['next_allowed_at' => $reserve()]);

            try {
                return $request($this->recordStatus(...));
            } finally {
                $db->table('request_state')->where('id', 1)->update(['next_allowed_at' => $reserve()]);
            }
        } finally {
            $db->selectOne('SELECT pg_advisory_unlock(?)', [self::LOCK_ID]);
        }
    }

    public function recordStatus(int $status, ?string $retryAfter, string $kind = 'http'): void
    {
        if ($kind === 'key' || $kind === 'version' || $kind === 'ok') {
            return;
        }

        $db = DB::connection('avito');

        if ($kind === 'gateway') {
            $until = CarbonImmutable::now('UTC')->addSeconds(
                max(30, (int) config('avito.gateways.all_blocked_pause_seconds', 300))
            );
            $this->extendPause($db, $until);

            return;
        }

        if ($status === 403) {
            if ($kind === 'blocked') {
                // Капча на всех шлюзах: это временная проблема IP, а не ключа.
                $until = CarbonImmutable::now('UTC')->addSeconds(
                    max(60, (int) config('avito.gateways.cooldown_403_seconds', 1800))
                );
                $this->extendPause($db, $until);

                return;
            }

            $db->table('request_state')->where('id', 1)->update(['blocked' => true]);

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
            DB::connection('avito')->update(
                'UPDATE request_state SET paused_until = GREATEST(paused_until, ?) WHERE id = 1',
                [$until->format('Y-m-d H:i:s.uP')]
            );
        }
    }

    private function extendPause(\Illuminate\Database\Connection $db, CarbonImmutable $until): void
    {
        $state = $db->table('request_state')->where('id', 1)->first();
        $current = $state?->paused_until ? CarbonImmutable::parse($state->paused_until) : null;
        if ($current !== null && $current->greaterThanOrEqualTo($until)) {
            return;
        }

        $db->table('request_state')->where('id', 1)->update([
            'paused_until' => $until->format('Y-m-d H:i:s.uP'),
        ]);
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
