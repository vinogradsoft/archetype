<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Cli\DiagnosticsCommand;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Diagnostics\SchemaDiagnostics;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Schema\SchemaExporter;
use Archetype\Sql\SqlIdentifiers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Support\SchemaDatabase;

final class DbE2eSchemaDiagnosticsTest extends TestCase
{
    use SchemaDatabase;

    public static function updates(): iterable
    {
        foreach (self::databaseDrivers() as $engine => [$db, $driver]) {
            foreach (['unqualified' => false, 'qualified' => true] as $form => $qualified) {
                foreach ([
                    'literal' => ["note = 'color=red'", 'color=red'],
                    'missing column' => ["note = 'ok where needed', tag = 7", null],
                    'control' => ["note = 'standard'", 'standard'],
                ] as $case => [$set, $expected]) {
                    yield "{$engine} {$form} {$case}" => [$db, $driver, $qualified, $set, $expected];
                }
            }
        }
    }

    /** @dataProvider updates */
    public function testSchemaReportAgreesWithTheWriteIndependentlyOfPrepare(
        string $db, string $driver, bool $qualified, string $set, ?string $expected,
    ): void {
        $client = $this->client($db);
        $dialect = $client->providerCapabilities()->dialect;
        $table = 'diag_' . bin2hex(random_bytes(6));
        $file = tempnam(sys_get_temp_dir(), 'diagnostics-');
        $client->update("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, note TEXT)");
        try {
            $client->insert("INSERT INTO {$table} VALUES (1, 'old')");
            $export = (new SchemaExporter())->export($client);
            self::assertSame(['id', 'note'], array_keys($export['tables'][$table]['columns']));
            $schema = $export['schema'];
            $target = $qualified ? SqlIdentifiers::quoteName($driver, $schema) . '.' . $table : $table;
            $sql = "UPDATE {$target} SET {$set} WHERE id = 1";
            $xml = '<mapper namespace="Demo"><update id="change"><![CDATA[' . $sql . ']]></update></mapper>';
            file_put_contents($file, $xml);
            $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            $plan = StatementExplanation::describe($mapping, 'change');
            self::assertSame($sql, $plan['variants'][$dialect->value]['sql']);
            foreach ([true, false] as $noSql) {
                $command = new CommandTester(new DiagnosticsCommand());
                $exit = $command->execute([
                    '--in' => [$file], '--dialect' => $dialect->value, '--schema' => true,
                    '--no-sql' => $noSql, '--strict' => true, '--json' => true,
                ]);
                $report = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame([], $report['parse']['errors']);
                self::assertSame($expected === null ? 2 : 0, $exit, $command->getDisplay());
                self::assertSame($expected === null, $report['strictStopped']);
                self::assertFalse($report['schema']['skipped']);
                self::assertSame([], $report['schema']['warnings']);
                self::assertSame($expected === null
                    ? ["[Demo] update change: unknown column 'tag' in {$schema}.{$table}"] : [], $report['schema']['errors']);
                self::assertSame($noSql, $report['sql']['skipped']);
                self::assertSame([], $report['sql']['warnings']);
                // PDO pgsql can defer server-side preparation until execute.
                if (!$noSql && $driver === 'mysql' && $expected === null) {
                    self::assertCount(1, $report['sql']['errors']);
                    self::assertStringContainsString('tag', $report['sql']['errors'][0]);
                } else {
                    self::assertSame([], $report['sql']['errors']);
                }
                self::assertSame('old', $client->select("SELECT note FROM {$table}")[0]['note']);
            }
            try {
                self::assertSame(1, $client->update($sql)['rowCount']);
                self::assertNotNull($expected);
            } catch (\PDOException $error) {
                self::assertNull($expected);
                self::assertSame($driver === 'pgsql' ? '42703' : '42S22', $error->getCode());
            }
            self::assertSame($expected ?? 'old', $client->select("SELECT note FROM {$table}")[0]['note']);
        } finally {
            $client->update("DROP TABLE {$table}");
            unlink($file);
        }
    }

