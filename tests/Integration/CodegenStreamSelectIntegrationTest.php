<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenStreamSelectIntegrationTest extends TestCase
{
    public function testStreamSelectUsesSelectStreamAndSkipsIdentityWhenReadOnly(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-stream.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $dataAccessMethod = $this->extractMethodBlock($dataAccessCode, 'streamUsers');
        $this->assertStringContainsString('public function streamUsers(): iterable', $dataAccessMethod);
        $this->assertStringContainsString('selectStream($sql', $dataAccessMethod);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_STREAM', $dataAccessMethod);

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapperMethod = $this->extractMethodBlock($mapperCode, 'streamUsers');
        $this->assertStringContainsString('return (function () use ($data): iterable {', $mapperMethod);
        $this->assertStringContainsString('yield $this->objectConstructor->buildForUser($row);', $mapperMethod);
        $this->assertStringNotContainsString('identityGet', $mapperMethod);
        $this->assertStringNotContainsString('identityPut', $mapperMethod);
        $this->assertStringNotContainsString('snapshotPut', $mapperMethod);

        $scalarStreamMethod = $this->extractMethodBlock($mapperCode, 'streamUsernames');
        $this->assertStringContainsString('public function streamUsernames(): iterable', $scalarStreamMethod);
        $this->assertStringContainsString('return (function () use ($data): iterable {', $scalarStreamMethod);
        $this->assertStringContainsString('yield (string)($value);', $scalarStreamMethod);
        $this->assertStringNotContainsString('$items = [];', $scalarStreamMethod);

        $readOnlyListMethod = $this->extractMethodBlock($mapperCode, 'listUsersReadOnly');
        $this->assertStringContainsString('public function listUsersReadOnly(): array', $readOnlyListMethod);
        $this->assertStringContainsString('$items[] = $this->objectConstructor->buildForUser($row);', $readOnlyListMethod);
        $this->assertStringNotContainsString('identityGet', $readOnlyListMethod);
        $this->assertStringNotContainsString('identityPut', $readOnlyListMethod);
        $this->assertStringNotContainsString('snapshotPut', $readOnlyListMethod);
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
