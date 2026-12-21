<?php

namespace App\Console\Commands\AgentLoop;

use App\Support\AgentLoop\FeedMonitor;
use App\Support\AgentLoop\IncidentCapture;
use App\Support\AgentLoop\ScheduledFeeds;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class RunScheduledFeed extends Command
{
    protected $signature = 'feeds:scheduled {parser : Полная команда из расписания, одним аргументом}';

    protected $description = 'Выполнить один плановый сбор, публикацию и проверку результата';

    public function handle(FeedMonitor $monitor): int
    {
        $parser = $this->argument('parser');
        foreach (ScheduledFeeds::all() as $source => $feed) {
            if ($parser === $feed['command'] || $parser === ($feed['external_command'] ?? null)) {
                return $this->collect($monitor, $source, $feed, $parser);
            }
        }

        $this->error('Команда отсутствует в списке плановых сборов.');

        return self::INVALID;
    }

    private function collect(FeedMonitor $monitor, string $source, array $feed, string $parser): int
    {
        $startedAt = now(ScheduledFeeds::TIMEZONE);
        $steps = [['collect', $parser]];
        foreach ($feed['generate'] ?? [] as $generator) {
            $steps[] = ['generate', $generator];
        }
        $steps[] = ['archive', 'xml:tar '.$source];

        $capture = IncidentCapture::start($source);
        $previous = [];
        foreach ($steps as [$stage, $command]) {
            if ($stage === 'archive') {
                $previous = $monitor->archives($source);
            }

            $tail = '';
            try {
                // Keep parser memory, HTTP pacing and console events isolated per command.
                $result = Process::path(base_path())
                    ->env(['AGENT_LOOP_CAPTURE' => $stage === 'collect' && $capture ? $capture->id : false])
                    ->forever()->quietly()->run(
                        [PHP_BINARY, base_path('artisan'), ...explode(' ', $command)],
                        function (string $type, string $chunk) use (&$tail) {
                            $this->output->write($chunk, false, OutputInterface::OUTPUT_RAW);
                            $tail = substr($tail.$chunk, -16384);
                        },
                    );
                $code = $result->exitCode() ?? self::FAILURE;
            } catch (Throwable $e) {
                $code = self::FAILURE;
                $tail = $e->getMessage();
                $this->error("Не удалось выполнить {$command} (".$e::class.').');
            }

            if ($code !== self::SUCCESS) {
                $this->error("Сбой команды {$command}, код {$code}.");
                break;
            }
        }

        // Runs inside the scheduled process, including for runInBackground and the external runner.
        try {
            $monitor->finished($source, $feed['cron'], $startedAt, $stage, $code, $tail, $previous, $capture);
        } catch (Throwable $e) {
            $this->warn('Не удалось записать результат мониторинга '.$source.' ('.$e::class.').');
        } finally {
            $capture?->discard();
        }

        return $code;
    }
}
