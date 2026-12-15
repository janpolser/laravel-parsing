<?php

namespace App\Console\Commands\Avito;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use XMLWriter;

class GenerateFeed extends Command
{
    private const TIMEZONE = 'Europe/Moscow';

    private const HOST = 'avito.ru';

    protected $signature = 'avito:feed
        {--output= : Каталог публикации, по умолчанию storage/app/public/avito}
        {--shard-size=50000 : Максимум записей в одном XML-шарде}
        {--limit=0 : Максимум записей, 0 — все}
        {--compress=gz : gz или none}
        {--keep=2 : Сколько опубликованных версий хранить}';

    protected $description = 'Публикует вакансии Avito шардированным XML-фидом';

    public function handle(): int
    {
        $shardSize = filter_var($this->option('shard-size'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $keep = filter_var($this->option('keep'), FILTER_VALIDATE_INT);
        $compress = (string) $this->option('compress');
        if ($shardSize === false || $shardSize < 1 || $limit === false || $limit < 0
            || $keep === false || $keep < 1 || ! in_array($compress, ['gz', 'none'], true)) {
            $this->error('Проверьте --shard-size, --limit, --keep и --compress.');

            return self::INVALID;
        }

        $output = (string) ($this->option('output') ?: '');
        $root = $output === ''
            ? storage_path('app/public/avito')
            : (str_starts_with($output, '/') ? $output : base_path($output));
        $releases = $root . '/releases';
        $version = CarbonImmutable::now(self::TIMEZONE)->format('Ymd_His');
        $tmp = $releases . '/.' . $version . '.tmp';

        try {
            if (is_dir($tmp)) {
                File::deleteDirectory($tmp);
            }
            File::ensureDirectoryExists($tmp, 0755);

            $result = $this->writeShards($tmp, $shardSize, $limit, $compress === 'gz');
            if ($result['records'] === 0) {
                throw new \RuntimeException('В таблице vacancies нет вакансий для фида.');
            }

            $manifest = [
                'host' => self::HOST,
                'version' => $version,
                'generated_at' => CarbonImmutable::now(self::TIMEZONE)->toIso8601String(),
                'shard_size' => $shardSize,
                'records' => $result['records'],
                'skipped' => $result['skipped'],
                'compression' => $compress === 'gz' ? 'gzip' : 'none',
                'shards' => $result['shards'],
            ];
            $this->writeManifest($tmp, $manifest);
            $this->writeIndex($tmp, $manifest);

            $release = $releases . '/' . $version;
            if (! rename($tmp, $release)) {
                throw new \RuntimeException('Не удалось зафиксировать версию фида.');
            }
            $this->publishLatest($root, $version);
            $this->pruneReleases($releases, $version, $keep);

            $this->info(sprintf(
                'Фид Avito опубликован: версия %s, записей %d, шардов %d, пропущено %d.',
                $version,
                $result['records'],
                count($result['shards']),
                $result['skipped']
            ));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if (is_dir($tmp)) {
                File::deleteDirectory($tmp);
            }
            $this->error('Фид Avito не опубликован; предыдущая версия сохранена: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @return array{records:int, skipped:int, shards:array<int, array<string, mixed>>}
     */
    private function writeShards(string $directory, int $shardSize, int $limit, bool $compress): array
    {
        $query = DB::connection('avito')->table('vacancies')->select([
            'source_id', 'url', 'title', 'description', 'company', 'location',
            'source_published_at', 'first_seen_at', 'last_seen_at',
        ])->orderBy('source_id');
        if ($limit > 0) {
            $query->limit($limit);
        }

        $records = 0;
        $skipped = 0;
        $shards = [];
        $inShard = 0;
        $writer = null;
        $path = '';

        foreach ($query->cursor() as $row) {
            $url = trim((string) ($row->url ?? ''));
            $title = trim((string) ($row->title ?? ''));
            if ($url === '' || $title === '') {
                $skipped++;

                continue;
            }

            if ($writer === null) {
                $index = count($shards) + 1;
                $extension = $compress ? '.xml.gz' : '.xml';
                $path = $directory . '/part-' . str_pad((string) $index, 5, '0', STR_PAD_LEFT) . $extension;
                $writer = new XMLWriter;
                if (! $writer->openURI(($compress ? 'compress.zlib://' : '') . $path)) {
                    throw new \RuntimeException('Не удалось открыть XML-шард: ' . basename($path));
                }
                $writer->startDocument('1.0', 'utf-8');
                $writer->startElement('source');
                $writer->writeAttribute('creation-time', CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d H:i:s') . ' GMT+3');
                $writer->writeAttribute('host', self::HOST);
                $writer->startElement('vacancies');
            }

            $this->writeVacancy($writer, $row);
            $records++;
            $inShard++;

            if ($inShard >= $shardSize) {
                $this->closeShard($writer);
                $writer = null;
                $shards[] = $this->shardInfo($path, $inShard);
                $path = '';
                $inShard = 0;
            }
            if ($records % 100000 === 0) {
                $this->line('Подготовлено записей: ' . $records);
            }
        }

        if ($writer !== null) {
            $this->closeShard($writer);
            $writer = null;
            $shards[] = $this->shardInfo($path, $inShard);
        }

        return ['records' => $records, 'skipped' => $skipped, 'shards' => $shards];
    }

    private function closeShard(XMLWriter $writer): void
    {
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();
        $writer->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function shardInfo(string $path, int $records): array
    {
        return [
            'file' => basename($path),
            'records' => $records,
            'bytes' => (int) filesize($path),
            'sha256' => hash_file('sha256', $path),
        ];
    }

    private function writeVacancy(XMLWriter $writer, object $row): void
    {
        $writer->startElement('vacancy');
        $this->writeTextElement($writer, 'url', trim((string) $row->url));
        $this->writeTextElement($writer, 'creation-date', $this->formatDate($row->source_published_at ?: $row->first_seen_at));
        $this->writeTextElement($writer, 'update-date', $this->formatDate($row->last_seen_at));
        $this->writeTextElement($writer, 'job-name', trim((string) $row->title));
        $this->writeTextElement($writer, 'description', trim((string) ($row->description ?? '')));

        $location = trim((string) ($row->location ?? ''));
        if ($location !== '') {
            $writer->startElement('addresses');
            $writer->startElement('address');
            $this->writeTextElement($writer, 'location', $location);
            $writer->endElement();
            $writer->endElement();
        }

        $writer->startElement('company');
        $this->writeTextElement($writer, 'name', trim((string) ($row->company ?? '')));
        $writer->endElement();
        $writer->endElement();
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value, 'UTC')
                ->setTimezone(self::TIMEZONE)
                ->format('Y-m-d H:i:s') . ' GMT+3';
        } catch (\Throwable) {
            return null;
        }
    }

    private function writeTextElement(XMLWriter $writer, string $name, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $writer->startElement($name);
        $writer->text((string) $value);
        $writer->endElement();
    }

    private function writeManifest(string $directory, array $manifest): void
    {
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($directory . '/manifest.json', $json . "\n") === false) {
            throw new \RuntimeException('Не удалось записать manifest.json.');
        }
    }

    private function writeIndex(string $directory, array $manifest): void
    {
        $writer = new XMLWriter;
        if (! $writer->openURI($directory . '/index.xml')) {
            throw new \RuntimeException('Не удалось записать index.xml.');
        }
        $writer->startDocument('1.0', 'utf-8');
        $writer->startElement('feed');
        $writer->writeAttribute('host', self::HOST);
        $writer->writeAttribute('creation-time', CarbonImmutable::parse($manifest['generated_at'])->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s') . ' GMT+3');
        $writer->writeAttribute('records', (string) $manifest['records']);
        $writer->startElement('shards');
        foreach ($manifest['shards'] as $shard) {
            $writer->startElement('shard');
            $writer->writeAttribute('file', (string) $shard['file']);
            $writer->writeAttribute('records', (string) $shard['records']);
            $writer->writeAttribute('bytes', (string) $shard['bytes']);
            $writer->writeAttribute('sha256', (string) $shard['sha256']);
            $writer->endElement();
        }
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();
        $writer->flush();
    }

    private function publishLatest(string $root, string $version): void
    {
        $latest = $root . '/latest';
        $tmpLink = $root . '/.latest-' . $version;

        if (is_link($tmpLink) || is_file($tmpLink)) {
            unlink($tmpLink);
        }
        if (! symlink('releases/' . $version, $tmpLink)) {
            throw new \RuntimeException('Не удалось создать временную ссылку latest.');
        }
        if (! is_link($latest) && is_dir($latest)) {
            $legacy = $root . '/releases/legacy-' . $version;
            if (! rename($latest, $legacy)) {
                unlink($tmpLink);
                throw new \RuntimeException('Не удалось переместить старый latest.');
            }
        }
        if (! rename($tmpLink, $latest)) {
            unlink($tmpLink);
            throw new \RuntimeException('Не удалось переключить latest.');
        }
    }

    private function pruneReleases(string $releases, string $current, int $keep): void
    {
        $names = array_values(array_filter(
            scandir($releases) ?: [],
            static fn (string $name): bool => $name !== '.' && $name !== '..' && ! str_starts_with($name, '.') && is_dir($releases . '/' . $name)
        ));
        sort($names);
        $remove = array_slice($names, 0, max(0, count($names) - $keep));
        foreach ($remove as $name) {
            if ($name !== $current) {
                File::deleteDirectory($releases . '/' . $name);
            }
        }
    }
}
