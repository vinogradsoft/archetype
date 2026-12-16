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
