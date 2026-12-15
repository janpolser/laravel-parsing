<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\DB;

class VacancyStorage
{
    public function save(array $vacancy): void
    {
        $id = trim((string) ($vacancy['source_id'] ?? ''));
        if ($id === '') {
            throw new \InvalidArgumentException('Для вакансии необходим ID.');
        }

        $seenAt = now('UTC')->format('Y-m-d H:i:s');
        $record = [
            'source_id' => $id,
            'first_seen_at' => $seenAt,
            'last_seen_at' => $seenAt,
        ];
        $updateFields = ['last_seen_at'];
        foreach (['url', 'title', 'description', 'company', 'location', 'source_published_at'] as $field) {
            if (array_key_exists($field, $vacancy)) {
                $record[$field] = $vacancy[$field];
                $updateFields[] = $field;
            }
        }

        DB::connection('avito')->table('vacancies')->upsert([$record], ['source_id'], $updateFields);
    }

    public function insertNew(array $vacancies): int
    {
        $seenAt = now('UTC')->format('Y-m-d H:i:s');
        $records = [];
        foreach ($vacancies as $vacancy) {
            $id = trim((string) ($vacancy['source_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $records[] = [
                'source_id' => $id,
                'url' => $vacancy['url'] ?? null,
                'title' => $vacancy['title'] ?? null,
                'description' => $vacancy['description'] ?? null,
                'company' => $vacancy['company'] ?? null,
                'location' => $vacancy['location'] ?? null,
                'source_published_at' => $vacancy['source_published_at'] ?? null,
                'first_seen_at' => $seenAt,
                'last_seen_at' => $seenAt,
            ];
        }
        if ($records === []) {
            return 0;
        }

        return DB::connection('avito')->table('vacancies')->insertOrIgnore($records);
    }
}
