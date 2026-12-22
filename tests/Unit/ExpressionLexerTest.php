<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\ExpressionLexer;
use PHPUnit\Framework\TestCase;

final class ExpressionLexerTest extends TestCase
{
    public function testTakingALiteralDoesNotReuseThePreviousValue(): void
    {
        $tokens = new ExpressionLexer("'a''' name", bind: true);
        self::assertSame("a'", $tokens->takeLiteral()->literal);
        self::assertSame('name', $tokens->token);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Expected a literal in bind expression '");
        $tokens->takeLiteral();
    }

    public function testAdjacentQuotedOperandsKeepTheirOffsets(): void
    {
        $tokens = new ExpressionLexer("'it''s'.''''", bind: true);
        self::assertSame("it's", $tokens->takeLiteral()->literal);
        self::assertSame(7, $tokens->offset);
        $tokens->expect('.');
        self::assertSame(8, $tokens->offset);
        self::assertSame("'", $tokens->takeLiteral()->literal);
        self::assertSame('end', $tokens->token);
    }

    public function testLongEscapedLiteralDoesNotDependOnThePcreBacktrackLimit(): void
    {
        $value = str_repeat("a'", 1_000_001);
        $input = "'" . str_replace("'", "''", $value) . "'";
        $tokens = new ExpressionLexer($input, bind: true);
        self::assertSame($value, $tokens->takeLiteral()->literal);
        self::assertSame(strlen($input), $tokens->offset);
        self::assertSame('end', $tokens->token);
    }
}
