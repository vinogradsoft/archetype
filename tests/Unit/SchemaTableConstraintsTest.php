<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaSqlGenerator;
use PHPUnit\Framework\TestCase;

final class SchemaTableConstraintsTest extends TestCase
{
    private const ID = ['type' => 'integer', 'nullable' => false];
    private const STATIONS = ['columns' => ['id' => self::ID], 'primaryKey' => ['id']];
    private const NOTES = [
        'columns' => ['id' => self::ID, 'station_id' => self::ID],
        'primaryKey' => ['id'],
        'indexes' => ['ix_notes_station' => ['columns' => ['station_id']]],
        'foreignKeys' => [
            'fk_notes_station' => ['columns' => ['station_id'], 'refTable' => 'stations', 'refColumns' => ['id']],
        ],
    ];

    public static function drivers(): iterable
    {
        yield 'PostgreSQL' => ['pgsql', '"', 'DROP CONSTRAINT IF EXISTS'];
        yield 'MySQL and MariaDB' => ['mysql', '`', 'DROP FOREIGN KEY'];
    }

    /** @dataProvider drivers */
    public function testNewTableIncludesItsIndexesAndForeignKeys(string $driver, string $quote, string $drop): void
    {
        $from = ['driver' => $driver, 'tables' => ['stations' => self::STATIONS]];
        $to = $from;
        $to['tables']['notes'] = self::NOTES;
        $generator = new SchemaSqlGenerator();
        $sql = $generator->generate($from, $to);

        self::assertSame(str_replace('"', $quote, [
            'CREATE TABLE IF NOT EXISTS "notes" ("id" integer NOT NULL, "station_id" integer NOT NULL, PRIMARY KEY ("id"))',
            'CREATE INDEX "ix_notes_station" ON "notes" ("station_id")',
            'ALTER TABLE "notes" ADD CONSTRAINT "fk_notes_station" FOREIGN KEY ("station_id") REFERENCES "stations" ("id")',
        ]), $sql['up']['statements']);
        self::assertSame(["DROP TABLE IF EXISTS {$quote}notes{$quote}"], $sql['down']['statements']);
        self::assertSame($sql['up']['statements'], $generator->generate($to, $from)['down']['statements']);
        self::assertSame(['safe' => 1, 'recheck' => 2, 'manual' => 0], $sql['up']['risk']['summary']);
        self::assertFalse($sql['up']['idempotent']);
        self::assertCount(2, $sql['up']['idempotencyWarnings']);
        self::assertSame('manual', $sql['down']['risk']['overall']);
        self::assertSame([], $generator->generate($to, $to)['up']['statements']);

        $both = $generator->generate(['tables' => []], $to);
        $guard = $driver === 'pgsql' ? 'IF EXISTS ' : '';
        self::assertSame(str_replace('"', $quote, [
            'ALTER TABLE ' . $guard . '"notes" ' . $drop . ' "fk_notes_station"',
            'DROP TABLE IF EXISTS "notes"',
            'DROP TABLE IF EXISTS "stations"',
        ]), $both['down']['statements']);
    }

    /** @dataProvider drivers */
    public function testReplaceTheReferencedTableWithoutRenamingTheConstraint(string $driver, string $q, string $drop): void
    {
        $from = ['driver' => $driver, 'tables' => ['stations' => self::STATIONS, 'notes' => self::NOTES]];
        $to = ['tables' => ['new_stations' => self::STATIONS, 'notes' => self::NOTES]];
        $to['tables']['notes']['foreignKeys']['fk_notes_station']['refTable'] = 'new_stations';
        $sql = (new SchemaSqlGenerator())->generate($from, $to);
        foreach (['up' => ['stations', 'new_stations'], 'down' => ['new_stations', 'stations']] as $key => [$old, $new]) {
            $steps = $sql[$key]['statements'];
            self::assertCount(4, $steps);
            self::assertSame("ALTER TABLE {$q}notes{$q} {$drop} {$q}fk_notes_station{$q}", $steps[0]);
            self::assertSame("DROP TABLE IF EXISTS {$q}{$old}{$q}", $steps[1]);
            self::assertStringStartsWith("CREATE TABLE IF NOT EXISTS {$q}{$new}{$q}", $steps[2]);
            self::assertStringEndsWith("REFERENCES {$q}{$new}{$q} ({$q}id{$q})", $steps[3]);
        }
    }

