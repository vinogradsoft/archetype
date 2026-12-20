<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenV1DomainIntegrationTest extends TestCase
{
    public function testUserDomainGeneratesLazyClassesAndCrossDb(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/domain/user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/V1/User/UserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('function loadDna(', $mapperCode);
        $this->assertStringContainsString('function loadProjects(', $mapperCode);
        $this->assertStringContainsString('DnaLazy::__lazyCreate()', $mapperCode);
        $this->assertStringContainsString('ProjectsLazy::__lazyCreate()', $mapperCode);
        $this->assertStringContainsString(
            "CollectionHelper::build('Archetype\\\\Util\\\\ArrayList'",
            $mapperCode
        );
        $this->assertStringContainsString('assignKey($__relValue1, \'user\', $root)', $mapperCode);
        $this->assertStringContainsString("'user'", $mapperCode);

        $dataAccessPath = 'Archetype/V1/User/UserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $this->assertStringContainsString("clientRegistry->get('emails')", $dataAccessCode);

        $lazyAssocPath = 'Archetype/V1/User/DnaLazy.php';
        $this->assertArrayHasKey($lazyAssocPath, $files);
        $lazyAssocCode = $files[$lazyAssocPath];
        $this->assertStringContainsString('extends \\Archetype\\V1\\User\\Dna', $lazyAssocCode);
        $this->assertStringContainsString('function getDnaChains', $lazyAssocCode);

        $lazyCollectionPath = 'Archetype/V1/User/ProjectsLazy.php';
        $this->assertArrayHasKey($lazyCollectionPath, $files);
        $lazyCollectionCode = $files[$lazyCollectionPath];
        $this->assertStringContainsString('extends \\Archetype\\Util\\ArrayList', $lazyCollectionCode);
    }

    public function testPostDomainUsesCollectionClass(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/domain/post.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/V1/Post/PostMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('function getCommentsByPostId(', $mapperCode);
        $this->assertStringContainsString(
            "CollectionHelper::build('Archetype\\\\Util\\\\ArrayList'",
            $mapperCode
        );
    }

    public function testCommentDomainGeneratesMapper(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/domain/comment.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/V1/Comment/CommentMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('function getCommentById(', $mapperCode);
        $this->assertStringContainsString('function getUserById(', $mapperCode);

        $dataAccessPath = 'Archetype/V1/Comment/CommentDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $this->assertStringContainsString("clientRegistry->get('default')", $dataAccessCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
