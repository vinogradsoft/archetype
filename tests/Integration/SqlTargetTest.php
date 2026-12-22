<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Sql\SqlDialect;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

#[Mapper(namespace: 'Test\Generated\AnnotatedTarget')]
interface AnnotatedTarget
{
    #[Select('SELECT 5 --2 + #{n}', resultType: 'array')]
    public function read(int $n): array;
}

#[Mapper(namespace: 'Test\Generated\AttributeQuotes')]
interface AttributeQuotes
{
    #[Select(<<<'SQL'
SELECT 'C:\' AS path <if test="include">, #{id} AS n</if>
SQL, resultType: 'array')]
    public function quoted(bool $include, int $id): array;
}

interface LocalTagWrites
{
    public function save(int $id, string $title): array;
}

#[Mapper(namespace: 'Test\Generated\NestedAttribute')]
interface NestedRead
{
    #[Select('SELECT 5 /* a /* b */ #{ghost} */ + #{n}')]
    public function read(int $n): int;
}

final class SqlTargetTest extends TestCase
{
    public function testNestedBlockIsHiddenBeforeCheckingTheInterface(): void
    {
        $compiler = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="Test\Generated\NestedXml">
  <select id="read" resultType="int">SELECT 5 /* a /* b */ #{ghost} */ + #{n}</select>
</mapper>
XML;
        foreach ([
            $compiler->compileXml($xml, NestedRead::class, dialect: SqlDialect::PgSql),
            $compiler->compileAttributes(NestedRead::class, SqlDialect::PgSql),
            $compiler->compileXml('<mapper namespace="Test\Generated\NestedHybrid"/>', NestedRead::class,
                hybrid: new Mapper('Test\Generated\NestedHybrid'), dialect: SqlDialect::PgSql),
        ] as $mapping) {
            self::assertSame(['n'], $mapping->mapper->getStatement('read')->inputs->params);
            self::assertSame(['n' => 'n'], $mapping->statement('read')->sql->primary->bindings);
            self::assertSame([], $mapping->statement('read')->sql->alternatives);
        }
        try {
            $compiler->compileXml($xml, NestedRead::class);
            self::fail('Expected a dialect diagnostic');
        } catch (MappingException $error) {
            self::assertSame(2, $error->xmlLine);
            self::assertSame('read', $error->statementId);
            self::assertStringContainsString('--dialect pg', $error->getMessage());
            self::assertStringNotContainsString('ghost', $error->getMessage());
        }
    }

