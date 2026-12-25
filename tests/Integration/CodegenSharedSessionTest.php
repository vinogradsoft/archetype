<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class DirectoryUser
{
    public int $id;
    public string $name;
    public string $address = '';
}

final class DirectoryOrder
{
    public int $id;
    public DirectoryUser $user;
}

final class DirectoryEntry
{
    public string $address = '';
    public ?string $nickname;
    public ?string $note;

    public function __construct(public int $id, private string $name)
    {
        $this->address = 'Not loaded';
        $this->note = null;
    }

    public function displayName(): string
    {
        return strtoupper($this->name);
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }
}

interface EntryQueries
{
    public function read(int $id): DirectoryEntry;
}

interface DynamicDirectoryQueries
{
    public function lookup(int $id): \stdClass;
}

interface OrderQueries
{
    public function read(int $id): DirectoryOrder;
    public function removeUser(int $id): int;
}

interface OrderMaintenance
{
    public function readOrder(int $id): DirectoryOrder;
    public function readUser(int $id): DirectoryUser;
    public function deleteUser(DirectoryUser $user): int;
}

interface DirectoryQueries
{
    public function lookup(int $id): ?DirectoryUser;
    public function view(int $id): DirectoryUser;
    public function save(DirectoryUser $user): int;
}

interface DirectoryEdits
{
    public function lookup(int $id): DirectoryUser;

    #[Update(<<<'SQL'
        UPDATE users
        <set>
          <if test="fields.name">name = #{user.name},</if>
          <if test="fields.address">address = #{user.address},</if>
        </set>
        WHERE id = #{user.id}
        SQL)]
    public function save(DirectoryUser $user, array $fields): bool;
}

final class StockLine
{
    public int $warehouseId;
    public int $sku;
    public string $label;
}

interface StockQueries
{
    public function find(int $warehouseId, int $sku): StockLine;
    public function view(int $warehouseId, int $sku): StockLine;
    public function save(StockLine $line): int;
}

final class IndexedRecord
{
    public string $id;
    public string $part = '';
    public string $label;
}

interface SingleIndex
{
    public function find(string $id): IndexedRecord;
    public function save(IndexedRecord $row): int;
}

interface PairIndex
{
    public function find(string $id, string $part): IndexedRecord;
    public function save(IndexedRecord $row): int;
}

final class CodegenSharedSessionTest extends TestCase
{
    private PdoClient $db;
    private ClientRegistry $clients;
    private SessionContext $context;

