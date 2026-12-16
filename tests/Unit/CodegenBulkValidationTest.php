<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenBulkValidationTest extends TestCase
{
    /** @dataProvider writes */
    public function testIgnoredChunkSettingIsRejected(string $tag): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Unsupported attribute 'bulkChunk'");
        (new MapperXmlParser())->parseString(
            '<mapper namespace="Test\Rows"><' . $tag . ' id="save" bulkParam="rows" bulkChunk="2">SQL</' . $tag . '></mapper>'
        );
    }

    public static function writes(): iterable
    {
        yield ['insert'];
        yield ['update'];
        yield ['delete'];
    }

    /** @dataProvider queriesWithoutItemFields */
    public function testBulkMustActuallyUseItsRows(string $sql): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('rows.');
        (new MapperXmlParser())->parseString('<mapper namespace="Test\Rows">'
            . '<delete id="remove" bulkParam="rows">' . $sql . '</delete></mapper>');
    }

    public static function queriesWithoutItemFields(): iterable
    {
        yield ['DELETE FROM posts WHERE id = #{id}'];
        yield ['DELETE FROM posts WHERE id = #{rows}'];
        yield ['DELETE FROM posts WHERE id = #{item.id}'];
        yield ['DELETE FROM posts /* #{rows.id} */'];
        yield ['DELETE FROM posts WHERE id = #{rows.id} AND author_id = #{rows}'];
    }

    public function testBulkShortNamesCannotSilentlyReadMissingProperties(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('tenatId');
        (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\Rows" interface="Archetype\Codegen\Bulk\ExampleBulk\Repository">
  <update id="updateUsersBulk" bulkParam="users">
    UPDATE users SET name = #{users.name} WHERE id = #{users.id} AND tenant_id = #{tenatId}
  </update>
</mapper>
XML);
    }

    public function testBulkPlaceholderMustBeMethodParamOrItemField(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-bulk-invalid-placeholder.xml');

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('must reference method parameter or bulk item field');
        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

