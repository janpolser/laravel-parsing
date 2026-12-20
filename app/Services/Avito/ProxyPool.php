<?php

namespace App\Services\Avito;

use InvalidArgumentException;

/**
 * Список выходных шлюзов Avito из окружения.
 *
 * Вынесен из AvitoApi, чтобы им пользовались и сборщик, и проверка ключа.
 */
class ProxyPool
{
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

    public function first(): ?string
    {
        return $this->all()[0] ?? null;
    }

    public function assert(string $proxy): void
    {
        $parts = parse_url($proxy);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https', 'socks5', 'socks5h'], true)
            || empty($parts['host']) || empty($parts['port'])) {
            throw new InvalidArgumentException('Некорректный адрес шлюза Avito.');
        }
    }
}
