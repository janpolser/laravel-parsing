<?php

namespace App\Services\Avito;

use Illuminate\Support\Facades\DB;

class VacancyStorage
{
    public function __construct(private readonly CompanyStorage $companies) {}

    public function save(array $vacancy): void
    {
        $id = trim((string) ($vacancy['source_id'] ?? ''));
        if ($id === '') {
            throw new \InvalidArgumentException('Для вакансии необходим ID.');
        }

        $vacancy = $this->attachCompanies([$vacancy])[0];
        $seenAt = now('UTC')->format('Y-m-d H:i:s');
        $record = [
            'source_id' => $id,
            'first_seen_at' => $seenAt,
            'last_seen_at' => $seenAt,
        ];
        $updateFields = ['last_seen_at'];
        foreach (['url', 'title', 'description', 'company', 'company_id', 'location', 'source_published_at'] as $field) {
            if (array_key_exists($field, $vacancy)) {
                $record[$field] = $vacancy[$field];
                $updateFields[] = $field;
            }
        }

        DB::connection('avito')->table('vacancies')->upsert([$record], ['source_id'], $updateFields);
    }

    public function insertNew(array $vacancies): int
    {
        $vacancies = $this->attachCompanies($vacancies);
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
                'company_id' => $vacancy['company_id'] ?? null,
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

    /**
     * @param  array<int, array<string, mixed>>  $vacancies
     * @return array<int, array<string, mixed>>
     */
    private function attachCompanies(array $vacancies): array
    {
        $companies = [];
        foreach ($vacancies as $vacancy) {
            $userId = trim((string) ($vacancy['company_avito_id'] ?? ''));
            if ($userId === '') {
                continue;
            }
            $previous = $companies[$userId] ?? [];
            $candidate = [
                'avito_user_id' => $userId,
                'name' => $vacancy['company'] ?? null,
                'url' => $vacancy['company_url'] ?? null,
                'employer_type' => $vacancy['company_employer_type'] ?? null,
                'reviews_count' => $vacancy['company_reviews_count'] ?? null,
            ];
            foreach ($candidate as $key => $value) {
                if (($value === null || $value === '') && array_key_exists($key, $previous)) {
                    $candidate[$key] = $previous[$key];
                }
            }
            $companies[$userId] = $candidate;
        }
        if ($companies === []) {
            return $vacancies;
        }

        $ids = $this->companies->upsertMany(array_values($companies));
        foreach ($vacancies as &$vacancy) {
            $userId = trim((string) ($vacancy['company_avito_id'] ?? ''));
            if ($userId !== '' && isset($ids[$userId])) {
                $vacancy['company_id'] = $ids[$userId];
            }
        }
        unset($vacancy);

        return $vacancies;
    }
}
