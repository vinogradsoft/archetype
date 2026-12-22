<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\PdoClient;

/** @internal Keep PostgreSQL's implicit TRUNCATE targets inside the selected set. */
final class PostgresSeedTruncator
{
    public function truncate(PdoClient $client, string $schema): void
    {
        $tx = $client->getTransactionManager();
        if (!$tx->beginTransaction()) {
            throw new ToolException('Cannot start PostgreSQL seed truncation.', ToolException::EXIT_DB);
        }
        try {
            // Recheck catalog membership on a fresh snapshot after waiting for locks.
            $client->update('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $tables = $this->tables($client, $schema);
            if ($tables !== []) {
                $client->update('LOCK TABLE ONLY ' . implode(', ONLY ', $tables) . ' IN ACCESS EXCLUSIVE MODE');
                if ($this->tables($client, $schema) !== $tables) {
                    throw new ToolException('Table selection changed during seed --truncate.', ToolException::EXIT_DB);
                }
                // One list permits internal foreign keys. RESTRICT refuses all other incoming references.
                $client->update('TRUNCATE TABLE ' . implode(', ', $tables) . ' RESTART IDENTITY RESTRICT');
            }
            if (!$tx->commit()) {
                throw new ToolException('Cannot commit PostgreSQL seed truncation.', ToolException::EXIT_DB);
            }
        } catch (\Throwable $error) {
            $tx->rollBack();
            if ($error instanceof \PDOException) {
                // PostgreSQL's FK hint suggests CASCADE, which would defeat the schema boundary.
                $message = explode("\n", $error->getMessage(), 2)[0];
                throw new ToolException("PostgreSQL refused seed --truncate in schema '{$schema}'. {$message}", ToolException::EXIT_DB);
            }
            throw $error;
        }
    }

    /** @return array<int, string> Relation OID to quoted, schema-qualified name. */
    private function tables(PdoClient $client, string $schema): array
    {
        // RESTRICT controls foreign keys only. A parent still truncates its partitions and
        // inheritance children, so reject every hierarchy that straddles the selection.
        $rows = $client->select(<<<'SQL'
            WITH targets AS (
                SELECT c.oid, pg_catalog.format('%I.%I', n.nspname, c.relname) AS qualified_name
                FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = :schema
                  AND c.relkind IN ('r', 'p')
                  AND c.relpersistence IN ('p', 'u')
                  AND c.relname <> 'schema_migrations'
                  AND NOT EXISTS (
                      SELECT 1 FROM pg_catalog.pg_depend d
                      WHERE d.classid = 'pg_catalog.pg_class'::regclass
                        AND d.objid = c.oid AND d.deptype = 'e'
                  )
            )
            SELECT t.oid, t.qualified_name, (
                SELECT pg_catalog.format('%s -> %s', i.inhparent::regclass, i.inhrelid::regclass)
                FROM pg_catalog.pg_inherits i
                WHERE (i.inhparent IN (SELECT oid FROM targets)) <> (i.inhrelid IN (SELECT oid FROM targets))
                LIMIT 1
            ) AS crossing
            FROM targets t ORDER BY t.oid
            SQL, ['schema' => $schema]);

        $tables = [];
        foreach ($rows as $row) {
            if ($row['crossing'] !== null) {
                throw new ToolException(
                    'Table inheritance crosses the seed --truncate selection. ' . $row['crossing'],
                    ToolException::EXIT_DB
                );
            }
            $tables[(int)$row['oid']] = (string)$row['qualified_name'];
        }
        return $tables;
    }
}
