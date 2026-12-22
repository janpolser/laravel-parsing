<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\DB;

class CompanyStorage
{
    /**
     * @param  array<int, array{avito_user_id: string, name?: ?string, url?: ?string, employer_type?: ?string, reviews_count?: ?int}>  $companies
     * @return array<string, int> map avito_user_id => internal avito_companies.id
     */
    public function upsertMany(array $companies): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        $rows = [];
        foreach ($companies as $company) {
            $userId = trim((string) ($company['avito_user_id'] ?? ''));
            if ($userId === '') {
                continue;
            }
            $reviews = $company['reviews_count'] ?? null;
            $reviews = $reviews === null ? null : max(0, (int) $reviews);

            $previous = $rows[$userId] ?? null;
            $rows[$userId] = [
                'avito_user_id' => $userId,
                'name' => ($company['name'] ?? null) !== null && ($company['name'] ?? '') !== ''
                    ? $company['name']
                    : ($previous['name'] ?? null),
                'url' => ($company['url'] ?? null) ?: ($previous['url'] ?? null),
                'employer_type' => ($company['employer_type'] ?? null) ?: ($previous['employer_type'] ?? null),
                'reviews_count' => $reviews ?? ($previous['reviews_count'] ?? null),
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows === []) {
            return [];
        }

        $db = DB::connection('avito');
        $existing = $db->table('avito_companies')
            ->whereIn('avito_user_id', array_keys($rows))
            ->get(['avito_user_id', 'name', 'url', 'employer_type', 'reviews_count'])
            ->keyBy('avito_user_id');

        foreach ($rows as $userId => &$row) {
            $old = $existing->get($userId);
            if ($old === null) {
                continue;
            }
            if (($row['name'] ?? null) === null) {
                $row['name'] = $old->name;
            }
            if (($row['url'] ?? null) === null) {
                $row['url'] = $old->url;
            }
            if (($row['employer_type'] ?? null) === null) {
                $row['employer_type'] = $old->employer_type;
            }
            if ($row['reviews_count'] === null) {
                $row['reviews_count'] = $old->reviews_count;
            }
        }
        unset($row);

        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            $db->table('avito_companies')->upsert(
                $chunk,
                ['avito_user_id'],
                ['name', 'url', 'employer_type', 'reviews_count', 'last_seen_at', 'updated_at']
            );
        }

        return $db->table('avito_companies')
            ->whereIn('avito_user_id', array_keys($rows))
            ->pluck('id', 'avito_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
}
