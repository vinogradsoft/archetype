<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaToolJsonInputTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    public function testExplicitlyEmptySchemaCanDescribeTableRemoval(): void
    {
        $from = $this->writeFile('{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
        $to = $this->writeFile('{"driver":"pgsql","tables":{}}');
        $result = (new SchemaTool())->execute(new SchemaOptions(action: 'diff', from: $from, to: $to));

        self::assertSame(['- table items'], $result->diff['changes']);
    }

    /** @dataProvider invalidSqlDrivers */
    public function testInvalidDriverStopsSqlBeforeWritingAPlan(
        string $action,
        string $fromDriver,
        string $toDriver,
        ?string $db,
        string $reason,
    ): void {
        $from = $this->writeSnapshot(['driver' => $fromDriver, 'tables' => []]);
        $to = $this->writeSnapshot(['driver' => $toDriver, 'tables' => []]);
        $out = $this->writeFile('existing plan');

        try {
            (new SchemaTool())->execute(new SchemaOptions(
                action: $action, db: $db, from: $from, to: $to, out: $out,
                sql: $action === 'diff', dryRun: $action === 'apply',
            ));
            self::fail('An invalid driver must stop SQL generation.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString($reason, $error->getMessage());
            self::assertSame('existing plan', file_get_contents($out));
        }
    }

    public static function invalidSqlDrivers(): iterable
    {
        yield 'different snapshots' => ['plan', 'pgsql', 'mysql', null, 'Conflicting'];
        yield 'different explicit connection' => ['apply', 'pgsql', 'pgsql', 'mysql', 'Conflicting'];
        yield 'unsupported source' => ['diff', 'sqlite', 'mysql', null, 'sqlite'];
        yield 'unsupported target' => ['plan', 'pgsql', 'other', 'pg', 'other'];
        yield 'unknown CLI alias' => ['plan', '', '', 'sqlite', 'sqlite'];
        yield 'missing driver' => ['apply', '', '', null, '--db'];
    }

    public function testInvalidAliasFailsBeforeConnectingToTheDatabase(): void
    {
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                action: 'plan', db: 'sqlite', from: 'db', to: 'db', json: true,
            ));
            self::fail('An invalid --db value must be rejected before opening a connection.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString('sqlite', $error->getMessage());
        }
    }

    /** @dataProvider invalidSnapshotProvider */
    public function testMalformedSnapshotCannotGenerateMigration(string $json, string $key): void
    {
        $from = $this->writeFile('{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
        $to = $this->writeFile($json);

        try {
            (new SchemaTool())->execute(new SchemaOptions(action: 'diff', from: $from, to: $to, sql: true));
            self::fail('An incomplete snapshot must not produce SQL.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString($key, $error->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidSnapshotProvider(): iterable
    {
        yield 'missing tables' => ['{"driver":"pgsql"}', 'tables'];
        yield 'null tables' => ['{"tables":null}', 'tables'];
        yield 'invalid driver' => ['{"driver":false,"tables":{}}', 'driver'];
        yield 'absent columns' => ['{"tables":{"items":{}}}', 'tables.items'];
        yield 'invalid type' => ['{"tables":{"items":{"columns":{"id":{"type":[],"nullable":false}}}}}', 'columns.id'];
        yield 'invalid nullability' => ['{"tables":{"items":{"columns":{"id":{"type":"int","nullable":"true"}}}}}', 'columns.id'];
        yield 'invalid primary key' => ['{"tables":{"items":{"columns":{},"primaryKey":[null]}}}', 'primaryKey'];
        yield 'invalid index' => ['{"tables":{"items":{"columns":{},"indexes":{"idx":{"columns":["x"],"unique":1}}}}}', 'idx.unique'];
        yield 'invalid foreign key' => ['{"tables":{"items":{"columns":{},"foreignKeys":{"fk":{"columns":["x"]}}}}}', 'fk.refTable'];
    }

    /** @dataProvider invalidKeys */
    public function testInvalidKeysPreserveThePreviousPlan(array $keys, string $reason): void
    {
        $id = ['type' => 'integer', 'nullable' => false];
        $from = $this->writeSnapshot(['driver' => 'pgsql', 'tables' => []]);
        $to = $this->writeSnapshot(['tables' => [
            'notes' => ['columns' => ['id' => $id, 'station_id' => $id]] + $keys,
            'stations' => ['columns' => ['id' => $id], 'primaryKey' => ['id']],
        ]]);
        $out = $this->writeFile('reviewed plan');
        try {
            (new SchemaTool())->execute(new SchemaOptions(action: 'plan', from: $from, to: $to, out: $out));
            self::fail('A malformed key must not produce a migration.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString($reason, $error->getMessage());
            self::assertStringNotContainsString('--db', $error->getMessage());
            self::assertSame('reviewed plan', file_get_contents($out));
        }
    }

    public static function invalidKeys(): iterable
    {
        yield 'unknown primary key column' => [['primaryKey' => ['other']], 'notes.primaryKey'];
        yield 'empty index' => [['indexes' => ['ix' => ['columns' => []]]], 'notes.indexes.ix'];
        yield 'unknown index column' => [['indexes' => ['ix' => ['columns' => ['other']]]], 'notes.indexes.ix'];
        yield 'duplicate index column' => [['indexes' => ['ix' => ['columns' => ['id', 'id']]]], 'notes.indexes.ix'];
        $key = ['columns' => ['station_id'], 'refTable' => 'stations', 'refColumns' => ['id']];
        foreach ([
            'empty key' => ['columns' => [], 'refColumns' => []],
            'different arity' => ['columns' => ['station_id', 'id']],
            'unknown child column' => ['columns' => ['missing']],
            'unknown table' => ['refTable' => 'missing'],
            'unknown parent column' => ['refColumns' => ['missing']],
            'invalid action' => ['onUpdate' => 'unknown'],
        ] as $label => $invalid) {
            yield $label => [['foreignKeys' => ['fk' => $invalid + $key]], 'notes.foreignKeys.fk'];
        }
    }

    public function testStrictIdempotencyChecksNewTableIndexesBeforeWritingThePlan(): void
    {
        $from = $this->writeSnapshot(['driver' => 'pgsql', 'tables' => []]);
        $to = $this->writeSnapshot(['tables' => ['notes' => [
            'columns' => ['station_id' => ['type' => 'integer', 'nullable' => false]],
            'indexes' => ['ix_notes_station' => ['columns' => ['station_id']]],
        ]]]);
        $out = $this->writeFile('reviewed plan');
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                action: 'plan', from: $from, to: $to, out: $out, idempotentStrict: true,
            ));
            self::fail('Only the table creation is guarded.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_IDEMPOTENCY_BLOCK, $error->exitCode());
            self::assertStringContainsString('ix_notes_station', $error->getMessage());
            self::assertSame('reviewed plan', file_get_contents($out));
        }
    }

    public function testSnapshotJsonSizeLimitRejectsLargeInputBeforeDecode(): void
    {
        $this->withEnv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES', '100', function (): void {
            $fromFile = $this->writeFile('{"driver":"pgsql","tables":{},"pad":"' . str_repeat('x', 200) . '"}');
            $toFile = $this->writeSnapshot([
                'driver' => 'pgsql',
                'tables' => [],
            ]);

            $tool = new SchemaTool(dirname(__DIR__, 2));

            try {
                $tool->execute(new SchemaOptions(
                    action: 'diff',
                    from: $fromFile,
                    to: $toFile,
                ));
                self::fail('Expected ToolException was not thrown');
            } catch (ToolException $e) {
                self::assertSame(ToolException::EXIT_INVALID_INPUT, $e->exitCode());
                self::assertStringContainsString('Snapshot JSON is too large', $e->getMessage());
            }
        });
    }

    public function testManualApprovalPlanJsonSizeLimitRejectsLargeInput(): void
    {
        $this->withEnv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES', '4096', function (): void {
            $fromFile = $this->writeSnapshot([
                'driver' => 'pgsql',
                'tables' => [
                    'users' => [
                        'columns' => [
                            'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                            'name' => ['type' => 'text', 'nullable' => true, 'default' => null],
                        ],
                        'primaryKey' => ['id'],
                        'foreignKeys' => [],
                        'indexes' => [],
                    ],
                ],
            ]);
            $toFile = $this->writeSnapshot([
                'driver' => 'pgsql',
                'tables' => [
                    'users' => [
                        'columns' => [
                            'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                            'full_name' => ['type' => 'text', 'nullable' => true, 'default' => null],
                        ],
                        'primaryKey' => ['id'],
                        'foreignKeys' => [],
                        'indexes' => [],
                    ],
                ],
            ]);

            $planFile = $this->writeFile(str_repeat('x', 8192));

            $tool = new SchemaTool(dirname(__DIR__, 2));

            try {
                $tool->execute(new SchemaOptions(
                    action: 'apply',
                    from: $fromFile,
                    to: $toFile,
                    dryRun: true,
                    failOnUnapprovedManual: true,
                    manualApprovalPlan: $planFile,
                ));
                self::fail('Expected ToolException was not thrown');
            } catch (ToolException $e) {
                self::assertSame(ToolException::EXIT_APPROVAL_BLOCK, $e->exitCode());
                self::assertStringContainsString('Plan JSON is too large', $e->getMessage());
            }
        });
    }

    /**
     * @param array<string,mixed> $snapshot
     */
    private function writeSnapshot(array $snapshot): string
    {
        return $this->writeFile((string)json_encode($snapshot));
    }

    private function writeFile(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_json_');
        if ($file === false) {
            self::fail('Failed to create temp file');
        }
        $this->files[] = $file;
        if (file_put_contents($file, $content) === false) {
            self::fail('Failed to write temp file');
        }
        return $file;
    }

    /**
     * @param callable():void $fn
     */
    private function withEnv(string $name, string $value, callable $fn): void
    {
        $prev = getenv($name);
        putenv($name . '=' . $value);
        try {
            $fn();
        } finally {
            if ($prev === false) {
                // Unset
                putenv($name);
            } else {
                putenv($name . '=' . $prev);
            }
        }
    }
}
