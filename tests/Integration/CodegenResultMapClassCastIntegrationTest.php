<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\User\ExampleResultMap\ExampleResultMapObjectConstructor;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenResultMapClassCastIntegrationTest extends TestCase
{
    public function testResultMapClassCastIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-resultmap-class-cast.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $generated = $generator->generate($mapping);
        $files = $generated->all();

        $constructorPath = 'Archetype/Codegen/User/ExampleResultMap/ExampleResultMapObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);

        $source = new GeneratedClassSource($files[$constructorPath], $mapping->symbols->objectConstructor);
        $code = $source->privateMethod('hydratorUser');

        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue(\$val_uuid, 'class:Archetype\\\\Codegen\\\\User\\\\ExampleResultMap\\\\Uuid::from');",
            $code
        );
        self::assertStringContainsString('$val_active = (bool)($val_active);', $code);

        GeneratedClasses::load($generated);
        $builder = new ExampleResultMapObjectConstructor();
        $user = $builder->buildForUser(['id' => 1, 'uuid' => 'key', 'active' => '0']);
        self::assertSame('key', $user->uuid->value);
        self::assertFalse($user->active);
        $builder->hydrateForUser($user, ['id' => 1, 'uuid' => null, 'active' => 'false']);
        self::assertNull($user->uuid);
        self::assertTrue($user->active);
    }
}
