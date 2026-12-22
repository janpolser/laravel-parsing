<?php

namespace App\Services\Avito;

/**
 * Классификация ответов мобильного API Авито.
 *
 * Отделяет проблему ключа/версии от блокировки конкретного выходного IP,
 * чтобы не останавливать весь сбор из-за одного шлюза.
 */
class AvitoResponse
{
    public static function isUnknownKey(int $status, string $body): bool
    {
        if ($status !== 403) {
            return false;
        }

        return str_contains(self::haystack($body), 'Неизвестный ключ');
    }

    public static function isVersionExpired(int $status, string $body): bool
    {
        return $status === 400 && str_contains(self::haystack($body), 'обновите приложение');
    }

    public static function isBlocked(int $status, string $body, ?string $firewallHeader = null): bool
    {
        if ($status === 429) {
            return true;
        }

        if ($status !== 403 || self::isUnknownKey($status, $body)) {
            return false;
        }

        if ($firewallHeader !== null && $firewallHeader !== '' && $firewallHeader !== '0') {
            return true;
        }

        $text = self::haystack($body);

        return str_contains($text, '<html')
            || str_contains($text, 'временно ограничен')
            || str_contains($text, 'too-many-requests')
            || str_contains($text, 'firewall')
            || stripos($text, 'captcha') !== false;
    }

    private static function haystack(string $body): string
    {
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return $body;
        }

        $message = (string) ($json['error']['message'] ?? $json['message'] ?? '');

        return $body.' '.$message;
    }
}
