<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\TestExpressionParser;
use PHPUnit\Framework\TestCase;

final class TestExpressionParserSafetyTest extends TestCase
{
    public function testParsesSimpleBooleanExpression(): void
    {
        $parser = new TestExpressionParser();

        $expr = $parser->parse("username != null and username != ''");

        self::assertSame(ExpressionKind::And, $expr->kind);
        self::assertSame(17, $expr->offset);
        self::assertSame(ExpressionKind::IsNotNull, $expr->operands[0]->kind);
        self::assertSame(ExpressionKind::NotEqual, $expr->operands[1]->kind);
        self::assertSame('', $expr->operands[1]->operands[1]->literal);
        $this->assertSame(['username'], $expr->getParams());
    }

    public function testNullOnEitherSideBecomesAUnaryTestAtTheComparisonOffset(): void
    {
        $parser = new TestExpressionParser();
        $expr = $parser->parse('null != (x) or !(y == ((null)))');
        self::assertSame(ExpressionKind::Or, $expr->kind);
        [$first, $negated] = $expr->operands;
        self::assertSame(ExpressionKind::IsNotNull, $first->kind);
        self::assertSame(5, $first->offset);
        self::assertCount(1, $first->operands);
        self::assertSame(ExpressionKind::Group, $first->operands[0]->kind);
        self::assertSame('x', $first->operands[0]->getDirectParam());
        self::assertNull($first->getDirectParam());
        self::assertSame(ExpressionKind::Not, $negated->kind);
        $second = $negated->operands[0]->operands[0];
        self::assertSame(ExpressionKind::IsNull, $second->kind);
        self::assertSame(19, $second->offset);
        self::assertCount(1, $second->operands);
        self::assertSame(['x', 'y'], $expr->getParams());
        self::assertSame(ExpressionKind::IsNull, $parser->parse('null == null')->kind);
    }

    public function testOtherComparisonsKeepBothOperands(): void
    {
        $parser = new TestExpressionParser();
        foreach (["x == 'null'", 'x == y', 'x != false', 'x != 0', 'x < null', 'x >= null'] as $test) {
            self::assertCount(2, $parser->parse($test)->operands, $test);
        }
    }

    public function testNullTestRejectsASecondOperand(): void
    {
        $this->expectException(\LogicException::class);
        SqlExpression::operation(ExpressionKind::IsNull, 2, SqlExpression::path(0, 'x'), SqlExpression::literal(5, null));
    }

    public function testOnlyGroupingPreservesADirectParameter(): void
    {
        $parser = new TestExpressionParser();
        foreach (['fields.name', '(fields.name)', '(( fields.name ))'] as $test) {
            self::assertSame('fields.name', $parser->parse($test)->getDirectParam(), $test);
        }
        foreach (['!fields.name', 'fields.name == true', 'fields.name or fields.name', "'fields.name'", 'true'] as $test) {
            self::assertNull($parser->parse($test)->getDirectParam(), $test);
        }
    }

    public function testRejectsFunctionCallSyntax(): void
    {
        $parser = new TestExpressionParser();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unexpected token');

        $parser->parse('phpinfo()');
    }

    public function testRejectsUnexpectedCharacters(): void
    {
        $parser = new TestExpressionParser();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unexpected character');

        $parser->parse("a == b; system('id')");
    }

    public function testComparisonBindsBeforeOrAndBooleanGroupingIsPreserved(): void
    {
        $expr = (new TestExpressionParser())->parse('one or !two and three >= 0.25');
        self::assertSame(ExpressionKind::Or, $expr->kind);
        self::assertSame(ExpressionKind::And, $expr->operands[1]->kind);
        self::assertSame(ExpressionKind::Not, $expr->operands[1]->operands[0]->kind);
        self::assertSame(0.25, $expr->operands[1]->operands[1]->operands[1]->literal);
        self::assertSame(['one', 'two', 'three'], $expr->getParams());
    }

    public function testMalformedNumberPointsAtTheStartOfTheToken(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("'1.2.3' at offset 5 in test expression 'n == 1.2.3'");
        (new TestExpressionParser())->parse('n == 1.2.3');
    }

    public function testUnboundNestedReferenceIsRejectedEvenWithoutAnInterface(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('user.profile.id');
        (new TestExpressionParser())->parse('user.profile.id != null');
    }
}
