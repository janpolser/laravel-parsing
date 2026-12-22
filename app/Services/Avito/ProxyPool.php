<?php

namespace App\Services\Avito;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Список выходных шлюзов Avito из окружения и простая ротация между ними.
 *
 * Шлюзов два, поэтому состояние (курсор и cooldown) живёт в памяти процесса
 * и не требует отдельной таблицы. Общая пауза при недоступности всех шлюзов
 * хранится в request_state.
 */
class ProxyPool
{
    private static int $cursor = 0;

    /** @var array<string, int> Unix-время окончания cooldown по адресу шлюза */
    private static array $cooldownUntil = [];

    public static function reset(): void
    {
        self::$cursor = 0;
        self::$cooldownUntil = [];
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        $raw = trim((string) getenv('AVITO_GATEWAY_URLS'));
        if ($raw === '') {
            $raw = trim((string) getenv('SCRAPER_PROXY_URLS'));
        }
        if ($raw === '') {
            $raw = trim((string) getenv('AVITO_GATEWAY_URL'));
        }

        $result = [];
        foreach (preg_split('/[,\n]/', $raw) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '' || in_array($entry, $result, true)) {
                continue;
            }

            $this->assert($entry);
            $result[] = $entry;
        }

        return $result;
    }

    public function configured(): bool
    {
        return $this->all() !== [];
    }

    public function first(): ?string
    {
        return $this->all()[0] ?? null;
    }

    /**
     * Следующий здоровый шлюз по кругу. null — если шлюзы не настроены или
     * все сейчас в cooldown.
     */
    public function next(): ?string
    {
        $all = $this->all();
        if ($all === []) {
            return null;
        }

        $now = time();
        $count = count($all);
        for ($i = 0; $i < $count; $i++) {
            $index = (self::$cursor + $i) % $count;
            $proxy = $all[$index];
            if ((self::$cooldownUntil[$proxy] ?? 0) > $now) {
                continue;
            }
            self::$cursor = ($index + 1) % $count;

            return $proxy;
        }

        return null;
    }

    public function availableCount(): int
    {
        $now = time();
        $available = 0;
        foreach ($this->all() as $proxy) {
            if ((self::$cooldownUntil[$proxy] ?? 0) <= $now) {
                $available++;
            }
        }

        return $available;
    }

    public function markSuccess(string $proxy): void
    {
        unset(self::$cooldownUntil[$proxy]);
    }

    public function markBlocked(string $proxy, ?string $retryAfter = null, string $reason = 'blocked'): void
    {
        $seconds = match ($reason) {
            '429' => max(60, (int) config('avito.gateways.cooldown_429_seconds', 3600)),
            '403' => max(60, (int) config('avito.gateways.cooldown_403_seconds', 1800)),
            'network' => max(10, (int) config('avito.gateways.cooldown_network_seconds', 120)),
            default => max(60, (int) config('avito.gateways.cooldown_403_seconds', 1800)),
        };

        if ($reason === 'network') {
            $until = time() + $seconds;
            self::$cooldownUntil[$proxy] = max(self::$cooldownUntil[$proxy] ?? 0, $until);

            return;
        }

        $until = self::retryAfterTimestamp($retryAfter);
        if ($until !== null) {
            $seconds = max($seconds, max(0, $until - time()));
        }

        self::$cooldownUntil[$proxy] = max(self::$cooldownUntil[$proxy] ?? 0, time() + $seconds);
    }

    public function cooldownRemaining(string $proxy): int
    {
        return max(0, (self::$cooldownUntil[$proxy] ?? 0) - time());
    }

    public function assert(string $proxy): void
    {
        $parts = parse_url($proxy);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https', 'socks5', 'socks5h'], true)
            || empty($parts['host']) || empty($parts['port'])) {
            throw new InvalidArgumentException('Некорректный адрес шлюза Avito.');
        }
    }

    private static function retryAfterTimestamp(?string $retryAfter): ?int
    {
        if ($retryAfter === null || trim($retryAfter) === '') {
            return null;
        }

        $retryAfter = trim($retryAfter);
        if (ctype_digit($retryAfter)) {
            return time() + (int) $retryAfter;
        }

        try {
            return CarbonImmutable::parse($retryAfter)->utc()->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
