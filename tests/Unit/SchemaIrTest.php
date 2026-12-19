<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\Ir\ColumnSchemaIr;
use Archetype\Schema\Ir\IndexSchemaIr;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Schema\Ir\TableSchemaIr;
use PHPUnit\Framework\TestCase;

final class SchemaIrTest extends TestCase
{
    public function testColumnSchemaIrConstruction(): void
    {
        $col = new ColumnSchemaIr('email', 'varchar(255)', false, null, false, false);

        self::assertSame('email', $col->getName());
        self::assertSame('varchar(255)', $col->getDbType());
        self::assertFalse($col->getNullable());
        self::assertNull($col->getDefault());
        self::assertFalse($col->isGenerated());
        self::assertFalse($col->isPrimaryKey());
    }

    public function testColumnSchemaIrWithAllOptions(): void
    {
        $col = new ColumnSchemaIr('id', 'bigint', false, null, true, true);

        self::assertSame('bigint', $col->getDbType());
        self::assertFalse($col->getNullable());
        self::assertTrue($col->isGenerated());
        self::assertTrue($col->isPrimaryKey());
    }

    public function testColumnSchemaIrNullableTriState(): void
    {
        $explicit = new ColumnSchemaIr('a', 'text', true);
        $notDeclared = new ColumnSchemaIr('b', 'text', null);

        self::assertTrue($explicit->getNullable());
        self::assertNull($notDeclared->getNullable());
    }

    public function testColumnSchemaIrRejectsEmptyName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Column name must be non-empty');
        new ColumnSchemaIr('', 'int');
    }

    public function testColumnSchemaIrRejectsEmptyDbType(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dbType must be non-empty');
        new ColumnSchemaIr('col', '');
    }

    public function testIndexSchemaIrConstruction(): void
    {
        $idx = new IndexSchemaIr(['email'], true, 'idx_email');

        self::assertSame(['email'], $idx->getColumns());
        self::assertTrue($idx->isUnique());
        self::assertSame('idx_email', $idx->getName());
    }

    public function testIndexSchemaIrMultiColumn(): void
    {
        $idx = new IndexSchemaIr(['status', 'created_at']);

        self::assertSame(['status', 'created_at'], $idx->getColumns());
        self::assertFalse($idx->isUnique());
        self::assertNull($idx->getName());
    }

    public function testIndexSchemaIrRejectsEmptyColumns(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('at least one column');
        new IndexSchemaIr([]);
    }

    public function testTableSchemaIrAddColumnsAndPk(): void
    {
        $table = new TableSchemaIr('users');
        $table->addColumn(new ColumnSchemaIr('id', 'bigint', false, null, true, true));
        $table->addColumn(new ColumnSchemaIr('email', 'varchar(255)', false));
        $table->setPrimaryKey(['id']);

        self::assertSame('users', $table->getName());
        self::assertCount(2, $table->getColumns());
        self::assertSame(['id'], $table->getPrimaryKey());
    }

    public function testTableSchemaIrRejectsDuplicateColumn(): void
    {
        $table = new TableSchemaIr('t');
        $table->addColumn(new ColumnSchemaIr('col', 'int'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Duplicate column 'col'");
        $table->addColumn(new ColumnSchemaIr('col', 'text'));
    }

    public function testTableSchemaIrRejectsEmptyName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Table name must be non-empty');
        new TableSchemaIr('');
    }

    public function testTableSchemaIrIndexes(): void
    {
        $table = new TableSchemaIr('t');
        foreach (['a', 'b', 'c'] as $column) {
            $table->addColumn(new ColumnSchemaIr($column, 'int', false));
        }
        $table->addIndex(new IndexSchemaIr(['a'], true));
        $table->addIndex(new IndexSchemaIr(['b', 'c']));

        self::assertSame(['uidx_t_a', 'idx_t_b_c'], array_keys($table->getIndexes()));
    }

    public function testMapperSchemaIrAddTables(): void
    {
        $schema = new MapperSchemaIr();
        self::assertTrue($schema->isEmpty());

        $schema->addTable(new TableSchemaIr('users'));
        $schema->addTable(new TableSchemaIr('posts'));

        self::assertFalse($schema->isEmpty());
        self::assertCount(2, $schema->getTables());
        self::assertSame('users', $schema->getTables()[0]->getName());
        self::assertSame('posts', $schema->getTables()[1]->getName());
    }

    public function testMapperSchemaIrRejectsDuplicateTable(): void
    {
        $schema = new MapperSchemaIr();
        $schema->addTable(new TableSchemaIr('users'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Duplicate table 'users'");
        $schema->addTable(new TableSchemaIr('users'));
    }
}