    /** @dataProvider drivers */
    public function testActionChangesAndDatabaseDefaultsAgreeWithTheStructuralDiff(string $driver, string $q, string $drop): void
    {
        $from = ['driver' => $driver, 'tables' => ['notes' => self::NOTES, 'stations' => self::STATIONS]];
        $from['tables']['notes']['columns']['station_id']['nullable'] = true;
        $to = $from;
        $fk = &$to['tables']['notes']['foreignKeys']['fk_notes_station'];
        $fk['onDelete'] = $driver === 'mysql' ? 'RESTRICT' : 'NO ACTION';
        $fk['onUpdate'] = 'NO ACTION';
        $differ = new SchemaDiffer();
        $generator = new SchemaSqlGenerator();
        self::assertSame([], $differ->diff($from, $to)['changes']);
        self::assertSame([], $generator->generate($from, $to)['up']['statements']);

        $fk['onDelete'] = 'cascade';
        $fk['onUpdate'] = 'set  null';
        self::assertCount(2, $differ->diff($from, $to)['changes']);
        $sql = $generator->generate($from, $to);
        self::assertSame("ALTER TABLE {$q}notes{$q} {$drop} {$q}fk_notes_station{$q}", $sql['up']['statements'][0]);
        self::assertStringEndsWith(' ON UPDATE SET NULL ON DELETE CASCADE', $sql['up']['statements'][1]);
        self::assertSame($sql['up']['statements'][0], $sql['down']['statements'][0]);
        self::assertStringEndsWith("REFERENCES {$q}stations{$q} ({$q}id{$q})", $sql['down']['statements'][1]);
    }

    public function testInnoDbUsesTheLongestSupportingIndexForOverlappingForeignKeys(): void
    {
        $notes = self::NOTES;
        unset($notes['indexes']);
        $notes['foreignKeys']['fk_pair'] = [
            'columns' => ['station_id', 'id'], 'refTable' => 'stations', 'refColumns' => ['id', 'code'],
        ];
        $stations = self::STATIONS;
        $stations['columns']['code'] = self::ID;
        $stations['indexes']['ux_pair'] = ['columns' => ['id', 'code'], 'unique' => true];
        $from = ['driver' => 'mysql', 'tables' => ['stations' => $stations]];
        $to = ['tables' => ['stations' => $stations, 'notes' => $notes]];
        $generator = new SchemaSqlGenerator();
        $sql = $generator->generate($from, $to);
        self::assertCount(4, $sql['up']['statements']);
        self::assertSame('CREATE INDEX `fk_pair` ON `notes` (`station_id`, `id`)', $sql['up']['statements'][1]);
        $exported = $to;
        $exported['tables']['notes']['indexes']['fk_pair'] = ['columns' => ['station_id', 'id'], 'unique' => false];
        self::assertSame([], $generator->generate($exported, $to, 'mysql')['up']['statements']);

        $to['tables']['notes']['primaryKey'] = ['station_id', 'id'];
        self::assertCount(3, $generator->generate($from, $to)['up']['statements']);
        $to['tables']['notes']['primaryKey'] = ['id', 'station_id'];
        self::assertCount(4, $generator->generate($from, $to)['up']['statements']);
        self::assertCount(3, $generator->generate(['tables' => $from['tables']], $to, 'pgsql')['up']['statements']);
    }

    public function testOnlyTheAffectedForeignKeyIsRebuiltWithItsSupportingIndex(): void
    {
        $from = ['driver' => 'mysql', 'tables' => ['notes' => self::NOTES, 'stations' => self::STATIONS]];
        $from['tables']['notes']['foreignKeys']['fk_self'] = [
            'columns' => ['id'], 'refTable' => 'notes', 'refColumns' => ['id'],
        ];
        $to = $from;
        $to['tables']['notes']['indexes']['ix_notes_station']['unique'] = true;
        $sql = (new SchemaSqlGenerator())->generate($from, $to);
        self::assertSame([
            'ALTER TABLE `notes` DROP FOREIGN KEY `fk_notes_station`',
            'DROP INDEX `ix_notes_station` ON `notes`',
            'CREATE UNIQUE INDEX `ix_notes_station` ON `notes` (`station_id`)',
            'ALTER TABLE `notes` ADD CONSTRAINT `fk_notes_station` FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`)',
        ], $sql['up']['statements']);
        self::assertSame(['~ index notes.ix_notes_station'], (new SchemaDiffer())->diff($from, $to)['changes']);

        $from['driver'] = $to['driver'] = 'pgsql';
        self::assertCount(2, (new SchemaSqlGenerator())->generate($from, $to)['up']['statements']);
    }

    public function testNewIndexesAreSortedByNameAndPreserveColumnOrder(): void
    {
        $notes = self::NOTES;
        $notes['indexes']['by_station'] = ['columns' => ['station_id', 'id'], 'unique' => true];
        $from = ['driver' => 'pgsql', 'tables' => []];
        $to = ['tables' => ['stations' => self::STATIONS, 'notes' => $notes]];
        $sql = (new SchemaSqlGenerator())->generate($from, $to);
        self::assertSame('CREATE UNIQUE INDEX "by_station" ON "notes" ("station_id", "id")', $sql['up']['statements'][2]);
        self::assertSame('CREATE INDEX "ix_notes_station" ON "notes" ("station_id")', $sql['up']['statements'][3]);
        self::assertStringStartsWith('ALTER TABLE "notes" ADD CONSTRAINT', $sql['up']['statements'][4]);

        $to['tables'] = array_reverse($to['tables']);
        $to['tables']['notes']['indexes'] = array_reverse($notes['indexes']);
        self::assertSame($sql, (new SchemaSqlGenerator())->generate($from, $to));
    }
}
