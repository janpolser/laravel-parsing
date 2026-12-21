<?php

namespace App\Support\AgentLoop;

use DateTimeInterface;
use Illuminate\Support\Facades\Log;

final class FeedMonitor
{
    public function __construct(private RunHistory $history, private FailureClassifier $classifier) {}

    public function archives(string $source): array
    {
        return glob(storage_path('app/public/'.$source.'/latest/*.tar')) ?: [];
    }

    public function finished(
        string $source,
        string $cron,
        DateTimeInterface $startedAt,
        string $stage,
        int $code,
        string $output,
        array $previous,
        ?IncidentCapture $capture = null,
    ): void {
        $archive = null;
        $bytes = null;

        if ($code !== 0) {
            $status = $stage === 'collect' ? $this->classifier->classify($source, $output) : $stage.'_failed';
        } else {
            // xml:tar can return zero without XML. Older TARs may also remain in latest/.
            $status = 'archive_missing';
            foreach (array_diff($this->archives($source), $previous) as $path) {
                if (!is_link($path) && is_file($path) && ($size = filesize($path)) > 0) {
                    $archive = basename($path);
                    $bytes = $size;
                    $status = 'ok';
                    break;
                }
            }
        }

        $run = [
            'source' => $source,
            'scheduled_for' => ScheduledFeeds::slot($cron, $startedAt),
            'started_at' => $startedAt->format(DATE_ATOM),
            'finished_at' => now(ScheduledFeeds::TIMEZONE)->format(DATE_ATOM),
            'stage' => $stage,
            'status' => $status,
            'exit_code' => $code,
            'archive' => $archive,
            'archive_bytes' => $bytes,
        ];

        $first = $this->history->record($run);
        try {
            $capture?->complete($run, $this->history);
        } finally {
            if ($first && $status !== 'ok') {
                Log::warning('Scheduled feed incident', $run);
            }
        }
    }
}
