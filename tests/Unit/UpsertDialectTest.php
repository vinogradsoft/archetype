<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class UpsertDialectTest extends TestCase
{
    public static function dialects(): iterable
    {
        yield ['pg', 'pg', 'ON CONFLICT (org, id) DO UPDATE SET a = EXCLUDED.a, b = EXCLUDED.b'];
        yield ['PostgreSQL', 'pg', 'ON CONFLICT (org, id) DO UPDATE SET a = EXCLUDED.a, b = EXCLUDED.b'];
        yield ['postgres', 'pg', 'ON CONFLICT (org, id) DO UPDATE SET a = EXCLUDED.a, b = EXCLUDED.b'];
        yield ['mysql', 'mysql', 'ON DUPLICATE KEY UPDATE a = VALUES(a), b = VALUES(b)'];
        yield ['MariaDB', 'mysql', 'ON DUPLICATE KEY UPDATE a = VALUES(a), b = VALUES(b)'];
    }

    /** @dataProvider dialects */
    public function testDialectAppliesOnlyToTheAnnotatedInsert(string $alias, string $name, string $clause): void
    {
        $sql = 'INSERT INTO tags (org, id, a, b) VALUES (1, 2, 3, 4)';
        $compiled = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Example">
  <insert id="save" upsert="{$alias}" upsertConflict="org, id, org" upsertUpdate="a,b,a">{$sql};</insert>
  <insert id="plain">{$sql};</insert>
</mapper>
XML);
        $insert = $compiled->mapper->getStatement('save');
        self::assertSame($name, $insert->getUpsertDialect());
        self::assertSame("{$sql} {$clause};", $insert->getSql());
        self::assertSame("{$sql};", $compiled->mapper->getStatement('plain')->getSql());
        self::assertNull($compiled->mapper->getStatement('plain')->getUpsertDialect());
    }

    public function testProfileChoosesTheStatementAndItsDirectiveChoosesTheSyntax(): void
    {
        $xml = <<<'XML'
<mapper namespace="Example">
  <insert id="put" upsert="pg" upsertConflict="id" upsertUpdate="" returning="id">
    INSERT INTO tags (id) VALUES (1);
  </insert>
  <insert id="put" profile="archive" upsert="mysql" upsertConflict="id,org" upsertUpdate=" ">
    INSERT INTO tags (id,org) VALUES (1,2);
  </insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $pg = $compiler->compileXml($xml);
        $my = $compiler->compileXml($xml, profile: 'archive');
        self::assertSame('INSERT INTO tags (id) VALUES (1) ON CONFLICT (id) DO NOTHING RETURNING id', $pg->mapper->getStatement('put')->getSql());
        self::assertSame('INSERT INTO tags (id,org) VALUES (1,2) ON DUPLICATE KEY UPDATE id = id;', $my->mapper->getStatement('put')->getSql());
    }

    public static function comments(): iterable
    {
        yield ['pg', '-- ON CONFLICT (id) DO NOTHING', 'ON CONFLICT (id) DO NOTHING'];
        yield ['pg', '--comment ON CONFLICT', 'ON CONFLICT (id) DO NOTHING'];
        yield ['mysql', '# ON DUPLICATE KEY UPDATE id=id', 'ON DUPLICATE KEY UPDATE id = id'];
    }

    /** @dataProvider comments */
    public function testTrailingCommentsCannotDisableTheGeneratedClause(string $dialect, string $comment, string $clause): void
    {
        $mapper = (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Example">
  <insert id="put" upsert="{$dialect}" upsertConflict="id">
    INSERT INTO tags (id) VALUES (1); {$comment}
  </insert>
</mapper>
XML);
        $sql = $mapper->getStatement('put')->getSql();
        self::assertSame("INSERT INTO tags (id) VALUES (1) {$clause};", $sql);
    }

    public function testEachKnownDialectPlansOnlyBindingsOutsideItsComments(): void
    {
        $compiled = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example">
  <insert id="writePg" upsert="pg" upsertConflict="id" returning="id">
    INSERT INTO tags (id) VALUES (#{id}) --note RETURNING #{hidden.value}
  </insert>
  <insert id="writeMy" upsert="mariadb" upsertConflict="id">
    INSERT INTO tags (id) VALUES (#{id}) # note #{hidden.value}
  </insert>
</mapper>
XML);
        foreach (['writePg', 'writeMy'] as $id) {
            $plan = $compiled->sql[$id];
            self::assertNull($plan->mysql);
            self::assertSame(['id' => 'id'], $plan->standard->bindings);
            self::assertStringNotContainsString('hidden', $plan->standard->sql);
        }
        self::assertStringEndsWith('DO NOTHING RETURNING id', $compiled->sql['writePg']->standard->sql);
        self::assertStringEndsWith('ON DUPLICATE KEY UPDATE id = id', $compiled->sql['writeMy']->standard->sql);
    }

    public function testExplicitReturningFollowsTheGeneratedConflictClause(): void
    {
        $mapper = (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Example">
  <insert id="put" upsert="pg" upsertConflict="id">
    INSERT INTO tags (id) VALUES (1) RETURNING id;
  </insert>
</mapper>
XML);
        self::assertSame('INSERT INTO tags (id) VALUES (1) ON CONFLICT (id) DO NOTHING RETURNING id;', $mapper->getStatement('put')->getSql());
    }

    public static function invalidDirectives(): iterable
    {
        yield ['upsert="unknown"', '', 'Unsupported upsert dialect'];
        yield ['upsert="pg"', '', 'upsertConflict requires'];
        yield ['upsertUpdate=""', '', 'require upsert'];
        yield ['upsert="pg" upsertConflict="id" upsertUpdate="a-b"', '', 'Invalid identifier'];
        yield ['upsert="mysql" upsertConflict="id" returning="id"', '', 'returning with upsert'];
        yield ['upsert="pg" upsertConflict="id" keyProperty="id"', '', 'upsert is not compatible'];
        yield ['upsert="pg" upsertConflict="id"', '<if test="id != null">X</if>', 'dynamic SQL'];
        yield ['upsert="mysql" upsertConflict="id"', 'ON DUPLICATE /* ignore */ KEY UPDATE id = id', 'already contains conflict clause'];
        yield ['upsert="pg" upsertConflict="id" textSubstitution="identifier"', 'RETURNING ${column}', 'text substitution'];
    }

    /** @dataProvider invalidDirectives */
    public function testInvalidDirectiveFailsDuringCompilation(string $options, string $tail, string $reason): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage($reason);
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Example">
  <insert id="put" {$options}>INSERT INTO tags (id) VALUES (#{id}) {$tail}</insert>
</mapper>
XML);
    }

    public function testDirectiveChoosesEscapingBeforeParameterCollection(): void
    {
        $compiled = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example">
  <sql id="values">VALUES ('it\'s #{ignored}', #{id})</sql>
  <insert id="store" upsert="mysql" upsertConflict="id">
    INSERT INTO tags (label, id) <include refid="values"/>
  </insert>
  <insert id="path" upsert="pg" upsertConflict="id">
    INSERT INTO tags (label, id) VALUES ('C:\', #{id})
  </insert>
</mapper>
XML);
        foreach (['store', 'path'] as $id) {
            self::assertSame(['id' => 'id'], $compiled->sql[$id]->standard->bindings);
            self::assertSame(['id'], $compiled->mapper->getStatement($id)->getParamOrder());
            self::assertNull($compiled->sql[$id]->mysql);
        }
        self::assertStringContainsString("'it\\'s #{ignored}', :id) ON DUPLICATE", $compiled->sql['store']->standard->sql);
        self::assertStringContainsString("'C:\\', :id) ON CONFLICT", $compiled->sql['path']->standard->sql);
    }
}
