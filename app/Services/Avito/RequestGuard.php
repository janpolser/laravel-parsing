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
                $response = Http::accept($accept)->timeout(30)->connectTimeout(10)
                    ->withOptions(['allow_redirects' => false])->get($url);
            } finally {
                $db->table('request_state')->where('id', 1)->update(['next_allowed_at' => $reserve()]);
            }

            if ($response->status() === 403) {
                $db->table('request_state')->where('id', 1)->update(['blocked' => true]);
            } elseif ($response->status() === 429) {
                $now = CarbonImmutable::now('UTC');
                $until = $now->addDay();
                $retryAfter = $response->header('Retry-After');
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
                $db->table('request_state')->where('id', 1)->update(['paused_until' => $until->format('Y-m-d H:i:s.uP')]);
            }

            return $response;
        } finally {
            $db->selectOne('SELECT pg_advisory_unlock(?)', [self::LOCK_ID]);
        }
    }
}
