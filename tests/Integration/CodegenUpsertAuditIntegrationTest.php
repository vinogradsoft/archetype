<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\AuditUpsert;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @group security */
final class CodegenUpsertAuditIntegrationTest extends TestCase
{
    public function testHybridGraphInsertRejectsCreationColumns(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("auditCreatedAtColumn 'created_at' from upsertUpdate in 'put'");
        AuditUpsert::registry('Invalid', 'pg', SqlDialect::Sqlite, 'title,updated_by,created_at');
    }

    public function testDirectAndGraphWritesPreserveCreationAndInvalidateTheStoredNote(): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        AuditUpsert::check($clients);
    }

    public function testNamesAloneDoNotProtectOrdinaryColumns(): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE notes (id INT PRIMARY KEY, created_by INT, created_at TEXT)');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\OrdinaryNotes">
              <insert id="put" upsert="pg" upsertConflict="id" upsertUpdate="created_by,created_at">
                INSERT INTO notes (id, created_by, created_at) VALUES (#{id}, #{author}, #{time})
              </insert>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        $mapper->put(7, 20, 'first');
        $mapper->put(7, 21, 'second');
        self::assertSame([['id' => 7, 'created_by' => 21, 'created_at' => 'second']], $db->select('SELECT * FROM notes'));
    }
}
