<?php

namespace App\Support\AgentLoop;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * The collector and its supervisor are separate PHP processes. Only a
 * synthetic contract sample may cross that boundary, never the HTTP body.
 */
final class IncidentCapture
{
    private bool $blocked = false;

    private const COMMANDS = [
        'wb' => 'wb:collect-wb-vacancies',
        'perekrestok' => 'perekrestok:collect-vacancies',
    ];

    private function __construct(private string $source, public readonly string $id) {}

    public static function start(string $source): ?self
    {
        if (!isset(self::COMMANDS[$source])) {
            return null;
        }

        return new self($source, $source.'-'.bin2hex(random_bytes(16)));
    }

    public static function listen(): void
    {
        $id = getenv('AGENT_LOOP_CAPTURE');
        if (!$id || !preg_match('/^([a-z]+)-[a-f0-9]{32}$/D', $id, $match) || !isset(self::COMMANDS[$match[1]])) {
            return;
        }

        $source = $match[1];
        Event::listen(CommandStarting::class, static function (CommandStarting $event) use ($source, $id) {
            if ($event->command === self::COMMANDS[$source]) {
                $capture = new self($source, $id);
                Event::listen(ResponseReceived::class, $capture->observe(...));
                Event::listen(ConnectionFailed::class, $capture->block(...));
            }
        });
    }

    public function block(): void
    {
        $this->blocked = true;
        $this->discard();
    }

    public function observe(ResponseReceived $event): void
    {
        try {
            $response = $event->response;
            if ($this->blocked || !$response->successful()) {
                // Even a later successful retry must not override a protection/network signal.
                $this->block();

                return;
            }

            $url = $event->request->url();
            $warmup = $this->source === 'wb' && $url === 'https://career.wb.ru/';
            if (!$warmup && !ResponseContract::matches($this->source, $url)) {
                return;
            }

            $stream = $response->toPsrResponse()->getBody();
            if (!$stream->isSeekable() || ($stream->getSize() ?? PHP_INT_MAX) > ResponseContract::MAX_BYTES) {
                return;
            }

            $position = $stream->tell();
            try {
                $body = $response->body();
                if (ResponseContract::isProtection($body)) {
                    $this->block();

                    return;
                }
                $example = ResponseContract::inspect($this->source, $url, $response->status(), $body);
            } finally {
                $stream->seek($position);
            }

            if ($example !== null) {
                File::ensureDirectoryExists(dirname($this->path()), 0700);
                File::put($this->path(), json_encode($example, JSON_THROW_ON_ERROR), true);
            }
        } catch (Throwable) {
            // Diagnostics must never turn a valid feed into a failed collection.
            $this->block();
        }
    }

    public function complete(array $run, RunHistory $history): void
    {
        $outbox = config('agent_loop.outbox') ?: storage_path('app/private/agent-loop/pending');
        if ($run['source'] !== $this->source) {
            return;
        }

        $slot = date_create_immutable($run['scheduled_for'])->format('Ymd-Hi');
        $job = $outbox.'/'.$this->source.'-'.$slot.'.json';
        if ($run['status'] !== 'schema_suspected' || $run['stage'] !== 'collect' || !$run['exit_code']) {
            // Cancel unclaimed work after a recovery or a subsequent protection signal.
            foreach (glob($outbox.'/'.$this->source.'-????????-????.json') ?: [] as $pending) {
                if (basename($pending) <= basename($job)) {
                    @unlink($pending);
                }
            }

            return;
        }

        if (!is_file($this->path())) {
            return;
        }

        $example = json_decode(File::get($this->path()), true, flags: JSON_THROW_ON_ERROR);
        $parser = match ($this->source) {
            'wb' => __DIR__.'/../../Console/Commands/WB/CollectWbVacancies.php',
            'perekrestok' => __DIR__.'/../../Console/Commands/Perekrestok/CollectVacancies.php',
        };
        $incident = [
            'source' => $this->source,
            'scheduled_for' => $run['scheduled_for'],
            'parser_sha256' => hash_file('sha256', $parser),
            'missing' => $example['missing'],
            'sample' => $example['sample'],
        ];

        $history->publishOnce($this->source, $slot, fn () => $this->publish($outbox, $job, $incident));
    }

    private function publish(string $outbox, string $job, array $incident): void
    {
        File::ensureDirectoryExists($outbox, 0700);
        // A consumer watching the directory must never see a partially written job.
        $temporary = $outbox.'/.'.$this->id;
        try {
            $json = json_encode($incident, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            // The host worker owns its private 0700 inbox. The app can run as another UID.
            if (File::put($temporary, $json, true) !== strlen($json) || !chmod($temporary, 0644) || !rename($temporary, $job)) {
                throw new RuntimeException('Cannot publish a diagnostic sample.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function discard(): void
    {
        if (is_file($this->path())) {
            @unlink($this->path());
        }
    }

    private function path(): string
    {
        return storage_path('app/private/agent-loop/capture/'.$this->id.'.json');
    }
}
