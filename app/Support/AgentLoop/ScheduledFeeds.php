<?php

namespace App\Support\AgentLoop;

use Cron\CronExpression;
use DateTimeInterface;

final class ScheduledFeeds
{
    public const TIMEZONE = 'Europe/Moscow';

    public static function all(): array
    {
        $feeds = json_decode(file_get_contents(base_path('agent-loop/config/sources.json')), true, flags: JSON_THROW_ON_ERROR);

        // A feed is opt-in. Never include Avito, even through a secondary command.
        foreach ($feeds as $source => $feed) {
            $commands = [$feed['command'], $feed['external_command'] ?? '', ...($feed['generate'] ?? [])];
            if (!preg_match('/^[a-z0-9-]+$/D', $source) || str_contains(strtolower($source.' '.implode(' ', $commands)), 'avito')) {
                unset($feeds[$source]);
            }
        }

        return $feeds;
    }

    public static function slot(string $cron, DateTimeInterface $at): string
    {
        return (new CronExpression($cron))->getPreviousRunDate($at, 0, true, self::TIMEZONE)->format(DATE_ATOM);
    }
}
