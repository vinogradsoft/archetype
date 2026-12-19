<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenGlobalFilterTextSubstitutionTest extends TestCase
{
    /** @dataProvider invalidMultilineFilters */
    public function testQuotesInCommentsCannotHideInvalidFilters(string $comment, string $expression, string $error): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($error);
        (new MappingCompiler())->validateXml(<<<XML
<mapper namespace="App\Filters">
  <select id="find" resultType="array" globalFilter="id = #{id} {$comment} don't&#10; {$expression} {$comment} don't">
    SELECT 1
  </select>
</mapper>
XML);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidMultilineFilters(): iterable
    {
        yield 'PostgreSQL text' => ['--note', 'OR value = ${input}', 'does not support text substitution'];
        yield 'MySQL colon' => ['#', 'OR value = :input', "uses ':param'"];
        yield 'PostgreSQL separator' => ['--note', ';', "must not contain ';'"];
        yield 'MySQL lock' => ['#', 'FOR UPDATE', 'must not contain a row lock'];
    }

    public function testMapperGlobalFilterRejectsTextSubstitution(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\GlobalFilter" globalFilter="tenant_id = ${tenantId}">
  <select id="find" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('globalFilter does not support text substitution');

        $parser->validateXml($xml);
    }

    public function testSelectGlobalFilterRejectsTextSubstitution(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\GlobalFilter2">
  <select id="find" resultType="array" globalFilter="active = ${active}">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('globalFilter does not support text substitution');

        $parser->validateXml($xml);
    }
}

