<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedTool;
use PHPUnit\Framework\TestCase;

final class DbE2eSeedTest extends TestCase
{
    /** @dataProvider databases */
    public function testSeedResolvesUnqualifiedNamesInTheRequestedSchema(string $db): void
    {
        $prefix = 'ARCHETYPE_TEST_' . strtoupper($db) . '_';
        if (!getenv($prefix . 'DB') || !getenv($prefix . 'USER')
            || (!getenv($prefix . 'HOST') && !($db === 'mysql' && getenv($prefix . 'SOCKET')))) {
            self::markTestSkipped("Set {$prefix}* to run the {$db} seed test.");
        }

        // The catalog is readable without creating a second database or clearing any tables.
        $file = tempnam(sys_get_temp_dir(), 'archetype_seed_');
        self::assertIsString($file);
        try {
            self::assertNotFalse(file_put_contents($file, 'SELECT schema_name FROM schemata LIMIT 1;'));
            $result = (new SeedTool())->execute(new SeedOptions(
                inputPath: $file,
                db: $db,
                schema: 'information_schema',
            ));
            self::assertSame(1, $result->totalStatements);
        } finally {
            unlink($file);
        }
    }

    public static function databases(): array
    {
        return [['pg'], ['mysql']];
    }
}
