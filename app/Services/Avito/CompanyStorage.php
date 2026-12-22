<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\DB;

class CompanyStorage
{
    /**
     * @param  array<int, array{avito_user_id: string, name?: ?string, url?: ?string, employer_type?: ?string}>  $companies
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
            $rows[$userId] = [
                'avito_user_id' => $userId,
                'name' => $company['name'] ?? null,
                'url' => $company['url'] ?? null,
                'employer_type' => $company['employer_type'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows === []) {
            return [];
        }

        $db = DB::connection('avito');
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            $db->table('avito_companies')->upsert(
                $chunk,
                ['avito_user_id'],
                ['name', 'url', 'employer_type', 'updated_at']
            );
        }

        return $db->table('avito_companies')
            ->whereIn('avito_user_id', array_keys($rows))
            ->pluck('id', 'avito_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
}
