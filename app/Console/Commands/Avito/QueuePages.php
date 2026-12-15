<?php

namespace App\Console\Commands\Avito;

use App\Jobs\Avito\CollectPublicPage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class QueuePages extends Command
{
    protected $signature = 'avito:queue-pages {--from=1 : Первая страница} {--to=1 : Последняя страница} {--chain : Ставить следующую страницу только после успешной обработки текущей}';

    protected $description = 'Добавляет страницы публичной выдачи вакансий Avito в очередь';

    public function handle(): int
    {
        $from = filter_var($this->option('from'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $to = filter_var($this->option('to'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($from === false || $to === false || $from > $to) {
            $this->error('Номера страниц должны быть положительными, а --from не больше --to.');

            return self::INVALID;
        }
        try {
            foreach (['jobs', 'vacancies', 'request_state'] as $table) {
                if (! Schema::connection('avito')->hasTable($table)) {
                    $this->error('Сначала выполните avito:storage-init.');

                    return self::FAILURE;
                }
            }
        } catch (\Throwable) {
            $this->error('Не удалось открыть хранилище Avito.');

            return self::FAILURE;
        }

        if ($this->option('chain')) {
            CollectPublicPage::dispatch($from, $to, true)->onConnection('avito');
            $this->info("Поставлена страница {$from} (далее по цепочке до {$to}).");

            return self::SUCCESS;
        }

        for ($page = $from; $page <= $to; $page++) {
            CollectPublicPage::dispatch($page, $to, false)->onConnection('avito');
        }
        $this->info('Поставлено страниц: '.($to - $from + 1).'.');

        return self::SUCCESS;
    }
}
