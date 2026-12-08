<?php

namespace App\Console\Commands\Avito;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class InitializeStorage extends Command
{
    protected $signature = 'avito:storage-init';

    protected $description = 'Создаёт отдельную базу для вакансий Avito';

    public function handle(): int
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->error('Не установлен драйвер PDO PostgreSQL.');

            return self::FAILURE;
        }

        $exitCode = Artisan::call('migrate', [
            '--database' => 'avito',
            '--path' => 'database/migrations/avito',
            '--force' => true,
        ]);
        $this->output->write(Artisan::output());

        return $exitCode;
    }
}
