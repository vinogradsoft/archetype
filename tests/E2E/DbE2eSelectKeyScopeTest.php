<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ServerDatabase;

/** @group security */
final class DbE2eSelectKeyScopeTest extends TestCase
{
    public static function engines(): iterable
    {
        foreach (['Auto' => false, 'Fixed' => true] as $name => $fixed) {
            yield "pgsql lastval {$name}" => ['pgsql', 'lastval()', 'PgLast' . $name, $fixed];
            yield "pgsql currval {$name}" => ['pgsql', "currval('scoped_keys_id_seq')", 'PgSequence' . $name, $fixed];
            yield "mysql {$name}" => ['mysql', 'LAST_INSERT_ID()', 'MySql' . $name, $fixed];
        }
    }

    /** @dataProvider engines */
    public function testTableAndConnectionKeysUseTheWritingSession(
        string $driver, string $function, string $name, bool $fixed,
    ): void
    {
        $calls = [];
        $clients = ServerDatabase::registry($driver, static function ($kind, $sql, $params) use (&$calls): void {
            $calls[] = [$kind, $sql, $params];
        });
        $db = $clients->get('default');
        $postgres = $driver === 'pgsql';
        $id = $postgres ? 'SERIAL' : 'INT AUTO_INCREMENT';
        $db->update("CREATE TEMPORARY TABLE scoped_keys (id {$id} PRIMARY KEY, code VARCHAR(32),"
            . ' org_id INT, enabled INT DEFAULT 1, deleted_at INT)');
        $db->insert("INSERT INTO scoped_keys (code, org_id, enabled, deleted_at) VALUES"
            . " ('same', 8, 1, NULL), ('same', 7, 0, NULL), ('same', 7, 1, 10)");
        $target = $fixed ? $db->providerCapabilities()->dialect : null;
        $prefix = 'ScopedKey' . $name;
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\\Generated\\{$prefix}" tenantColumn="org_id" tenantParam="tenant"
                    globalFilter="enabled = #{visible}" softDeleteColumn="deleted_at">
              <insert id="byCode">
                INSERT INTO scoped_keys (code) VALUES (#{code})
                <selectKey resultType="int">
                  SELECT id FROM scoped_keys WHERE code = #{code} OR code IS NULL ORDER BY id LIMIT 1
                </selectKey>
              </insert>
              <insert id="byFunction">
                INSERT INTO scoped_keys (code) VALUES (#{code})
                <selectKey resultType="int">SELECT {$function}</selectKey>
              </insert>
            </mapper>
            XML, dialect: $target);
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$mapping], $clients, true));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        $calls = [];
        self::assertSame(4, $mapper->byCode('same', 7, 1));
        self::assertSame(5, $mapper->byFunction('other', 7));
        $insert = 'INSERT INTO scoped_keys (code, org_id) VALUES (:code, :tenant)';
        self::assertSame([
            ['insert', $insert, ['code' => 'same', 'tenant' => 7]],
            ['select', 'SELECT id FROM scoped_keys WHERE (code = :code OR code IS NULL)'
                . ' AND org_id = :tenant AND enabled = :visible AND deleted_at IS NULL ORDER BY id LIMIT 1',
                ['code' => 'same', 'visible' => 1, 'tenant' => 7]],
            ['insert', $insert, ['code' => 'other', 'tenant' => 7]],
            ['select', "SELECT {$function}", null],
        ], $calls);
        self::assertSame([['id' => 4, 'org_id' => 7], ['id' => 5, 'org_id' => 7]],
            $db->select('SELECT id, org_id FROM scoped_keys WHERE id > 3 ORDER BY id'));
    }
}
