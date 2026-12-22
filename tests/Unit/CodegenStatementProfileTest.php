<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenStatementProfileTest extends TestCase
{
    public function testProfileSelectsStatement(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/profile/profile-select.xml');

        $this->assertFileExists($path);

        $pgMapper = $parser->validateFile($path, null, false, 'pg');
        $pgStatement = $pgMapper->getStatement('getUser');
        $this->assertNotNull($pgStatement);
        $this->assertStringContainsString('users_pg', $pgStatement->sql);

        $defaultMapper = $parser->validateFile($path);
        $defaultStatement = $defaultMapper->getStatement('getUser');
        $this->assertNotNull($defaultStatement);
        $this->assertStringContainsString('users', $defaultStatement->sql);
        $this->assertStringNotContainsString('users_pg', $defaultStatement->sql);
    }
}
