<?php
declare(strict_types=1);

namespace Test\Seed;

use Archetype\Tool\DatabaseConnector;
use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedTool;
use PHPUnit\Framework\TestCase;
use Test\Support\ServerDatabase;

/** Run on empty disposable databases before the other E2E tests create their tables. */
final class SeedTruncateTest extends TestCase
{
    public static function drivers(): iterable
    {
        yield 'PostgreSQL' => ['pg', 'pgsql', 'current_schema()'];
        yield 'MySQL or MariaDB' => ['mysql', 'mysql', 'DATABASE()'];
    }

    /** @dataProvider drivers */
    public function testOnlyApplicationTablesAreClearedBeforeReload(string $db, string $driver, string $current): void
    {
        ServerDatabase::parameters($driver);
        ServerDatabase::assertNoSchemaOverrides($driver);
        [$client] = (new DatabaseConnector())->connect($driver);
        $schema = $client->select("SELECT {$current} AS selected_name")[0]['selected_name'];
        self::assertIsString($schema);
        self::assertNotSame('', $schema);
        self::assertSame([], $client->select(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = {$current}"
        ), 'Refusing to run seed --truncate on a non-empty schema.');

        $file = tempnam(sys_get_temp_dir(), 'seed_data_');
        self::assertIsString($file);
        $created = [];
        try {
            foreach (['orders', 'pgorders', 'pg_orders', 'schema_migrations'] as $table) {
                $client->update("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)");
                $created[] = $table;
                $client->update("INSERT INTO {$table} VALUES (1)");
            }
            $client->update('CREATE VIEW order_view AS SELECT id FROM orders');
            try {
                self::assertNotFalse(file_put_contents($file, 'INSERT INTO orders VALUES (2);'));
                $result = (new SeedTool())->execute(new SeedOptions($file, $db, $schema, truncate: true));
                self::assertSame(1, $result->totalStatements);
                self::assertSame([2], array_map('intval', array_column($client->select('SELECT id FROM order_view'), 'id')));
                self::assertSame([], $client->select('SELECT id FROM pgorders'));
                self::assertSame([], $client->select('SELECT id FROM pg_orders'));
                self::assertSame([1], array_map('intval', array_column($client->select('SELECT id FROM schema_migrations'), 'id')));
            } finally {
                $client->update('DROP VIEW order_view');
            }
        } finally {
            foreach (array_reverse($created) as $table) {
                $client->update("DROP TABLE {$table}");
            }
            unlink($file);
        }
    }
}
