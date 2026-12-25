<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\PdoClient;
use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaExporter;
use Archetype\Schema\SchemaMetadata;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaDatabase;
use Test\Support\SchemaFixtures;
use Test\Support\ServerDatabase;

/** @group security */
final class DbE2eSchemaDefaultsTest extends TestCase
{
    use SchemaDatabase;
    use SchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        ServerDatabase::assertNoSchemaOverrides();
    }

    public static function modes(): iterable
    {
        yield 'normal' => [false];
        yield 'NO_BACKSLASH_ESCAPES' => [true];
    }

    /** @dataProvider modes */
    public function testMySqlMappingAndExportAgreeOnColumnDefaults(bool $noEscapes): void
    {
        $client = $this->mysql($noEscapes);
        $table = 'defaults_' . bin2hex(random_bytes(6));
        $dir = $this->makeTempDir();
        $mapping = $dir . '/default.xml';
        $tool = new SchemaTool();
        $xml = <<<'XML'
            <mapper namespace="App\Notes">
                <resultMap id="Note" type="App\Notes\Note" table="placeholder">
                    <id property="id" column="id" dbType="integer"/>
                    <result property="body" column="body" dbType="text" nullable="false" default="''"/>
                    <result property="path" column="path" dbType="varchar(80)" nullable="false" default="C:\notes\O'Brien"/>
                    <result property="code" column="code" dbType="varchar(80)" nullable="false" default="007"/>
                    <result property="quantity" column="quantity" dbType="integer" nullable="false" default="0"/>
                    <result property="created" column="created" dbType="timestamp" nullable="false" default="NOW()"/>
                </resultMap>
            </mapper>
            XML;
        file_put_contents($mapping, str_replace('placeholder', $table, $xml));
        try {
            $empty = $this->writeSnapshot(['driver' => 'mysql', 'tables' => []]);
            $plan = $tool->execute(new SchemaOptions('plan', from: $empty, toMapping: [$mapping], json: true))->plan;
            $this->runStatements($client, $plan['migration']['up']['statements'], 1);
            $row = $this->insertAndRead($client, $table, 1, [
                'body' => '', 'path' => "C:\\notes\\O'Brien", 'code' => '007', 'quantity' => 0,
            ]);
            self::assertNotEmpty($row['created']);
            $actual = $this->writeSnapshot($this->export($client, $table));
            $repeat = $tool->execute(new SchemaOptions('diff', from: $actual, toMapping: [$mapping], sql: true));
            self::assertSame([], $repeat->sqlDiff['up']['statements']);
            self::assertSame([], $repeat->sqlDiff['down']['statements']);
        } finally {
            unlink($mapping);
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @dataProvider modes */
    public function testScalarTextSurvivesCreateAddAndModify(bool $noEscapes): void
    {
        $client = $this->mysql($noEscapes);
        $table = 'defaults_' . bin2hex(random_bytes(6));
        $value = "lab\\reports\\new";
        $initial = $this->snapshot($table, [
            'body' => ['type' => 'varchar(80)', 'nullable' => false, 'default' => $value],
        ]);
        $changed = $this->snapshot($table, [
            'body' => ['type' => 'varchar(80)', 'nullable' => false, 'default' => "été\\texts"],
            'code' => ['type' => 'varchar(80)', 'nullable' => true, 'default' => '007'],
        ]);
        $tool = new SchemaTool();
        $empty = $this->writeSnapshot(['driver' => 'mysql', 'tables' => []]);
        $from = $this->writeSnapshot($initial);
        $to = $this->writeSnapshot($changed);
        try {
            $create = $tool->execute(new SchemaOptions('plan', from: $empty, to: $from, json: true))->plan['migration'];
            $this->runStatements($client, $create['up']['statements'], 1);
            $this->insertAndRead($client, $table, 1, ['body' => $value]);

            $alter = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, json: true))->plan['migration'];
            $this->runStatements($client, $alter['up']['statements'], 2);
            $this->insertAndRead($client, $table, 2, ['body' => "été\\texts", 'code' => '007']);
            $this->assertRoundTrip($client, $table, $changed);
            $this->runStatements($client, $alter['down']['statements'], 2);
            $this->insertAndRead($client, $table, 3, ['body' => $value]);
            $this->assertRoundTrip($client, $table, $initial);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @dataProvider modes */
    public function testMySqlSnapshotsPreserveLiteralKindsAndTimeExpressions(bool $noEscapes): void
    {
        $client = $this->mysql($noEscapes);
        $table = 'defaults_' . bin2hex(random_bytes(6));
        $literals = [
            'empty_text' => '', 'leading_zero' => '001', 'apostrophe' => "O'Brien",
            'path' => "C:\\notes\\", 'unicode_text' => "Датчик\\'s 🌿", 'time_text' => 'CURRENT_TIMESTAMP',
            'null_text' => 'NULL', 'parentheses' => 'tag(1)', 'quoted' => "'word'", 'question_mark' => '?',
            'punctuation' => "line\nnext; # --", 'space_text' => " space ",
            'escapes' => "\0\r\n\t\x1a\\0\\r\\n\\t\\\\''",
            'expression_text' => 'convert(0x61 using utf8mb4)', 'empty_body' => '', 'body' => "объект\\'s 🌿",
        ];
        $columns = [
            'unspecified' => ['type' => 'varchar(80)', 'nullable' => true],
            'nullable_value' => ['type' => 'varchar(80)', 'nullable' => true, 'default' => 'NULL'],
            'quantity' => ['type' => 'int', 'nullable' => false, 'default' => 42],
            'enabled' => ['type' => 'bit(1)', 'nullable' => false, 'default' => true],
            'flags' => ['type' => 'bit(8)', 'nullable' => false, 'default' => "b'00001100'"],
            'price' => ['type' => 'decimal(8,3)', 'nullable' => false, 'default' => -1.25],
            'distance' => ['type' => 'decimal(12,6)', 'nullable' => false, 'default' => 0.000001],
            'balance' => ['type' => 'decimal(24,3)', 'nullable' => false, 'default' => '12345678901234567890.125'],
            'created_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
            'edited_at' => ['type' => 'datetime(3)', 'nullable' => false, 'default' => 'NOW(3)'],
            'today' => ['type' => 'date', 'nullable' => false, 'default' => 'CURRENT_DATE'],
        ];
        foreach ($literals as $name => $text) {
            $type = str_ends_with($name, 'body') ? 'text' : 'varchar(80)';
            $columns[$name] = ['type' => $type, 'nullable' => false, 'default' => ['literal' => $text]];
        }
        $target = $this->snapshot($table, $columns);
        $empty = ['driver' => 'mysql', 'tables' => []];
        $plan = (new SchemaTool())->execute(new SchemaOptions(
            'plan', from: $this->writeSnapshot($empty), to: $this->writeSnapshot($target), json: true,
        ))->plan['migration'];
        $expected = $literals + [
            'unspecified' => null, 'nullable_value' => null, 'quantity' => 42, 'price' => '-1.250',
            'distance' => '0.000001', 'balance' => '12345678901234567890.125', 'enabled' => 1, 'flags' => 12,
        ];
        try {
            $this->runStatements($client, $plan['up']['statements'], 1);
            $actual = $this->assertRoundTrip($client, $table, $target);
            $calls = [];
            $client->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
                $calls[] = [$kind, $sql, $params];
            });
            try {
                $metadata = SchemaMetadata::columnDefinitions($client, 'mysql', $actual['schema'], $table);
            } finally {
                $client->setLogger(null);
            }
            self::assertSame($actual['tables'][$table]['columns'], $metadata);
            self::assertCount(1, $calls);
            self::assertSame('select', $calls[0][0]);
            self::assertStringContainsString('information_schema.columns', $calls[0][1]);
            self::assertSame(['schema_name' => $actual['schema'], 'table_name' => $table], $calls[0][2]);
            foreach ($literals as $name => $text) {
                self::assertSame(['literal' => $text], $actual['tables'][$table]['columns'][$name]['default']);
            }
            $row = $this->insertAndRead($client, $table, 1, $expected);
            self::assertNotEmpty($row['created_at']);
            self::assertSame($row['created_at'], substr($row['edited_at'], 0, 19));
            self::assertSame($row['today'], substr($row['created_at'], 0, 10));
            $this->runStatements($client, $plan['down']['statements'], 1);
            $otherMode = $this->mysql(!$noEscapes);
            $copy = (new SchemaSqlGenerator())->generate($empty, $actual);
            $this->runStatements($otherMode, $copy['up']['statements'], 1);
            $this->insertAndRead($otherMode, $table, 2, $expected);
            $this->assertRoundTrip($otherMode, $table, $target);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @dataProvider modes */
    public function testLossyCatalogLiteralIsDiagnosedBeforeExportingAnIncorrectDefault(bool $noEscapes): void
    {
        $client = $this->mysql($noEscapes);
        $table = 'defaults_' . bin2hex(random_bytes(6));
        try {
            $client->update("CREATE TABLE {$table} (body varchar(80) NOT NULL DEFAULT _utf8mb4 X'f09f8cbf')");
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("Ambiguous MySQL DEFAULT at {$table}.body");
            $this->export($client, $table);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function testAnUnsupportedExpressionStopsExportBeforeOverwritingAPreviousSnapshot(): void
    {
        $client = $this->client('mysql');
        $table = 'defaults_' . bin2hex(random_bytes(6));
        $out = $this->writeFile('prior snapshot');
        try {
            $client->update("CREATE TABLE {$table} (body varchar(30) DEFAULT (upper('station')))");
            try {
                (new SchemaTool())->execute(new SchemaOptions('export', db: 'mysql', out: $out));
                self::fail('An unknown server expression must never be exported as literal text.');
            } catch (ToolException $error) {
                self::assertSame(40, $error->exitCode());
                self::assertStringContainsString("Unsupported MySQL DEFAULT expression at {$table}.body", $error->getMessage());
                self::assertSame('prior snapshot', file_get_contents($out));
            }
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function testApprovedDefaultChangeAndRollbackPreserveExistingValuesAndRecordOnlyCompletedActions(): void
    {
        $client = $this->client('mysql');
        $tool = new SchemaTool();
        $table = 'defaults_' . bin2hex(random_bytes(6));
        $old = "O'Brien";
        $new = "C:\\notes\\'s 🌿";
        $client->update("CREATE TABLE {$table} (id int PRIMARY KEY, body varchar(40) NOT NULL DEFAULT 'O''Brien')");
        try {
            $this->insertAndRead($client, $table, 1, ['body' => $old]);
            $from = $this->writeFile();
            $tool->execute(new SchemaOptions('export', db: 'mysql', out: $from));
            $target = json_decode(file_get_contents($from), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['literal' => $old], $target['tables'][$table]['columns']['body']['default']);
            $target['tables'][$table]['columns']['body'] = [
                'type' => 'varchar(80)', 'nullable' => false, 'default' => ['literal' => $new],
            ];
            $to = $this->writeSnapshot($target);
            $path = $this->writeFile();
            $options = ['db' => 'mysql', 'from' => $from, 'to' => $to];
            $plan = $tool->execute(new SchemaOptions('plan', ...$options, out: $path))->plan;
            $live = $tool->execute(new SchemaOptions('plan', db: 'mysql', from: 'db', to: $to, out: $path, verify: true));
            self::assertTrue($live->planInfo['verified']);
            $options += ['manualApprovalPlan' => $path, 'failOnUnapprovedManual' => true];
            foreach (['up' => false, 'down' => true] as $direction => $rollback) {
                $plan['migration'][$direction]['manualSteps'][0]['status'] = 'approved';
                file_put_contents($path, json_encode($plan, JSON_THROW_ON_ERROR));
                $result = $tool->execute(new SchemaOptions('apply', ...$options, rollback: $rollback));
                self::assertTrue($result->applied);
                self::assertSame($direction, $result->direction);
                self::assertSame(1, $result->executedStatements);
                self::assertSame($plan['migration'][$direction]['statements'], $result->sqlDiff[$direction]['statements']);
                self::assertSame(['modify_column'], array_column($result->sqlDiff[$direction]['risk']['steps'], 'operation'));
                $this->insertAndRead($client, $table, $rollback ? 3 : 2, ['body' => $rollback ? $old : $new]);
                $repeat = $tool->execute(new SchemaOptions('apply', ...$options, rollback: $rollback));
                self::assertTrue($repeat->skipped);
                self::assertFalse($repeat->applyInfo['historyRecorded']);
                $history = 'SELECT direction, status FROM schema_migrations WHERE migration_id = :id';
                self::assertSame([['direction' => $direction, 'status' => 'success']],
                    $client->select($history, ['id' => $result->applyInfo['migrationId']]));
                if (!$rollback) {
                    $pending = $tool->execute(new SchemaOptions('apply', ...$options, rollback: true, preflightOnly: true));
                    self::assertSame('block', $pending->applyInfo['preflight']['decision']);
                    try {
                        $tool->execute(new SchemaOptions('apply', ...$options, rollback: true));
                        self::fail('An up approval must leave the reverse type and DEFAULT change pending.');
                    } catch (ToolException $error) {
                        self::assertSame(24, $error->exitCode());
                    }
                    self::assertSame([], $client->select($history, ['id' => $pending->applyInfo['migrationId']]));
                    self::assertSame(['literal' => $new], $this->export($client, $table)['tables'][$table]['columns']['body']['default']);
                }
            }
            self::assertSame([$old, $new, $old], array_column($client->select("SELECT body FROM {$table} ORDER BY id"), 'body'));
            $initial = json_decode(file_get_contents($from), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($initial['tables'][$table], $this->export($client, $table)['tables'][$table]);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function testPostgresExportedExpressionsCanBeReappliedWithoutChanges(): void
    {
        $client = $this->client('pg');
        $table = 'defaults_' . bin2hex(random_bytes(6));
        $empty = ['driver' => 'pgsql', 'tables' => []];
        try {
            $client->update("CREATE TABLE {$table} (
                id integer PRIMARY KEY, code text DEFAULT '007', qty integer DEFAULT 42,
                note text DEFAULT 'O''Brien', flags integer[] DEFAULT ARRAY[1, 2], created_at timestamptz DEFAULT now()
            )");
            $export = $this->export($client, $table);
            $sql = (new SchemaSqlGenerator())->generate($empty, $export);
            $this->runStatements($client, $sql['down']['statements'], 1);
            $this->runStatements($client, $sql['up']['statements'], 1);
            $row = $this->insertAndRead($client, $table, 1, [
                'code' => '007', 'qty' => 42, 'note' => "O'Brien", 'flags' => '{1,2}',
            ]);
            self::assertNotEmpty($row['created_at']);
            $this->assertRoundTrip($client, $table, $export);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    private function mysql(bool $noEscapes): PdoClient
    {
        $client = $this->client('mysql');
        $modes = explode(',', $client->select('SELECT @@SESSION.sql_mode AS modes')[0]['modes']);
        $modes = array_diff($modes, ['NO_BACKSLASH_ESCAPES', '']);
        if ($noEscapes) {
            $modes[] = 'NO_BACKSLASH_ESCAPES';
        }
        $client->update('SET SESSION sql_mode = :modes', ['modes' => implode(',', $modes)]);
        $actual = $client->select('SELECT @@SESSION.sql_mode AS modes')[0]['modes'];
        self::assertSame($noEscapes, in_array('NO_BACKSLASH_ESCAPES', explode(',', $actual), true));
        return $client;
    }

    private function snapshot(string $table, array $columns): array
    {
        return ['driver' => 'mysql', 'tables' => [$table => [
            'columns' => ['id' => ['type' => 'int', 'nullable' => false]] + $columns, 'primaryKey' => ['id'],
        ]]];
    }

    private function runStatements(PdoClient $client, array $statements, int $count): void
    {
        self::assertCount($count, $statements);
        $calls = [];
        $client->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            $calls[] = [$kind, $sql, $params];
        });
        try {
            foreach ($statements as $statement) {
                $client->update($statement);
            }
        } finally {
            $client->setLogger(null);
        }
        self::assertSame(array_map(static fn(string $sql): array => ['update', $sql, null], $statements), $calls);
    }

    private function insertAndRead(PdoClient $client, string $table, int $id, array $expected): array
    {
        $client->insert("INSERT INTO {$table} (id) VALUES (:id)", ['id' => $id]);
        $row = $client->select("SELECT * FROM {$table} WHERE id = :id", ['id' => $id])[0];
        foreach ($expected as $column => $value) {
            self::assertSame($value, $row[$column], $column);
        }
        return $row;
    }

    private function export(PdoClient $client, string $table): array
    {
        $snapshot = (new SchemaExporter())->export($client);
        $snapshot['tables'] = [$table => $snapshot['tables'][$table]];
        return $snapshot;
    }

    private function assertRoundTrip(PdoClient $client, string $table, array $target): array
    {
        $actual = $this->export($client, $table);
        self::assertSame([], (new SchemaDiffer())->diff($target, $actual)['changes']);
        $plan = (new SchemaTool())->execute(new SchemaOptions(
            'plan', from: $this->writeSnapshot($actual), to: $this->writeSnapshot($target), json: true,
        ))->plan['migration'];
        self::assertSame([], $plan['up']['statements']);
        self::assertSame([], $plan['down']['statements']);
        return $actual;
    }
}
