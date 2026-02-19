<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenAssociationCollectionTest extends TestCase
{
    public function testAssociationAndCollectionAreParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-nested.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $postMap = $mapper->getResultMap('PostMap');
        $this->assertNotNull($postMap);

        $associations = $postMap->getAssociations();
        $this->assertCount(1, $associations);
        $this->assertSame('author', $associations[0]->getProperty());
        $this->assertSame('UserMap', $associations[0]->getResultMapId());
        $this->assertSame('user_', $associations[0]->getColumnPrefix());

        $collections = $postMap->getCollections();
        $this->assertCount(1, $collections);
        $this->assertSame('comments', $collections[0]->getProperty());
        $this->assertSame('CommentMap', $collections[0]->getResultMapId());
        $this->assertSame('comment_', $collections[0]->getColumnPrefix());
    }

    public function testCollectionTargetRequiresId(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-nested-invalid-collection.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testNestedRelationCycleFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-nested-cycle.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testNestedPrefixCollisionFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-nested-prefix-collision.xml');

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
