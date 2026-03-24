<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\Ir\ColumnSchemaIr;
use Archetype\Schema\Ir\IndexSchemaIr;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Schema\Ir\TableSchemaIr;
use Archetype\Schema\MappingSchemaExtractor;
use PHPUnit\Framework\TestCase;

final class MappingSchemaExtractorTest extends TestCase
{
    private function makeTable(string $name, array $columns, array $pk = [], array $indexes = []): TableSchemaIr
    {
        $table = new TableSchemaIr($name);
        foreach ($columns as $col) {
            $table->addColumn($col);
        }
        if ($pk !== []) {
            $table->setPrimaryKey($pk);
        }
        foreach ($indexes as $idx) {
            $table->addIndex($idx);
        }
        return $table;
    }

    private function makeMapper(TableSchemaIr ...$tables): MapperSchemaIr
    {
        $schema = new MapperSchemaIr();
        foreach ($tables as $t) {
            $schema->addTable($t);
        }
        return $schema;
    }

    public function testSingleTableSnapshot(): void
    {
        $table = $this->makeTable('users', [
            new ColumnSchemaIr('id', 'bigint', false, null, true, true),
            new ColumnSchemaIr('email', 'varchar(255)', false),
            new ColumnSchemaIr('bio', 'text', true, "''"),
        ], ['id']);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);

        self::assertSame('', $result['driver']);
        self::assertSame('', $result['schema']);
        self::assertArrayHasKey('users', $result['tables']);

        $t = $result['tables']['users'];
        self::assertSame(['id'], $t['primaryKey']);
        self::assertSame([], $t['foreignKeys']);

        self::assertSame(['type' => 'bigint', 'nullable' => false, 'default' => null], $t['columns']['id']);
        self::assertSame(['type' => 'varchar(255)', 'nullable' => false, 'default' => null], $t['columns']['email']);
        self::assertSame(['type' => 'text', 'nullable' => true, 'default' => "''"], $t['columns']['bio']);
    }

    public function testMultipleTablesFromOneMapper(): void
    {
        $users = $this->makeTable('users', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']);
        $posts = $this->makeTable('posts', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
            new ColumnSchemaIr('title', 'varchar(200)', false),
        ], ['id']);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($users, $posts)]);

        self::assertCount(2, $result['tables']);
        self::assertArrayHasKey('users', $result['tables']);
        self::assertArrayHasKey('posts', $result['tables']);
    }

    public function testMultipleMapperSchemasAggregated(): void
    {
        $m1 = $this->makeMapper($this->makeTable('users', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']));
        $m2 = $this->makeMapper($this->makeTable('orders', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']));

        $result = (new MappingSchemaExtractor())->extract([$m1, $m2]);

        self::assertCount(2, $result['tables']);
        self::assertArrayHasKey('users', $result['tables']);
        self::assertArrayHasKey('orders', $result['tables']);
    }

    public function testUnnamedIndexGetsDeterministicName(): void
    {
        $table = $this->makeTable('users', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
            new ColumnSchemaIr('email', 'varchar(255)', false),
        ], ['id'], [
            new IndexSchemaIr(['email'], true),
        ]);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);

        $indexes = $result['tables']['users']['indexes'];
        self::assertArrayHasKey('uidx_users_email', $indexes);
        self::assertSame(['columns' => ['email'], 'unique' => true], $indexes['uidx_users_email']);
    }

    public function testUnnamedNonUniqueIndexPrefix(): void
    {
        $table = $this->makeTable('orders', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
            new ColumnSchemaIr('status', 'smallint', false),
            new ColumnSchemaIr('created_at', 'timestamp', false),
        ], ['id'], [
            new IndexSchemaIr(['status', 'created_at']),
        ]);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);

        $indexes = $result['tables']['orders']['indexes'];
        self::assertArrayHasKey('idx_orders_status_created_at', $indexes);
        self::assertSame(
            ['columns' => ['status', 'created_at'], 'unique' => false],
            $indexes['idx_orders_status_created_at']
        );
    }

    public function testNamedIndexPreservesName(): void
    {
        $table = $this->makeTable('t', [
            new ColumnSchemaIr('a', 'int', false),
        ], [], [
            new IndexSchemaIr(['a'], false, 'my_custom_idx'),
        ]);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);

        self::assertArrayHasKey('my_custom_idx', $result['tables']['t']['indexes']);
    }

    public function testDuplicateTableAcrossInputsFails(): void
    {
        $m1 = $this->makeMapper($this->makeTable('users', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']));
        $m2 = $this->makeMapper($this->makeTable('users', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Duplicate table 'users'");
        (new MappingSchemaExtractor())->extract([$m1, $m2]);
    }

    public function testUnresolvedNullableFails(): void
    {
        $table = $this->makeTable('t', [
            new ColumnSchemaIr('col', 'text', null),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unresolved nullable');
        (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);
    }

    public function testForeignKeysAlwaysEmptyArray(): void
    {
        $table = $this->makeTable('t', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);

        self::assertSame([], $result['tables']['t']['foreignKeys']);
    }

    public function testDriverAndSchemaPassedThrough(): void
    {
        $table = $this->makeTable('t', [
            new ColumnSchemaIr('id', 'int', false, null, false, true),
        ], ['id']);

        $result = (new MappingSchemaExtractor())->extract(
            [$this->makeMapper($table)],
            'pgsql',
            'public'
        );

        self::assertSame('pgsql', $result['driver']);
        self::assertSame('public', $result['schema']);
    }

    public function testEmptyInputReturnsEmptyTables(): void
    {
        $result = (new MappingSchemaExtractor())->extract([]);

        self::assertSame('', $result['driver']);
        self::assertSame('', $result['schema']);
        self::assertSame([], $result['tables']);
    }

    public function testColumnDefaultPreserved(): void
    {
        $table = $this->makeTable('t', [
            new ColumnSchemaIr('status', 'smallint', false, '0'),
            new ColumnSchemaIr('note', 'text', true, "''"),
            new ColumnSchemaIr('ts', 'timestamp', false, 'CURRENT_TIMESTAMP'),
        ]);

        $result = (new MappingSchemaExtractor())->extract([$this->makeMapper($table)]);

        self::assertSame('0', $result['tables']['t']['columns']['status']['default']);
        self::assertSame("''", $result['tables']['t']['columns']['note']['default']);
        self::assertSame('CURRENT_TIMESTAMP', $result['tables']['t']['columns']['ts']['default']);
    }
}
