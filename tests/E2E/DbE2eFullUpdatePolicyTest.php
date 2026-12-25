<?php
declare(strict_types=1);

namespace Test\E2E\FullUpdatePolicy;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Mapper\SessionContext;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\FullUpdatePredicate;
use Test\Support\GeneratedClasses;
use Test\Support\ServerDatabase;

final class Document
{
    public int $id = 1;
    public string $title = 'edited';
    public array $ids = [1, 2];
    public int $org = 7;
    public int $creator = 11;
    public int $editor = 12;
}

interface Writer
{
    public function save(Document $doc, array $ids, int $tenant, int $actor): void;
}

/** @group security */
final class DbE2eFullUpdatePolicyTest extends TestCase
{
    public static function engines(): iterable
    {
        foreach (['pgsql', 'mysql'] as $driver) {
            yield "{$driver} auto" => [$driver, false];
            yield "{$driver} fixed" => [$driver, true];
        }
    }

    /** @dataProvider engines */
    public function testIdentifierMatchesTheLiteralWhere(string $driver, bool $fixed): void
    {
        FullUpdatePredicate::check(ServerDatabase::registry($driver), $fixed, list: false);
    }

    /** @dataProvider engines */
    public function testWhereInTheLoopOpeningMatchesTheLiteralWhere(string $driver, bool $fixed): void
    {
        FullUpdatePredicate::check(ServerDatabase::registry($driver), $fixed, list: true);
    }

    /** @dataProvider engines */
    public function testOnlyTheScopedRowGetsTheNewTitleAndEditor(string $driver, bool $fixed): void
    {
        $writes = [];
        $clients = ServerDatabase::registry($driver, static function ($kind, $sql, $params) use (&$writes): void {
            if ($kind === 'update' && str_starts_with($sql, 'UPDATE')) {
                $writes[] = [$sql, $params];
            }
        });
        $db = $clients->get('default');
        $db->update('CREATE TEMPORARY TABLE docs (id INT, title TEXT, org INT, created_by INT, updated_by INT, PRIMARY KEY (org, id))');
        $db->insert("INSERT INTO docs VALUES (1, 'first', 7, 11, 12), (1, 'other', 8, 21, 22)");
        $dialect = $fixed ? $db->providerCapabilities()->dialect : null;
        $prefix = $driver . ($fixed ? 'Fixed' : 'Auto');
        $assignment = match ($dialect) {
            SqlDialect::MySql, SqlDialect::MariaDb => 'd.`title` = #{doc.title} /* org */ # created_by = 1',
            SqlDialect::PgSql => '"title" = COALESCE(#{doc.title}, $$WHERE created_by = 1$$) FROM (SELECT 1 AS k) AS x',
            default => "title = COALESCE(#{doc.title}, 'WHERE created_by = 1') /* org */",
        };
        $xml = <<<XML
            <mapper namespace="Test\\E2E\\FullUpdatePolicy" classPrefix="{$prefix}" interface="Test\\E2E\\FullUpdatePolicy\\Writer"
                    tenantColumn="d.org" tenantParam="tenant" auditActorParam="actor"
                    auditCreatedByColumn="created_by" auditUpdatedByColumn="updated_by">
              <resultMap id="Doc" type="Test\\E2E\\FullUpdatePolicy\\Document" update="save">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="ids" column="ids"/>
                <result property="org" column="org"/>
                <result property="creator" column="created_by"/>
                <result property="editor" column="updated_by"/>
              </resultMap>
              <update id="save">
                UPDATE docs AS d SET {$assignment}
                <choose>
                  <when test="ids">WHERE d.id IN (<foreach collection="ids" item="key" separator=",">#{key}</foreach>)</when>
                  <otherwise>WHERE d.id = #{doc.id}</otherwise>
                </choose>
              </update>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext(tenant: 7, actor: 13));
        $doc = new Document();
        $mapper->updateGraph($doc);
        self::assertSame([7, 11, 13], [$doc->org, $doc->creator, $doc->editor]);
        self::assertCount(1, $writes);
        self::assertStringContainsString('updated_by = :actor', $writes[0][0]);
        self::assertStringContainsString('AND d.org = :tenant', $writes[0][0]);
        self::assertSame(['edited', 1, 2, 13, 7], array_values($writes[0][1]));
        self::assertSame([
            ['id' => 1, 'title' => 'edited', 'org' => 7, 'created_by' => 11, 'updated_by' => 13],
            ['id' => 1, 'title' => 'other', 'org' => 8, 'created_by' => 21, 'updated_by' => 22],
        ], $db->select('SELECT * FROM docs ORDER BY org'));
    }
}
