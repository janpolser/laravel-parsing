<?php

use App\Services\Avito\RequestGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Соединение с PostgreSQL удерживает блокировку, пока открыт stdin браузерной команды.
try {
    $app->make(RequestGuard::class)->withPermit(function (callable $record) {
        echo "ready\n";
        fflush(STDOUT);
        while (($line = fgets(STDIN)) !== false) {
            $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $record($event['status'], $event['retry_after']);
            echo "saved\n";
            fflush(STDOUT);
        }
    });
} catch (QueryException|PDOException $e) {
    fwrite(STDERR, "Не удалось прочитать или записать состояние ограничителя Avito в PostgreSQL.\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
