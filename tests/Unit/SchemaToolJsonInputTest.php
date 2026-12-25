<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaFixtures;

/** @group security */
final class SchemaToolJsonInputTest extends TestCase
{
    use SchemaFixtures;

    /** @dataProvider unsupportedDefaults */
    public function testUnsupportedDefaultStopsBeforeHooksOrWritingThePlan(
        string $driver, string $type, mixed $default, string $reason,
    ): void {
        $from = $this->writeSnapshot(['driver' => $driver, 'tables' => []]);
        $to = $this->writeSnapshot(['driver' => $driver, 'tables' => ['notes' => ['columns' => [
            'body' => ['type' => $type, 'nullable' => false, 'default' => $default],
        ]]]]);
        $out = $this->writeFile('reviewed');
        foreach ([
            new SchemaOptions('plan', from: $from, to: $to, out: $out),
            new SchemaOptions('apply', from: $from, to: $to, reportOut: $out, preHooks: ['missing']),
        ] as $options) {
            try {
                (new SchemaTool())->execute($options);
                self::fail('Expected an invalid default to stop before running the hook.');
            } catch (ToolException $failure) {
                self::assertSame(2, $failure->exitCode());
                self::assertStringContainsString($reason, $failure->getMessage());
                self::assertSame('reviewed', file_get_contents($out));
            }
        }
    }

    public static function unsupportedDefaults(): iterable
    {
        yield 'multiple kinds' => ['mysql', 'varchar(80)', ['literal' => 'x', 'expression' => 'now()'], 'columns.body'];
        yield 'numeric literal object' => ['mysql', 'varchar(80)', ['literal' => 7], 'columns.body'];
        yield 'empty object' => ['mysql', 'varchar(80)', [], 'columns.body'];
        yield 'PG has SQL expressions' => ['pgsql', 'text', ['literal' => 'x'], 'MySQL'];
        yield 'SQL null not allowed' => ['mysql', 'int', 'NULL', 'NOT NULL'];
        yield 'ambiguous quoted string' => ['mysql', 'varchar(80)', "'C:\\notes'", 'literal'];
        yield 'ambiguous raw expression' => ['mysql', 'varchar(80)', "concat('C:\\notes', 'file')", 'literal'];
        yield 'bad time precision' => ['mysql', 'timestamp', 'CURRENT_TIMESTAMP(7)', 'precision'];
        yield 'exponent above the limit' => ['mysql', 'decimal(12,6)', '1e309', 'exponent'];
        yield 'exponent below the limit' => ['mysql', 'decimal(12,6)', '1e-325', 'exponent'];
        yield 'bit is not text' => ['mysql', 'bit(4)', ['literal' => '1'], 'columns.body'];
        yield 'invalid bit digits' => ['mysql', 'bit(4)', "b'12'", 'columns.body'];
        yield 'too many bits' => ['mysql', 'bit(4)', 16, 'columns.body'];
        yield 'implicit bit width' => ['mysql', 'bit', 2, 'columns.body'];
        yield 'excessive bit width' => ['mysql', 'bit(65)', 0, 'columns.body'];
        yield 'extra characters before bit literal' => ['mysql', 'bit(4)', "xb'1'", 'columns.body'];
        yield 'extra characters after bit literal' => ['mysql', 'bit(4)', "b'1'2", 'columns.body'];
        yield 'trailing line break in bit literal' => ['mysql', 'bit(4)', "b'1'\n", 'columns.body'];
        yield 'negative bit value' => ['mysql', 'bit', -1, 'columns.body'];
        yield 'bit beyond PHP integer needs bit notation' => ['mysql', 'bit(64)', '18446744073709551615', 'columns.body'];
    }

