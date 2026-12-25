<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

interface UpsertKey
{
    public function put(int $id, string $note): int;
}

final class UpsertDialectTest extends TestCase
{
    public static function unsafeTenantConflicts(): iterable
    {
        foreach ([null, SqlDialect::PgSql, SqlDialect::Sqlite] as $dialect) {
            $mode = $dialect?->value ?? 'auto';
            yield "$mode global key" => [$dialect, 'pg', 'id', 'note', 'upsertConflict'];
            yield "$mode tenant assignment" => [$dialect, 'postgres', 'id,org_id', 'note,ORG_ID', 'upsertUpdate'];
        }
        foreach ([null, SqlDialect::MySql, SqlDialect::MariaDb] as $dialect) {
            $mode = $dialect?->value ?? 'auto';
            yield "$mode implicit target" => [$dialect, 'mysql', 'org_id,id', 'note', 'unique index'];
            yield "$mode self assignment" => [$dialect, 'MariaDB', 'org_id,id', '', 'unique index'];
        }
    }

    /**
     * @group security
     * @dataProvider unsafeTenantConflicts
     */
    public function testTenantConflictIsCheckedBeforePlanningTheSelectedStatement(
        ?SqlDialect $dialect, string $family, string $target, string $updates, string $reason,
    ): void {
        $xml = <<<XML
<mapper namespace="Example" tenantColumn="tags.org_id" tenantParam="org">
  <insert id="put">INSERT INTO tags (id, note) VALUES (#{id}, #{note})</insert>
  <insert id="put" profile="archive" upsert="{$family}" upsertConflict="{$target}" upsertUpdate="{$updates}">
    INSERT INTO tags (id, note) VALUES (#{id}, #{note})
  </insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        self::assertSame('INSERT INTO tags (id, note, org_id) VALUES (:id, :note, :org)',
            $compiler->compileXml($xml, dialect: $dialect)->dml('put')->sql->primary->sql);
        $draft = (new MapperXmlParser())->parseDraft($xml, profile: 'archive', dialect: $dialect);
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("{$method} accepted an unsafe tenant conflict");
            } catch (MappingException $error) {
                self::assertSame('put', $error->statementId);
                self::assertSame('archive', $error->statementProfile);
                self::assertSame(3, $error->xmlLine);
                self::assertStringContainsString('org_id', $error->description);
                self::assertStringContainsString($reason, $error->description);
            }
        }
    }

    public static function dialects(): iterable
    {
        yield ['pg', 'pg', 'ON CONFLICT (org, id) DO UPDATE SET a = EXCLUDED.a, b = EXCLUDED.b'];
        yield ['PostgreSQL', 'pg', 'ON CONFLICT (org, id) DO UPDATE SET a = EXCLUDED.a, b = EXCLUDED.b'];
        yield ['postgres', 'pg', 'ON CONFLICT (org, id) DO UPDATE SET a = EXCLUDED.a, b = EXCLUDED.b'];
        yield ['mysql', 'mysql', 'ON DUPLICATE KEY UPDATE a = VALUES(a), b = VALUES(b)'];
        yield ['MariaDB', 'mysql', 'ON DUPLICATE KEY UPDATE a = VALUES(a), b = VALUES(b)'];
    }

    /** @group security */
    public function testSqliteCannotReplaceAnotherUniqueRowOutsideTheConflictTarget(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('INSERT OR');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example" tenantColumn="org_id" tenantParam="org">
  <insert id="put" upsert="pg" upsertConflict="org_id,id" upsertUpdate="note">
    INSERT /* mode */ OR REPLACE INTO tags (id, note) VALUES (#{id}, #{note})
  </insert>
</mapper>
XML, dialect: SqlDialect::Sqlite);
    }

    public function testDirectiveRequiresAnOuterInsert(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('outer INSERT');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Example">
  <insert id="put" upsert="pg" upsertConflict="id">
    REPLACE INTO tags (id, note) VALUES (#{id}, #{note})
  </insert>
</mapper>
XML, dialect: SqlDialect::Sqlite);
    }

