<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\Client;
use Archetype\Schema\SchemaMetadata;
use Archetype\Sql\SqlIdentifiers;

/** @internal Read the migration table selected by the metadata query, including older layouts. */
final readonly class SchemaMigrationHistory
{
    public const string TABLE = 'schema_migrations';

    private const array FIELDS = [
        'migration_id', 'direction', 'status', 'statements_count', 'started_at',
        'finished_at', 'error', 'checksum', 'actor', 'applied_at',
    ];

    /** @param array<string, true> $columns */
    private function __construct(
        private Client $client,
        private string $driver,
        private ?string $schema,
        private ?string $table,
        public array $columns,
    ) {
    }

    public static function inspect(Client $client, string $driver, ?string $schema = null): self
    {
        $metadata = SchemaMetadata::columnNames($client, $driver, $schema, self::TABLE);
        $table = $metadata === null ? null : SqlIdentifiers::quoteName($driver, $metadata['schema']) . '.' . self::TABLE;
        return new self($client, $driver, $schema, $table, $metadata['columns'] ?? []);
    }

    /** @return array<string,mixed> */
    public function status(int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        $rows = [];
        $summary = [
            'total' => 0, 'success' => 0, 'failed' => 0, 'running' => 0, 'other' => 0,
            'lastAppliedAt' => null,
        ];
        foreach ($this->entries($limit) as $entry) {
            $row = $this->normalize($entry);
            $rows[] = $row;
            $status = $row['status'];
            $group = in_array($status, ['success', 'failed', 'running'], true) ? $status : 'other';
            $summary[$group]++;
            $summary['total']++;
            $summary['lastAppliedAt'] ??= $row['appliedAt'];
        }
        return [
            'driver' => $this->driver,
            'schema' => $this->schema,
            'tableExists' => $this->table !== null,
            'limit' => $limit,
            'summary' => $summary,
            'rows' => $rows,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function entries(int $limit): array
    {
        if ($this->table === null) {
            return [];
        }
        $fields = [];
        foreach (self::FIELDS as $name) {
            if (isset($this->columns[$name])) {
                $fields[] = "{$name} AS {$name}";
            }
        }
        // A forced re-apply updates the date without changing the original id.
        $order = [];
        if (isset($this->columns['applied_at'])) {
            $order[] = $this->driver === 'pgsql' ? 'applied_at DESC NULLS LAST' : 'applied_at DESC';
        }
        if (isset($this->columns['id'])) {
            $order[] = 'id DESC';
        } else {
            // Older tables can have only the natural key (migration_id, direction).
            foreach (['migration_id', 'direction'] as $key) {
                if (isset($this->columns[$key])) {
                    $order[] = $key . ' DESC';
                }
            }
        }
        $select = $fields === [] ? '1 AS present' : implode(', ', $fields);
        $sort = $order === [] ? '' : ' ORDER BY ' . implode(', ', $order);
        return $this->client->select("SELECT {$select} FROM {$this->table}{$sort} LIMIT {$limit}");
    }

    /**
     * @param array<string,mixed> $entry
     * @return array{status:string,appliedAt:?string,...}
     */
    private function normalize(array $entry): array
    {
        return [
            'migrationId' => (string)($entry['migration_id'] ?? null),
            'direction' => (string)($entry['direction'] ?? null),
            'status' => self::normalizeStatus($entry['status'] ?? null),
            'statementsCount' => (int)($entry['statements_count'] ?? null),
            'startedAt' => self::nullableString($entry['started_at'] ?? null),
            'finishedAt' => self::nullableString($entry['finished_at'] ?? null),
            'appliedAt' => self::nullableString($entry['applied_at'] ?? null),
            'checksum' => self::nullableString($entry['checksum'] ?? null),
            'actor' => self::nullableString($entry['actor'] ?? null),
            'error' => self::nullableString($entry['error'] ?? null),
        ];
    }

    public static function normalizeStatus(mixed $status): string
    {
        return strtolower(self::nullableString($status) ?? 'success');
    }

    private static function nullableString(mixed $value): ?string
    {
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }
}
