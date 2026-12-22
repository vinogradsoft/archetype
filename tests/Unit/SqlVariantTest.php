<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\SqlVariant;
use PHPUnit\Framework\TestCase;

final class SqlVariantTest extends TestCase
{
    public function testComparisonPreservesExactTextInsideIndependentTrees(): void
    {
        $plan = static fn(string $text): SqlVariant => new SqlVariant('', [], nodes: [new SqlTextNode($text, [])]);
        self::assertTrue($plan('0')->sameAs($plan('0')));
        self::assertFalse($plan('0')->sameAs($plan('00')));
        self::assertFalse($plan('0')->sameAs($plan('')));
    }

    public function testNodeKindAndBindingOrderArePartOfThePlan(): void
    {
        $parts = [new SqlTextNode('key = :id', ['id'])];
        $where = new SqlVariant('', [], nodes: [new SqlWhereNode($parts)]);
        self::assertFalse($where->sameAs(new SqlVariant('', [], nodes: [new SqlSetNode($parts)])));
        $bound = new SqlVariant('SELECT :a, :b', ['a' => 'x', 'b' => 'y']);
        self::assertFalse($bound->sameAs(new SqlVariant('SELECT :a, :b', ['b' => 'y', 'a' => 'x'])));
        self::assertFalse($bound->sameAs(new SqlVariant('SELECT :a, :b', ['a' => 'x'])));
    }

    public function testAutoModeKeepsOnlyMeaningfulDifferencesBetweenDialects(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Variants">
  <select id="literal" resultType="array">SELECT '#' AS marker WHERE 1 = #{id}</select>
  <select id="dynamic" resultType="array">SELECT '#' AS marker <where><if test="id != null">1 = #{id}</if></where></select>
  <select id="comment" resultType="array">SELECT 1--2 + #{id}</select>
</mapper>
XML);
        self::assertSame([], $mapping->statement('literal')->sql->alternatives);
        self::assertSame([], $mapping->statement('dynamic')->sql->alternatives);
        $plan = $mapping->statement('comment')->sql;
        self::assertSame(['mysql'], array_keys($plan->alternatives));
        self::assertSame([], $plan->primary->bindings);
        self::assertSame(['id' => 'id'], $plan->alternatives['mysql']->bindings);
    }
}
