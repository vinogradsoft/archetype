<?php
declare(strict_types=1);

namespace Test\Integration\MaskedTargets;

use Archetype\Codegen\Allowlist\ExampleAllowlist\Repository;
use Archetype\Codegen\Allowlist\ExampleAllowlist\User;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

interface Directory extends Repository
{
    public function find(int $id): User;
}

interface Views extends Directory
{
    public function other(int $id): User;
}

interface Emails
{
    public function read(int $id): User;
}

interface Chain extends Repository
{
    public function contact(User $user, array $fields): void;
}

interface HybridDirectory
{
    #[Update('UPDATE users <set><if test="fields.name">name = #{user.name}, id = #{user.id}</if></set> WHERE id = #{user.id}')]
    public function updateUser(User $user, array $fields): void;
}

/** @group security */
final class CodegenMaskedTargetsTest extends TestCase
{
    private const string NAME = 'name = #{user.name}';
    private const string STATUS = 'status = #{user.status}';
    private const string EMAIL = 'email = #{user.email}';

    private static function mapping(string $assignment = self::NAME): string
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-update-allowlist.xml'));
        return str_replace(self::NAME, $assignment, $xml);
    }

    public static function excludedTargets(): iterable
    {
        foreach (['insert', 'never', 'omitted'] as $mode) {
            foreach ([
                'only' => self::STATUS,
                'first' => self::STATUS . ', ' . self::NAME,
                'last' => self::NAME . ', ' . self::STATUS,
                'literal' => "status = 'changed'",
            ] as $order => $set) {
                $field = '<field property="status" column="status" write="insert"/>';
                $replacement = $mode === 'omitted' ? '' : str_replace('insert', $mode, $field);
                yield "{$mode} {$order}" => [str_replace($field, $replacement, self::mapping($set)), 'status'];
            }
        }
        yield 'unmapped' => [self::mapping('other = #{user.name}'), 'other'];
        yield 'two guards' => [str_replace(self::EMAIL, self::STATUS, self::mapping(self::STATUS)), 'status'];
        yield 'identifier' => [self::mapping('id = #{user.id}'), 'id'];
        yield 'read alias is not a write column' => [
            str_replace('<field property="name" column="name"', '<field property="name" column="full_name"', self::mapping()),
            'name',
        ];
        yield 'tail' => [str_replace('WHERE id', ', status = 1 WHERE id', self::mapping()), 'status', false];
        yield 'tail before dynamic where' => [
            str_replace('WHERE id = #{user.id}', ', status = 1 <where>id = #{user.id}</where>', self::mapping()),
            'status', false,
        ];
    }

    /** @dataProvider excludedTargets */
    public function testEachTargetMustBeWritableInThisStatement(string $xml, string $column, bool $guarded = true): void
    {
        try {
            (new MappingCompiler())->compileXml($xml);
            self::fail("Compiled excluded SET column '{$column}'");
        } catch (MappingException $error) {
            self::assertSame('updateUser', $error->statementId);
            self::assertSame(substr_count($xml, "\n", 0, strpos($xml, '<update ')) + 1, $error->xmlLine);
            self::assertStringContainsString("update 'updateUser'", $error->description);
            self::assertStringContainsString("writeMap 'UserWrite'", $error->description);
            self::assertStringContainsString("column '{$column}'", $error->description);
            if ($guarded) {
                self::assertStringContainsString('fields.name', $error->description);
            }
        }
    }

    private static function withoutWriteMap(string $assignment): string
    {
        return str_replace(' writeMap="UserWrite" writeParam="user"', '', self::mapping($assignment));
    }

    public function testReadMapWithoutAWriteMapExcludesIdentifiersAndUnknownColumns(): void
    {
        $compiler = new MappingCompiler();
        foreach (['id', 'other'] as $column) {
            $draft = (new MapperXmlParser())->parseDraft(self::withoutWriteMap("{$column} = 1"));
            $compiler->validateDraft($draft);
            try {
                $compiler->compileDraft($draft);
                self::fail("Compiled excluded SET column '{$column}'");
            } catch (MappingException $error) {
                self::assertSame('updateUser', $error->statementId);
                self::assertStringContainsString("resultMap 'UserMap'", $error->description);
                self::assertStringContainsString("column '{$column}'", $error->description);
                self::assertStringContainsString('fields.name', $error->description);
            }
        }
    }

    public function testAnUnresolvedReadAliasRequiresPhysicalWriteColumns(): void
    {
        $xml = str_replace('column="name"', 'column="display_alias"', self::withoutWriteMap('full_name = #{user.name}'));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('writeMap');
        (new MappingCompiler())->compileXml($xml);
    }

    public function testAnAttributeUpdateUsesTheSameCheckWhenJoinedToAnXmlMap(): void
    {
        $xml = self::mapping();
        $xml = substr($xml, 0, strpos($xml, '<writeMap')) . '</mapper>';
        $compiler = new MappingCompiler();
        $hybrid = new Mapper('Archetype\Codegen\Allowlist\ExampleAllowlist');
        $draft = (new MapperXmlParser())->parseDraft($xml, HybridDirectory::class, true);
        (new AttributeParser())->collectInto($draft, HybridDirectory::class);
        $compiler->validateDraft($draft);
        foreach ([
            fn() => $compiler->compileXml($xml, HybridDirectory::class, hybrid: $hybrid),
            fn() => $compiler->compileDraft($draft),
        ] as $compile) {
            try {
                $compile();
                self::fail('The hybrid update was allowed to write the ID');
            } catch (MappingException $error) {
                self::assertSame('updateUser', $error->statementId);
                self::assertStringContainsString("column 'id' in fields.name", $error->description);
            }
        }
    }

    private static function aliased(string $read): string
    {
        return str_replace(
            [Repository::class, '<result property="name" column="name"', '</mapper>'],
            [Directory::class, '<result property="name" column="display_alias"', $read . '</mapper>'],
            self::withoutWriteMap('full_name = #{user.name}'),
        );
    }

    public function testAnAliasIsResolvedOnlyForAnUnambiguousReadOfThisTableAndClient(): void
    {
        $read = <<<'XML'
            <select id="find" resultMap="UserMap">
              SELECT u.id, u.full_name AS display_alias, u.status, u.email FROM users u WHERE u.id = #{id}
            </select>
            XML;
        $compiler = new MappingCompiler();
        $xml = self::aliased($read);
        $plan = $compiler->compileXml($xml);
        self::assertSame(['name' => true, 'email' => true], $plan->writes->operations['UserMap']->fields->allowlist);
        $upper = str_replace('u.full_name AS display_alias', 'u.FULL_NAME AS DISPLAY_ALIAS', $xml);
        $compiler->compileXml($upper, dialect: SqlDialect::PgSql);
        $compiler->compileXml(str_replace('UPDATE users', 'UPDATE USERS', $upper), dialect: SqlDialect::PgSql);
        $compiler->compileXml(str_replace('FROM users', 'FROM USERS', $xml), dialect: SqlDialect::Sqlite);
        $other = str_replace(['id="find"', 'u.full_name'], ['id="other"', 'u.nickname'], $read);
        $otherId = str_replace(['id="find"', 'SELECT u.id,'], ['id="other"', 'SELECT u.full_name AS id,'], $read);
        foreach ([
            'alias itself' => str_replace('full_name =', 'display_alias =', $xml),
            'other table' => str_replace('FROM users', 'FROM archive', $xml),
            'other client' => str_replace('id="find"', 'id="find" client="archive"', $xml),
            'conflict first' => str_replace(Directory::class, Views::class, self::aliased($other . $read)),
            'conflict last' => str_replace(Directory::class, Views::class, self::aliased($read . $other)),
            'two paths to the id' => str_replace('full_name', 'id', $xml),
            'also an id in one read' => str_replace(Directory::class, Views::class, self::aliased($read . $otherId)),
        ] as $case => $source) {
            try {
                $compiler->compileXml($source);
                self::fail("Accepted {$case}");
            } catch (MappingException $error) {
                self::assertSame('updateUser', $error->statementId, $case);
                self::assertStringContainsString('fields.name', $error->description, $case);
                self::assertStringContainsString('writeMap', $error->description, $case);
            }
        }
    }

    public static function uncertainTargets(): iterable
    {
        yield 'tuple' => [null, '(name, status) = (#{user.name}, #{user.status})'];
        yield 'unrelated qualifier' => [SqlDialect::MySql, 'other.name = #{user.name}'];
        yield 'possible composite' => [null, 'users.name = #{user.name}'];
        yield 'composite' => [SqlDialect::PgSql, 'users.name = #{user.name}'];
        yield 'qualified sqlite' => [SqlDialect::Sqlite, 'users.name = #{user.name}'];
    }

    /** @dataProvider uncertainTargets */
    public function testUnknownTargetsFailBeforeGeneration(?SqlDialect $dialect, string $assignment): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Cannot determine SET targets for update 'updateUser'");
        $this->expectExceptionMessageMatches('/fields\.name/');
        (new MappingCompiler())->compileXml(self::mapping($assignment), dialect: $dialect);
    }

    public function testTheVersionKeyStillRequiresAWritableTarget(): void
    {
        $write = <<<'XML'
            <writeMap id="Versions" type="Archetype\Codegen\User\ExampleOptimisticFields\User">
              <field property="name" column="name"/>
              <field property="version" column="revision" write="update"/>
            </writeMap>
            XML;
        $xml = str_replace(
            ['<update id="updateUser"', 'version = #{user.version}'],
            [$write . '<update id="updateUser" writeMap="Versions"', 'revision = #{user.version}'],
            file_get_contents(ProjectRoot::path('tests/fixtures/xml/examples/optimistic-lock-fields.xml')),
        );
        $compiler = new MappingCompiler();
        $fields = $compiler->compileXml($xml)->writes->operations['UserMap']->fields;
        self::assertSame('version', $fields->optimisticVersion);
        self::assertSame(['name' => true, 'version' => true], $fields->allowlist);
        foreach (['never', 'insert'] as $mode) {
            try {
                $compiler->compileXml(str_replace('write="update"', 'write="' . $mode . '"', $xml));
                self::fail("The version cannot override write={$mode}");
            } catch (MappingException $error) {
                self::assertStringContainsString("column 'revision' in fields.version", $error->description);
            }
        }
    }

    public function testPrefixedWriteColumnsFollowTheEmbeddedDeclaration(): void
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-embeddable.xml'));
        [$read, $write] = explode('<writeMap ', $xml);
        $write = str_replace('columnPrefix="price_"', 'columnPrefix="cost_" write="update"', $write);
        $xml = str_replace(
            ['<if test="fields.price_amount">price_amount = #{price_amount},</if>',
                '<if test="fields.price_currency">price_currency = #{price_currency},</if>', 'name = #{name}'],
            ['', '', 'name = #{name}, cost_amount = #{cost_amount}, cost_currency = #{cost_currency}'],
            $read . '<writeMap ' . $write,
        );
        $compiler = new MappingCompiler();
        $operation = $compiler->compileXml($xml)->writes->operations['ProductMap'];
        self::assertSame(['name' => true], $operation->fields->allowlist);
        self::assertSame('price.amount', $operation->fields->properties['cost_amount']);
        self::assertSame(
            ['name' => true, 'cost_amount' => true, 'cost_currency' => true],
            $operation->fields->writtenByField['name'],
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("column 'cost_amount' in fields.name");
        $compiler->compileXml(str_replace('write="update"', 'write="insert"', $xml));
    }

    public function testAGroupCanWriteAResultPropertyWithoutExposingItAsAMaskKey(): void
    {
        $xml = str_replace(
            '<if test="fields.email">email = #{user.email},</if>', '',
            self::withoutWriteMap(self::NAME . ', ' . self::EMAIL),
        );
        $fields = (new MappingCompiler())->compileXml($xml)->writes->operations['UserMap']->fields;
        self::assertSame(['name' => true], $fields->allowlist);
        self::assertSame(['name' => ['name' => true, 'email' => true]], $fields->writtenByField);
    }

    public function testAnAssignmentToAnotherPropertyCannotUseTheSingleRowSnapshot(): void
    {
        $xml = strtr(self::mapping(), [
            Repository::class => Directory::class,
            '<field property="name" column="name"' => '<field property="name" column="email"',
            '<field property="email" column="email"' => '<field property="email" column="name"',
            '#{user.name}' => '#{user.email}',
            '#{user.email}' => '#{user.name}',
            '</mapper>' => '<select id="find" resultMap="UserMap">SELECT * FROM users WHERE id = #{id}</select></mapper>',
        ]);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite);
        self::assertNull($mapping->dml('updateUser')->singleRow);
        self::assertSame(
            ['name' => ['email' => true], 'email' => ['name' => true]],
            $mapping->writes->operations['UserMap']->fields->writtenByField,
        );
    }

    private static function chain(string $order, string $set): string
    {
        $contact = <<<'XML'
            <writeMap id="Contact" type="Archetype\Codegen\Allowlist\ExampleAllowlist\User">
              <field property="email" column="email" write="both"/>
            </writeMap>
            <update id="contact" writeMap="Contact">
              UPDATE contacts <set><if test="fields.email">email = #{user.email}</if></set> WHERE id = #{user.id}
            </update>
            XML;
        return str_replace(
            [Repository::class, 'update="updateUser"', '<if test="fields.email">email = #{user.email},</if>', '</mapper>'],
            [Chain::class, 'update="' . $order . '"', '', $contact . '</mapper>'],
            self::mapping($set),
        );
    }

    public function testAChainDoesNotGrantOneStepsWriteColumnsToTheOther(): void
    {
        foreach (['updateUser,contact', 'contact,updateUser'] as $order) {
            $xml = str_replace(self::EMAIL, self::EMAIL . ', ' . self::NAME, self::chain($order, self::NAME));
            try {
                (new MappingCompiler())->compileXml($xml);
                self::fail('Accepted name in the contact step');
            } catch (MappingException $error) {
                self::assertSame('contact', $error->statementId);
                self::assertStringContainsString("writeMap 'Contact'", $error->description);
                self::assertStringContainsString("column 'name' in fields.email", $error->description);
            }
        }
    }

    public function testAGroupedWriteDoesNotEnableAnotherStep(): void
    {
        $xml = self::chain('updateUser,contact', self::NAME . ', ' . self::EMAIL);
        $mapping = (new MappingCompiler())->compileXml(str_replace('<mapper ', '<mapper classPrefix="GroupedChain" ', $xml));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        foreach (['users', 'contacts'] as $table) {
            $db->update("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, name TEXT, email TEXT)");
            $db->insert("INSERT INTO {$table} VALUES (1, 'old', 'a')");
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $session = new SessionContext();
        $mapper = ($mapping->symbols->registry)::create($clients, $session);
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user = new User();
        $user->id = 1;
        $user->name = 'old';
        $user->email = 'a';
        $work->attach($user);
        $writes = [];
        $db->setLogger(static function ($kind, $sql, $params) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $params];
            }
        });
        $user->name = 'new';
        $user->email = 'b';
        $work->markDirty($user, ['name']);
        $work->flush();
        $work->flush();
        self::assertSame([[
            'UPDATE users SET name = :user__name, email = :user__email WHERE id = :user__id',
            ['user__name' => 'new', 'user__email' => 'b', 'user__id' => 1],
        ]], $writes);
        self::assertSame(['name' => 'new', 'email' => 'b'], $session->snapshotMap->get(User::class, '1'));
        self::assertSame('a', $db->select('SELECT email FROM contacts')[0]['email']);
        $user->email = 'c';
        $work->flush();
        $work->flush();
        self::assertCount(2, $writes);
        self::assertSame([
            'UPDATE contacts SET email = :user__email WHERE id = :user__id',
            ['user__email' => 'c', 'user__id' => 1],
        ], $writes[1]);
        self::assertSame('c', $db->select('SELECT email FROM contacts')[0]['email']);
        self::assertSame('b', $db->select('SELECT email FROM users')[0]['email']);

        // Both edits are now detected. The group in users cannot cover the separate write to contacts.
        $user->name = 'both';
        $user->email = 'd';
        $work->flush();
        $work->flush();
        self::assertCount(4, $writes);
        self::assertSame(['name' => 'both', 'email' => 'd'], $db->select('SELECT name, email FROM users')[0]);
        self::assertSame('d', $db->select('SELECT email FROM contacts')[0]['email']);
    }

    public static function dialects(): iterable
    {
        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            $mode = $dialect?->value ?? 'auto';
            yield $mode => [$dialect, match ($dialect) {
                SqlDialect::MySql, SqlDialect::MariaDb => 'u.`FULL_NAME`',
                SqlDialect::PgSql => '"full_name"',
                SqlDialect::Sqlite => '[FULL_NAME]',
                null => 'FULL_NAME',
            }];
        }
    }

    /** @dataProvider dialects */
    public function testOnlyLeftHandColumnsAreChecked(?SqlDialect $dialect, string $target): void
    {
        $xml = str_replace(
            ['UPDATE users', 'WHERE id', '<field property="name" column="name"'],
            ['UPDATE users AS u', 'WHERE u.status IS NOT NULL AND u.id', '<field property="name" column="full_name"'],
            self::mapping($target . " = COALESCE(#{user.name}, u.status, 'status = 0') /* status */, " . self::EMAIL),
        );
        $compiler = new MappingCompiler();
        $plan = $compiler->compileXml($xml, dialect: $dialect);
        self::assertSame(['name' => true, 'email' => true], $plan->writes->operations['UserMap']->fields->allowlist);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('fields.name');
        $compiler->compileXml(str_ireplace($target . ' =', str_ireplace('full_name', 'status', $target) . ' =', $xml), dialect: $dialect);
    }

    public function testQuotedPostgresColumnCannotBorrowPermissionFromAnotherSpelling(): void
    {
        $compiler = new MappingCompiler();
        $xml = str_replace('<field property="status" column="status"', '<field property="status" column="NAME"', self::mapping());
        $compiler->compileXml($xml, dialect: SqlDialect::PgSql);
        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            $column = $dialect === SqlDialect::PgSql ? '"NAME"' : 'name';
            try {
                $compiler->compileXml(str_replace(self::NAME, $column . ' = #{user.name}', $xml), dialect: $dialect);
                self::fail('Ambiguous or excluded column accepted');
            } catch (MappingException $error) {
                self::assertStringContainsString('fields.name', $error->description);
            }
        }
    }

    public function testAutoRequiresThePhysicalCaseOfAnUnquotedPostgresTarget(): void
    {
        $xml = str_replace('<field property="name" column="name"', '<field property="name" column="Name"', self::mapping());
        $compiler = new MappingCompiler();
        $compiler->compileXml(str_replace(self::NAME, '"Name" = #{user.name}', $xml));
        $compiler->compileXml($xml, dialect: SqlDialect::Sqlite);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("column 'name' in fields.name");
        $compiler->compileXml($xml);
    }

    private static function directory(string $prefix, string $xml): array
    {
        $xml = str_replace(
            ['<mapper ', Repository::class, '</mapper>'],
            [
                '<mapper classPrefix="Masked' . $prefix . '" ', Directory::class,
                '<select id="find" resultMap="UserMap">SELECT * FROM users WHERE id = #{id}</select></mapper>',
            ],
            $xml,
        );
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, status TEXT, email TEXT)');
        $db->insert("INSERT INTO users VALUES (1, 'old', 'created', 'a'), (2, 'other', 'created', 'b')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $session = new SessionContext();
        $mapper = ($mapping->symbols->registry)::create($clients, $session);
        return [$mapping->dml('updateUser'), $mapper, $db, $session];
    }

    private static function swapped(): string
    {
        return strtr(self::mapping(), ['fields.name' => 'fields.email', 'fields.email' => 'fields.name']);
    }

    public function testSelectingAGuardDoesNotConfirmAnUnwrittenProperty(): void
    {
        [$statement, $mapper, $db, $session] = self::directory('Swapped', self::swapped());
        self::assertNull($statement->singleRow);
        $user = $mapper->find(1);
        $user->name = 'pending';
        $user->email = 'c';
        self::assertSame(['email' => true], $mapper->updateGraph($user, ['name' => true]));
        $expected = ['name' => 'old', 'email' => 'c'];
        self::assertSame($expected, $db->select('SELECT name, email FROM users WHERE id = 1')[0]);
        self::assertSame($expected, $session->snapshotMap->get(User::class, '1'));
        self::assertSame(['name' => true], $mapper->updateGraph($user, ['email' => true]));
        self::assertSame(['name' => 'pending', 'email' => 'c'], $session->snapshotMap->get(User::class, '1'));
    }

    public function testDetectedChangesSelectTheGuardWritingTheChangedPropertyOnlyOnce(): void
    {
        [, $mapper, $db, $session] = self::directory('Detected', self::swapped());
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user = $mapper->find(1);
        $writes = [];
        $db->setLogger(static function ($kind, $sql, $params) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $params];
            }
        });

        $user->name = 'pending';
        $work->flush();
        $work->flush();
        $work->flush();
        self::assertSame([[
            'UPDATE users SET name = :user__name WHERE id = :user__id',
            ['user__name' => 'pending', 'user__id' => 1],
        ]], $writes);
        self::assertSame(0, $work->pendingCount());
        self::assertSame(['name' => 'pending', 'email' => 'a'], $session->snapshotMap->get(User::class, '1'));
        self::assertSame([
            ['name' => 'pending', 'email' => 'a'], ['name' => 'other', 'email' => 'b'],
        ], $db->select('SELECT name, email FROM users ORDER BY id'));

        $work->setAutoDetectChanges(false);
        $user->email = 'c';
        $work->markDirty($user);
        $work->flush();
        $work->markDirty($user);
        self::assertSame(0, $work->pendingCount());
        self::assertCount(2, $writes);
        self::assertSame([
            'UPDATE users SET email = :user__email WHERE id = :user__id',
            ['user__email' => 'c', 'user__id' => 1],
        ], $writes[1]);
        self::assertSame(['name' => 'pending', 'email' => 'c'], $session->snapshotMap->get(User::class, '1'));
    }

    public function testExplicitMarkDirtyStillSelectsItsGuardAndLeavesTheOtherChangePending(): void
    {
        [, $mapper, $db, $session] = self::directory('Explicit', self::swapped());
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user = $mapper->find(1);
        $user->name = 'pending';
        $user->email = 'changed';
        $work->markDirty($user, ['name']);
        $work->flush();
        $partial = ['name' => 'old', 'email' => 'changed'];
        self::assertSame($partial, $db->select('SELECT name, email FROM users WHERE id = 1')[0]);
        self::assertSame($partial, $session->snapshotMap->get(User::class, '1'));
        $work->flush();
        $complete = ['name' => 'pending', 'email' => 'changed'];
        self::assertSame($complete, $db->select('SELECT name, email FROM users WHERE id = 1')[0]);
        self::assertSame($complete, $session->snapshotMap->get(User::class, '1'));
    }

    public function testAnEditWithOnlyAGroupedAssignmentDoesNotBecomeAnExplicitKey(): void
    {
        $xml = str_replace(
            '<if test="fields.email">email = #{user.email},</if>', '',
            self::mapping(self::NAME . ', ' . self::EMAIL),
        );
        [, $mapper, $db, $session] = self::directory('OnlyGroup', $xml);
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user = $mapper->find(1);
        $user->email = 'group';
        $work->flush();
        self::assertSame('group', $db->select('SELECT email FROM users WHERE id = 1')[0]['email']);
        self::assertSame(['name' => 'old', 'email' => 'group'], $session->snapshotMap->get(User::class, '1'));
        self::assertSame(['name' => true], $mapper->updateFieldsAllowlist($user));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown update fields');
        $work->markDirty($user, ['email']);
    }

    public function testAChangedPropertyWithoutAnAssignmentCannotTriggerAnUnrelatedUpdate(): void
    {
        [, $mapper, $db, $session] = self::directory('Unwritten', self::mapping(self::EMAIL));
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user = $mapper->find(1);
        $db->setLogger(static function ($kind): void {
            self::assertNotSame('update', $kind);
        });
        $user->name = 'unwritten';
        $work->flush();
        $work->markDirty($user);
        self::assertSame(0, $work->pendingCount());
        self::assertSame(['name' => 'old', 'email' => 'a'], $session->snapshotMap->get(User::class, '1'));
    }

    public function testRepeatedMarkDirtyDoesNotAddAnAssignmentAlreadyInTheGroup(): void
    {
        [, $mapper, $db, $session] = self::directory('Merged', self::mapping(self::NAME . ', ' . self::EMAIL));
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user = $mapper->find(1);
        $writes = [];
        $db->setLogger(static function ($kind, $sql, $params) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $params];
            }
        });
        $user->email = 'c';
        $work->markDirty($user);
        $user->name = 'new';
        $work->markDirty($user);
        $work->flush();
        $work->flush();
        self::assertSame([[
            'UPDATE users SET name = :user__name, email = :user__email WHERE id = :user__id',
            ['user__name' => 'new', 'user__email' => 'c', 'user__id' => 1],
        ]], $writes);
        self::assertSame(['name' => 'new', 'email' => 'c'], $session->snapshotMap->get(User::class, '1'));
    }

    public function testAnAutomaticallySelectedGroupRequiresTheOtherValuesToBeLoaded(): void
    {
        $xml = str_replace(
            '<if test="fields.email">email = #{user.email},</if>', '',
            self::mapping(self::NAME . ', ' . self::EMAIL),
        );
        [, $mapper, $db, $session] = self::directory('Partial', $xml);
        $read = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\MaskedTargets" classPrefix="Emails" interface="Test\Integration\MaskedTargets\Emails">
              <resultMap id="User" type="Archetype\Codegen\Allowlist\ExampleAllowlist\User">
                <id property="id" column="id"/>
                <result property="email" column="email"/>
              </resultMap>
              <select id="read" resultMap="User">SELECT id, email FROM users WHERE id = #{id}</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($read));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $user = ($read->symbols->registry)::create($clients, $session)->read(1);
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $db->getTransactionManager());
        $user->email = 'local';
        try {
            $work->flush();
            self::fail('Automatically selected a group with an unloaded name');
        } catch (\LogicException $error) {
            self::assertStringContainsString('Load name first', $error->getMessage());
        }
        self::assertSame(0, $work->pendingCount());
        self::assertSame(['name' => 'old', 'email' => 'a'], $db->select('SELECT name, email FROM users WHERE id = 1')[0]);
        self::assertSame($user, $mapper->find(1));
        $work->flush();
        self::assertSame(['name' => 'old', 'email' => 'local'], $db->select('SELECT name, email FROM users WHERE id = 1')[0]);
    }

    public static function generatedUpdates(): iterable
    {
        yield 'single row' => ['SingleRow', self::NAME, false, true];
        yield 'folded group' => ['Folded', self::NAME . ', ' . self::EMAIL, true, true];
        yield 'ordinary group' => ['Ordinary', 'name = COALESCE(#{user.name}, status), ' . self::EMAIL, true, false];
    }

    /** @dataProvider generatedUpdates */
    public function testOnlyActualWritesAdvanceTheSnapshot(string $prefix, string $set, bool $group, bool $folded): void
    {
        $xml = self::mapping($set);
        if (!$folded) {
            $xml = str_replace('WHERE id = #{user.id}', '<where>id = #{user.id}</where>', $xml);
        }
        [$statement, $mapper, $db, $session] = self::directory($prefix, $xml);
        self::assertSame($folded, $statement->sql->primary->fields?->update !== null);
        self::assertSame(!$group, $statement->singleRow !== null);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $session), $tx);
        $user = $mapper->find(1);
        self::assertSame(['name' => true, 'email' => true], $mapper->updateFieldsAllowlist($user));
        $writes = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $params];
            }
        });
        $check = static function (string $name, string $email) use ($db, $session, $user): void {
            self::assertSame([
                ['id' => 1, 'name' => $name, 'status' => 'created', 'email' => $email],
                ['id' => 2, 'name' => 'other', 'status' => 'created', 'email' => 'b'],
            ], $db->select('SELECT * FROM users ORDER BY id'));
            self::assertSame(['name' => $name, 'email' => $email], $session->snapshotMap->get(User::class, '1'));
            self::assertSame($user, $session->identityMap->get(User::class, '1'));
        };
        $check('old', 'a');
        $user->name = 'first';
        $user->email = 'c';
        $user->status = 'local';
        $tx->beginTransaction();
        $written = $mapper->updateGraph($user, ['name' => true, 'status' => true]);
        $check('first', $group ? 'c' : 'a');
        self::assertSame($group ? ['name' => true, 'email' => true] : ['name' => true], $written);
        $sql = str_replace(['#{user.name}', '#{user.email}'], [':user__name', ':user__email'], $set);
        self::assertSame([[
            "UPDATE users SET {$sql} WHERE id = :user__id",
            ['user__name' => 'first'] + ($group ? ['user__email' => 'c'] : []) + ['user__id' => 1],
        ]], $writes);
        $tx->rollBack();
        $check('old', 'a');
        $work->markDirty($user, ['name']);
        $work->flush();
        $check('first', $group ? 'c' : 'a');
        self::assertSame([$writes[0], $writes[0]], $writes);
        $work->flush();
        $check('first', 'c');
        self::assertCount($group ? 2 : 3, $writes);
        $user->name = 'second';
        $work->flush();
        $check('second', 'c');
        $work->flush();
        self::assertCount($group ? 3 : 4, $writes);
    }
}
