<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenResultCacheValidationTest extends TestCase
{
    public function testCacheTtlIsRejectedForStreamSelect(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache-invalid-stream.xml');

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('cacheTtl is not allowed with stream select');
        $parser->parseFile($path);
    }

    public function testCacheTtlIsRejectedForLockedSelect(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache-invalid-lock.xml');

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('cacheTtl is not allowed with lock select');
        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

