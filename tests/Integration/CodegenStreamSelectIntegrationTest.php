<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenStreamSelectIntegrationTest extends TestCase
{
    public function testStreamSelectUsesSelectStreamAndSkipsIdentityWhenReadOnly(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-stream.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $dataAccessMethod = $this->extractMethodBlock($dataAccessCode, 'streamUsers');
        $this->assertStringContainsString('public function streamUsers(): iterable', $dataAccessMethod);
        $this->assertStringContainsString('selectStream($sql', $dataAccessMethod);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_STREAM', $dataAccessMethod);

        self::assertStringNotContainsString('firstColumn', $dataAccessMethod);
        $scalarAccess = $this->extractMethodBlock($dataAccessCode, 'streamUsernames');
        self::assertStringContainsString('selectStream($sql, firstColumn: true)', $scalarAccess);

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapperMethod = $this->extractMethodBlock($mapperCode, 'streamUsers');
        self::assertStringContainsString('yield $constructor->buildForUser($row);', $mapperMethod);
        $this->assertStringNotContainsString('identityStore->get', $mapperMethod);
        $this->assertStringNotContainsString('identityStore->put', $mapperMethod);
        $this->assertStringNotContainsString('snapshotStore->put', $mapperMethod);

        $scalarStreamMethod = $this->extractMethodBlock($mapperCode, 'streamUsernames');
        $this->assertStringContainsString('public function streamUsernames(): iterable', $scalarStreamMethod);
        self::assertStringContainsString('foreach ($data as $value)', $scalarStreamMethod);
        self::assertStringNotContainsString('reset(', $scalarStreamMethod);
        $this->assertStringContainsString('yield (string)($value);', $scalarStreamMethod);
        $this->assertStringNotContainsString('$items = [];', $scalarStreamMethod);

        $readOnlyListMethod = $this->extractMethodBlock($mapperCode, 'listUsersReadOnly');
        $this->assertStringContainsString('public function listUsersReadOnly(): array', $readOnlyListMethod);
        $this->assertStringContainsString('$items[] = $this->objectConstructor->buildForUser($row);', $readOnlyListMethod);
        $this->assertStringNotContainsString('identityStore->get', $readOnlyListMethod);
        $this->assertStringNotContainsString('identityStore->put', $readOnlyListMethod);
        $this->assertStringNotContainsString('snapshotStore->put', $readOnlyListMethod);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