    public function testPostgresChecksAnUnfinishedBlockWithoutAnyPlaceholders(): void
    {
        $sql = 'SELECT 5 /* outer /* inner */';
        $xml = '<mapper namespace="Test\Nested"><select id="read" resultType="int">' . $sql . '</select></mapper>';
        $compiler = new MappingCompiler();
        foreach ([SqlDialect::MySql, SqlDialect::MariaDb, SqlDialect::Sqlite] as $dialect) {
            self::assertSame($sql, $compiler->compileXml($xml, dialect: $dialect)->statement('read')->sql->primary->sql);
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unclosed SQL');
        $compiler->compileXml($xml, dialect: SqlDialect::PgSql);
    }

    public function testCommentDelimitersInLiteralsAndLineCommentsAreData(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Nested"><select id="read" resultType="array">
  SELECT '/* a /* b */', $tag$/* a /* b */$tag$, #{n} -- /* outer /* inner */ #{ghost}
</select></mapper>
XML;
        foreach ([null, SqlDialect::PgSql] as $target) {
            $source = $target === null ? str_replace('$tag$', "'", $xml) : $xml;
            $plan = (new MappingCompiler())->compileXml($source, dialect: $target)->statement('read')->sql;
            self::assertSame(['n' => 'n'], $plan->primary->bindings);
        }
    }

    public function testSeparateBlocksDoNotChangeTheSignatureOfADashExpression(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Adjacent">
  <select id="read" resultType="int">SELECT /* a */ 5 /* b */ --2 + #{n}</select>
  <select id="line" resultType="int">SELECT 5 --note /* ignored</select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::PgSql);
        self::assertSame(['n'], $mapping->mapper->getStatement('read')->inputs->params);
        self::assertSame([], $mapping->statement('read')->sql->primary->bindings);
        self::assertSame('SELECT 5', trim($mapping->statement('line')->sql->primary->sql));
    }

    public static function incompatibleStatements(): iterable
    {
        $pg = '<insert id="write" upsert="pg" upsertConflict="id">INSERT INTO t(id) VALUES(1)</insert>';
        $my = '<insert id="write" upsert="mysql" upsertConflict="id">INSERT INTO t(id) VALUES(1)</insert>';
        yield [SqlDialect::PgSql, $my, 'upsert="pg"'];
        yield [SqlDialect::Sqlite, $my, 'upsert="pg"'];
        yield [SqlDialect::MySql, $pg, 'upsert="mysql"'];
        yield [SqlDialect::MariaDb, $pg, 'upsert="mysql"'];
        yield [SqlDialect::MySql, '<insert id="write" returning="id">INSERT INTO t(id) VALUES(1)</insert>', 'RETURNING'];
        yield [SqlDialect::MySql, '<insert id="write">INSERT INTO t(id) VALUES(1) RETURNING id</insert>', 'RETURNING'];
        yield [SqlDialect::Sqlite, '<select id="write" resultType="array" lock="share">SELECT * FROM t</select>', 'row locks'];
        yield [SqlDialect::Sqlite, '<select id="write" resultType="array">SELECT * FROM t FOR UPDATE</select>', 'row locks'];
    }

    /** @dataProvider incompatibleStatements */
    public function testDialectErrorsKeepStatementIdentity(SqlDialect $dialect, string $body, string $cause): void
    {
        $xml = '<mapper namespace="Test\Example">' . $body . '</mapper>';
        $compiler = new MappingCompiler();
        $compiler->compileXml($xml);
        try {
            $compiler->compileXml($xml, dialect: $dialect);
            self::fail('Expected incompatible statement to fail');
        } catch (MappingException $error) {
            self::assertSame('write', $error->statementId);
            self::assertStringContainsString($dialect->value, $error->getMessage());
            self::assertStringContainsString($cause, $error->getMessage());
        }
    }

    public function testProfileSelectionPrecedesCompatibilityChecks(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\Profile">
  <insert id="put" upsert="pg" upsertConflict="id" returning="id">INSERT INTO t(id) VALUES(1)</insert>
  <insert id="put" profile="archive" upsert="mysql" upsertConflict="id">INSERT INTO t(id) VALUES(1)</insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $portable = $compiler->compileXml($xml, dialect: SqlDialect::Sqlite);
        self::assertStringContainsString('ON CONFLICT (id) DO NOTHING RETURNING id', $portable->statement('put')->sql->primary->sql);
        $archive = $compiler->compileXml($xml, profile: 'archive', dialect: SqlDialect::MariaDb);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $archive->statement('put')->sql->primary->sql);
        $this->expectExceptionMessage('upsert="mysql"');
        $compiler->compileXml($xml, dialect: SqlDialect::MySql);
    }

    public function testPortableQueryAndQuotedKeywordsAreUnaffected(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\Portable">
  <select id="read" resultType="array">SELECT 'FOR UPDATE' AS label WHERE #{n} = 1</select>
  <insert id="put">INSERT INTO t(s) VALUES('RETURNING') /* RETURNING id */</insert>
</mapper>
XML;
        $generator = new StubGenerator();
        $compiler = new MappingCompiler();
        $expected = $generator->generate($compiler->compileXml($xml))->all();
        foreach (SqlDialect::cases() as $dialect) {
            self::assertSame($expected, $generator->generate($compiler->compileXml($xml, dialect: $dialect))->all());
        }
    }

    public function testAttributeAndHybridCompilationUseTheSameDialect(): void
    {
        $compiler = new MappingCompiler();
        $attribute = $compiler->compileAttributes(AnnotatedTarget::class, SqlDialect::PgSql);
        self::assertSame([], $attribute->statement('read')->sql->primary->bindings);
        self::assertSame([], $attribute->statement('read')->sql->alternatives);
        $hybrid = $compiler->compileXml(
            '<mapper namespace="Test\Generated\AnnotatedTarget"/>',
            interface: AnnotatedTarget::class,
            hybrid: new Mapper('Test\Generated\AnnotatedTarget'),
            dialect: SqlDialect::MySql,
        );
        self::assertSame(['n' => 'n'], $hybrid->statement('read')->sql->primary->bindings);
        self::assertSame([], $hybrid->statement('read')->sql->alternatives);
    }

    public function testSqliteExecutesTheConflictClauseAndReturnsTheUpdatedRow(): void
    {
        $sql = <<<'XML'
<mapper namespace="Test\Generated\LocalTags" interface="Test\Integration\LocalTagWrites">
  <insert id="save" upsert="pg" upsertConflict="id" upsertUpdate="title" returning="*">
    INSERT INTO tags(id, title) VALUES(#{id}, #{title})
  </insert>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($sql, dialect: SqlDialect::Sqlite);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $registry->get('default')->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, title TEXT)');
        $access = new \Test\Generated\LocalTags\LocalTagsDataAccess($registry);
        $access->save(1, 'first');
        self::assertSame([['id' => 1, 'title' => 'edit']], $access->save(1, 'edit')['rows']);
    }

    public function testDiagnosticsRejectsLiveDriverMismatchBeforePreparingSql(): void
    {
        $compiler = new MappingCompiler();
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $matching = $compiler->compileAttributes(AnnotatedTarget::class, SqlDialect::Sqlite);
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$matching], $registry));
        $wrong = $compiler->compileAttributes(AnnotatedTarget::class, SqlDialect::MySql);
        $errors = SqlDiagnostics::validate([$wrong], $registry, strict: true);
        self::assertTrue($errors['stopped']);
        self::assertStringContainsString("Expected dialect 'mysql' for client 'default', found 'sqlite'", $errors['errors'][0]);
    }

    public function testOfflineDiagnosticsAndCodegenRejectTheSameIncompatibleDirective(): void
    {
        $xml = __DIR__ . '/../fixtures/xml/e2e/e2e-pessimistic-lock.xml';
        $report = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$xml], noSql: true, strict: true, dialect: 'sqlite'));
        self::assertSame('sqlite', $report->toReportArray()['dialect']);
        self::assertTrue($report->strictStopped);
        self::assertStringContainsString('e2e-pessimistic-lock.xml', $report->parseErrors[0]);
        self::assertStringContainsString('row locks', $report->parseErrors[0]);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage(substr($report->parseErrors[0], strlen('[parse] ')));
        (new CodegenTool())->execute(new CodegenOptions([$xml], dryRun: true, dialect: 'sqlite'));
    }

    public function testInvalidDialectDoesNotSilentlySelectAuto(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage("Invalid --dialect 'myslq'");
        (new CodegenTool())->execute(new CodegenOptions([__DIR__], dryRun: true, dialect: 'myslq'));
    }

    public function testOnlyRealParametersAreCollectedForTheSelectedSyntax(): void
    {
        $standard = <<<'SQL'
SELECT 'C:\' AS path, 'hi '' #{hidden}' AS s, #{user.id}, #{user.id}
SQL;
        $pg = <<<'SQL'
SELECT E'it\'s #{hidden}', 'C:\' AS path, $tag$'#{hidden}'$tag$ AS s, #{user.id}, #{user.id}
SQL;
        $mysql = <<<'SQL'
SELECT 'it\'s #{hidden}   still' AS path, 'hi '' #{hidden}' AS s, #{user.id}, #{user.id} # #{ignored}
SQL;
        $compiler = new MappingCompiler();
        foreach (SqlDialect::cases() as $target) {
            $sql = match ($target) {
                SqlDialect::Sqlite => $standard,
                SqlDialect::PgSql => $pg,
                default => $mysql,
            };
            $mapping = $compiler->compileXml('<mapper namespace="Test\Quote">'
                . '<select id="read" resultType="array">' . $sql . '</select></mapper>', dialect: $target);
            $plan = $mapping->statement('read')->sql;
            self::assertSame([], $plan->alternatives);
            self::assertSame(['user.id' => 'user__id'], $plan->keys);
            self::assertSame(['user__id' => 'user.id'], $plan->primary->bindings);
            self::assertSame(str_replace(['#{user.id}', ' # #{ignored}'], [':user__id', ''], $sql), trim($plan->primary->sql));
        }
    }

    public function testAmbiguousBackslashWithoutTargetRequiresAnExplicitChoice(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Quote">
  <select id="read" resultType="array">SELECT 'C:\' AS path, #{id}</select>
</mapper>
XML;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('--dialect');
        (new MappingCompiler())->compileXml($xml);
    }

    public function testMysqlCannotSilentlyDropAnInputBehindAnUnclosedString(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Quote">
  <select id="read" resultType="array">SELECT 'C:\' AS path, #{id}</select>
</mapper>
XML;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unclosed SQL quote');
        (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::MySql);
    }

    public function testAttributeDynamicTagAfterAClosingBackslashUsesTheSelectedTarget(): void
    {
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileAttributes(AttributeQuotes::class, SqlDialect::Sqlite);
        $hybrid = $compiler->compileXml(
            '<mapper namespace="Test\Generated\AttributeQuotes"/>',
            interface: AttributeQuotes::class,
            hybrid: new Mapper('Test\Generated\AttributeQuotes'),
            dialect: SqlDialect::Sqlite,
        );
        self::assertEquals($mapping->statements, $hybrid->statements);
        self::assertNotNull($mapping->statement('quoted')->sql->primary->nodes);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = \Test\Generated\AttributeQuotes\AttributeQuotesRegistry::create($clients, new SessionContext());
        self::assertSame(['path' => 'C:\\'], $mapper->quoted(false, 7)[0]);
        self::assertSame(7, (int)$mapper->quoted(true, 7)[0]['n']);
    }

    public static function rawPlaceholdersBeforeClauses(): iterable
    {
        yield 'lock' => ['lock="update"', 'FOR UPDATE', 'already contains a row lock'];
        yield 'filter' => ['globalFilter="visible = 1"', 'UNION SELECT 2', 'UNION'];
    }

    /** @dataProvider rawPlaceholdersBeforeClauses */
    public function testMysqlValidationSeesClausesAfterAPlaceholder(string $option, string $tail, string $error): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($error);
        (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Sql">
  <select id="read" resultType="array" {$option}>SELECT 'it\\'s fine', #{id} FROM items {$tail}</select>
</mapper>
XML, dialect: SqlDialect::MySql);
    }
}
