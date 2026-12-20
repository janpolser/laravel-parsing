<?php

namespace App\Services\Avito;

use InvalidArgumentException;

class SearchUrl
{
    public function build(?int $page = null, ?int $location = null, ?int $category = null, ?string $query = null, ?string $key = null, ?int $apiVersion = null): string
    {
        $legacy = (string) config('avito.search_url', '');
        if ($legacy !== '') {
            $parts = parse_url($legacy);
            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || ($parts['host'] ?? '') !== 'app.avito.ru' || ($parts['path'] ?? '') !== '/api/11/items'
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
                throw new InvalidArgumentException('Некорректный адрес API Avito.');
            }
            parse_str($parts['query'] ?? '', $params);
            $params += ['page' => config('avito.page', 1), 'locationId' => config('avito.location_id', 648760)];
        } else {
            $key ??= (string) config('avito.api_key', '');
            if ($key === '') {
                throw new InvalidArgumentException('Настройте AVITO_APP_API_KEY или avito:client-key refresh.');
            }
            $params = [
                'key' => $key,
                'areNotificationsEnabled' => 1,
                'categoryId' => 111,
                'context' => (string) config('avito.context'),
                'layoutRange' => 'narrow',
                'localPriority' => 0,
                'locationId' => config('avito.location_id'),
                'page' => config('avito.page'),
                'presentationType' => 'serp',
                'sort' => 'default',
            ];
        }
        if ($page !== null) {
            $params['page'] = $page;
        }
        if ($location !== null) {
            $params['locationId'] = $location;
        }
        if ($category !== null) {
            $params['categoryId'] = $category;
        }
        if ($query !== null && trim($query) !== '') {
            $params['q'] = trim($query);
        }
        foreach (['page', 'locationId'] as $name) {
            if (filter_var($params[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new InvalidArgumentException('Номер страницы и ID региона должны быть положительными числами.');
            }
        }

        return 'https://app.avito.ru/api/'.max(1, $apiVersion ?? (int) config('avito.api_version', 11)).'/items?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
