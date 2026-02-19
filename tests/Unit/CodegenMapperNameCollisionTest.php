<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenMapperNameCollisionTest extends TestCase
{
    public function testTwoMappersSameNamespaceDoNotCollide(): void
    {
        $parser = new MapperXmlParser();
        $mapperUser = $parser->parseFile($this->rootPath('tests/fixtures/xml/mapper/mapper-name-same-namespace-user.xml'));
        $mapperPost = $parser->parseFile($this->rootPath('tests/fixtures/xml/mapper/mapper-name-same-namespace-post.xml'));

        $generator = new StubGenerator();
        $filesUser = $generator->generate($mapperUser);
        $filesPost = $generator->generate($mapperPost);

        $overlap = array_values(array_intersect(array_keys($filesUser), array_keys($filesPost)));
        $this->assertSame([], $overlap);

        $this->assertArrayHasKey('Archetype/Codegen/Post/ExampleMulti/UserMapper.php', $filesUser);
        $this->assertArrayHasKey('Archetype/Codegen/Post/ExampleMulti/PostMapper.php', $filesPost);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
