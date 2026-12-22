<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenFetchProfileIntegrationTest extends TestCase
{
    public function testFetchProfileIncludesRelation(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-fetch-profile.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path, fetchProfile: 'detail');
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Fetch/ExampleFetchProfile/ExampleFetchProfileMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $block = $mapper->publicMethod('getUser');
        $this->assertStringContainsString('getProfileByUserId', $block);
    }

    public function testFetchProfileSkipsRelationByDefault(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-fetch-profile.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Fetch/ExampleFetchProfile/ExampleFetchProfileMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $block = $mapper->publicMethod('getUser');
        $this->assertStringNotContainsString('getProfileByUserId', $block);
    }
}
