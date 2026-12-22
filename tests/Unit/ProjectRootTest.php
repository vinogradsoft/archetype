<?php
declare(strict_types=1);

namespace Test\Unit;

use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class ProjectRootTest extends TestCase
{
    public function testEmptyPathsAndTrailingSeparatorsArePreserved(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertSame($root, ProjectRoot::path());
        self::assertSame($root, ProjectRoot::path(''));
        self::assertSame($root . DIRECTORY_SEPARATOR . 'tests/', ProjectRoot::path('tests/'));
        self::assertSame(__FILE__, realpath(ProjectRoot::path('tests/Unit/ProjectRootTest.php')));
    }
}
