<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\Assert;

final class AuditedNote
{
    public int $id;
    public string $title;
    public int $creator;
    public int $editor;
    public string $createdAt;
    public string $updatedAt;
}

interface AuditedNotes
{
    #[Select('SELECT * FROM audit_notes WHERE id = #{id}', lookup: 'primaryKey')]
    #[ResultMap('Note')]
    public function find(int $id): AuditedNote;

    public function put(AuditedNote $note, int $actor): bool;
}

/** Exercise the same XML insert as a direct method and a graph write on each provider. */
final class AuditUpsert
{
    public static function registry(string $prefix, string $family, ?SqlDialect $target, string $updates): string
    {
        $xml = <<<XML
            <mapper namespace="Test\Generated\AuditNotes" classPrefix="{$prefix}" auditActorParam="actor"
                    auditCreatedByColumn="audit_notes.created_by" auditUpdatedByColumn="audit_notes.updated_by"
                    auditCreatedAtColumn="audit_notes.created_at" auditUpdatedAtColumn="audit_notes.updated_at">
              <resultMap id="Note" type="Test\Support\AuditedNote" insert="put" cacheUsage="read_write">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="creator" column="created_by"/>
                <result property="editor" column="updated_by"/>
                <result property="createdAt" column="created_at"/>
                <result property="updatedAt" column="updated_at"/>
              </resultMap>
              <insert id="put" upsert="{$family}" upsertConflict="id" upsertUpdate="{$updates}">
                INSERT INTO audit_notes (id, title) VALUES (#{note.id}, #{note.title})
              </insert>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml(
            $xml, AuditedNotes::class, hybrid: new Mapper('Test\Generated\AuditNotes'), dialect: $target,
        );
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry;
    }

    public static function check(ClientRegistry $clients): void
    {
        $db = $clients->get('default');
        $target = $db->providerCapabilities()->dialect;
        $mysql = $target === SqlDialect::MySql || $target === SqlDialect::MariaDb;
        $db->update('CREATE TEMPORARY TABLE audit_notes (
            id INT PRIMARY KEY, title VARCHAR(32) NOT NULL, created_by INT NOT NULL, updated_by INT NOT NULL,
            created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL
        )');
        $sql = 'INSERT INTO audit_notes (id, title, created_at, updated_at, created_by, updated_by)'
            . ' VALUES (:note__id, :note__title, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :actor, :actor)'
            . ($mysql
                ? ' ON DUPLICATE KEY UPDATE title = VALUES(title), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
                : ' ON CONFLICT (id) DO UPDATE SET title = EXCLUDED.title, updated_by = EXCLUDED.updated_by, updated_at = EXCLUDED.updated_at');
        foreach (['Auto' => null, 'Fixed' => $target] as $mode => $dialect) {
            $registry = self::registry($target->name . $mode, $mysql ? 'mysql' : 'pg', $dialect, 'title,updated_by,updated_at');
            self::checkConflict($clients, $registry, $sql, graph: false);
            self::checkConflict($clients, $registry, $sql, graph: true);
        }
    }

    private static function checkConflict(ClientRegistry $clients, string $registry, string $sql, bool $graph): void
    {
        $db = $clients->get('default');
        $db->delete('DELETE FROM audit_notes');
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $session = new SessionContext(actor: 22);
        $mapper = $registry::create($clients, $session, $cache);
        $note = new AuditedNote();
        $note->id = 7;
        $note->title = 'first';
        Assert::assertTrue($mapper->put($note, 20));
        $row = $db->select('SELECT * FROM audit_notes')[0];
        Assert::assertSame(['first', 20, 20], [$row['title'], $row['created_by'], $row['updated_by']]);
        Assert::assertSame($row['created_at'], $row['updated_at']);

        // Distinguish both stored timestamps from the database clock even on a fast run.
        $db->update("UPDATE audit_notes SET created_at = '2001-02-03 04:05:06', updated_at = '2002-02-03 04:05:06'");
        $original = $mapper->find(7);
        Assert::assertSame($original, $session->identityMap->get(AuditedNote::class, '7'));
        Assert::assertSame('first', $session->snapshotMap->get(AuditedNote::class, '7')['title']);
        Assert::assertTrue($mapper->containsEntity(AuditedNote::class, 7));

        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $values) use (&$calls): void {
            $calls[] = [$kind, $sql, $values];
        });
        $note->title = 'changed';
        if ($graph) {
            $mapper->insertGraph($note);
        } else {
            Assert::assertTrue($mapper->put($note, 21));
        }
        $actor = $graph ? 22 : 21;
        Assert::assertSame([['insert', $sql, ['note__id' => 7, 'note__title' => 'changed', 'actor' => $actor]]], $calls);
        Assert::assertNull($session->identityMap->get(AuditedNote::class, '7'));
        Assert::assertNull($session->snapshotMap->get(AuditedNote::class, '7'));
        Assert::assertFalse($mapper->containsEntity(AuditedNote::class, 7));

        $stored = $mapper->find(7);
        Assert::assertNotSame($original, $stored);
        Assert::assertSame(['changed', 20, $actor], [$stored->title, $stored->creator, $stored->editor]);
        Assert::assertSame('2001-02-03 04:05:06', $stored->createdAt);
        Assert::assertNotSame('2002-02-03 04:05:06', $stored->updatedAt);
        Assert::assertSame($mapper->snapshotEntity($stored), $session->snapshotMap->get(AuditedNote::class, '7'));
        Assert::assertEquals($stored, $registry::create($clients, new SessionContext(), $cache)->find(7));
        Assert::assertSame(['insert', 'select'], array_column($calls, 0));
        $db->setLogger(null);
    }
}
