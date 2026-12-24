<?php

namespace App\Console\Commands\Avito;

use App\Services\Avito\RequestGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResumeRequests extends Command
{
    protected $signature = 'avito:resume-requests';

    protected $description = 'Вручную снимает остановку запросов Avito после HTTP 403';

    public function handle(): int
    {
        $db = DB::connection('avito');
        $lock = $db->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [RequestGuard::LOCK_ID]);
        if (! filter_var($lock->locked ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->error('Запрос к Avito уже выполняется.');

            return self::FAILURE;
        }
        try {
            $state = $db->table('request_state')->where('id', 1)->first();
            if ($state === null) {
                $this->error('Состояние ограничителя отсутствует.');

                return self::FAILURE;
            }
            if ($state->paused_until && CarbonImmutable::parse($state->paused_until)->isFuture()) {
                $this->error('Пауза после HTTP 429 ещё не закончилась.');

                return self::FAILURE;
            }
            $hasProxyStates = Schema::connection('avito')->hasTable('avito_proxy_states');
            if ($hasProxyStates && $db->table('avito_proxy_states')
                ->whereNotNull('paused_until')
                ->where('paused_until', '>', now('UTC'))
                ->exists()) {
                $this->error('Пауза после HTTP 429 ещё не закончилась.');

                return self::FAILURE;
            }
            $db->table('request_state')->where('id', 1)->update(['blocked' => false, 'paused_until' => null]);
            if (Schema::connection('avito')->hasTable('avito_proxy_states')) {
                $db->table('avito_proxy_states')->update(['blocked' => false, 'paused_until' => null]);
            }
            $this->info('Остановка Avito снята; запросы не выполнялись.');

            return self::SUCCESS;
        } finally {
            $db->selectOne('SELECT pg_advisory_unlock(?)', [RequestGuard::LOCK_ID]);
        }
    }
}
