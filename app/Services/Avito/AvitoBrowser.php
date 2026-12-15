<?php

namespace App\Services\Avito;

use RuntimeException;
use Symfony\Component\Process\Process;

class AvitoBrowser
{
    public function fetchPage(int $page): array
    {
        $htmlPath = tempnam(sys_get_temp_dir(), 'avito-page-');
        if ($htmlPath === false) {
            throw new RuntimeException('Не удалось создать временный файл для страницы Avito.');
        }

        try {
            $process = new Process([
                'xvfb-run',
                '-a',
                'python3',
                base_path('scripts/avito_fetch_page.py'),
                '--page',
                (string) $page,
                '--html-output',
                $htmlPath,
            ], base_path(), null, null, 120);
            $process->run();

            $decoded = json_decode(trim($process->getOutput()), true);
            if (! is_array($decoded)) {
                throw new RuntimeException('Не удалось получить результат загрузки страницы Avito (код '.$process->getExitCode().').');
            }
            $decoded['html'] = '';
            if (($decoded['ok'] ?? false) && is_readable($htmlPath)) {
                $decoded['html'] = (string) file_get_contents($htmlPath);
            }

            return $decoded;
        } finally {
            if (is_file($htmlPath)) {
                @unlink($htmlPath);
            }
        }
    }
}
