<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenPropertyMapIntegrationTest extends TestCase
{
    public function testPropertyMapGeneratesAccessHelpers(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-propertymap.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExamplePropertyMap/ExamplePropertyMapDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];

        $this->assertStringContainsString('PROPERTY_MAPS', $code);
        $this->assertStringContainsString("'UserProps'", $code);
        $this->assertStringContainsString(
            "'cast' => 'class:Archetype\\\\Codegen\\\\User\\\\ExamplePropertyMap\\\\Uuid::from'",
            $code
        );
        $this->assertStringContainsString('PROPERTY_MAP_TYPE_INDEX', $code);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readProperty(\$user, 'id', 'UserProps', self::PROPERTY_MAPS, self::PROPERTY_MAP_TYPE_INDEX)",
            $code
        );
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readProperty(\$user, 'uuid', 'UserProps', self::PROPERTY_MAPS, self::PROPERTY_MAP_TYPE_INDEX)",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
