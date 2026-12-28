<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Database\PdoClient;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\CollectionOwners;
use Test\Support\ServerDatabase;

/** @group security */
final class DbE2eCollectionBatchTest extends TestCase
{
    public static function comparisons(): iterable
    {
        $text = 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE';
        foreach (['Batch', 'StringBatch'] as $mode) {
            yield "$mode case-insensitive" => ["$text utf8mb4_general_ci", 'APR', 'apr', true, $mode];
            yield "$mode binary" => ["$text utf8mb4_bin", 'APR', 'apr', false, $mode];
            yield "$mode numeric text" => ['INTEGER', '1', '01', true, $mode];
        }
        foreach (['utf8mb4_general_ci' => true, 'utf8mb4_bin' => false] as $collation => $equivalent) {
            yield "$collation Cyrillic" => ["$text $collation", 'АПР', 'апр', $equivalent, 'Batch'];
            yield "$collation accent" => ["$text $collation", 'APR', 'ápr', $equivalent, 'StringBatch'];
        }
    }

    /** @dataProvider comparisons */
    public function testMysqlBatchMatchesTheSingleLoader(
        string $type,
        string $stored,
        string $alternate,
        bool $equivalent,
        string $mode,
    ): void {
        $db = ServerDatabase::registry('mysql')->get('default');
        self::assertInstanceOf(PdoClient::class, $db);
        $db->update('CREATE TEMPORARY TABLE owners (seq INTEGER PRIMARY KEY, owner_key VARCHAR(16))');
        $db->update("CREATE TEMPORARY TABLE members (id INTEGER PRIMARY KEY, owner_key $type)");
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        CollectionOwners::checkBatchComparison($db, $cache, $cache, $stored, $alternate, $equivalent, $mode);
    }

    public static function ratedCollations(): iterable
    {
        yield 'case-insensitive' => ['utf8mb4_general_ci', true];
        yield 'binary' => ['utf8mb4_bin', false];
    }

    /** @dataProvider ratedCollations */
    public function testMysqlCompositeFloatBatchChecksBothNonemptyGroups(string $collation, bool $equivalent): void
    {
        $db = ServerDatabase::registry('mysql')->get('default');
        self::assertInstanceOf(PdoClient::class, $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        CollectionOwners::checkRatedBatch(
            $db, $cache, $cache, "VARCHAR(16) CHARACTER SET utf8mb4 COLLATE $collation", 'apr', $equivalent,
        );
    }

    public function testMysqlIntegerArgumentsCanSelectSeveralTextSpellings(): void
    {
        $selects = [];
        $db = ServerDatabase::registry('mysql', static function (string $kind, string $sql, ?array $args) use (&$selects): void {
            if ($kind === 'select' && str_contains($sql, 'FROM members')) {
                $selects[] = array_values($args ?? []);
            }
        })->get('default');
        $db->update('CREATE TEMPORARY TABLE owners (seq INTEGER PRIMARY KEY, owner_key INTEGER)');
        $db->update('CREATE TEMPORARY TABLE members (id INTEGER PRIMARY KEY, owner_key VARCHAR(16))');
        $db->insert('INSERT INTO owners VALUES (1,1), (2,2), (3,4)');
        $db->insert("INSERT INTO members VALUES (10,'01'), (11,'1'), (20,'02'), (40,'4')");
        $expected = (new CollectionOwners($db, 'Typed'))->read(null, 1, 3);
        self::assertSame([[11, 10], [20], [40]], $expected);
        $join = $db->providerCapabilities()->dialect === SqlDialect::MySql;
        $batch = new CollectionOwners($db, 'TypedBatch');
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        foreach ([null, $cache, $cache] as $pass => $factory) {
            $selects = [];
            self::assertSame($expected, $batch->read($factory, 1, 3));
            $calls = $join ? [[0, 1, 0, 1, 1, 2], [0, 0, 4]] : [[0, 1, 1, 2], [0, 4]];
            self::assertSame($pass === 2 ? [] : $calls, $selects);
        }
        $batch->session($cache)->evictCollection(CollectionOwners::RELATION, ['owner' => 2]);
        self::assertSame($expected, $batch->read($cache, 1, 3));
        self::assertSame($join ? [[0, 0, 2]] : [[0, 2]], $selects);
    }
}
