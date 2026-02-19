<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenRelationOwnershipTest extends TestCase
{
    public function testOwnershipAndModesAreParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-owned.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $map = $mapper->getResultMap('UserMap');
        $this->assertNotNull($map);

        $associations = $map->getAssociations();
        $this->assertCount(1, $associations);
        $this->assertSame(RelationMapIr::OWNERSHIP_OWNED, $associations[0]->getOwnership());
        $this->assertSame(RelationMapIr::DELETE_MODE_CASCADE, $associations[0]->getDeleteMode());
        $this->assertFalse($associations[0]->isOrphanRemoval());
        $this->assertSame(RelationMapIr::INSERT_ORDER_BEFORE, $associations[0]->getInsertOrder());

        $collections = $map->getCollections();
        $this->assertCount(1, $collections);
        $this->assertSame(RelationMapIr::OWNERSHIP_OWNED, $collections[0]->getOwnership());
        $this->assertSame(RelationMapIr::DELETE_MODE_DETACH, $collections[0]->getDeleteMode());
        $this->assertTrue($collections[0]->isOrphanRemoval());
        $this->assertSame(RelationMapIr::INSERT_ORDER_AFTER, $collections[0]->getInsertOrder());
        $this->assertSame('detachUserProjects', $collections[0]->getDetachId());
    }

    public function testDeleteModeRequiresOwned(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-delete-mode-reference.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testOrphanRemovalRequiresCollection(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-orphan-association.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInsertOrderRequiresOwned(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-insert-order-reference.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testDetachRequiresDeleteModeDetach(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-detach-invalid-mode.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testDetachStatementMustBeUpdateOrDelete(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-detach-invalid-statement.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testLinkRequiresOwnershipLink(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-link-reference.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testLinkRequiresStatement(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-link-missing-link.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testLinkStatementMustBeInsert(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-link-bad-statement.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testUnlinkByOwnerRejectsChildParams(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/ownership/relation-ownership-unlink-owner-child.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
