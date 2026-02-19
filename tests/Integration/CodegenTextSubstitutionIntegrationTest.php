<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenTextSubstitutionIntegrationTest extends TestCase
{
    public function testTextSubstitutionGeneratesReplaceCall(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-textsub.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleTextSub/ExampleTextSubDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];

        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, ['orderBy' => \$orderBy], 'identifier')",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
