<?php

namespace App\Support\AgentLoop;

final class ResponseContract
{
    public const MAX_BYTES = 1_048_576;

    private const ENDPOINTS = [
        'wb' => 'https://career.wb.ru/crm-api/api/v1/pub/vacancies',
        'perekrestok' => 'https://rabota5ka.ru/gw/api/vacancy/hire-request',
    ];

    private const PAGINATION = [
        'wb' => [
            'count' => ['total', 'totalCount'],
            'offset' => ['start'],
        ],
        'perekrestok' => [
            'page' => ['currentPage'],
            'limit' => ['pageSize'],
            'total' => ['totalCount'],
            'totalPages' => ['pageCount'],
        ],
    ];

    public static function matches(string $source, string $url): bool
    {
        return (self::ENDPOINTS[$source] ?? null) === explode('?', $url, 2)[0];
    }

    /** @return array{missing: list<string>, sample: array}|null */
    public static function inspect(string $source, string $url, int $status, string $body): ?array
    {
        if ($status !== 200 || strlen($body) > self::MAX_BYTES || !self::matches($source, $url)) {
            return null;
        }

        // Decode objects separately from lists, including {} versus [].
        $response = json_decode($body, depth: 32);
        if (!is_object($response) || self::hasError($response)) {
            return null;
        }

        $wb = $source === 'wb';
        $data = $wb ? ($response->data ?? null) : $response;
        if (!is_object($data)) {
            return null;
        }

        $list = self::select($data, ['items', 'vacancies', 'results', 'jobs', 'list'], 'is_array');
        if ($list === null || !$data->$list || !self::validRows($data->$list, $wb)) {
            return null;
        }

        $missing = $list === 'items' ? [] : [$wb ? 'data.items' : 'items'];
        $page = $data;
        if ($wb) {
            $range = self::select($data, ['range', 'pagination'], 'is_object');
            if ($range === null) {
                return null;
            }
            if ($range !== 'range') {
                $missing[] = 'data.range';
            }
            $page = $data->$range;
        }

        $numbers = $pagination = [];
        foreach (self::PAGINATION[$source] as $expected => $aliases) {
            $key = self::select($page, [$expected, ...$aliases],
                fn ($value) => is_int($value) || (!$wb && is_string($value) && ctype_digit($value)));
            if ($key === null) {
                return null;
            }
            if ($key !== $expected) {
                $missing[] = ($wb ? 'data.range.' : '').$expected;
            }
            $numbers[$expected] = (int) $page->$key;
            $pagination[$key] = match ($expected) {
                'offset' => 0,
                'limit' => 100,
                default => 1,
            };
        }
        if (!$missing || !self::consistent($numbers, count($data->$list), $wb)) {
            return null;
        }

        // Emit only keys selected from our constants and fixed single-page fixtures.
        $sample = $wb
            ? ['status' => 200, 'data' => [
                $list => [['id' => 1, 'name' => 'Тестовая вакансия', 'city_title' => 'Тестовый город']],
                $range => $pagination + ['limit' => 50],
            ]]
            : [$list => [[
                'id' => 'test-1', 'name' => 'Тестовая вакансия', 'description' => 'Тестовое описание', 'address' => 'Тестовый город',
            ]]] + $pagination;

        return ['missing' => $missing, 'sample' => $sample];
    }

    private static function select(object $data, array $keys, callable $accept): ?string
    {
        // A non-null key of the wrong type would disappear from the synthetic example.
        if (isset($data->{$keys[0]}) && !$accept($data->{$keys[0]})) {
            return null;
        }

        $matches = array_filter($keys, fn ($key) => $accept($data->$key ?? null));

        return count($matches) === 1 ? reset($matches) : null;
    }

    private static function consistent(array $numbers, int $size, bool $wb): bool
    {
        if ($wb) {
            return $numbers['offset'] >= 0 && $size <= $numbers['count'] - $numbers['offset'];
        }

        return $numbers['page'] > 0 && $numbers['limit'] >= $size && $numbers['total'] >= $size
            && $numbers['page'] <= $numbers['totalPages']
            && $size <= $numbers['total'] - ($numbers['page'] - 1) * $numbers['limit']
            && ceil($numbers['total'] / $numbers['limit']) === (float) $numbers['totalPages'];
    }

    private static function validRows(array $rows, bool $wb): bool
    {
        foreach ($rows as $row) {
            $id = $row->id ?? null;
            $name = $row->name ?? ($wb ? null : ($row->vacancy->name ?? null));
            if (!is_string($name) || trim($name) === '') {
                return false;
            }
            if ($wb ? ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) || (int) $id < 1)
                : (!is_string($id) || trim($id) === '')) {
                return false;
            }
        }

        return true;
    }

    public static function isProtection(string $text): bool
    {
        if (str_contains($text, '\\u')) {
            $decoded = json_decode($text, depth: 32);
            if ($decoded !== null) {
                $text = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $text;
            }
        }

        return preg_match('~captcha|капч|challenge|cloudflare|cf-chl-|access[ _-]?denied|forbidden|unauthorized|too many requests|rate.?limit|blocked|verify you are human|доступ (?:временно )?ограничен|вы не робот~iu', $text) !== 0
            || preg_match('~(?:\bhttp(?:/\d(?:\.\d)?)?\s+|"(?:code|status|statusCode)"\s*:\s*"?)(?:403|429|498)\b~i', $text) !== 0;
    }

    private static function hasError(object $response): bool
    {
        // Check decoded text so JSON escapes cannot hide a protection marker.
        $text = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $text === false || !in_array($response->status ?? 200, [200, '200', 'ok', 'success'], true)
            || !in_array($response->code ?? 0, [0, '0', 200, '200'], true)
            || ($response->success ?? true) !== true || ($response->ok ?? true) !== true
            || self::isProtection($text)
            || preg_match('~"(?:errors?|errorCode|errorMessage|exception)"\s*:|"(?:code|status|statusCode)"\s*:\s*"?[45]\d\d\b~i', $text);
    }
}
