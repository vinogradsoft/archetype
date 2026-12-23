<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\Client;

/** @internal Autocommit writes before and after each SQL attempt, keyed by migration and direction. */
final readonly class SchemaMigrationLog
{
    /** @var array{migration_id:string,direction:string} */
    private array $key;

    private string $successId;

    private function __construct(
        private Client $client,
        private SchemaMigration $migration,
        private ?string $previous,
        private string $observedSuccess,
        private ?string $reverses,
    ) {
        $this->key = ['migration_id' => $migration->id, 'direction' => $migration->direction];
        $this->successId = bin2hex(random_bytes(16));
    }

    /** A null result means the requested change is still in effect. */
    public static function prepare(Client $client, SchemaMigration $migration): ?self
    {
        self::ensureTable($client, $migration->driver);
        $opposite = $migration->options->oppositeDirection;
        $rows = $client->select(
            'SELECT direction, status, success_id, reverses_id FROM schema_migrations
             WHERE (migration_id = :migration_id AND direction = :direction)
                OR (migration_id = :opposite_id AND direction = :opposite_direction)',
            [
                'migration_id' => $migration->id, 'direction' => $migration->direction,
                'opposite_id' => $migration->oppositeId, 'opposite_direction' => $opposite,
            ]
        );
        $history = array_column($rows, null, 'direction');
        $current = $history[$migration->direction] ?? null;
        $other = $history[$opposite] ?? null;
        $previous = $current === null ? null : (string)($current['status'] ?? '');
        $status = $previous === null ? null : SchemaMigrationHistory::normalizeStatus($previous);
        $oppositeStatus = $other === null ? null : SchemaMigrationHistory::normalizeStatus($other['status'] ?? null);
        // Status describes the latest attempt. A failed forced rerun leaves the last success in effect.
        // Legacy rows have no success id, so their first inverse refers to the stable migration id.
        $observed = (string)($current['success_id'] ?? $migration->id);
        $reverses = isset($other['success_id'])
            ? (string)$other['success_id']
            : ($oppositeStatus === 'success' ? $migration->oppositeId : null);
        if (!$migration->options->force) {
            foreach ([$migration->direction => $status, $opposite => $oppositeStatus] as $direction => $state) {
                if ($state !== null && $state !== 'success' && $state !== 'failed') {
                    throw new \RuntimeException(
                        "Migration {$direction} status is {$state}. Check the database and concurrent runs before using --force."
                    );
                }
            }
            if ($status === 'success') {
                if ($reverses === null || ($current['reverses_id'] ?? null) === $reverses) {
                    return null;
                }
                // Only the successful inverse of this exact execution can make its SQL eligible again.
                if (($other['reverses_id'] ?? null) !== $observed) {
                    throw new \RuntimeException(
                        'Cannot determine the order of successful up and down migrations. Check the schema before using --force.'
                    );
                }
            }
        }
        return new self($client, $migration, $previous, $observed, $reverses);
    }

    public function start(bool $retry): string
    {
        $previous = $retry ? 'failed' : $this->previous;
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
            // A competing apply may have gone from success through running back to success.
            $result = $this->client->update(
                "UPDATE schema_migrations
                 SET checksum = :checksum, status = :status, statements_count = :statements_count,
                     started_at = :started_at, finished_at = NULL, error = NULL, actor = :actor
                 WHERE migration_id = :migration_id AND direction = :direction
                   AND COALESCE(status, '') = :previous AND COALESCE(success_id, migration_id) = :observed",
                $values + ['previous' => $previous, 'observed' => $this->observedSuccess]
            );
        }
        if ($result['rowCount'] === 1) {
            return $started;
        }
        // MySQL counts changed rows. A forced restart can assign identical values within the same second.
        if ($this->migration->driver === 'mysql' && $this->migration->options->force
            && $previous === 'running' && $result['rowCount'] === 0 && $this->client->select(
                "SELECT status FROM schema_migrations WHERE migration_id = :migration_id AND direction = :direction
                   AND status = 'running' AND COALESCE(success_id, migration_id) = :observed",
                $this->key + ['observed' => $this->observedSuccess]
            ) !== []) {
            return $started;
        }
        throw new \RuntimeException('Migration history changed before starting the attempt.');
    }

    public function finish(string $status, ?string $error): string
    {
        $finished = gmdate('Y-m-d H:i:s');
        // Publish both ends of the link with the success itself. Failed attempts cannot undo another success.
        $link = '';
        $values = $this->key + [
            'status' => $status, 'finished_at' => $finished, 'error' => $error, 'observed' => $this->observedSuccess,
        ];
        if ($status === 'success') {
            $link = ', applied_at = :applied_at, success_id = :success_id, reverses_id = :reverses_id';
            $values += ['applied_at' => $finished, 'success_id' => $this->successId, 'reverses_id' => $this->reverses];
        }
        $result = $this->client->update(
            "UPDATE schema_migrations
             SET status = :status, finished_at = :finished_at, error = :error{$link}
             WHERE migration_id = :migration_id AND direction = :direction AND status = 'running'
               AND COALESCE(success_id, migration_id) = :observed",
            $values
        );
        if ($result['rowCount'] !== 1) {
            throw new \RuntimeException('Missing running migration in history.');
        }
        return $finished;
    }

    private static function ensureTable(Client $client, string $driver): void
    {
        $existing = SchemaMigrationHistory::inspect($client, $driver)->columns;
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
            'success_id' => 'VARCHAR(40) NULL',
            'reverses_id' => 'VARCHAR(40) NULL',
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
            $client->update('ALTER TABLE schema_migrations ' . $add . implode(', ' . $add, $definitions));
            return;
        }

        $id = $postgres ? 'BIGSERIAL' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT';
        $date = $postgres ? 'TIMESTAMPTZ NOT NULL DEFAULT NOW()' : 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $unique = $postgres ? 'UNIQUE' : 'UNIQUE KEY uq_schema_migrations_migration_direction';
        $engine = $postgres ? '' : ' ENGINE=InnoDB';
        $client->update("CREATE TABLE IF NOT EXISTS schema_migrations (
    id {$id} PRIMARY KEY,
    migration_id VARCHAR(64) NOT NULL,
    direction VARCHAR(8) NOT NULL,
    " . implode(",\n    ", $definitions) . ",
    applied_at {$date},
    {$unique} (migration_id, direction)
){$engine}");
    }
}
