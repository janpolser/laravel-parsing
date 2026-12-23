<?php

namespace App\Services\Avito;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Отслеживает исходящий IP каждого шлюза Avito.
 *
 * Если IP шлюза изменился, ключ этого шлюза нужно пометить stale и
 * перепроверить/обновить: ключ мобильного API привязан к сессии прокси.
 */
class ProxyIpTracker
{
    public function __construct(private readonly ProxyPool $proxies) {}

    public function sync(string $proxy): bool
    {
        if (! (bool) config('avito.proxy_ip.enabled', true)) {
            return false;
        }

        $proxy = trim($proxy);
        if ($proxy === '') {
            return false;
        }

        if (! Schema::connection('avito')->hasTable('avito_proxy_ips')) {
            return false;
        }

        $db = DB::connection('avito');
        $ttl = max(0, (int) config('avito.proxy_ip.check_ttl_seconds', 0));
        $row = $db->table('avito_proxy_ips')->where('proxy', $proxy)->first();

        if ($row !== null && $ttl > 0 && $row->checked_at !== null) {
            if (CarbonImmutable::parse($row->checked_at)->greaterThan(CarbonImmutable::now('UTC')->subSeconds($ttl))) {
                return false;
            }
        }

        $ip = $this->fetchIp($proxy);
        if ($ip === null) {
            $this->proxies->markBlocked($proxy, null, 'network');

            return false;
        }

        $now = now();
        if ($row === null) {
            $db->table('avito_proxy_ips')->insert([
                'proxy' => $proxy,
                'ip' => $ip,
                'checked_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return false;
        }

        $previous = is_string($row->ip) ? trim($row->ip) : '';
        $db->table('avito_proxy_ips')->where('proxy', $proxy)->update([
            'ip' => $ip,
            'checked_at' => $now,
            'updated_at' => $now,
        ]);

        if ($previous !== '' && $previous !== $ip) {
            Log::warning('IP прокси Avito изменился', [
                'proxy' => $proxy,
                'old_ip' => $previous,
                'new_ip' => $ip,
            ]);

            return true;
        }

        return false;
    }

    private function fetchIp(string $proxy): ?string
    {
        $raw = (string) config('avito.proxy_ip.url', 'https://api.ipify.org');
        $urls = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $url): bool => $url !== ''));
        $timeout = max(1, (int) config('avito.proxy_ip.timeout_seconds', 10));

        foreach ($urls as $url) {
            try {
                $response = Http::timeout($timeout)
                    ->connectTimeout(min(5, $timeout))
                    ->withHeaders(['Accept' => 'text/plain'])
                    ->withOptions(['proxy' => $proxy, 'allow_redirects' => false])
                    ->get($url);

                if (! $response->successful()) {
                    continue;
                }

                $body = trim($response->body());
                if (str_starts_with($body, '{')) {
                    $json = $response->json();
                    $body = is_array($json) ? trim((string) ($json['ip'] ?? '')) : '';
                }

                if ($body !== '' && filter_var($body, FILTER_VALIDATE_IP) !== false) {
                    return $body;
                }
            } catch (\Throwable $e) {
                Log::warning('Не удалось проверить IP прокси Avito', [
                    'proxy' => $proxy,
                    'url' => $url,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return null;
    }
}
