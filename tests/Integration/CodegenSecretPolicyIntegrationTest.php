<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Policy\ExampleSecret\ExampleSecretDataAccess;
use Archetype\Codegen\Policy\ExampleSecret\SecretStringConverter;
use Archetype\Codegen\Policy\ExampleSecret\User;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class CodegenSecretPolicyIntegrationTest extends TestCase
{
    public function testSecretConverterPolicyIsAppliedToResultEmbeddableAndPropertyMap(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-secret-policy.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $constructorPath = 'Archetype/Codegen/Policy/ExampleSecret/ExampleSecretObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);
        $constructorCode = $files[$constructorPath];
        $this->assertStringContainsString("SecretStringConverter', \$val_token)", $constructorCode);
        $this->assertStringContainsString("SecretStringConverter', \$val_apiKey)", $constructorCode);

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleSecret/ExampleSecretDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $read = $mapping->statement('selectByUser')->bindings->input('token')->read;
        self::assertSame('UserProps', $read->mapId);
        self::assertSame(SecretStringConverter::class, $read->field->getConverter());
        self::assertStringContainsString('PropertyAccessHelper::convertValue(', $dataAccessCode);
        foreach ($generator->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $db = $this->createMock(Client::class);
        $db->expects(self::once())->method('select')->with(self::anything(), ['token' => ''])->willReturn([]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        (new ExampleSecretDataAccess($clients))->selectByUser(new User());
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
