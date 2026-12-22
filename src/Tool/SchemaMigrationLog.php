<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\Client;

/** @internal Autocommit writes before and after each SQL attempt, keyed by migration and direction. */
final readonly class SchemaMigrationLog
{
    /** @var array{migration_id:string,direction:string} */
    private array $key;

    public function __construct(private Client $client, private SchemaMigration $migration)
    {
        $this->key = ['migration_id' => $migration->id, 'direction' => $migration->direction];
    }

    public function prepare(): ?string
    {
        $this->ensureTable();
        return $this->currentStatus();
    }

    /** Keep the original value to conditionally claim the row we observed. */
    private function currentStatus(): ?string
    {
        $rows = $this->client->select(
            'SELECT status FROM schema_migrations WHERE migration_id = :migration_id AND direction = :direction LIMIT 1',
            $this->key
        );
        return $rows === [] ? null : (string)($rows[0]['status'] ?? '');
    }

    public function start(?string $previous): string
    {
        $started = gmdate('Y-m-d H:i:s');
        $values = $this->key + [
            'checksum' => $this->migration->id,
            'status' => 'running',
            'statements_count' => count($this->migration->statements),
            'started_at' => $started,
            'actor' => $this->migration->actor,
        ];
        if ($previous === null) {
            $result = $this->client->insert(
                'INSERT INTO schema_migrations
                    (migration_id, direction, checksum, status, statements_count, started_at, actor, applied_at)
                 VALUES (:migration_id, :direction, :checksum, :status, :statements_count, :started_at, :actor, :applied_at)',
                $values + ['applied_at' => $started]
            );
        } else {
            // A competing apply may already have claimed the previously failed row.
            $result = $this->client->update(
                "UPDATE schema_migrations
                 SET checksum = :checksum, status = :status, statements_count = :statements_count,
                     started_at = :started_at, finished_at = NULL, error = NULL, actor = :actor
                 WHERE migration_id = :migration_id AND direction = :direction
                   AND COALESCE(status, '') = :previous",
                $values + ['previous' => $previous]
            );
        }
        if ($result['rowCount'] === 1) {
            return $started;
        }
        // MySQL counts changed rows. A forced restart can assign identical values within the same second.
        if ($this->migration->driver === 'mysql' && $this->migration->options->force
            && $previous === 'running' && $result['rowCount'] === 0 && $this->currentStatus() === 'running') {
            return $started;
        }
        throw new \RuntimeException('Migration history changed before starting the attempt.');
    }

    public function finish(string $status, ?string $error): string
    {
        $finished = gmdate('Y-m-d H:i:s');
        $result = $this->client->update(
            "UPDATE schema_migrations
             SET status = :status, finished_at = :finished_at, error = :error,
                 applied_at = CASE WHEN :status_success = 1 THEN :applied_at ELSE applied_at END
             WHERE migration_id = :migration_id AND direction = :direction AND status = 'running'",
            $this->key + [
                'status' => $status,
                'finished_at' => $finished,
                'error' => $error,
                'status_success' => $status === 'success' ? 1 : 0,
                'applied_at' => $finished,
            ]
        );
        if ($result['rowCount'] !== 1) {
            throw new \RuntimeException('Missing running migration in history.');
        }
        return $finished;
    }

    private function ensureTable(): void
    {
        $driver = $this->migration->driver;
        $existing = SchemaMigrationHistory::inspect($this->client, $driver)->columns;
        $postgres = $driver === 'pgsql';
        $time = $postgres ? 'TIMESTAMPTZ NULL' : 'TIMESTAMP NULL DEFAULT NULL';
        $columns = [
            'checksum' => 'VARCHAR(64) NULL',
            'status' => "VARCHAR(16) NOT NULL DEFAULT 'success'",
        ];
        if ($existing === []) {
            // Schema export preserves the original column order of each dialect.
            $count = ['statements_count' => 'INT NOT NULL'];
            $columns = $postgres ? $columns + $count : $count + $columns;
        }
        $columns += [
            'started_at' => $time,
            'finished_at' => $time,
            'error' => 'TEXT NULL',
            'actor' => 'VARCHAR(191) NULL',
        ];
        $definitions = [];
        foreach (array_diff_key($columns, $existing) as $column => $type) {
            $definitions[] = "{$column} {$type}";
        }
        if ($definitions === []) {
            return;
        }
        if ($existing !== []) {
            // MySQL lacks MariaDB's ADD COLUMN IF NOT EXISTS syntax.
            $add = $postgres ? 'ADD COLUMN IF NOT EXISTS ' : 'ADD COLUMN ';
            $this->client->update('ALTER TABLE schema_migrations ' . $add . implode(', ' . $add, $definitions));
            return;
        }

        $id = $postgres ? 'BIGSERIAL' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT';
        $date = $postgres ? 'TIMESTAMPTZ NOT NULL DEFAULT NOW()' : 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $unique = $postgres ? 'UNIQUE' : 'UNIQUE KEY uq_schema_migrations_migration_direction';
        $engine = $postgres ? '' : ' ENGINE=InnoDB';
        $this->client->update("CREATE TABLE IF NOT EXISTS schema_migrations (
    id {$id} PRIMARY KEY,
    migration_id VARCHAR(64) NOT NULL,
    direction VARCHAR(8) NOT NULL,
    " . implode(",\n    ", $definitions) . ",
    applied_at {$date},
    {$unique} (migration_id, direction)
){$engine}");
    }
}
