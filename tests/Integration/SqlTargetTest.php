<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

#[Mapper(namespace: 'Test\Generated\AnnotatedTarget')]
interface AnnotatedTarget
{
    #[Select('SELECT 5 --2 + #{n}', resultType: 'array')]
    public function read(int $n): array;
}

interface LocalTagWrites
{
    public function save(int $id, string $title): array;
}

final class SqlTargetTest extends TestCase
{
    public static function incompatibleStatements(): iterable
    {
        $pg = '<insert id="write" upsert="pg" upsertConflict="id">INSERT INTO t(id) VALUES(1)</insert>';
        $my = '<insert id="write" upsert="mysql" upsertConflict="id">INSERT INTO t(id) VALUES(1)</insert>';
        yield [SqlTarget::PgSql, $my, 'upsert="pg"'];
        yield [SqlTarget::Sqlite, $my, 'upsert="pg"'];
        yield [SqlTarget::MySql, $pg, 'upsert="mysql"'];
        yield [SqlTarget::MariaDb, $pg, 'upsert="mysql"'];
        yield [SqlTarget::MySql, '<insert id="write" returning="id">INSERT INTO t(id) VALUES(1)</insert>', 'RETURNING'];
        yield [SqlTarget::MySql, '<insert id="write">INSERT INTO t(id) VALUES(1) RETURNING id</insert>', 'RETURNING'];
        yield [SqlTarget::Sqlite, '<select id="write" resultType="array" lock="share">SELECT * FROM t</select>', 'row locks'];
        yield [SqlTarget::Sqlite, '<select id="write" resultType="array">SELECT * FROM t FOR UPDATE</select>', 'row locks'];
    }

    /** @dataProvider incompatibleStatements */
    public function testDialectErrorsKeepStatementIdentity(SqlTarget $dialect, string $body, string $cause): void
    {
        $xml = '<mapper namespace="Test\Example">' . $body . '</mapper>';
        $compiler = new MappingCompiler();
        $compiler->compileXml($xml);
        try {
            $compiler->compileXml($xml, dialect: $dialect);
            self::fail('Expected incompatible statement to fail');
        } catch (MapperParseException $error) {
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
        $portable = $compiler->compileXml($xml, dialect: SqlTarget::Sqlite);
        self::assertStringContainsString('ON CONFLICT (id) DO NOTHING RETURNING id', $portable->sql['put']->standard->sql);
        $archive = $compiler->compileXml($xml, profile: 'archive', dialect: SqlTarget::MariaDb);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $archive->sql['put']->standard->sql);
        $this->expectExceptionMessage('upsert="mysql"');
        $compiler->compileXml($xml, dialect: SqlTarget::MySql);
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
        $expected = $generator->generate($compiler->compileXml($xml));
        foreach (SqlTarget::cases() as $dialect) {
            self::assertSame($expected, $generator->generate($compiler->compileXml($xml, dialect: $dialect)));
        }
    }

    public function testAttributeAndHybridCompilationUseTheSameDialect(): void
    {
        $compiler = new MappingCompiler();
        $attribute = $compiler->compileAttributes(AnnotatedTarget::class, SqlTarget::PgSql);
        self::assertSame([], $attribute->sql['read']->standard->bindings);
        self::assertNull($attribute->sql['read']->mysql);
        $hybrid = $compiler->compileXml(
            '<mapper namespace="Test\Generated\AnnotatedTarget"/>',
            interface: AnnotatedTarget::class,
            hybrid: new Mapper('Test\Generated\AnnotatedTarget'),
            dialect: SqlTarget::MySql,
        );
        self::assertSame(['n' => 'n'], $hybrid->sql['read']->standard->bindings);
        self::assertNull($hybrid->sql['read']->mysql);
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
        $mapping = (new MappingCompiler())->compileXml($sql, dialect: SqlTarget::Sqlite);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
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
        $matching = $compiler->compileAttributes(AnnotatedTarget::class, SqlTarget::Sqlite);
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$matching], $registry));
        $wrong = $compiler->compileAttributes(AnnotatedTarget::class, SqlTarget::MySql);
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
}
