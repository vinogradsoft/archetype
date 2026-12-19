<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenStatementProfileTest extends TestCase
{
    public function testProfileSelectsStatement(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/profile/profile-select.xml');

        $this->assertFileExists($path);

        $pgMapper = $parser->validateFile($path, null, false, 'pg');
        $pgStatement = $pgMapper->getStatement('getUser');
        $this->assertNotNull($pgStatement);
        $this->assertStringContainsString('users_pg', $pgStatement->getSql());

        $defaultMapper = $parser->validateFile($path);
        $defaultStatement = $defaultMapper->getStatement('getUser');
        $this->assertNotNull($defaultStatement);
        $this->assertStringContainsString('users', $defaultStatement->getSql());
        $this->assertStringNotContainsString('users_pg', $defaultStatement->getSql());
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
