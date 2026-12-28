<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

/** @group security */
final class CodegenUpsertAuditTest extends TestCase
{
    public static function creationColumns(): iterable
    {
        $creator = 'auditCreatedByColumn="notes.author_id" auditActorParam="actor"';
        $time = 'auditCreatedAtColumn="notes.posted_at"';
        foreach ([
            'pg' => [null, SqlDialect::PgSql, SqlDialect::Sqlite],
            'mysql' => [null, SqlDialect::MySql, SqlDialect::MariaDb],
        ] as $family => $targets) {
            foreach ($targets as $target) {
                $name = $family . ' ' . ($target?->value ?? 'auto');
                yield "$name creator" => [
                    $family, $target, $creator, 'title,AUTHOR_id', "auditCreatedByColumn 'author_id'",
                ];
                yield "$name time without actor" => [
                    $family, $target, $time, 'POSTED_AT,title', "auditCreatedAtColumn 'posted_at'",
                ];
                yield "$name both" => [
                    $family, $target, "$creator $time", 'title,posted_at,author_id',
                    "auditCreatedByColumn 'author_id' and auditCreatedAtColumn 'posted_at'",
                ];
            }
        }
    }

    /** @dataProvider creationColumns */
    public function testSelectedProfileRejectsCreationColumnsBeforePlanning(
        string $family, ?SqlDialect $target, string $policy, string $updates, string $forbidden,
    ): void {
        $xml = <<<XML
            <mapper namespace="App\Notes" {$policy}>
              <insert id="put" upsert="{$family}" upsertConflict="id" upsertUpdate="title">
                INSERT INTO notes (id, title) VALUES (#{id}, #{title})
              </insert>
              <insert id="put" profile="archive" upsert="{$family}" upsertConflict="id" upsertUpdate="{$updates}">
                INSERT INTO notes (id, title) VALUES (#{id}, #{title})
              </insert>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $normal = $compiler->compileXml($xml, dialect: $target);
        self::assertSame(['title'], $normal->mapper->getStatement('put')->insert->upsert->updateColumns);

        $draft = (new MapperXmlParser())->parseDraft($xml, profile: 'archive', dialect: $target);
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("{$method} accepted a creation column in upsertUpdate");
            } catch (MappingException $error) {
                self::assertSame('put', $error->statementId);
                self::assertSame('archive', $error->statementProfile);
                self::assertSame(5, $error->xmlLine);
                self::assertSame("Remove {$forbidden} from upsertUpdate in 'put' (profile 'archive')", $error->description);
            }
        }
    }

    public function testCreationColumnsCanStillIdentifyAConflictWithoutCopyingProposedValues(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Notes" auditCreatedByColumn="creator" auditActorParam="actor" auditCreatedAtColumn="posted_at">
              <insert id="keep" upsert="pg" upsertConflict="creator,posted_at">
                INSERT INTO notes (title) VALUES (#{title})
              </insert>
              <insert id="keepMy" upsert="mysql" upsertConflict="creator,posted_at" upsertUpdate="">
                INSERT INTO notes (title) VALUES (#{title})
              </insert>
            </mapper>
            XML);
        self::assertStringEndsWith('ON CONFLICT (creator, posted_at) DO NOTHING', $mapping->dml('keep')->sql->primary->sql);
        self::assertStringEndsWith('ON DUPLICATE KEY UPDATE creator = creator', $mapping->dml('keepMy')->sql->primary->sql);
    }
}
