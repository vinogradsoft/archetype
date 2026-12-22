<?php
declare(strict_types=1);

namespace Test\Seed;

use Archetype\Database\PdoClient;
use Archetype\Tool\DatabaseConnector;
use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\ServerDatabase;

final class PostgresSeedTruncateTest extends TestCase
{
    private PdoClient $db;
    private string $schema;
    private string $other;
    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        ServerDatabase::parameters('pgsql');
        ServerDatabase::assertNoSchemaOverrides('pgsql');
        [$this->db] = (new DatabaseConnector())->connect('pgsql');
        $this->schema = 'seed_' . bin2hex(random_bytes(6));
        $this->other = $this->schema . '_other';
        foreach ([$this->schema, $this->other] as $schema) {
            $this->db->update("CREATE SCHEMA {$schema}");
            $this->created[] = $schema;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $schema) {
            $this->db->update("DROP SCHEMA {$schema} CASCADE");
        }
    }

    public function testTruncateUsesTheSameSchemaAsTheSeedWhenNoSchemaIsSpecified(): void
    {
        // A regression to hard-coded public must not be allowed to clear an existing database.
        self::assertSame([], $this->db->select("SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = 'public'"));
        foreach ([$this->schema, $this->other] as $schema) {
            $this->db->update("CREATE TABLE {$schema}.events (id INT PRIMARY KEY)");
            $this->db->update("INSERT INTO {$schema}.events VALUES (1)");
        }
        $previous = getenv('PGOPTIONS');
        try {
            putenv("PGOPTIONS=-c search_path={$this->schema},{$this->other}");
            // The fixture should also see just one application schema in its search path.
            $this->seed(null, 'INSERT INTO events SELECT 1 + cardinality(current_schemas(false));');
        } finally {
            putenv($previous === false ? 'PGOPTIONS' : "PGOPTIONS={$previous}");
        }
        self::assertSame([2], $this->ids("{$this->schema}.events"));
        self::assertSame([1], $this->ids("{$this->other}.events"));
    }

    public function testLocalForeignKeysPartitionsAndQuotedNamesAllowACompleteReload(): void
    {
        $schema = $this->schema;
        $this->db->update("CREATE TABLE {$schema}.orders (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY)");
        $this->db->update("CREATE TABLE {$schema}.lines (id INT REFERENCES {$schema}.orders) PARTITION BY LIST (id)");
        $this->db->update("CREATE TABLE {$schema}.part PARTITION OF {$schema}.lines FOR VALUES IN (1)");
        $this->db->update("CREATE UNLOGGED TABLE {$schema}.\"pg_x\"\"y\" (id INT)");
        $this->db->update("INSERT INTO {$schema}.orders DEFAULT VALUES");
        $this->db->update("INSERT INTO {$schema}.lines VALUES (1)");
        $this->db->update("INSERT INTO {$schema}.\"pg_x\"\"y\" VALUES (1)");
        $this->seed($schema, 'INSERT INTO orders DEFAULT VALUES;');
        self::assertSame([1], $this->ids("{$schema}.orders"));
        self::assertSame([], $this->ids("{$schema}.lines"));
        self::assertSame([], $this->ids("{$schema}.\"pg_x\"\"y\""));
    }

    public function testExtensionMembersArePreservedButTablesUsingAnExtensionTypeAreCleared(): void
    {
        $schema = $this->schema;
        // The extension belongs to this test only. Never attach a table to a pre-existing installation.
        $this->db->update("CREATE EXTENSION hstore WITH SCHEMA {$this->other}");
        try {
            $this->db->update("CREATE TABLE {$schema}.lookup_data (id INT)");
            $this->db->update("ALTER EXTENSION hstore ADD TABLE {$schema}.lookup_data");
            $this->db->update("CREATE TABLE {$schema}.orders (id INT, labels {$this->other}.hstore)");
            $this->db->update("INSERT INTO {$schema}.lookup_data VALUES (1)");
            $this->db->update("INSERT INTO {$schema}.orders (id) VALUES (2)");
            $this->seed($schema, 'SELECT 1;');
            self::assertSame([1], $this->ids("{$schema}.lookup_data"));
            self::assertSame([], $this->ids("{$schema}.orders"));
        } finally {
            $this->db->update("DROP TABLE IF EXISTS {$schema}.orders");
            $this->db->update('DROP EXTENSION hstore');
        }
    }

    public static function boundaries(): iterable
    {
        yield 'referencing table in another schema' => ['foreign key'];
        yield 'migration history references an application table' => ['history'];
        yield 'partition in another schema' => ['partition'];
        yield 'inherited table in another schema' => ['inheritance'];
    }

    /** @dataProvider boundaries */
    public function testRefusesToClearProtectedTablesOrAnyPartOfTheTargetOnFailure(string $case): void
    {
        $schema = $this->schema;
        $child = $case === 'history' ? "{$schema}.schema_migrations" : "{$this->other}.lines";
        $partition = $case === 'partition' ? ' PARTITION BY LIST (id)' : '';
        $this->db->update("CREATE TABLE {$schema}.untouched (id INT)");
        $this->db->update("INSERT INTO {$schema}.untouched VALUES (7)");
        $this->db->update("CREATE TABLE {$schema}.orders (id INT PRIMARY KEY){$partition}");
        $definition = match ($case) {
            'partition' => "PARTITION OF {$schema}.orders FOR VALUES IN (1)",
            'inheritance' => "() INHERITS ({$schema}.orders)",
            default => "(id INT REFERENCES {$schema}.orders)",
        };
        $this->db->update("CREATE TABLE {$child} {$definition}");
        if ($case !== 'partition') {
            $this->db->update("INSERT INTO {$schema}.orders VALUES (1)");
        }
        $this->db->update("INSERT INTO {$child} VALUES (1)");
        try {
            $this->seed($schema, 'INSERT INTO untouched VALUES (8);');
            self::fail('Refused truncation must also prevent the seed script from running.');
        } catch (ToolException $failure) {
            self::assertSame(ToolException::EXIT_DB, $failure->exitCode());
            self::assertStringNotContainsString('CASCADE', $failure->getMessage());
        }
        self::assertSame([7], $this->ids("{$schema}.untouched"));
        self::assertSame([1], $this->ids($child));
        self::assertSame($case === 'inheritance' ? [1, 1] : [1], $this->ids("{$schema}.orders"));
    }

    public function testMissingSchemaIsNotTreatedAsAnEmptyOne(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('schema');
        $this->seed($this->schema . '_missing', 'SELECT 1;');
    }

    public function testSystemSchemaIsNotASeedTruncationTarget(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('non-system');
        $this->seed('information_schema', 'SELECT 1;');
    }

    public function testEmptyUserSchemaStillAllowsTheSeedToCreateTables(): void
    {
        $this->seed($this->schema, 'CREATE TABLE users (id INT); INSERT INTO users VALUES (3);');
        self::assertSame([3], $this->ids("{$this->schema}.users"));
    }

    private function seed(?string $schema, string $sql): void
    {
        $file = tempnam(sys_get_temp_dir(), 'seed_data_');
        self::assertIsString($file);
        try {
            self::assertNotFalse(file_put_contents($file, $sql));
            (new SeedTool())->execute(new SeedOptions($file, 'pg', $schema, truncate: true));
        } finally {
            unlink($file);
        }
    }

    /** @return list<int> */
    private function ids(string $table): array
    {
        return array_map('intval', array_column($this->db->select("SELECT id FROM {$table} ORDER BY id"), 'id'));
    }
}
