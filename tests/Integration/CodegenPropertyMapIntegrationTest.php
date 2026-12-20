<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExamplePropertyMap\ExamplePropertyMapDataAccess;
use Archetype\Codegen\User\ExamplePropertyMap\User;
use Archetype\Codegen\User\ExamplePropertyMap\Uuid;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class CodegenPropertyMapIntegrationTest extends TestCase
{
    public function testKnownPropertiesUseThePlannedAccessAndCast(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-propertymap.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $dataAccessPath = 'Archetype/Codegen/User/ExamplePropertyMap/ExamplePropertyMapDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];

        self::assertStringNotContainsString('PROPERTY_MAPS', $code);
        self::assertStringContainsString('ResultMapHelper::castValue(', $code);
        $read = $mapping->statement('selectByUser')->bindings->input('uuid')->read;
        self::assertSame('UserProps', $read->mapId);
        self::assertSame('class:' . Uuid::class . '::from', $read->field->getCast());

        foreach ($generator->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $user = new User();
        MapperHelper::assignKey($user, 'id', 13);
        $db = $this->createMock(Client::class);
        $db->expects(self::once())->method('select')
            ->with(self::anything(), self::callback(static function (array $values): bool {
                self::assertSame(13, $values['id']);
                self::assertInstanceOf(Uuid::class, $values['uuid']);
                self::assertSame('', $values['uuid']->value);
                return true;
            }))->willReturn([]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        (new ExamplePropertyMapDataAccess($clients))->selectByUser($user);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
