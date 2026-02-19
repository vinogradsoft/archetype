<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\TestExpressionParser;
use PHPUnit\Framework\TestCase;

final class TestExpressionParserSafetyTest extends TestCase
{
    public function testParsesSimpleBooleanExpression(): void
    {
        $parser = new TestExpressionParser();

        $expr = $parser->parse("username != null and username != ''");

        $this->assertSame("((\$username != null) && (\$username != ''))", $expr->getPhp());
        $this->assertSame(['username'], $expr->getParams());
    }

    public function testRejectsFunctionCallSyntax(): void
    {
        $parser = new TestExpressionParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Unexpected token');

        $parser->parse('phpinfo()');
    }

    public function testRejectsUnexpectedCharacters(): void
    {
        $parser = new TestExpressionParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Unexpected character');

        $parser->parse("a == b; system('id')");
    }
}
