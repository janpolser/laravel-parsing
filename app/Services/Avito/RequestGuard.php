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
        // Мобильный API Авито пропускает только запросы с заголовками приложения.
        // Без них app.avito.ru отвечает 403 «Доступ с вашего IP-адреса временно ограничен».
        $headers = [];
        $options = ['allow_redirects' => false];
        if (parse_url($url, PHP_URL_HOST) === 'app.avito.ru') {
            $appVersion = (string) config('avito.mobile_api.app_version');
            $headers = [
                'User-Agent' => str_replace('{app_version}', $appVersion, 'Avito/{app_version} (Android 13; SM-G991B)'),
                'Accept-Language' => 'ru-RU,ru;q=0.9',
                'X-Mob-App' => 'avito',
                'X-Platform-Type' => 'android',
                'X-Mob-App-Ver' => $appVersion,
                'X-App-Info' => $appVersion.' ('.config('avito.mobile_api.app_build', '4686').')',
            ];
            $proxy = app(ProxyPool::class)->first();
            if ($proxy !== null) {
                $options['proxy'] = $proxy;
            }
        }

        return $this->withPermit(function (callable $record) use ($accept, $url, $headers, $options) {
            $response = Http::accept($accept)->timeout(30)->connectTimeout(10)
                ->withHeaders($headers)->withOptions($options)->get($url);
            $record($response->status(), $response->header('Retry-After'));

            return $response;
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
                throw new \RuntimeException('Avito приостановлен после HTTP 429 до '.CarbonImmutable::parse($state->paused_until)->toIso8601String().'.');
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

    private function recordStatus(int $status, ?string $retryAfter): void
    {
        if ($status === 403) {
            DB::connection('avito')->table('request_state')->where('id', 1)->update(['blocked' => true]);
        } elseif ($status === 429) {
            $now = CarbonImmutable::now('UTC');
            $until = $now->addDay();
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
}
