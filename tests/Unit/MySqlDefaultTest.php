<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\MySqlDefault;
use PHPUnit\Framework\TestCase;

/** @group security */
final class MySqlDefaultTest extends TestCase
{
    /** @dataProvider catalogDefaults */
    public function testCatalogPreservesTheKindReportedByTheServer(
        string $type, ?string $mysql, string $extra, ?string $mariaDb, mixed $expected,
    ): void {
        foreach ([false, true] as $maria) {
            $value = MySqlDefault::fromCatalog(
                $maria ? $mariaDb : $mysql, $type, $maria ? '' : $extra, $maria, 'readings.value',
            );
            self::assertSame($expected, $value);
            if ($value !== null) {
                self::assertSame($value, MySqlDefault::fromSnapshot($value, $type, true, 'readings.value'));
            }
        }
    }

    public static function catalogDefaults(): iterable
    {
        yield 'absent' => ['varchar(80)', null, '', null, null];
        yield 'nullable SQL NULL' => ['varchar(80)', null, '', 'NULL', null];
        yield 'int' => ['int', '42', '', '42', '42'];
        yield 'bit literal' => ['bit(8)', "b'1010'", '', "b'1010'", "b'1010'"];
        yield 'text shaped like a bit literal' => ['varchar(20)', "b'1'", '', "'b''1'''", ['literal' => "b'1'"]];
        yield 'decimal' => ['decimal(9,3)', '-1.250', '', '-1.250', '-1.25'];
        yield 'expression' => ['timestamp(6)', 'CURRENT_TIMESTAMP(6)', 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP(6)', 'current_timestamp(6)', 'CURRENT_TIMESTAMP(6)'];
        yield 'date' => ['date', 'curdate()', 'DEFAULT_GENERATED', 'curdate()', '(CURRENT_DATE)'];
        foreach (['', 'NULL', '0001', 'CURRENT_TIMESTAMP', 'convert(0x61 using utf8mb4)', "'yes'", 'text()'] as $s) {
            yield 'string ' . $s => ['varchar(80)', $s, '', "'" . str_replace("'", "''", $s) . "'", ['literal' => $s]];
        }
        $s = "x\r\n\0\\n\\'s";
        yield 'escaped catalog text' => ['varchar(80)', $s, '', "'x\\r\\n\\0\\\\n\\\\''s'", ['literal' => $s]];
        yield 'empty text expression' => [
            'text', "convert(X\\'\\' using utf8mb4)", 'DEFAULT_GENERATED', "convert(X'' using utf8mb4)", ['literal' => ''],
        ];
        $body = 'convert(0xf09f8cbf3f using utf8mb4)';
        yield 'UTF-8 text expression' => ['longtext', $body, 'DEFAULT_GENERATED', strtoupper($body), ['literal' => '🌿?']];
    }

    /** @dataProvider catalogErrors */
    public function testCatalogReportsTheAffectedColumnInsteadOfGuessingTheValue(
        string $value, string $extra, bool $mariaDb, string $message,
    ): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message . ' at readings.value');
        MySqlDefault::fromCatalog($value, 'varchar(30)', $extra, $mariaDb, 'readings.value');
    }

    public static function catalogErrors(): iterable
    {
        yield 'lossy MySQL literal' => ['?', '', false, 'Ambiguous MySQL DEFAULT'];
        yield 'lossy MariaDB literal' => ["'a?b'", '', true, 'Ambiguous MySQL DEFAULT'];
        foreach ([
            'UNKNOWN()', 'convert(0x3 using utf8mb4)', 'convert(0xff using utf8mb4)',
            'xconvert(0x61 using utf8mb4)', 'convert(0x61 using utf8mb4) + 1', "convert(0x61 using utf8mb4)\n",
            "'left' + 1", "1 + 'right'",
        ] as $value) {
            yield $value => [$value, '', true, 'Unsupported MySQL DEFAULT expression'];
        }
        yield 'unsupported generated expression' => ['uuid()', 'DEFAULT_GENERATED', false, 'Unsupported MySQL DEFAULT expression'];
    }

    /** @dataProvider numbers */
    public function testNumberComparisonUsesExactDecimalDigits(mixed $input, string $expected): void
    {
        self::assertSame($expected, MySqlDefault::fromSnapshot($input, 'DECIMAL(30,8)', false, 'readings.value'));
    }

    public static function numbers(): iterable
    {
        yield [true, '1'];
        yield [false, '0'];
        yield ['-0.00', '0'];
        yield ['  +000.200 ', '0.2'];
        yield ['15.25E+1', '152.5'];
        yield ['.5e-2', '0.005'];
        yield ['5E4', '50000'];
        yield ['1.25e-1', '0.125'];
        yield ['1e-324', '0.' . str_repeat('0', 323) . '1'];
        yield ['1e308', '1' . str_repeat('0', 308)];
    }

    public function testBitDefaultsCompareWithTheCatalogWithoutFloatingPointConversions(): void
    {
        foreach ([true, 1, '01', "B'001'"] as $value) {
            self::assertSame("b'1'", MySqlDefault::fromSnapshot($value, 'BIT(8)', false, 'readings.value'));
        }
        self::assertSame("b'0'", MySqlDefault::fromSnapshot(false, 'bit', false, 'readings.value'));
        self::assertSame("b'0'", MySqlDefault::fromSnapshot("b'000'", 'bit(3)', false, 'readings.value'));
        self::assertSame("b'0'", MySqlDefault::fromSnapshot('0', 'bit(1)', false, 'readings.value'));
        self::assertSame("b'1010'", MySqlDefault::fromSnapshot(10, 'bit(4)', true, 'readings.value'));
        $large = "b'" . str_repeat('1', 64) . "'";
        self::assertSame($large, MySqlDefault::fromSnapshot($large, 'bit(64)', true, 'readings.value'));
    }

    public function testTypeAndExpressionNamesAreMatchedOnlyInTheirOwnContext(): void
    {
        $type = "enum('bit','text','int','007')";
        self::assertSame(['literal' => '007'], MySqlDefault::fromSnapshot('007', $type, false, 'readings.value'));
        self::assertSame("_utf8mb4 X'303037'", MySqlDefault::literalSql('007', $type));
        self::assertSame('(CONVERT(0x303037 USING utf8mb4))', MySqlDefault::literalSql('007', 'MEDIUMTEXT'));
        self::assertSame('CURRENT_TIMESTAMP(3)', MySqlDefault::fromSnapshot('nOw(3)', 'datetime(3)', false, 'readings.value'));
    }

    /** @dataProvider invalidInput */
    public function testInvalidPhpSnapshotValuesFailWithAColumnPath(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('readings.value');
        MySqlDefault::fromSnapshot($value, 'varchar(30)', true, 'readings.value');
    }

    public static function invalidInput(): iterable
    {
        yield [['literal' => 0]];
        yield [new \stdClass()];
        yield [INF];
        yield [NAN];
    }
}
