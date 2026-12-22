<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\BindExpressionParser;
use PHPUnit\Framework\TestCase;

final class BindExpressionParserSafetyTest extends TestCase
{
    public function testCaseInsensitiveFunctionsAndAConcatenationAfterAPath(): void
    {
        $expression = (new BindExpressionParser())->parse("UpPer(trIM(person._code)).'!'");
        self::assertSame(ExpressionKind::Concat, $expression->kind);
        self::assertSame(ExpressionKind::Upper, $expression->operands[0]->kind);
        self::assertSame(['person._code'], $expression->getParams());
        self::assertSame('!', $expression->operands[1]->literal);
    }

    /** @dataProvider invalidTokens */
    public function testReportsTheReasonForInvalidInput(string $input, string $reason): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($reason);
        (new BindExpressionParser())->parse($input);
    }

    public static function invalidTokens(): iterable
    {
        yield ['x y', 'Unexpected token'];
        yield ["'missing", 'Unterminated string'];
        yield ['user.name.first', 'Property path is too deep for bind'];
        yield ['x, y', "Unexpected character ','"];
    }

    /** @group security */
    public function testFunctionNestingIsLimitedPerBranch(): void
    {
        $parser = new BindExpressionParser();
        $nested = str_repeat('trim(', 64) . 'label' . str_repeat(')', 64);
        self::assertSame(['label'], $parser->parse($nested . ' . ' . $nested)->getParams());
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Nesting exceeds 64 levels in bind expression');
        $parser->parse('upper(' . $nested . ')');
    }

    public function testParsesNestedAllowedFunctions(): void
    {
        $parser = new BindExpressionParser();

        $expr = $parser->parse("upper(trim(username)) + '!'"); // + and . are both concat

        self::assertSame(ExpressionKind::Concat, $expr->kind);
        self::assertSame(ExpressionKind::Upper, $expr->operands[0]->kind);
        self::assertSame(ExpressionKind::Trim, $expr->operands[0]->operands[0]->kind);
        self::assertSame('!', $expr->operands[1]->literal);
        $this->assertSame(['username'], $expr->getParams());
    }

    public function testRejectsUnsupportedFunction(): void
    {
        $parser = new BindExpressionParser();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsupported bind function');

        $parser->parse("system('id')");
    }

    public function testStringContentNeverBecomesAReference(): void
    {
        $expr = (new BindExpressionParser())->parse(<<<'EXPR'
'it''s $user->id' + user.name + '08'
EXPR);
        self::assertSame(['user.name'], $expr->getParams());
        self::assertSame("it's \$user->id", $expr->operands[0]->literal);
        self::assertSame('08', $expr->operands[2]->literal);
    }

    public function testSignedIntegerAndDecimalLimits(): void
    {
        $parser = new BindExpressionParser();
        foreach ([PHP_INT_MIN, -1, 0, 10, PHP_INT_MAX, 0.25] as $number) {
            self::assertSame($number, $parser->parse((string)$number)->literal);
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('decimal out of range');
        $parser->parse(str_repeat('9', 400) . '.1');
    }

    public static function malformed(): iterable
    {
        foreach (['-', '-.', '1 +', '1..2', 'upper()', 'user.profile.id', '08', '010', '-010', '1.'] as $input) {
            yield [$input];
        }
    }

    /** @dataProvider malformed */
    public function testMalformedOperandsAreRejected(string $input): void
    {
        $this->expectException(MappingException::class);
        (new BindExpressionParser())->parse($input);
    }
}
