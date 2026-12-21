<?php

namespace App\Support\AgentLoop;

use Illuminate\Support\Str;

final class FailureClassifier
{
    private const PROTECTION_MARKERS = [
        'hirehi' => ['hirehi.disabled', 'hirehi.pause_until', 'hirehi.probe_completed'],
        'gossluzhba' => ['gossluzhba.disabled'],
    ];

    public function classify(string $source, string $output): string
    {
        foreach (self::PROTECTION_MARKERS[$source] ?? [] as $marker) {
            if (is_file(storage_path('app/private/'.$marker))) {
                return 'protected';
            }
        }

        $output = mb_strtolower($output);
        // A page number, offset or vacancy ID can equal an HTTP status.
        $statusPrefix = '~\b(?:http(?:/\d(?:\.\d)?)?|status(?: code)?|ошибка при (?:получении данных|запросе страницы \d+))\b\h*[:=(]?\h*';
        if (preg_match($statusPrefix.'(?:403|429|498)\b~u', $output)
            || Str::contains($output, ['captcha', 'капча', 'после защитного ответа', 'hirehi поставлен на паузу', 'контроль hirehi уже выполнен'])) {
            return 'protected';
        }

        if (Str::contains($output, ['уже выполняется', 'уже собирается другим процессом', 'already running', 'lock already held'])) {
            return 'running';
        }

        if (preg_match($statusPrefix.'5\d\d\b~u', $output)
            || preg_match('~\bcurl error (?:5|6|7|28|35|52|55|56|60|97)\b~', $output)
            || Str::contains($output, [
                'could not resolve', 'name resolution', 'dns lookup failed', 'dns resolution failed', 'dns error',
                'failed to connect', 'connection refused', 'connection reset', 'connection timeout', 'timed out',
                'network error', 'proxy error', 'proxy timeout', 'proxy connection failed', 'таймаут',
                'ошибка соединения', 'прокси не настроены', 'no space left on device', 'sqlstate[',
            ])) {
            return 'infra';
        }

        if (Str::contains($output, [
            'некорректный ответ', 'некорректный json', 'невалидный json', 'некорректный html',
            'некорректное поле', 'некорректная вакансия', 'некорректные детали вакансии',
            'некорректная карточка вакансии', 'некорректная пагинация локаций', 'некорректная страница вакансий',
            'противоречивую пагинацию на первой странице', 'api вернуло неполную страницу',
            'в ответе api нет массива', 'в ответе нет массива', 'в ответе нет справочника городов',
            'invalid vacancies payload', 'invalid vacancy id on page', 'неизвестный тип вакансии',
        ])) {
            return 'schema_suspected';
        }

        return 'unknown';
    }
}