    /** @group security */
    public function testTenantUpsertRequiresAllRowsToReceiveThePolicyValues(): void
    {
        $xml = <<<'XML'
        <mapper namespace="Example" tenantColumn="org_id" tenantParam="org">
          <insert id="put" upsert="pg" upsertConflict="org_id,id" upsertUpdate="note">
            INSERT INTO tags (id, note) VALUES (#{id}, #{note})
            UNION ALL SELECT id, note, org_id FROM archived_tags WHERE active = 1
          </insert>
        </mapper>
        XML;
        $compiler = new MappingCompiler();
        foreach ([null, SqlDialect::PgSql, SqlDialect::Sqlite] as $dialect) {
            try {
                $compiler->compileXml($xml, dialect: $dialect);
                self::fail('The extra rows do not bind the declared tenant');
            } catch (MappingException $error) {
                self::assertSame('put', $error->statementId);
                self::assertStringContainsString('UNION', $error->description);
            }
        }
    }

    /** @dataProvider dialects */
    public function testDialectAppliesOnlyToTheAnnotatedInsert(string $alias, string $name, string $clause): void
    {
        $sql = 'INSERT INTO tags (org, id, a, b) VALUES (1, 2, 3, 4)';
        $compiled = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Example">
  <insert id="save" upsert="{$alias}" upsertConflict="org, id, ORG" upsertUpdate="a,b,A">{$sql};</insert>
  <insert id="plain">{$sql};</insert>
</mapper>
XML);
        $insert = $compiled->mapper->getStatement('save');
        self::assertSame($name, $insert->insert->upsert->dialect);
        self::assertSame(['org', 'id'], $insert->insert->upsert->conflictColumns);
        self::assertSame(['a', 'b'], $insert->insert->upsert->updateColumns);
        self::assertSame("{$sql};", $insert->sql);
        self::assertSame("{$sql} {$clause};", $compiled->dml('save')->sql->primary->sql);
        self::assertSame("{$sql};", $compiled->mapper->getStatement('plain')->sql);
        self::assertSame("{$sql};", $compiled->dml('plain')->sql->primary->sql);
        self::assertNull($compiled->mapper->getStatement('plain')->insert?->upsert);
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
        self::assertSame('INSERT INTO tags (id) VALUES (1) ON CONFLICT (id) DO NOTHING RETURNING id', $pg->statement('put')->sql->primary->sql);
        self::assertSame('INSERT INTO tags (id,org) VALUES (1,2) ON DUPLICATE KEY UPDATE id = id;', $my->statement('put')->sql->primary->sql);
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
        $compiled = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Example">
  <insert id="put" upsert="{$dialect}" upsertConflict="id">
    INSERT INTO tags (id) VALUES (1); {$comment}
  </insert>
</mapper>
XML);
        $sql = $compiled->dml('put')->sql->primary->sql;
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
            $plan = $compiled->statement($id)->sql;
            self::assertSame([], $plan->alternatives);
            self::assertSame(['id' => 'id'], $plan->primary->bindings);
            self::assertStringNotContainsString('hidden', $plan->primary->sql);
        }
        self::assertStringEndsWith('DO NOTHING RETURNING id', $compiled->statement('writePg')->sql->primary->sql);
        self::assertStringEndsWith('ON DUPLICATE KEY UPDATE id = id', $compiled->statement('writeMy')->sql->primary->sql);
    }

    public function testExplicitReturningFollowsTheGeneratedConflictClause(): void
    {
        $compiled = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example">
  <insert id="put" upsert="pg" upsertConflict="id">
    INSERT INTO tags (id) VALUES (1) RETURNING id;
  </insert>
</mapper>
XML);
        self::assertSame('INSERT INTO tags (id) VALUES (1) RETURNING id;', $compiled->mapper->getStatement('put')->sql);
        self::assertSame('INSERT INTO tags (id) VALUES (1) ON CONFLICT (id) DO NOTHING RETURNING id;', $compiled->dml('put')->sql->primary->sql);
    }

    public static function invalidDirectives(): iterable
    {
        yield ['upsert="unknown"', '', 'Unsupported upsert dialect'];
        yield ['upsert="pg"', '', 'upsertConflict requires'];
        yield ['upsertUpdate=""', '', 'require upsert'];
        yield ['upsert="pg" upsertConflict="id" upsertUpdate="a-b"', '', 'Invalid identifier'];
        yield ['upsert="mysql" upsertConflict="id" returning="id"', '', 'returning with upsert'];
        yield ['upsert="pg" upsertConflict="id" keyProperty="id"', '', 'upsert is not compatible'];
        yield ['upsert="pg" upsertConflict="id" keyFromParam="id"', '', 'upsert is not compatible'];
        yield ['upsert="pg" upsertConflict="id"', '<selectKey>SELECT 1</selectKey>', 'upsert is not compatible'];
        yield ['upsert="pg" upsertConflict="id"', '<if test="id != null">X</if>', 'dynamic SQL'];
        yield ['upsert="mysql" upsertConflict="id"', 'ON DUPLICATE /* ignore */ KEY UPDATE id = id', 'already contains conflict clause'];
        yield ['upsert="pg" upsertConflict="id" returning="id"', 'RETURNING id', 'already contains RETURNING'];
        yield ['upsert="pg" upsertConflict="id"', 'RETURNING id RETURNING id', 'already contains RETURNING'];
        yield ['upsert="pg" upsertConflict="id"', '; SELECT 1', 'single statement'];
        yield ['upsert="pg" upsertConflict="id" textSubstitution="identifier"', 'RETURNING ${column}', 'text substitution'];
    }

    public function testACommentAloneCannotBecomeAnUpsert(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Empty SQL');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Example">
  <insert id="put" upsert="pg" upsertConflict="id">--nothing #{ignored}</insert>
</mapper>
XML);
    }

    public static function conflictUpdates(): iterable
    {
        yield 'directive' => ['upsert="pg" upsertConflict="id" upsertUpdate="note"', ''];
        yield 'explicit' => ['', 'ON /* comment */ CONFLICT (id) DO UPDATE SET note = EXCLUDED.note'];
    }

    /** @dataProvider conflictUpdates */
    public function testConflictUpdateCannotUseLastInsertIdEvenDuringPartialValidation(string $options, string $tail): void
    {
        $xml = <<<XML
<mapper namespace="Example" interface="Test\Unit\UpsertKey">
  <insert id="put" profile="archive" {$options}>
    INSERT INTO tags (id, note) VALUES (#{id}, #{note}) {$tail}
  </insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml, profile: 'archive');
        foreach ([
            static fn() => $compiler->validateXml($xml, profile: 'archive'),
            static fn() => $compiler->validateDraft($draft),
            static fn() => $compiler->compileDraft($draft),
        ] as $check) {
            try {
                $check();
                self::fail('An update cannot return the last inserted key.');
            } catch (MappingException $error) {
                self::assertStringContainsString('Specify returning', $error->description);
                self::assertSame('put', $error->statementId);
                self::assertSame('archive', $error->statementProfile);
                self::assertSame(2, $error->xmlLine);
            }
        }
        $withKey = str_replace('<insert ', '<insert returning="id" ', $xml);
        $put = $compiler->compileXml($withKey, profile: 'archive')->dml('put');
        self::assertStringEndsWith('DO UPDATE SET note = EXCLUDED.note RETURNING id', $put->sql->primary->sql);
    }

    public function testIgnoringAConflictDoesNotRequireReturning(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example" interface="Test\Unit\UpsertKey">
  <insert id="put" upsert="pg" upsertConflict="id">
    INSERT INTO tags (id, note) VALUES (#{id}, #{note})
  </insert>
</mapper>
XML);
        self::assertStringEndsWith('ON CONFLICT (id) DO NOTHING', $mapping->dml('put')->sql->primary->sql);
    }

    public function testDuplicateKeyUpdateCannotPromiseTheAffectedKey(): void
    {
        foreach (['note', ''] as $updates) {
            $xml = <<<XML
<mapper namespace="Example" interface="Test\Unit\UpsertKey">
  <insert id="put" upsert="mysql" upsertConflict="id" upsertUpdate="{$updates}">
    INSERT INTO tags (id, note) VALUES (#{id}, #{note})
  </insert>
</mapper>
XML;
            try {
                (new MappingCompiler())->validateXml($xml);
                self::fail('lastInsertId may be 0 even when the conflicting ID is non-zero');
            } catch (MappingException $error) {
                self::assertSame('put', $error->statementId);
                self::assertStringContainsString('lastInsertId', $error->description);
            }
        }
    }

    /** @dataProvider invalidDirectives */
    public function testInvalidDirectiveFailsDuringCompilation(string $options, string $tail, string $reason): void
    {
        $xml = <<<XML
<mapper namespace="Example">
  <insert id="put" profile="archive" {$options}>INSERT INTO tags (id) VALUES (#{id}) {$tail}</insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        foreach (['validateXml', 'compileXml'] as $method) {
            try {
                $compiler->$method($xml, profile: 'archive');
                self::fail("{$method} accepted an invalid UPSERT");
            } catch (MappingException $error) {
                self::assertStringContainsString($reason, $error->description);
                self::assertSame('put', $error->statementId);
                self::assertSame('archive', $error->statementProfile);
                self::assertSame(2, $error->xmlLine);
            }
        }
    }

    public function testAutoPlansArrayIndexesAndBracketedNamesFromTheSameTemplate(): void
    {
        $xml = <<<'XML'
<mapper namespace="Example">
  <insert id="put" upsert="pg" upsertConflict="id">
    INSERT INTO tags (id, note) VALUES (#{id}, (ARRAY[#{data.first}, #{other}])[#{idx}]) RETURNING id; --end #{ignored}
  </insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $plan = $compiler->compileXml($xml)->dml('put')->sql;
        self::assertSame(['sqlite'], array_keys($plan->alternatives));
        $pg = $plan->forDialect(SqlDialect::PgSql);
        $sqlite = $plan->forDialect(SqlDialect::Sqlite);
        self::assertSame(
            'INSERT INTO tags (id, note) VALUES (:id, (ARRAY[:data__first, :other])[:idx]) ON CONFLICT (id) DO NOTHING RETURNING id;',
            $pg->sql,
        );
        self::assertSame(['id' => 'id', 'data__first' => 'data.first', 'other' => 'other', 'idx' => 'idx'], $pg->bindings);
        self::assertSame(
            'INSERT INTO tags (id, note) VALUES (:id, (ARRAY[#{data.first}, #{other}])[#{idx}]) ON CONFLICT (id) DO NOTHING RETURNING id;',
            $sqlite->sql,
        );
        self::assertSame(['id' => 'id'], $sqlite->bindings);
        foreach ([SqlDialect::PgSql, SqlDialect::Sqlite] as $dialect) {
            $fixed = $compiler->compileXml($xml, dialect: $dialect)->dml('put')->sql;
            self::assertSame([], $fixed->alternatives);
            self::assertEquals($fixed->primary, $plan->forDialect($dialect));
        }
    }

    public function testDirectiveChoosesEscapingBeforeParameterCollection(): void
    {
        $xml = <<<'XML'
<mapper namespace="Example">
  <sql id="values">VALUES ('it\'s #{ignored}', #{id})</sql>
  <insert id="store" upsert="mysql" upsertConflict="id">
    INSERT INTO tags (label, id) <include refid="values"/>; # #{unused} ON DUPLICATE KEY UPDATE
  </insert>
  <insert id="store" profile="pg" upsert="pg" upsertConflict="id">
    INSERT INTO tags (label, id) VALUES ('C:\', #{id})
  </insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        foreach (SqlDialect::cases() as $dialect) {
            $mysql = $dialect === SqlDialect::MySql || $dialect === SqlDialect::MariaDb;
            $profile = $mysql ? null : 'pg';
            $auto = $compiler->compileXml($xml, profile: $profile);
            $fixed = $compiler->compileXml($xml, profile: $profile, dialect: $dialect);
            $plan = $auto->dml('store')->sql;
            self::assertSame([], $plan->alternatives);
            self::assertEquals($fixed->dml('store')->sql, $plan);
            self::assertSame(['id'], $auto->mapper->getStatement('store')->getParamOrder());
            self::assertSame(['id' => 'id'], $plan->primary->bindings);
            self::assertSame($mysql
                ? "INSERT INTO tags (label, id) VALUES ('it\\'s #{ignored}', :id) ON DUPLICATE KEY UPDATE id = id;"
                : "INSERT INTO tags (label, id) VALUES ('C:\\', :id) ON CONFLICT (id) DO NOTHING",
                $plan->primary->sql,
            );
        }
    }
}
