<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenStreamSelectIntegrationTest extends TestCase
{
    public function testStreamSelectUsesSelectStreamAndSkipsIdentityWhenReadOnly(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-stream.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $dataAccessMethod = $dataAccess->publicMethod('streamUsers');
        $this->assertStringContainsString('public function streamUsers(): iterable', $dataAccessMethod);
        $this->assertStringContainsString('selectStream($sql', $dataAccessMethod);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_STREAM', $dataAccessMethod);

        self::assertStringNotContainsString('firstColumn', $dataAccessMethod);
        $scalarAccess = $dataAccess->publicMethod('streamUsernames');
        self::assertStringContainsString('selectStream($sql, firstColumn: true)', $scalarAccess);

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        $mapperMethod = $mapper->publicMethod('streamUsers');
        self::assertStringContainsString('yield $constructor->buildForUser($row);', $mapperMethod);
        $this->assertStringNotContainsString('identityStore->get', $mapperMethod);
        $this->assertStringNotContainsString('identityStore->put', $mapperMethod);
        $this->assertStringNotContainsString('snapshotStore->put', $mapperMethod);

        $scalarStreamMethod = $mapper->publicMethod('streamUsernames');
        $this->assertStringContainsString('public function streamUsernames(): iterable', $scalarStreamMethod);
        self::assertStringContainsString('foreach ($data as $value)', $scalarStreamMethod);
        self::assertStringNotContainsString('reset(', $scalarStreamMethod);
        $this->assertStringContainsString('yield (string)($value);', $scalarStreamMethod);
        $this->assertStringNotContainsString('$items = [];', $scalarStreamMethod);

        $readOnlyListMethod = $mapper->publicMethod('listUsersReadOnly');
        $this->assertStringContainsString('public function listUsersReadOnly(): array', $readOnlyListMethod);
        $this->assertStringContainsString('$items[] = $this->objectConstructor->buildForUser($row);', $readOnlyListMethod);
        $this->assertStringNotContainsString('identityStore->get', $readOnlyListMethod);
        $this->assertStringNotContainsString('identityStore->put', $readOnlyListMethod);
        $this->assertStringNotContainsString('snapshotStore->put', $readOnlyListMethod);
    }
}
