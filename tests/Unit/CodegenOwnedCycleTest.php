<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenOwnedCycleTest extends TestCase
{
    public function testOwnedSelectCycleIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/ownership/relation-ownership-owned-cycle.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }
}
