<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\PublicVacancies;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\VacancyStorage;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;

class CollectPublicSample extends Command
{
    protected $signature = 'avito:collect-public-sample {--limit=10}';

    protected $description = 'Сохраняет до 20 вакансий с первой публичной страницы Авито';

    public function handle(RequestGuard $guard, PublicVacancies $parser, VacancyStorage $storage): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        if ($limit === false) {
            $this->error('Лимит должен быть от 1 до 20.');

            return self::INVALID;
        }

        try {
            $response = $guard->get('https://www.avito.ru/rossiya/vakansii', 'text/html');
        } catch (ConnectionException) {
            $this->error('Ошибка соединения с Авито.');

            return self::FAILURE;
        }
        if (! $response->ok()) {
            $this->error('Страница вернула HTTP '.$response->status());

            return self::FAILURE;
        }
        $rows = $parser->extract($response->body(), $limit);
        if ($rows === []) {
            $this->error('В HTML страницы не найдены карточки вакансий.');

            return self::FAILURE;
        }
        foreach ($rows as $row) {
            $storage->save($row);
        }
        $this->info('Сохранено вакансий: '.count($rows));

        return self::SUCCESS;
    }
}
