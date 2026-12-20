<?php

namespace App\Services\Avito;

use ZipArchive;

/**
 * Вытаскивает кандидатов в ключ мобильного API из APK, HTML и JSON.
 *
 * APK не разбирается до smali: строки в dex/resources.arsc лежат в пуле
 * строк открытым текстом, поэтому достаточно регулярных выражений по байтам.
 * Точность не важна — кандидаты всё равно проверяются живым запросом
 * в AvitoClientKeyValidator, а веса нужны только для порядка проверки.
 */
class ClientKeyExtractor
{
    private const PATTERN_PARAM = '~[?&]key=([A-Za-z0-9_\-]{16,80})~';

    private const PATTERN_NAMED = '~["\']?(?:mobileApiKey|mobile_api_key|clientKey|client_key|apiKey|api_key|x-client-key|X-Client-Key|X-API-KEY)["\']?\s*[:=]\s*["\']?([A-Za-z0-9_\-]{16,80})~';

    private const PATTERN_POOL = '~(?<![A-Za-z0-9_\-])([A-Za-z0-9_\-]{32,80})(?![A-Za-z0-9_\-])~';

    private const WEIGHT_PARAM = 10;

    private const WEIGHT_NAMED = 8;

    private const WEIGHT_POOL = 1;

    /** @var array<string, int> */
    private array $candidates = [];

    private int $remainingBytes = 0;

    private int $maxCandidates = 300;

    /**
     * @return array<string, int> кандидат => вес
     */
    public function extractFromApk(string $path, ?int $maxScanBytes = null, int $maxCandidates = 300): array
    {
        $this->reset($maxScanBytes, $maxCandidates);

        $this->scanArchive($path, 1);

        return $this->sorted();
    }

    /**
     * @return array<string, int>
     */
    public function extractFromHtml(string $html, int $maxCandidates = 300): array
    {
        $this->reset(null, $maxCandidates);
        $this->scanBytes($html);

        return $this->sorted();
    }

    /**
     * @return array<string, int>
     */
    public function extractFromJson(string $json, int $maxCandidates = 300): array
    {
        $this->reset(null, $maxCandidates);
        $this->scanBytes($json);

        return $this->sorted();
    }

    private function reset(?int $maxScanBytes, int $maxCandidates): void
    {
        $this->candidates = [];
        $this->remainingBytes = $maxScanBytes ?? (int) config('avito.client_keys.max_scan_mb', 384) * 1024 * 1024;
        $this->maxCandidates = max(1, $maxCandidates);
    }

    private function scanArchive(string $path, int $depth): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return;
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);

                if ($stat === false) {
                    continue;
                }

                $name = $stat['name'];

                if ($this->isNestedArchive($name)) {
                    if ($depth > 0 && $stat['size'] <= 40 * 1024 * 1024) {
                        $contents = $zip->getFromIndex($i);
                        if ($contents !== false) {
                            $this->scanNestedArchive($contents);
                        }
                    }

                    continue;
                }

                if (!$this->shouldScanEntry($name)) {
                    continue;
                }

                $limit = min($stat['size'], $this->remainingBytes);
                if ($limit <= 0) {
                    break;
                }

                $contents = $zip->getFromIndex($i);
                if ($contents === false) {
                    continue;
                }

                $this->scanBytes(substr($contents, 0, $limit));
            }
        } finally {
            $zip->close();
        }
    }

    private function scanNestedArchive(string $contents): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'avito-apk-');

        if ($tmp === false) {
            return;
        }

        try {
            file_put_contents($tmp, $contents);
            $this->scanArchive($tmp, 0);
        } finally {
            @unlink($tmp);
        }
    }

    private function isNestedArchive(string $name): bool
    {
        return (bool) preg_match('~\.(apk|apks|xapk)$~i', $name);
    }

    private function shouldScanEntry(string $name): bool
    {
        // Картинки и прочие бинарные ресурсы не нужны, а вот пул строк
        // resources.arsc и нативные библиотеки — да.
        return (bool) preg_match('~^(classes\d*\.dex|resources\.arsc|AndroidManifest\.xml)$~', $name)
            || (bool) preg_match('~^assets/.*\.(json|properties|txt|html|js)$~', $name)
            || (bool) preg_match('~^lib/[^/]+/.*\.so$~', $name);
    }

    private function scanBytes(string $blob): void
    {
        if ($this->remainingBytes <= 0) {
            return;
        }

        $this->remainingBytes -= strlen($blob);

        foreach ([
            self::PATTERN_PARAM => self::WEIGHT_PARAM,
            self::PATTERN_NAMED => self::WEIGHT_NAMED,
            self::PATTERN_POOL => self::WEIGHT_POOL,
        ] as $pattern => $weight) {
            if (!preg_match_all($pattern, $blob, $matches)) {
                continue;
            }

            foreach ($matches[1] as $candidate) {
                $this->add($candidate, $weight);
            }
        }
    }

    private function add(string $candidate, int $weight): void
    {
        $candidate = trim($candidate, " \t\n\r\0\x0B\"'");

        if (!$this->looksLikeKey($candidate)) {
            return;
        }

        if (isset($this->candidates[$candidate])) {
            $this->candidates[$candidate] = max($this->candidates[$candidate], $weight);

            return;
        }

        if (count($this->candidates) >= $this->maxCandidates) {
            // Держим только самых перспективных: если новый кандидат слабее
            // текущего минимума, дешевле его не запоминать.
            asort($this->candidates);
            $minimumKey = array_key_first($this->candidates);

            if ($minimumKey === null || $this->candidates[$minimumKey] >= $weight) {
                return;
            }

            unset($this->candidates[$minimumKey]);
        }

        $this->candidates[$candidate] = $weight;
    }

    private function looksLikeKey(string $candidate): bool
    {
        if (strlen($candidate) < 16 || strlen($candidate) > 80) {
            return false;
        }

        if (!preg_match('~^[A-Za-z0-9_\-]+$~', $candidate)) {
            return false;
        }

        if (ctype_digit($candidate)) {
            return false;
        }

        // Строки вида "KKKKKKKK..." или "-----" — почти всегда заливка.
        if (count(array_unique(str_split($candidate))) <= 3) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, int>
     */
    private function sorted(): array
    {
        $candidates = $this->candidates;
        arsort($candidates);

        return $candidates;
    }
}
