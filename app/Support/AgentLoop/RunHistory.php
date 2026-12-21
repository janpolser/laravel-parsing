<?php

namespace App\Support\AgentLoop;

use PDO;
use RuntimeException;

final class RunHistory
{
    public function record(array $run): bool
    {
        $statement = $this->database()->prepare(<<<'SQL'
            INSERT INTO runs (source, scheduled_for, started_at, finished_at, stage, status, exit_code, archive, archive_bytes)
            VALUES (:source, :scheduled_for, :started_at, :finished_at, :stage, :status, :exit_code, :archive, :archive_bytes)
            ON CONFLICT (source, scheduled_for, stage, status) DO UPDATE SET
                started_at = excluded.started_at, finished_at = excluded.finished_at,
                exit_code = excluded.exit_code, archive = excluded.archive, archive_bytes = excluded.archive_bytes,
                occurrences = runs.occurrences + 1
            WHERE julianday(excluded.finished_at) >= julianday(runs.finished_at)
            RETURNING occurrences
            SQL);
        $statement->execute($run);

        // Only the first occurrence should raise an alert, even when a retry refreshes the status.
        return $statement->fetchColumn() === 1;
    }

    /** Reserve only a real, publishable sample. A failure to write it must be retryable. */
    public function publishOnce(string $source, string $slot, callable $publish): void
    {
        $database = $this->database();
        $database->exec('CREATE TABLE IF NOT EXISTS submissions (source TEXT, slot TEXT, PRIMARY KEY (source, slot))');
        $database->beginTransaction();
        try {
            $insert = $database->prepare('INSERT OR IGNORE INTO submissions (source, slot) VALUES (?, ?)');
            $insert->execute([$source, $slot]);
            if ($insert->rowCount() === 1) {
                $publish();
            }
            $database->commit();
        } catch (\Throwable $e) {
            $database->rollBack();
            throw $e;
        }
    }

    public function recent(int $limit = 20): array
    {
        $statement = $this->database()->prepare(<<<'SQL'
            SELECT * FROM runs ORDER BY julianday(finished_at) DESC, rowid DESC LIMIT :limit
            SQL);
        $statement->bindValue(':limit', max(0, $limit), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function latestBySource(): array
    {
        $statement = $this->database()->query(<<<'SQL'
            WITH ranked AS (
                SELECT rowid AS id, ROW_NUMBER() OVER (
                    PARTITION BY source ORDER BY julianday(finished_at) DESC, rowid DESC
                ) AS position
                FROM runs
            )
            SELECT * FROM runs WHERE rowid IN (SELECT id FROM ranked WHERE position = 1)
            SQL);

        return array_column($statement->fetchAll(PDO::FETCH_ASSOC), null, 'source');
    }

    private function database(): PDO
    {
        $directory = storage_path('app/private/agent-loop');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create private agent loop directory.');
        }

        $database = new PDO('sqlite:'.$directory.'/state.sqlite');
        $database->exec('PRAGMA busy_timeout = 5000');
        $database->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS runs (
                source TEXT NOT NULL,
                scheduled_for TEXT NOT NULL,
                started_at TEXT NOT NULL,
                finished_at TEXT NOT NULL,
                stage TEXT NOT NULL,
                status TEXT NOT NULL,
                exit_code INTEGER NOT NULL,
                archive TEXT,
                archive_bytes INTEGER,
                occurrences INTEGER NOT NULL DEFAULT 1,
                UNIQUE (source, scheduled_for, stage, status)
            )
            SQL);

        return $database;
    }
}
