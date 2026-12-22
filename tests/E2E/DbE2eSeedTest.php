<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedTool;
use PHPUnit\Framework\TestCase;
use Test\Support\ServerDatabase;

final class DbE2eSeedTest extends TestCase
{
    /** @dataProvider databases */
    public function testSeedResolvesUnqualifiedNamesInTheRequestedSchema(string $db): void
    {
        ServerDatabase::parameters($db === 'pg' ? 'pgsql' : 'mysql');
        ServerDatabase::assertNoSchemaOverrides();

        // The catalog is readable without creating a second database or clearing any tables.
        $file = tempnam(sys_get_temp_dir(), 'archetype_seed_');
        self::assertIsString($file);
        try {
            $sql = "SELECT schema_name FROM schemata LIMIT 1;\nSELECT 1/* separator ; */AS n;\n";
            $sql .= $db === 'pg' ? '/*projection*/; SELECT $text$a;b$text$;' : "#{ignored; note;}\nSELECT 'a;b'; # trailing ; comment";
            self::assertNotFalse(file_put_contents($file, $sql));
            $result = (new SeedTool())->execute(new SeedOptions(
                inputPath: $file,
                db: $db,
                schema: 'information_schema',
            ));
            self::assertSame(3, $result->totalStatements);
        } finally {
            unlink($file);
        }
    }

    public static function databases(): array
    {
        return [['pg'], ['mysql']];
    }
}
