<?php

namespace App\Console\Commands\AgentLoop;

use App\Support\AgentLoop\RunHistory;
use App\Support\AgentLoop\ScheduledFeeds;
use Illuminate\Console\Command;

class ShowFeedStatus extends Command
{
    protected $signature = 'agent-loop:status {--history : Последние 20 результатов в порядке завершения}';

    protected $description = 'Показать результаты плановых сборов без запуска парсеров';

    public function handle(RunHistory $history): int
    {
        if ($this->option('history')) {
            $this->table(
                ['Фид', 'План (МСК)', 'Старт', 'Конец', 'Этап', 'Статус', 'Код', 'Архив', 'Байт', 'Раз'],
                $history->recent(),
            );

            return self::SUCCESS;
        }

        $latest = $history->latestBySource();
        $now = now(ScheduledFeeds::TIMEZONE);
        $rows = [];
        foreach (ScheduledFeeds::all() as $source => $feed) {
            $slot = ScheduledFeeds::slot($feed['cron'], $now);
            $last = $latest[$source] ?? null;
            $rows[] = [
                $source, $slot,
                ($last['scheduled_for'] ?? null) === $slot ? $last['status'] : 'no_completion',
                $last['finished_at'] ?? '—',
            ];
        }
        $this->table(['Фид', 'Последний плановый запуск (МСК)', 'Статус', 'Последнее завершение'], $rows);
        $this->line('no_completion — нет события завершения. Сбор мог ещё идти, не запуститься или пройти до подключения мониторинга.');

        return self::SUCCESS;
    }
}
