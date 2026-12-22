<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\Types\ExampleTypes\ExampleTypesObjectConstructor;
use Archetype\Codegen\Types\ExampleTypes\UserStatus;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenEnumStrictCastIntegrationTest extends TestCase
{
    public function testEnumAndStrictCastsAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-resultmap-enum-strict-cast.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $generated = $generator->generate($mapping);
        $files = $generated->all();

        $constructorPath = 'Archetype/Codegen/Types/ExampleTypes/ExampleTypesObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);

        $source = new GeneratedClassSource($files[$constructorPath], $mapping->symbols->objectConstructor);
        $code = $source->privateMethod('hydratorUser');

        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue(\$val_id, 'strict:int');",
            $code
        );
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue(\$val_status, 'enum:Archetype\\\\Codegen\\\\Types\\\\ExampleTypes\\\\UserStatus');",
            $code
        );

        GeneratedClasses::load($generated);
        $builder = new ExampleTypesObjectConstructor();
        $user = $builder->buildForUser(['id' => '7', 'status' => 'active', 'score' => '-4']);
        self::assertSame(7, MapperHelper::readKey($user, 'id'));
        self::assertSame(UserStatus::Active, MapperHelper::readKey($user, 'status'));
        self::assertSame(-4, MapperHelper::readKey($user, 'score'));

        try {
            $builder->hydrateForUser($user, ['id' => '7', 'status' => 'private-status', 'score' => 'invalid']);
            self::fail('The invalid status precedes the invalid score.');
        } catch (\ValueError $error) {
            self::assertStringContainsString(UserStatus::class, $error->getMessage());
            self::assertStringNotContainsString('private-status', $error->getMessage());
        }
        self::assertSame(UserStatus::Active, MapperHelper::readKey($user, 'status'));
    }
}
