<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenV1DomainIntegrationTest extends TestCase
{
    public function testUserDomainGeneratesLazyClassesAndCrossDb(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/domain/user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/V1/User/UserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        self::assertStringContainsString("transactionExecutor('emails')", $mapper->publicMethod('loadDna'));
        self::assertStringContainsString("transactionExecutor('default')", $mapper->publicMethod('loadProjects'));
        $getById = $mapper->publicMethod('getById');
        self::assertStringContainsString('DnaLazy::__lazyCreate()', $getById);
        self::assertStringContainsString('ProjectsLazy::__lazyCreate()', $getById);
        self::assertStringContainsString('new \Archetype\Util\ArrayList()', $getById);
        self::assertStringContainsString('$obj->merge($items)', $mapper->publicMethod('loadProjects'));
        self::assertStringContainsString('assignKey($__relValue1, \'user\', $root)', $getById);

        $dataAccessPath = 'Archetype/V1/User/UserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        self::assertStringContainsString("clientRegistry->get('emails')", $dataAccess->publicMethod('getEmailByUserId'));
        self::assertStringContainsString("clientRegistry->get('emails')", $dataAccess->publicMethod('getDnaByUserId'));

        $lazyAssocPath = 'Archetype/V1/User/DnaLazy.php';
        $this->assertArrayHasKey($lazyAssocPath, $files);
        $lazyAssocCode = $files[$lazyAssocPath];
        $this->assertStringContainsString('extends \\Archetype\\V1\\User\\Dna', $lazyAssocCode);
        $lazy = new GeneratedClassSource($lazyAssocCode, $mapping->lazy['UserMap.dna']->proxyClass);
        self::assertStringContainsString('$this->__lazyLoad()', $lazy->publicMethod('getDnaChains'));

        $lazyCollectionPath = 'Archetype/V1/User/ProjectsLazy.php';
        $this->assertArrayHasKey($lazyCollectionPath, $files);
        $lazyCollectionCode = $files[$lazyCollectionPath];
        $this->assertStringContainsString('extends \\Archetype\\Util\\ArrayList', $lazyCollectionCode);
    }

    public function testPostDomainUsesCollectionClass(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/domain/post.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/V1/Post/PostMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        self::assertStringContainsString(
            '$this->dataAccess->getCommentsByPostId($id)',
            $mapper->publicMethod('getCommentsByPostId')
        );
        self::assertStringContainsString('new \Archetype\Util\ArrayList()', $mapper->publicMethod('getPost'));
        self::assertStringContainsString('->merge(', $mapper->publicMethod('getPost'));
    }

    public function testCommentDomainGeneratesMapper(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/domain/comment.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/V1/Comment/CommentMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $dataAccessPath = 'Archetype/V1/Comment/CommentDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        foreach (['getCommentById', 'getUserById'] as $method) {
            self::assertStringContainsString('$this->dataAccess->' . $method . '($id)', $mapper->publicMethod($method));
            self::assertStringContainsString("clientRegistry->get('default')", $dataAccess->publicMethod($method));
        }
    }
}
