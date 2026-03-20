<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\ArchetypeApplication;
use PHPUnit\Framework\TestCase;

final class ArchetypeApplicationTest extends TestCase
{
    public function testApplicationExposesStableCommandsAndVersion(): void
    {
        $app = new ArchetypeApplication();

        self::assertSame('Archetype CLI', $app->getName());
        self::assertNotSame('UNKNOWN', $app->getVersion());

        $commands = array_keys($app->all());
        self::assertContains('codegen', $commands);
        self::assertContains('diagnostics', $commands);
        self::assertContains('xml:merge', $commands);
        self::assertContains('schema', $commands);
        self::assertContains('seed', $commands);
        self::assertContains('ci-e2e', $commands);
        self::assertContains('l2-cache', $commands);
    }
}
