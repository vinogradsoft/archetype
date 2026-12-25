<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Allowlist\ExampleAllowlist\User;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

/** @group security */
final class DbE2eMaskedTargetsTest extends TestCase
{
    public static function engines(): iterable
    {
        foreach (['pgsql', 'mysql'] as $driver) {
            foreach (['auto' => false, 'fixed' => true] as $mode => $fixed) {
                yield "{$driver} {$mode} grouped" => [$driver, $fixed, false];
                yield "{$driver} {$mode} swapped" => [$driver, $fixed, true];
            }
        }
    }

    /** @dataProvider engines */
    public function testDetectedUpdateWritesOnlyTheMappedColumnsOfOneRow(string $driver, bool $fixed, bool $swapped): void
    {
        $calls = [];
        $clients = ServerDatabase::registry($driver, static function ($kind, $sql, $params) use (&$calls): void {
            if ($kind === 'update' && str_starts_with($sql, 'UPDATE')) {
                $calls[] = [$sql, $params];
            }
        });
        $db = $clients->get('default');
        $dialect = $fixed ? $db->providerCapabilities()->dialect : null;
        $column = match ($dialect) {
            SqlDialect::PgSql => '"DisplayName"',
            SqlDialect::MySql, SqlDialect::MariaDb => 'u.`DISPLAY_NAME`',
            default => 'display_name',
        };
        $name = $dialect === SqlDialect::PgSql ? 'DisplayName' : 'display_name';
        $ddl = $dialect === SqlDialect::PgSql ? $column : $name;
        $db->update("CREATE TEMPORARY TABLE masked_users (id INT PRIMARY KEY, {$ddl} TEXT, email TEXT, status TEXT)");
        $db->insert("INSERT INTO masked_users VALUES (1, 'old', 'a', 'initial'), (2, 'other', 'b', 'initial')");
        $prefix = 'Masked' . $driver . ($fixed ? 'Fixed' : 'Auto') . ($swapped ? 'Swapped' : 'Grouped');
        $assignment = $swapped ? ' = #{user.name}' : ' = COALESCE(#{user.name}, u.status), email = #{user.email}';
        $xml = str_replace(
            ['<mapper ', '<field property="name" column="name"', 'UPDATE users', 'name = #{user.name}', 'WHERE id'],
            [
                '<mapper classPrefix="' . $prefix . '" ', '<field property="name" column="' . $name . '"',
                'UPDATE masked_users AS u', $column . $assignment, 'WHERE u.id',
            ],
            file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-update-allowlist.xml')),
        );
        if ($swapped) {
            $xml = strtr($xml, ['fields.name' => 'fields.email', 'fields.email' => 'fields.name']);
        }
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml, dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $session = new SessionContext();
        $mapper = ($mapping->symbols->registry)::create($clients, $session);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $tx);
        $user = new User();
        $user->id = 1;
        $user->name = 'old';
        $user->email = 'a';
        $user->status = 'initial';
        $work->attach($user);
        $user->name = 'updated';
        $user->email = $swapped ? 'a' : 'new';
        $user->status = 'local';
        $tx->beginTransaction();
        $work->flush();
        $work->flush();
        $work->flush();
        $expected = $swapped ? ':user__name' : 'COALESCE(:user__name, u.status), email = :user__email';
        self::assertSame([[
            "UPDATE masked_users AS u SET {$column} = {$expected} WHERE u.id = :user__id",
            ['user__name' => 'updated'] + ($swapped ? [] : ['user__email' => 'new']) + ['user__id' => 1],
        ]], $calls);
        self::assertSame([
            ['id' => 1, $name => 'updated', 'email' => $swapped ? 'a' : 'new', 'status' => 'initial'],
            ['id' => 2, $name => 'other', 'email' => 'b', 'status' => 'initial'],
        ], $db->select('SELECT * FROM masked_users ORDER BY id'));
        self::assertSame(['name' => 'updated', 'email' => $swapped ? 'a' : 'new'], $session->snapshotMap->get(User::class, '1'));

        $user->email = 'only';
        $work->flush();
        $work->flush();
        self::assertCount(2, $calls);
        self::assertSame([
            'UPDATE masked_users AS u SET email = :user__email WHERE u.id = :user__id',
            ['user__email' => 'only', 'user__id' => 1],
        ], $calls[1]);
        self::assertSame(['name' => 'updated', 'email' => 'only'], $session->snapshotMap->get(User::class, '1'));
        if (!$swapped) {
            $user->email = 'merged';
            $work->markDirty($user);
            $user->name = 'both';
            $work->markDirty($user);
            $work->flush();
            $work->flush();
            self::assertCount(3, $calls);
            self::assertSame([$calls[0][0], ['user__name' => 'both', 'user__email' => 'merged', 'user__id' => 1]], $calls[2]);
            self::assertSame(['name' => 'both', 'email' => 'merged'], $session->snapshotMap->get(User::class, '1'));
        }
        $tx->rollBack();
        self::assertSame(['name' => 'old', 'email' => 'a'], $session->snapshotMap->get(User::class, '1'));
        self::assertSame([$name => 'old', 'email' => 'a'], $db->select("SELECT {$ddl}, email FROM masked_users WHERE id = 1")[0]);

        $before = count($calls);
        $work->markDirty($user, ['name']);
        $work->flush();
        self::assertCount($before + 1, $calls);
        self::assertSame($swapped ? $calls[1][0] : $calls[0][0], $calls[$before][0]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("column 'status' in fields." . ($swapped ? 'email' : 'name'));
        $compiler->compileXml(str_replace($column . $assignment, $column . $assignment . ', status = #{user.status}', $xml), dialect: $dialect);
    }
}
