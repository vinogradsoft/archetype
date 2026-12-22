<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphIntegrationTest extends TestCase
{
    public function testWriteGraphMethodsAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/resultmap/resultmap-crud-links.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $user = '\Archetype\Codegen\User\ExampleCrud\User $entity';
        foreach ([
            'insertUserGraph' => $user,
            'updateUserSelf' => $user,
            'deleteUserGraph' => $user,
            'insertGraph' => 'object $entity',
            'updateGraph' => 'object $entity, ?array $fields = null',
            'deleteGraph' => 'object $entity',
            'removeOrphans' => 'object $owner, string $relation, iterable $items',
            'removeOrphansByOwner' => 'object $owner, string $relation',
            'extractId' => 'object $entity',
            'persistMissingIdPolicy' => 'object $entity',
            'snapshotEntity' => 'object $entity',
            'supportsFieldUpdate' => 'object $entity',
            'updateFieldsAllowlist' => 'object $entity',
        ] as $method => $parameters) {
            self::assertStringStartsWith("public function $method($parameters)", $mapper->publicMethod($method));
        }
    }
}
