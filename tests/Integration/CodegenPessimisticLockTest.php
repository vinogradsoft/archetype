<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenPessimisticLockTest extends TestCase
{
    public function testSelectLockAppendedToStaticSql(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/pessimistic-lock.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExamplePessimistic/ExamplePessimisticDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        $block = $this->extractMethodBlock($code, 'getUser');
        $this->assertStringContainsString('FOR UPDATE', $block);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_LOCKS', $block);
    }

    public function testSelectLockAppendedToDynamicSql(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/pessimistic-lock.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExamplePessimistic/ExamplePessimisticDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        $block = $this->extractMethodBlock($code, 'findUsers');
        $this->assertStringContainsString('appendLock', $block);
        $this->assertStringContainsString('FOR SHARE', $block);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_LOCKS', $block);
    }

    public function testSelectLockWaitAppended(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/pessimistic-lock.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExamplePessimistic/ExamplePessimisticDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        $nowaitBlock = $this->extractMethodBlock($code, 'getUserNowait');
        $this->assertStringContainsString('FOR UPDATE NOWAIT', $nowaitBlock);

        $skipLockedBlock = $this->extractMethodBlock($code, 'findUsersSkipLocked');
        $this->assertStringContainsString('FOR SHARE SKIP LOCKED', $skipLockedBlock);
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