    public function testMysqlUpdateModifiersAreNotMistakenForTableNames(): void
    {
        $client = $this->client('mysql');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $table = 'diag_' . bin2hex(random_bytes(6));
        $client->update("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, note TEXT)");
        try {
            $client->insert("INSERT INTO {$table} VALUES (1, 'old')");
            foreach (['IGNORE', 'LOW_PRIORITY', 'LOW_PRIORITY IGNORE'] as $modifier) {
                $sql = "UPDATE {$modifier} {$table} SET note = '{$modifier}' WHERE id = 1";
                $mapping = (new MappingCompiler())->compileXml(
                    '<mapper namespace="Notes"><update id="change">' . $sql . '</update></mapper>',
                );
                self::assertSame(1, $client->update($sql)['rowCount']);
                self::assertSame(['errors' => [], 'warnings' => []], SchemaDiagnostics::validate([$mapping], $clients));
            }
        } finally {
            $client->update("DROP TABLE {$table}");
        }
    }

    public function testPostgresCompositeFieldIsNotReportedAsATopLevelColumn(): void
    {
        $client = $this->client('pg');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $table = 'diag_' . bin2hex(random_bytes(6));
        $client->update("CREATE TABLE {$table}_item (note TEXT)");
        try {
            $client->update("CREATE TABLE {$table} (details {$table}_item)");
            $client->insert("INSERT INTO {$table} VALUES (ROW('old'))");
            $sql = "UPDATE {$table} AS details SET details.note = 'new'";
            $mapping = (new MappingCompiler())->compileXml(
                '<mapper namespace="Catalog"><update id="change">' . $sql . '</update></mapper>',
            );
            $report = SchemaDiagnostics::validate([$mapping], $clients, true);
            self::assertSame(1, $client->update($sql)['rowCount']);
            self::assertSame('new', $client->select("SELECT (details).note AS note FROM {$table}")[0]['note']);
            self::assertSame([], $report['errors']);
            self::assertSame(['[Catalog] update change: schema check skipped (unsupported SQL)'], $report['warnings']);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->update("DROP TABLE {$table}_item");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testQuotedNamesAndRepeatedAccessShareOnlyTheIntendedTable(string $db, string $driver): void
    {
        $client = $this->client($db);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $dialect = $client->providerCapabilities()->dialect;
        $current = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $schema = $client->select("SELECT {$current} AS chosen")[0]['chosen'];
        $table = SqlIdentifiers::quoteName($driver, $driver === 'pgsql' ? 'columns' : 'COLUMNS');
        $column = SqlIdentifiers::quoteName($driver, $driver === 'pgsql' ? 'My."Note' : 'My.`Note');
        $qualified = SqlIdentifiers::quoteName($driver, $schema) . '.' . $table;
        $client->update("CREATE TABLE {$qualified} (id INTEGER PRIMARY KEY, {$column} TEXT)");
        try {
            $mapping = (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Catalog">
                  <insert id="add">INSERT INTO {$table} (id, {$column}) VALUES (1, 'ok')</insert>
                  <update id="edit">UPDATE {$qualified} SET {$column} = 'ok' WHERE id = 1</update>
                  <delete id="remove">DELETE FROM {$table} WHERE id = 1</delete>
                  <update id="other">UPDATE information_schema.{$table} SET column_name = 'unused'</update>
                </mapper>
                XML, dialect: $dialect);
            $queries = [];
            $client->setLogger(static function (string $kind, string $sql) use (&$queries): void {
                $queries[] = [$kind, $sql];
            });
            self::assertSame(['errors' => [], 'warnings' => []], SchemaDiagnostics::validate([$mapping], $clients));
            $client->setLogger(null);
            self::assertSame(['select', 'select', 'select'], array_column($queries, 0));
            self::assertSame(2, substr_count(strtolower(implode(' ', array_column($queries, 1))), 'information_schema.columns'));
            self::assertSame([], $client->select("SELECT * FROM {$qualified}"));
        } finally {
            $client->update("DROP TABLE {$qualified}");
        }
    }
}