    public function testExactMySqlNumbersArePreservedAcrossJsonDdlAndCatalogFormatting(): void
    {
        $from = $this->writeSnapshot(['driver' => 'mysql', 'tables' => []]);
        $to = $this->writeFile(<<<'JSON'
            {"driver":"mysql","tables":{"amounts":{"columns":{
              "a":{"type":"bigint unsigned","nullable":false,"default":18446744073709551615},
              "b":{"type":"decimal(19,13)","nullable":false,"default":"-00123456.1234567890123"},
              "c":{"type":"decimal(12,6)","nullable":false,"default":0.000001},
              "d":{"type":"decimal(12,6)","nullable":false,"default":"-1.25e+2"},
              "e":{"type":"decimal(17,16)","nullable":false,"default":0.1234567890123456}
            }}}}
            JSON);
        $tool = new SchemaTool();
        $result = $tool->execute(new SchemaOptions('diff', from: $from, to: $to, sql: true));
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS `amounts` (`a` bigint unsigned NOT NULL DEFAULT 18446744073709551615, '
            . '`b` decimal(19,13) NOT NULL DEFAULT -123456.1234567890123, `c` decimal(12,6) NOT NULL DEFAULT 0.000001, '
            . '`d` decimal(12,6) NOT NULL DEFAULT -125, `e` decimal(17,16) NOT NULL DEFAULT 0.1234567890123456)',
        ], $result->sqlDiff['up']['statements']);
        $catalog = json_decode(file_get_contents($to), true, flags: JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        foreach (['b' => '-123456.1234567890123', 'c' => '0.000001', 'd' => '-125.000000', 'e' => '0.1234567890123456'] as $key => $value) {
            $catalog['tables']['amounts']['columns'][$key]['default'] = $value;
        }
        $actual = $this->writeSnapshot($catalog);
        self::assertSame([], $tool->execute(new SchemaOptions('diff', from: $actual, to: $to))->diff['changes']);
    }

    public function testJsonSnapshotAndExportUseTheSameRepresentationForTextAndTemporalDefaults(): void
    {
        $columns = [
            'title' => ['type' => 'varchar(80)', 'nullable' => false, 'default' => "Путь\\'s"],
            'price' => ['type' => 'decimal(8,3)', 'nullable' => false, 'default' => -1.25],
            'quantity' => ['type' => 'int', 'nullable' => false, 'default' => 42],
            'created' => ['type' => 'datetime(3)', 'nullable' => false, 'default' => 'NOW(3)'],
        ];
        $source = ['driver' => 'mysql', 'tables' => ['notes' => ['columns' => $columns]]];
        $actual = $source;
        $actual['tables']['notes']['columns']['title']['default'] = ['literal' => "Путь\\'s"];
        $actual['tables']['notes']['columns']['price']['default'] = '-1.250';
        $actual['tables']['notes']['columns']['quantity']['default'] = '42';
        $actual['tables']['notes']['columns']['created']['default'] = 'current_timestamp(3)';
        $tool = new SchemaTool();
        $from = $this->writeSnapshot($source);
        $to = $this->writeSnapshot($actual);
        self::assertSame([], $tool->execute(new SchemaOptions('diff', from: $from, to: $to))->diff['changes']);
        $plan = $tool->execute(new SchemaOptions('plan', from: $to, to: $from, json: true))->plan['migration'];
        self::assertSame([], $plan['up']['statements']);
        self::assertSame([], $plan['down']['statements']);
        $preview = $tool->execute(new SchemaOptions('apply', from: $from, to: $to, rollback: true, dryRun: true));
        self::assertTrue($preview->skipped);
        self::assertFalse($preview->applyInfo['historyRecorded']);
    }

    public function testEqualSnapshotsStillRequireValidReferencesAndDefaults(): void
    {
        $tool = new SchemaTool();
        $table = ['columns' => ['body' => ['type' => 'varchar(80)', 'nullable' => false]]];
        $invalid = $table;
        $invalid['columns']['body']['default'] = 'NULL';
        foreach ([
            'notes.primaryKey' => $table + ['primaryKey' => ['missing']],
            'notes.columns.body.default' => $invalid,
        ] as $path => $definition) {
            $input = $this->writeSnapshot(['driver' => 'mysql', 'tables' => ['notes' => $definition]]);
            foreach (['diff', 'plan', 'apply'] as $action) {
                try {
                    $tool->execute(new SchemaOptions($action, from: $input, to: $input, json: true));
                    self::fail('Equal inputs must still be validated.');
                } catch (ToolException $failure) {
                    self::assertSame(ToolException::EXIT_INVALID_INPUT, $failure->exitCode());
                    self::assertStringContainsString($path, $failure->getMessage());
                }
            }
        }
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

    public function testMaximumIntegerLimitAllowsSmallSnapshotsAndPlans(): void
    {
        $this->withEnv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES', (string)PHP_INT_MAX, function (): void {
            $from = $this->writeFile('{"driver":"pgsql","tables":{}}');
            $to = $this->writeFile('{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
            $path = $this->writeFile('');
            $tool = new SchemaTool();
            $tool->execute(new SchemaOptions(action: 'plan', from: $from, to: $to, out: $path));
            $result = $tool->execute(new SchemaOptions(action: 'plan', verifyChain: $path));
            self::assertTrue($result->planInfo['verified']);
        });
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
            [$fromFile, $toFile] = $this->renameCandidateSnapshots();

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