    public static function setUpBeforeClass(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $fields = '<id property="id" column="id" cast="int"/><result property="name" column="name"/>';
        foreach (['DynamicNames', 'DynamicDirectory'] as $prefix) {
            $extra = $prefix === 'DynamicDirectory' ? '<result property="address" column="address"/>' : '';
            GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\DynamicDirectoryQueries">
                  <resultMap id="User" type="stdClass">{$fields}{$extra}</resultMap>
                  <select id="lookup" resultMap="User">SELECT * FROM users WHERE id=#{id}</select>
                </mapper>
                XML)));
        }
        foreach (['NarrowEntry', 'FullEntry'] as $prefix) {
            $access = $prefix === 'NarrowEntry' ? 'readAccess="getter" getter="displayName"' : '';
            $extra = $prefix === 'FullEntry' ? '<result property="address" column="address"/>
                    <result property="nickname" column="nickname"/><result property="note" column="note"/>' : '';
            GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\EntryQueries">
                  <resultMap id="Entry" type="Test\Integration\DirectoryEntry" constructor="auto">
                    <id property="id" column="id" cast="int"/>
                    <result property="name" column="name" {$access}/>
                    {$extra}
                  </resultMap>
                  <select id="read" resultMap="Entry">SELECT *, name AS nickname, name AS note FROM users WHERE id=#{id}</select>
                </mapper>
                XML)));
        }
        GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
            <mapper namespace="Test\Integration" classPrefix="EntryNote" interface="Test\Integration\EntryQueries">
              <resultMap id="Entry" type="Test\Integration\DirectoryEntry">
                <id property="id" column="id" cast="int"/>
                <result property="note" column="note"/>
              </resultMap>
              <select id="read" resultMap="Entry">SELECT id, address AS note FROM users WHERE id=#{id}</select>
            </mapper>
            XML)));
        foreach (['PartialOrder', 'FullOrder'] as $prefix) {
            $full = $prefix === 'FullOrder';
            $address = $full ? '<result property="address" column="address"/>' : '';
            $column = $full ? ', u.address AS u_address' : '';
            GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\OrderQueries">
                  <resultMap id="User" type="Test\Integration\DirectoryUser">{$fields}{$address}</resultMap>
                  <resultMap id="Order" type="Test\Integration\DirectoryOrder">
                    <id property="id" column="id" cast="int"/>
                    <association property="user" resultMap="User" columnPrefix="u_"/>
                  </resultMap>
                  <select id="read" resultMap="Order">
                    SELECT o.id, u.id AS u_id, u.name AS u_name {$column}
                    FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = #{id}
                  </select>
                  <delete id="removeUser">DELETE FROM users WHERE id = #{id}</delete>
                </mapper>
                XML)));
        }
        GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
            <mapper namespace="Test\Integration" classPrefix="OrderMaintenance" interface="Test\Integration\OrderMaintenance">
              <resultMap id="User" type="Test\Integration\DirectoryUser" delete="deleteUser">{$fields}</resultMap>
              <resultMap id="Order" type="Test\Integration\DirectoryOrder">
                <id property="id" column="id" cast="int"/>
              </resultMap>
              <select id="readOrder" resultMap="Order">SELECT id FROM orders WHERE id=#{id}</select>
              <select id="readUser" resultMap="User">SELECT id, name FROM users WHERE id=#{id}</select>
              <delete id="deleteUser">DELETE FROM users WHERE id=#{user.id}</delete>
            </mapper>
            XML)));
        GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
            <mapper namespace="Test\Integration" classPrefix="DirectoryEdits">
              <resultMap id="User" type="Test\Integration\DirectoryUser" update="save">
                {$fields}<result property="address" column="address"/>
              </resultMap>
              <select id="lookup" resultMap="User" lookup="primaryKey">SELECT * FROM users WHERE id=#{id}</select>
            </mapper>
            XML, DirectoryEdits::class, hybrid: new Mapper(__NAMESPACE__))));
        foreach (['Directory' => '', 'CachedDirectory' => 'cacheUsage="nonstrict_read_write"', 'OnlyName' => ''] as $prefix => $cache) {
            $address = $prefix === 'OnlyName' ? '' : ', address=#{user.address}';
            GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\DirectoryQueries">
                  <resultMap id="User" type="Test\Integration\DirectoryUser" update="save" {$cache}>
                    {$fields}<result property="address" column="address"/>
                  </resultMap>
                  <select id="lookup" resultMap="User" lookup="primaryKey">SELECT * FROM users WHERE id=#{id}</select>
                  <select id="view" resultMap="User">SELECT * FROM users WHERE id=#{id}</select>
                  <update id="save">UPDATE users SET name=#{user.name}{$address} WHERE id=#{user.id}</update>
                </mapper>
                XML)));
        }
    }

    protected function setUp(): void
    {
        $this->context = new SessionContext();
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, address TEXT)');
        $this->db->update('CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $this->db->insert("INSERT INTO users VALUES (1, 'Ada', 'First Street')");
        $this->db->insert('INSERT INTO orders VALUES (11, 1)');
    }

    /** @return array{OrderQueries, DirectoryMapper, UnitOfWork} */
    private function mappers(bool $full = false): array
    {
        $orders = $full ? FullOrderRegistry::create($this->clients, $this->context)
            : PartialOrderRegistry::create($this->clients, $this->context);
        $users = DirectoryRegistry::create($this->clients, $this->context);
        $registry = new MapperRegistry([DirectoryOrder::class => $orders, DirectoryUser::class => $users], $this->context);
        return [$orders, $users, new UnitOfWork($registry, $this->db->getTransactionManager())];
    }

    public function testWiderLookupCompletesTheSameObjectAndPreservesPendingEdits(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        $work->flush();
        self::assertSame([], $calls);
        $user->name = 'Grace';
        self::assertSame($user, $users->lookup(1));
        self::assertSame('First Street', $user->address);
        self::assertSame('Grace', $user->name);
        self::assertSame($user, $users->lookup(1));
        $work->flush();
        $work->flush();
        self::assertSame(['select', 'update'], $calls);
        self::assertSame(['name' => 'Grace', 'address' => 'First Street'], $this->db->select('SELECT name,address FROM users')[0]);
    }

    public static function joinedEdits(): iterable
    {
        yield 'loaded field' => ['name', 'Grace'];
        yield 'field known only to the other mapper' => ['address', 'New address'];
    }

    /** @dataProvider joinedEdits */
    public function testEditedJoinedObjectRequiresARegisteredWriter(string $field, string $value): void
    {
        [$orders, $users, $work] = $this->mappers();
        $registry = new MapperRegistry([DirectoryOrder::class => $orders], $this->context);
        $other = new UnitOfWork($registry, $this->db->getTransactionManager());
        $user = $orders->read(11)->user;
        $other->flush();
        $user->{$field} = $value;
        try {
            $other->flush();
            self::fail('An edited user was silently ignored.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString(DirectoryUser::class, $error->getMessage());
            self::assertStringContainsString('not registered', $error->getMessage());
        }
        self::assertSame(['name' => 'Ada', 'address' => 'First Street'], $this->db->select('SELECT name,address FROM users')[0]);
        self::assertSame($user, $users->lookup(1));
        $work->flush();
        self::assertSame($value, $this->db->select('SELECT name,address FROM users')[0][$field]);
        $other->flush();
    }

    public function testAReadOnlyMapperCannotSilentlyAcceptChangedRows(): void
    {
        [$orders] = $this->mappers();
        $registry = new MapperRegistry([DirectoryUser::class => $orders], $this->context);
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $user = $orders->read(11)->user;
        $work->flush();
        $user->name = 'Grace';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not implement WriteGraphMapper');
        $work->flush();
    }

    public function testMissingWriterComparesTheOriginalGetterAndIgnoresConstructorDefaults(): void
    {
        $reader = NarrowEntryRegistry::create($this->clients, $this->context);
        $entry = $reader->read(1);
        self::assertSame('Not loaded', $entry->address);
        $work = new UnitOfWork(new MapperRegistry([], $this->context), $this->db->getTransactionManager());
        $work->flush();
        $full = FullEntryRegistry::create($this->clients, $this->context);
        self::assertSame($entry, $full->read(1));
        self::assertSame('First Street', $entry->address);
        $work->flush();
        $entry->rename('Grace');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(DirectoryEntry::class);
        $work->flush();
    }

    public function testAssigningNullToAnUninitializedScalarSurvivesAWiderRead(): void
    {
        $entry = NarrowEntryRegistry::create($this->clients, $this->context)->read(1);
        $entry->nickname = null;
        $full = FullEntryRegistry::create($this->clients, $this->context);
        self::assertSame($entry, $full->read(1));
        self::assertNull($entry->nickname);
        self::assertSame('Ada', $entry->note);
        self::assertSame('Ada', $this->context->snapshotMap->get(DirectoryEntry::class, '1')['nickname']);
    }

    public function testDynamicPropertiesAreCheckedOnEachInstance(): void
    {
        $this->db->insert("INSERT INTO users VALUES (2, 'Mary', 'Second Street')");
        $names = DynamicNamesRegistry::create($this->clients, $this->context);
        $directory = DynamicDirectoryRegistry::create($this->clients, $this->context);
        $first = $names->lookup(1);
        $second = $names->lookup(2);
        $first->address = 'New address';
        self::assertSame('New address', $directory->lookup(1)->address);
        self::assertSame('First Street', $this->context->snapshotMap->get(\stdClass::class, '1')['address']);
        self::assertSame($second, $directory->lookup(2));
        self::assertSame('Second Street', $second->address);
    }

    public function testReadingIndependentFieldsKeepsTheOriginalSnapshotGetter(): void
    {
        $entry = NarrowEntryRegistry::create($this->clients, $this->context)->read(1);
        $notes = EntryNoteRegistry::create($this->clients, $this->context);
        self::assertSame($entry, $notes->read(1));
        self::assertSame('First Street', $entry->note);
        $work = new UnitOfWork(new MapperRegistry([], $this->context), $this->db->getTransactionManager());
        $work->flush();
        $entry->rename('Grace');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(DirectoryEntry::class);
        $work->flush();
    }

    public function testAManagedObjectWithoutASnapshotStillRequiresAWriter(): void
    {
        [, $users] = $this->mappers();
        $user = $users->lookup(1);
        $this->context->snapshotMap->clear();
        $user->name = 'Grace';
        $work = new UnitOfWork(new MapperRegistry([], $this->context), $this->db->getTransactionManager());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(DirectoryUser::class);
        $work->flush();
    }

    public function testWiderReadComparesAPendingEditToTheActualDatabaseValue(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $user->address = 'Changed';
        self::assertSame($user, $users->lookup(1));
        self::assertSame('Changed', $user->address);
        self::assertSame('First Street', $this->context->snapshotMap->get(DirectoryUser::class, '1')['address']);
        $user->address = '';
        $work->flush();
        self::assertSame('', $this->db->select('SELECT address FROM users')[0]['address']);
    }

    /** @group security */
    public function testReattachedObjectKeepsAnEditAfterClearingManagedState(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        self::assertFalse($this->context->snapshotMap->covers($user, ['address' => true]));
        $work->clearManagedState();
        self::assertSame([], $this->context->snapshotMap->loadedProperties($user));
        $work->attach($user);
        $user->address = 'New address';
        self::assertSame($user, $users->lookup(1));
        self::assertSame('New address', $user->address);
        $work->flush();
        self::assertSame('New address', $this->db->select('SELECT address FROM users')[0]['address']);
    }

    /** @group security */
    public function testReattachingAPartialObjectDoesNotAuthorizeWritingItsDefaults(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $work->clearManagedState();
        $updates = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$updates): void {
            if ($kind === 'update') {
                $updates[] = array_values($bindings);
            }
        });
        foreach (['detached', 'attached', 'flush'] as $step) {
            if ($step === 'attached') {
                $work->attach($user);
                $user->name = 'Grace';
            }
            try {
                $step === 'flush' ? $work->flush() : $users->save($user);
                self::fail("An unread address cannot be written during {$step}.");
            } catch (\LogicException $error) {
                self::assertStringContainsString('address', $error->getMessage());
            }
            self::assertSame([], $updates);
        }
        self::assertSame($user, $users->lookup(1));
        self::assertSame('Grace', $user->name);
        self::assertSame('First Street', $user->address);
        $work->flush();
        $work->flush();
        self::assertSame([['Grace', 'First Street', 1]], $updates);
        self::assertSame(['name' => 'Grace', 'address' => 'First Street'], $this->db->select('SELECT name,address FROM users')[0]);
    }

    public static function editsOutsideProjection(): iterable
    {
        yield 'automatic detection' => [false, false];
        yield 'wider read' => [false, true];
        yield 'reattached automatic detection' => [true, false];
        yield 'reattached wider read' => [true, true];
    }

    /** @dataProvider editsOutsideProjection */
    public function testAnEditOutsideTheProjectionSurvivesUntilWritten(bool $reattach, bool $read): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        if ($reattach) {
            $work->clearManagedState();
            self::assertSame($user, $work->merge($user));
        }
        $updates = 0;
        $this->db->setLogger(static function (string $kind) use (&$updates): void {
            if ($kind === 'update') {
                ++$updates;
            }
        });
        $work->flush();
        self::assertSame(0, $updates);
        $user->address = 'New address';
        if ($read) {
            self::assertSame($user, $users->lookup(1));
            self::assertSame('New address', $user->address);
        }
        $work->flush();
        $work->flush();
        self::assertSame(1, $updates);
        self::assertSame('New address', $this->db->select('SELECT address FROM users')[0]['address']);
        $user->address = '';
        self::assertSame($user, $users->lookup(1));
        self::assertSame('', $user->address);
        $work->flush();
        self::assertSame(2, $updates);
        self::assertSame('', $this->db->select('SELECT address FROM users')[0]['address']);
    }

    public function testCompletingAReattachedProjectionDoesNotTurnAnUnchangedValueIntoAnEdit(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $work->clearManagedState();
        $work->attach($user);
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        self::assertSame($user, $users->lookup(1));
        self::assertSame('First Street', $user->address);
        $work->flush();
        self::assertSame(['select'], $calls);
    }

    public function testRollbackRestoresTheProjectionAndLeavesTheNewAddressPending(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $user->address = 'New address';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $users->save($user);
        self::assertTrue($this->context->snapshotMap->covers($user, ['address' => true]));
        $tx->rollBack();
        $tx->commit();

        self::assertFalse($this->context->snapshotMap->covers($user, ['address' => true]));
        self::assertSame('First Street', $this->db->select('SELECT address FROM users')[0]['address']);
        $work->flush();
        self::assertSame('New address', $this->db->select('SELECT address FROM users')[0]['address']);
    }

    public function testClearingTheSessionCannotConfirmAnAddressWrittenInARolledBackTransaction(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $user->address = 'New address';
        $users->save($user);
        $work->clearManagedState();
        $tx->rollBack();

        $user->address = '';
        $work->attach($user);
        $user->name = 'Grace';
        self::assertFalse($this->context->snapshotMap->covers($user, ['address' => true]));
        self::assertSame($user, $users->lookup(1));
        $work->flush();
        self::assertSame(['name' => 'Grace', 'address' => 'First Street'], $this->db->select('SELECT name,address FROM users')[0]);
    }

    /** @group security */
    public function testClearingSnapshotsAloneCannotPromoteAPartialObjectToAFullyLoadedOne(): void
    {
        [$orders, $users] = $this->mappers();
        $user = $orders->read(11)->user;
        $this->context->snapshotMap->clear();
        self::assertFalse($this->context->snapshotMap->covers($user, ['address' => true]));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('address');
        $users->save($user);
    }

    /** @group security */
    public function testSnapshotClearDuringDeleteKeepsTheProjectionAfterRollback(): void
    {
        [, $users, $work] = $this->mappers();
        $maintenance = OrderMaintenanceRegistry::create($this->clients, $this->context);
        $work->clearManagedState();
        $user = $maintenance->readUser(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $maintenance->deleteGraph($user);
        self::assertSame([], $this->context->identityMap->getAll());
        $this->context->snapshotMap->clear();
        $tx->rollBack();

        self::assertSame($user, $this->context->identityMap->get(DirectoryUser::class, '1'));
        self::assertNull($this->context->snapshotMap->get(DirectoryUser::class, '1'));
        $user->name = 'Grace';
        try {
            $users->save($user);
            self::fail('A restored partial object cannot supply the missing address.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('address', $error->getMessage());
        }
        self::assertSame(['name' => 'Ada', 'address' => 'First Street'], $this->db->select('SELECT name, address FROM users')[0]);
    }

    /** @group security */
    public function testSnapshotClearDoesNotCancelRollbackOfALoadedRelation(): void
    {
        [$orders] = $this->mappers();
        $maintenance = OrderMaintenanceRegistry::create($this->clients, $this->context);
        $order = $maintenance->readOrder(11);
        $snapshots = $this->context->snapshotMap;
        self::assertFalse($snapshots->covers($order, ['user' => true]));
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame($order, $orders->read(11));
        self::assertSame(1, $order->user->id);
        self::assertTrue($snapshots->covers($order, ['user' => true]));
        $snapshots->clear();
        $tx->rollBack();
        self::assertFalse(isset($order->user));
        self::assertSame(['id' => true], $snapshots->loadedProperties($order));
    }

    public function testPartialObjectCannotOverwriteAnUnloadedField(): void
    {
        [$orders, $users, $work] = $this->mappers();
        $user = $orders->read(11)->user;
        $user->name = 'Grace';
        foreach ([fn() => $users->save($user), fn() => $work->flush()] as $write) {
            try {
                $write();
                self::fail('A full update cannot infer the address from the PHP default.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('address', $error->getMessage());
            }
            self::assertSame('First Street', $this->db->select('SELECT address FROM users')[0]['address']);
        }
        self::assertSame($user, $users->view(1));
        $work->flush();
        self::assertSame('Grace', $this->db->select('SELECT name FROM users')[0]['name']);
    }

    public function testMaskedDirectUpdateDoesNotCompleteTheProjectionOrHideALaterEdit(): void
    {
        $orders = PartialOrderRegistry::create($this->clients, $this->context);
        $users = DirectoryEditsRegistry::create($this->clients, $this->context);
        $work = new UnitOfWork(new MapperRegistry([DirectoryUser::class => $users], $this->context), $this->db->getTransactionManager());
        $user = $orders->read(11)->user;
        $snapshots = $this->context->snapshotMap;
        $before = $snapshots->get(DirectoryUser::class, '1');
        $loaded = $snapshots->loadedProperties($user);
        self::assertArrayNotHasKey('address', $loaded);
        $user->name = 'Grace';
        $writes = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $bindings];
            }
        });
        self::assertTrue($users->save($user, ['name' => false, 'ignored' => true]));
        self::assertSame(array_replace($before, ['name' => 'Grace']), $snapshots->get(DirectoryUser::class, '1'));
        self::assertSame($loaded, $snapshots->loadedProperties($user));
        $work->flush();
        self::assertSame($user, $users->lookup(1));
        self::assertSame('First Street', $user->address);
        $user->name = 'Ada';
        $user->address = 'Second Street';
        self::assertTrue($users->save($user, ['name' => true]));
        self::assertSame('First Street', $snapshots->get(DirectoryUser::class, '1')['address']);
        $work->flush();
        $work->flush();
        self::assertSame([
            ['UPDATE users SET name = :user__name WHERE id = :user__id', ['user__name' => 'Grace', 'user__id' => 1]],
            ['UPDATE users SET name = :user__name WHERE id = :user__id', ['user__name' => 'Ada', 'user__id' => 1]],
            ['UPDATE users SET address = :user__address WHERE id = :user__id', ['user__address' => 'Second Street', 'user__id' => 1]],
        ], $writes);
        self::assertSame(['name' => 'Ada', 'address' => 'Second Street'], $this->db->select('SELECT name, address FROM users')[0]);
    }

    public function testOnlyTheValuesActuallyBoundAreConfirmedDespiteAnObserverEdit(): void
    {
        $mapper = DirectoryEditsRegistry::create($this->clients, $this->context);
        $work = new UnitOfWork(new MapperRegistry([DirectoryUser::class => $mapper], $this->context), $this->db->getTransactionManager());
        $user = $mapper->lookup(1);
        $user->name = 'First edit';
        $updates = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $bindings) use ($user, &$updates): void {
            if ($kind === 'update') {
                $updates[] = $bindings;
                $user->name = 'Second edit';
                $user->address = 'New address';
            }
        });
        self::assertTrue($mapper->save($user, ['name' => true]));
        self::assertSame(['name' => 'First edit', 'address' => 'First Street'], $this->context->snapshotMap->get(DirectoryUser::class, '1'));
        $work->flush();
        $work->flush();
        self::assertSame([
            ['user__name' => 'First edit', 'user__id' => 1],
            ['user__name' => 'Second edit', 'user__address' => 'New address', 'user__id' => 1],
        ], $updates);
        self::assertSame(['name' => 'Second edit', 'address' => 'New address'], $this->db->select('SELECT name, address FROM users')[0]);
    }

    public function testStaticAssignmentKeepsTheUnwrittenPartOfAWiderSnapshot(): void
    {
        $names = OnlyNameRegistry::create($this->clients, $this->context);
        $users = DirectoryEditsRegistry::create($this->clients, $this->context);
        $work = new UnitOfWork(new MapperRegistry([DirectoryUser::class => $users], $this->context), $this->db->getTransactionManager());
        $user = $users->lookup(1);
        $user->name = 'Grace';
        $user->address = 'New address';
        $updates = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$updates): void {
            if ($kind === 'update') {
                $updates[] = $bindings;
            }
        });
        self::assertSame(1, $names->save($user));
        self::assertSame(['name' => 'Grace', 'address' => 'First Street'], $this->context->snapshotMap->get(DirectoryUser::class, '1'));
        $user->name = 'Mary';
        $names->updateGraph($user);
        self::assertSame(['name' => 'Mary', 'address' => 'First Street'], $this->context->snapshotMap->get(DirectoryUser::class, '1'));
        $namesOnly = new UnitOfWork(new MapperRegistry([DirectoryUser::class => $names], $this->context), $this->db->getTransactionManager());
        $namesOnly->flush();
        $namesOnly->flush();
        self::assertCount(2, $updates);
        self::assertSame(['name' => true], $names->updateFieldsAllowlist($user));
        $work->flush();
        $work->flush();
        self::assertSame([
            ['user__name' => 'Grace', 'user__id' => 1],
            ['user__name' => 'Mary', 'user__id' => 1],
            ['user__address' => 'New address', 'user__id' => 1],
        ], $updates);
        self::assertSame($user, $names->lookup(1));
        self::assertSame(['name' => 'Mary', 'address' => 'New address'], $this->db->select('SELECT name, address FROM users')[0]);
    }

    public function testNarrowStaticWriteRequiresOnlyThePropertiesItBinds(): void
    {
        $orders = PartialOrderRegistry::create($this->clients, $this->context);
        $names = OnlyNameRegistry::create($this->clients, $this->context);
        $user = $orders->read(11)->user;
        $loaded = $this->context->snapshotMap->loadedProperties($user);
        self::assertArrayNotHasKey('address', $loaded);
        $user->name = 'Grace';
        self::assertSame(1, $names->save($user));
        self::assertSame($user, $this->context->identityMap->get(DirectoryUser::class, '1'));
        $user->name = 'Mary';
        $names->updateGraph($user);
        self::assertSame($loaded, $this->context->snapshotMap->loadedProperties($user));
        self::assertSame('Mary', $this->context->snapshotMap->get(DirectoryUser::class, '1')['name']);
        self::assertSame(['name' => 'Mary', 'address' => 'First Street'], $this->db->select('SELECT name, address FROM users')[0]);
    }

    public function testMissingRowDoesNotAcknowledgeMaskedWrites(): void
    {
        $mapper = DirectoryEditsRegistry::create($this->clients, $this->context);
        $user = $mapper->lookup(1);
        $old = $this->context->snapshotMap->get(DirectoryUser::class, '1');
        $this->db->delete('DELETE FROM users WHERE id = 1');
        $user->name = 'Grace';
        self::assertFalse($mapper->save($user, ['name' => true]));
        self::assertSame($old, $this->context->snapshotMap->get(DirectoryUser::class, '1'));
        self::assertSame([], $mapper->updateGraph($user, ['name' => true]));
        self::assertSame($old, $this->context->snapshotMap->get(DirectoryUser::class, '1'));
        self::assertSame($user, $this->context->identityMap->get(DirectoryUser::class, '1'));
    }

    public function testRollbackDiscardsAProjectionCompletedInsideTheTransaction(): void
    {
        [$orders, $users] = $this->mappers();
        $user = $orders->read(11)->user;
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->update("UPDATE users SET address = 'temporary'");
        self::assertSame($user, $users->lookup(1));
        self::assertSame('temporary', $user->address);
        $tx->rollBack();
        self::assertNull($this->context->snapshotMap->get(DirectoryUser::class, '1'));
        $fresh = $users->lookup(1);
        self::assertNotSame($user, $fresh);
        self::assertSame('First Street', $fresh->address);
    }

    public function testCrossMapperDeleteEvictsTheLookupRegionOnlyOnCommit(): void
    {
        $orders = FullOrderRegistry::create($this->clients, $this->context);
        $factory = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $users = CachedDirectoryRegistry::create($this->clients, $this->context, $factory);
        $tx = $this->db->getTransactionManager();
        self::assertSame('Ada', $users->lookup(1)->name);
        self::assertTrue($users->containsEntity(DirectoryUser::class, 1));
        foreach (['rollBack', 'commit'] as $finish) {
            $tx->beginTransaction();
            self::assertSame(1, $orders->removeUser(1));
            self::assertNull($users->lookup(1));
            self::assertTrue($users->containsEntity(DirectoryUser::class, 1));
            $tx->{$finish}();
            self::assertSame($finish === 'rollBack', $users->containsEntity(DirectoryUser::class, 1));
        }
        self::assertNull($users->lookup(1));
    }

    public function testDeleteInvalidatesOnlyLookupTypesAcrossMappersAndRollback(): void
    {
        [$orders, $users] = $this->mappers(full: true);
        $order = $orders->read(11);
        self::assertSame($order->user, $users->lookup(1));
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(1, $orders->removeUser(1));
        self::assertNull($users->lookup(1));
        self::assertSame($order, $this->context->identityMap->get(DirectoryOrder::class, '11'));
        $tx->rollBack();
        self::assertSame('Ada', $users->lookup(1)->name);
        self::assertSame(1, $orders->removeUser(1));
        self::assertNull($this->context->snapshotMap->get(DirectoryUser::class, '1'));
        self::assertNull($users->lookup(1));
    }

    /** @group security */
    public function testSingleAndCompositeIdentitiesStaySeparateAcrossReadsCachesAndWrites(): void
    {
        $this->db->update('CREATE TABLE singles (id TEXT PRIMARY KEY, label TEXT)');
        $this->db->update('CREATE TABLE pairs (id TEXT, part TEXT, label TEXT, PRIMARY KEY(id,part))');
        $this->db->insert("INSERT INTO singles VALUES ('1:a1:b', 'single')");
        $this->db->insert("INSERT INTO pairs VALUES ('a', 'b', 'pair')");
        foreach (['SingleIndex' => 'singles', 'PairIndex' => 'pairs'] as $prefix => $table) {
            $pair = $table === 'pairs';
            $second = $pair ? '<id property="part" column="part"/>' : '';
            $find = $pair ? ' AND part=#{part}' : '';
            $save = $pair ? ' AND part=#{row.part}' : '';
            $mapping = (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\\{$prefix}">
                  <resultMap id="Row" type="Test\Integration\IndexedRecord" update="save"
                             cacheUsage="nonstrict_read_write" cacheRegion="indexes">
                    <id property="id" column="id"/>{$second}
                    <result property="label" column="label"/>
                  </resultMap>
                  <select id="find" resultMap="Row" lookup="primaryKey">SELECT * FROM {$table} WHERE id=#{id}{$find}</select>
                  <update id="save">UPDATE {$table} SET label=#{row.label} WHERE id=#{row.id}{$save}</update>
                </mapper>
                XML);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
        }
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $single = SingleIndexRegistry::create($this->clients, $this->context, $cache);
        $pair = PairIndexRegistry::create($this->clients, $this->context, $cache);
        $reads = [];
        $this->db->setLogger(static function (string $kind, string $sql) use (&$reads): void {
            if ($kind === 'select') {
                $reads[] = $sql;
            }
        });
        $one = $single->find('1:a1:b');
        $two = $pair->find('a', 'b');
        self::assertNotSame($one, $two);
        self::assertSame($one, $single->find('1:a1:b'));
        self::assertSame($two, $pair->find('a', 'b'));
        $fresh = new SessionContext();
        self::assertSame('pair', PairIndexRegistry::create($this->clients, $fresh, $cache)->find('a', 'b')->label);
        self::assertSame('single', SingleIndexRegistry::create($this->clients, $fresh, $cache)->find('1:a1:b')->label);
        self::assertCount(2, $reads);

        $one->label = 'direct';
        self::assertSame(1, $single->save($one));
        self::assertFalse($single->containsEntity(IndexedRecord::class, '1:a1:b'));
        self::assertTrue($pair->containsEntity(IndexedRecord::class, ['id' => 'a', 'part' => 'b']));
        $two->label = 'graph';
        $pair->updateGraph($two);
        self::assertFalse($pair->containsEntity(IndexedRecord::class, ['id' => 'a', 'part' => 'b']));
        $snapshots = $this->context->snapshotMap;
        self::assertSame(['label' => 'direct'], $snapshots->get(IndexedRecord::class, IdentityKey::encode('1:a1:b')));
        self::assertSame(['label' => 'graph'], $snapshots->get(IndexedRecord::class, IdentityKey::encode(['a', 'b'])));
        self::assertSame('direct', $this->db->select('SELECT label FROM singles')[0]['label']);
        self::assertSame('graph', $this->db->select('SELECT label FROM pairs')[0]['label']);
    }

    public function testReorderedCompositeKeysUseTheSameIdentityForReadsAndWrites(): void
    {
        $this->db->update('CREATE TABLE stock (warehouse_id INT, sku INT, label TEXT, PRIMARY KEY(warehouse_id,sku))');
        $this->db->insert("INSERT INTO stock VALUES (1,2,'first'), (2,1,'second')");
        $warehouse = '<id property="warehouseId" column="warehouse_id" cast="int"/>';
        $sku = '<id property="sku" column="sku" cast="int"/>';
        $sql = 'SELECT * FROM stock WHERE warehouse_id=#{warehouseId} AND sku=#{sku}';
        foreach (['WarehouseFirst' => $warehouse . $sku, 'SkuFirst' => $sku . $warehouse] as $prefix => $ids) {
            $mapping = (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\StockQueries">
                  <resultMap id="Line" type="Test\Integration\StockLine" update="save">
                    {$ids}<result property="label" column="label"/>
                  </resultMap>
                  <select id="find" resultMap="Line" lookup="primaryKey">{$sql}</select>
                  <select id="view" resultMap="Line">{$sql}</select>
                  <update id="save">UPDATE stock SET label=#{line.label} WHERE warehouse_id=#{line.warehouseId} AND sku=#{line.sku}</update>
                </mapper>
                XML);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
        }
        $a = WarehouseFirstRegistry::create($this->clients, $this->context);
        $b = SkuFirstRegistry::create($this->clients, $this->context);
        $first = $a->view(1, 2);
        $second = $b->find(2, 1);
        self::assertNotSame($first, $second);
        self::assertSame($first, $b->find(1, 2));
        self::assertSame($second, $b->view(2, 1));
        self::assertSame('second', $second->label);
        $second->label = 'edited';
        self::assertSame(1, $b->save($second));
        self::assertSame($second, $a->find(2, 1));
        self::assertSame(['label' => 'edited'], $this->context->snapshotMap->get(StockLine::class, '1:11:2'));
        $work = new UnitOfWork(new MapperRegistry([StockLine::class => $a], $this->context), $this->db->getTransactionManager());
        $writes = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = $bindings;
            }
        });
        $work->flush();
        self::assertSame([], $writes);
        self::assertSame(['first', 'edited'], array_column($this->db->select('SELECT label FROM stock ORDER BY warehouse_id'), 'label'));
        $second->label = 'next';
        $work->flush();
        self::assertSame([['line__label' => 'next', 'line__warehouseId' => 2, 'line__sku' => 1]], $writes);
        self::assertSame(['first', 'next'], array_column($this->db->select('SELECT label FROM stock ORDER BY warehouse_id'), 'label'));
    }
}
