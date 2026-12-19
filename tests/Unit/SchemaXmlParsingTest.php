<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class SchemaXmlParsingTest extends TestCase
{
    private static function fixturesDir(): string
    {
        return __DIR__ . '/../fixtures/xml/schema';
    }

    public function testParsesBasicSchemaMapper(): void
    {
        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft(MapperXmlDocument::readFile(self::fixturesDir() . '/schema-basic.xml'));
        (new MappingCompiler())->validateDraft($draft);
        $schema = $draft->schema;

        self::assertFalse($schema->isEmpty());
        self::assertCount(1, $schema->getTables());

        $table = $schema->getTables()[0];
        self::assertSame('users', $table->getName());
        self::assertCount(4, $table->getColumns());
        self::assertSame(['id'], $table->getPrimaryKey());

        // id column
        $id = $table->getColumns()[0];
        self::assertSame('id', $id->getName());
        self::assertSame('bigint', $id->getDbType());
        self::assertFalse($id->getNullable());
        self::assertTrue($id->isGenerated());
        self::assertTrue($id->isPrimaryKey());

        // email column
        $email = $table->getColumns()[1];
        self::assertSame('email', $email->getName());
        self::assertSame('varchar(255)', $email->getDbType());
        self::assertFalse($email->getNullable());
        self::assertNull($email->getDefault());

        // bio column
        $bio = $table->getColumns()[2];
        self::assertSame('bio', $bio->getName());
        self::assertSame('text', $bio->getDbType());
        self::assertTrue($bio->getNullable());
        self::assertSame("''", $bio->getDefault());

        // status column
        $status = $table->getColumns()[3];
        self::assertSame('status', $status->getName());
        self::assertSame('smallint', $status->getDbType());
        self::assertFalse($status->getNullable());
        self::assertSame('0', $status->getDefault());

        // indexes
        self::assertCount(2, $table->getIndexes());
        $idx0 = $table->getIndexes()['uidx_users_email'];
        self::assertSame(['email'], $idx0->getColumns());
        self::assertTrue($idx0->isUnique());

        $idx1 = $table->getIndexes()['idx_users_status_email'];
        self::assertSame(['status', 'email'], $idx1->getColumns());
        self::assertFalse($idx1->isUnique());
    }

    /** @dataProvider invalidIndexes */
    public function testInvalidIndexesFailBeforeGeneration(string $index, string $message): void
    {
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $this->expectExceptionMessage($message);
        (new MappingCompiler())->validateXml(<<<XML
<mapper namespace="App\Notes">
    <resultMap id="Note" type="App\Notes\Note" table="notes">
        <id property="id" column="id" dbType="integer"/>
        {$index}
        <result property="stationId" column="station_id" dbType="integer" nullable="false"/>
    </resultMap>
</mapper>
XML);
    }

    public static function invalidIndexes(): iterable
    {
        yield 'unknown column' => ['<index columns="stationId"/>', 'stationId'];
        yield 'empty column' => ['<index columns="id,,station_id"/>', 'Empty index column'];
        yield 'duplicate column' => ['<index columns="id,id"/>', 'Duplicate'];
        yield 'resolved name collision' => [
            '<index columns="station_id"/><index name="idx_notes_station_id" columns="id"/>',
            'idx_notes_station_id',
        ];
    }

    public function testIndexCannotBeIgnoredByATablelessMap(): void
    {
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $this->expectExceptionMessage('requires a table');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="App\Notes">
    <resultMap id="Note" type="App\Notes\Note">
        <id property="id" column="id"/>
        <index columns="id"/>
    </resultMap>
</mapper>
XML);
    }

    public function testIndexMayPrecedeItsColumn(): void
    {
        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft(<<<'XML'
<mapper namespace="App\Notes">
    <resultMap id="Note" type="App\Notes\Note" table="notes">
        <index columns="station_id"/>
        <id property="id" column="id" dbType="integer"/>
        <result property="stationId" column="station_id" dbType="integer" nullable="false"/>
    </resultMap>
</mapper>
XML);
        (new MappingCompiler())->validateDraft($draft);
        self::assertSame(['station_id'], $draft->schema->getTables()[0]->getIndexes()['idx_notes_station_id']->getColumns());
    }

    public function testParsesMultiTableMapper(): void
    {
        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft(MapperXmlDocument::readFile(self::fixturesDir() . '/schema-multi-table.xml'));
        (new MappingCompiler())->validateDraft($draft);
        $schema = $draft->schema;

        self::assertCount(2, $schema->getTables());
        self::assertSame('posts', $schema->getTables()[0]->getName());
        self::assertSame('comments', $schema->getTables()[1]->getName());

        $posts = $schema->getTables()[0];
        self::assertCount(3, $posts->getColumns());
        self::assertSame(['id'], $posts->getPrimaryKey());

        $comments = $schema->getTables()[1];
        self::assertCount(3, $comments->getColumns());
        self::assertCount(1, $comments->getIndexes());
        self::assertSame(['post_id'], $comments->getIndexes()['idx_comments_post_id']->getColumns());
    }

    public function testMapperWithoutSchemaMetadataYieldsEmptyRoot(): void
    {
        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft(MapperXmlDocument::readFile(self::fixturesDir() . '/schema-no-metadata.xml'));
        (new MappingCompiler())->validateDraft($draft);
        $schema = $draft->schema;

        self::assertTrue($schema->isEmpty());
        self::assertSame([], $schema->getTables());
    }

    public function testMissingDbTypeOnSchemaFieldThrowsParseError(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Test">
    <resultMap id="TestMap" type="App\Test\Entity" table="test_table">
        <id property="id" column="id" dbType="bigint"/>
        <result property="name" column="name"/>
    </resultMap>
</mapper>
XML;

        $parser = new MapperXmlParser();
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $this->expectExceptionMessage('requires dbType');
        (new MappingCompiler())->validateXml($xml);
    }

    public function testMissingNullableOnResultFieldThrowsParseError(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Test">
    <resultMap id="TestMap" type="App\Test\Entity" table="test_table">
        <id property="id" column="id" dbType="bigint"/>
        <result property="name" column="name" dbType="varchar(100)"/>
    </resultMap>
</mapper>
XML;

        $parser = new MapperXmlParser();
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $this->expectExceptionMessage('requires nullable');
        (new MappingCompiler())->validateXml($xml);
    }

    public function testIdFieldGetsImplicitNullableFalse(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Test">
    <resultMap id="TestMap" type="App\Test\Entity" table="test_table">
        <id property="id" column="id" dbType="integer"/>
    </resultMap>
</mapper>
XML;

        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft($xml);
        (new MappingCompiler())->validateDraft($draft);
        $schema = $draft->schema;

        self::assertCount(1, $schema->getTables());
        $col = $schema->getTables()[0]->getColumns()[0];
        self::assertFalse($col->getNullable());
        self::assertTrue($col->isPrimaryKey());
    }

    public function testInvalidNullableValueThrowsParseError(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Test">
    <resultMap id="TestMap" type="App\Test\Entity" table="test_table">
        <id property="id" column="id" dbType="bigint"/>
        <result property="name" column="name" dbType="varchar(100)" nullable="yes"/>
    </resultMap>
</mapper>
XML;

        $parser = new MapperXmlParser();
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $this->expectExceptionMessage("Invalid nullable value");
        (new MappingCompiler())->validateXml($xml);
    }

    public function testSchemaDoesNotPolluteOrmIr(): void
    {
        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft(MapperXmlDocument::readFile(self::fixturesDir() . '/schema-basic.xml'));
        $mapper = (new MappingCompiler())->validateDraft($draft);

        // ORM IR should parse normally — resultMap exists
        self::assertNotNull($mapper->getResultMap('UserMap'));
        // FieldMapIr should NOT have schema fields
        $field = $mapper->getResultMap('UserMap')->getFields()[0];
        self::assertSame('id', $field->getColumn());

        // Schema IR should be separate
        $schema = $draft->schema;
        self::assertCount(1, $schema->getTables());
    }

    public function testSchemaLivesOnItsDraftWhenParserIsReused(): void
    {
        $parser = new MapperXmlParser();
        $first = $parser->parseDraft(MapperXmlDocument::readFile(self::fixturesDir() . '/schema-basic.xml'));
        $second = $parser->parseDraft('<mapper namespace="Other"/>');

        self::assertTrue($second->schema->isEmpty());
        self::assertCount(1, $first->schema->getTables());
    }
}
