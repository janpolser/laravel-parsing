<?php

namespace App\Jobs\Avito;

use App\Services\Avito\AvitoBrowser;
use App\Services\Avito\PublicVacancies;
use App\Services\Avito\RequestGuard;
use App\Services\Avito\VacancyStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class CollectPublicPage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $page,
        public int $lastPage = 1,
        public bool $chain = false,
    ) {
    }

    public function handle(RequestGuard $guard, AvitoBrowser $browser, PublicVacancies $parser, VacancyStorage $storage): void
    {
        $guard->withPermit(function (callable $record) use ($browser, $parser, $storage) {
            $result = $browser->fetchPage($this->page);
            $denial = $result['denial_status'] ?? null;
            $retryAfter = is_string($result['retry_after'] ?? null) ? $result['retry_after'] : null;
            if (is_int($denial) && in_array($denial, [403, 429], true)) {
                $record($denial, $retryAfter);
            }
            if (! ($result['ok'] ?? false)) {
                throw new RuntimeException($result['message'] ?? 'Страница Avito не загружена.');
            }

            $rows = $parser->extract($result['html'] ?? '', 500);
            foreach ($rows as $row) {
                $storage->save($row);
            }
            Log::info('Avito public page collected', ['page' => $this->page, 'saved' => count($rows)]);

            if ($this->chain && $rows !== [] && $this->page < $this->lastPage) {
                self::dispatch($this->page + 1, $this->lastPage, true)->onConnection('avito');
            }
        });
    }
}
