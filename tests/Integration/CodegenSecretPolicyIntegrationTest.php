<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSecretPolicyIntegrationTest extends TestCase
{
    public function testSecretConverterPolicyIsAppliedToResultEmbeddableAndPropertyMap(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-secret-policy.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $constructorPath = 'Archetype/Codegen/Policy/ExampleSecret/ExampleSecretObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);
        $constructorCode = $files[$constructorPath];
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($constructorCode, "SecretStringConverter', \$value"),
            'Expected secret converter to be applied at least for resultMap and embeddable fields.'
        );

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleSecret/ExampleSecretDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $this->assertStringContainsString("'UserProps'", $dataAccessCode);
        $this->assertStringContainsString(
            "'converter' => 'Archetype\\\\Codegen\\\\Policy\\\\ExampleSecret\\\\SecretStringConverter'",
            $dataAccessCode
        );
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readProperty(\$user, 'token', 'UserProps', self::PROPERTY_MAPS, self::PROPERTY_MAP_TYPE_INDEX)",
            $dataAccessCode
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
