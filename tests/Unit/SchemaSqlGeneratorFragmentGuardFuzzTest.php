<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaSqlGenerator;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaSqlGeneratorFragmentGuardFuzzTest extends TestCase
{
    /**
     * @dataProvider unsafeColumnTypeProvider
     */
    public function testColumnTypeGuardRejectsUnsafeValues(string $driver, string $type): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column type');

        $this->generateForType($driver, $type);
    }

    /**
     * @dataProvider safeColumnTypeProvider
     */
    public function testColumnTypeGuardAllowsSafeComplexValues(string $driver, string $type): void
    {
        $result = $this->generateForType($driver, $type);

        $this->assertNotEmpty($result['statements']);
    }

    /**
     * @dataProvider unsafePgDefaultProvider
     */
    public function testPgDefaultGuardRejectsTopLevelClausePayloads(string $default): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column default');

        $this->generateForDefault('pgsql', $default);
    }

    /**
     * @dataProvider safePgDefaultProvider
     */
    public function testPgDefaultGuardAllowsNestedAndQuotedCommas(string $default): void
    {
        $result = $this->generateForDefault('pgsql', $default);

        $this->assertNotEmpty($result['statements']);
    }

    /**
     * @dataProvider unsafeMysqlDefaultProvider
     */
    public function testMysqlDefaultGuardRejectsOnUpdateClausePayloads(string $default): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column default');

        $this->generateForDefault('mysql', $default);
    }

    /**
     * @dataProvider safeMysqlDefaultProvider
     */
    public function testMysqlDefaultGuardAllowsQuotedAndNestedOnUpdateTokens(string $default): void
    {
        $result = $this->generateForDefault('mysql', $default);

        $this->assertNotEmpty($result['statements']);
    }

    /**
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function unsafeColumnTypeProvider(): iterable
    {
        yield 'using clause pg' => ['pgsql', 'integer USING (coalesce(id, 0))'];
        yield 'using clause mixed case' => ['pgsql', 'INTEGER using (1)'];
        yield 'top-level comma' => ['pgsql', 'int, DROP COLUMN shadow'];
        yield 'top-level comma after valid type' => ['mysql', 'numeric(10,2), text'];
    }

    /**
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function safeColumnTypeProvider(): iterable
    {
        yield 'numeric precision comma nested' => ['pgsql', 'numeric(10,2)'];
        yield 'enum contains using literal' => ['mysql', "enum('using','active')"];
        yield 'decimal precision nested comma' => ['mysql', 'decimal(20, 4)'];
        yield 'array type nested bracket comma' => ['pgsql', 'int[2]'];
    }

    /**
     * @return iterable<string,array{0:string}>
     */
    public static function unsafePgDefaultProvider(): iterable
    {
        yield 'top-level comma raw expression' => ['0, DROP COLUMN audit_log'];
        yield 'top-level comma after parenthesized expression' => ['(0), DROP COLUMN x'];
        yield 'top-level comma between function results' => ['now(), current_date'];
    }

    /**
     * @return iterable<string,array{0:string}>
     */
    public static function safePgDefaultProvider(): iterable
    {
        yield 'array literal comma nested in brackets' => ['ARRAY[1,2]'];
        yield 'single-quoted comma' => ["'a,b'"];
        yield 'dollar-quoted comma' => ['$$a,b$$'];
        yield 'function args comma nested in parens' => ["json_build_object('k','v')"];
    }

    /**
     * @return iterable<string,array{0:string}>
     */
    public static function unsafeMysqlDefaultProvider(): iterable
    {
        yield 'parenthesized then on update clause' => ['(CURRENT_TIMESTAMP) ON UPDATE CURRENT_TIMESTAMP'];
        yield 'function call then on update clause' => ["json_array('x') ON UPDATE CURRENT_TIMESTAMP"];
    }

    /**
     * @return iterable<string,array{0:string}>
     */
    public static function safeMysqlDefaultProvider(): iterable
    {
        yield 'on update token becomes quoted literal' => ['ON UPDATE CURRENT_TIMESTAMP'];
        yield 'current timestamp with on update suffix becomes quoted literal' => ['CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'];
        yield 'mixed case on update becomes quoted literal' => ['current_timestamp on update current_timestamp'];
        yield 'quoted on update token' => ["'ON UPDATE CURRENT_TIMESTAMP'"];
        yield 'function args include on update token' => ["json_array('ON UPDATE', 1)"];
        yield 'current timestamp builtin' => ['CURRENT_TIMESTAMP'];
        yield 'now builtin' => ['NOW()'];
    }

    /**
     * @return array{
     *   statements:string[],
     *   rollback:string[],
     *   warnings:string[],
     *   manual:array<int,array<string,mixed>>,
     *   rollbackPolicy:array{mode:string,reasons:string[]},
     *   risk:array<string,mixed>,
     *   idempotent:bool,
     *   idempotencyWarnings:string[]
     * }
     */
    private function generateForType(string $driver, string $type): array
    {
        $from = [
            'driver' => $driver,
            'tables' => [],
        ];
        $to = [
            'driver' => $driver,
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => $type, 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        return (new SchemaSqlGenerator())->generate($from, $to);
    }

    /**
     * @return array{
     *   statements:string[],
     *   rollback:string[],
     *   warnings:string[],
     *   manual:array<int,array<string,mixed>>,
     *   rollbackPolicy:array{mode:string,reasons:string[]},
     *   risk:array<string,mixed>,
     *   idempotent:bool,
     *   idempotencyWarnings:string[]
     * }
     */
    private function generateForDefault(string $driver, string $default): array
    {
        $from = [
            'driver' => $driver,
            'tables' => [],
        ];
        $to = [
            'driver' => $driver,
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => $default],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        return (new SchemaSqlGenerator())->generate($from, $to);
    }
}
