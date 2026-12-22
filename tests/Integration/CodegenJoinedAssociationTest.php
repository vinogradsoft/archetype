<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

#[\AllowDynamicProperties]
final class DynamicShipment
{
    public int $id;
}

final class Shipment
{
    public int $id;
    public ?Depot $depot;
    public ?Destination $destination;
    public int $assignments = 0;

    public bool $backrefAtAssignment = false;

    public function setDepot(?Depot $depot): void
    {
        ++$this->assignments;
        $this->backrefAtAssignment = $depot?->shipment === $this;
        $this->depot = $depot;
    }
}

final class Depot
{
    public ?Shipment $shipment = null;
    public int $region;
    public int $id;
    public int $assignments = 0;

    public function setShipment(Shipment $shipment): void
    {
        ++$this->assignments;
        $this->shipment = $shipment;
    }
}

final class Destination
{
    public ?string $name;
    public ?PostalAddress $address;
}

final class PostalAddress
{
    public string $zip;
}

interface ShipmentRepository
{
    public function all(): array;
}

interface ShipmentLookup extends ShipmentRepository
{
    public function findDepot(int $id): ?Depot;
}

/** @requires extension pdo_sqlite */
final class CodegenJoinedAssociationTest extends TestCase
{
    private const string ASSIGN = <<<'XML'
        <mapper namespace="Test\Integration" classPrefix="Assigned" interface="Test\Integration\ShipmentLookup" assign="setter">
          <resultMap id="Shipment" type="Test\Integration\Shipment" writeAccess="reflection">
            <id property="id" column="id"/>
            <association property="depot" select="findDepot" column="id" backref="shipment"/>
          </resultMap>
          <resultMap id="Depot" type="Test\Integration\Depot">
            <id property="id" column="id"/>
          </resultMap>
          <select id="all" resultMap="Shipment">SELECT 1 AS id, 10 AS depot_id</select>
          <select id="findDepot" resultMap="Depot">SELECT #{id} + 9 AS id</select>
        </mapper>
        XML;

    public static function assignments(): iterable
    {
        yield 'secondary select' => [self::ASSIGN];
        yield 'join' => [str_replace(
            ['classPrefix="Assigned"', 'select="findDepot" column="id"'],
            ['classPrefix="AssignedJoin"', 'resultMap="Depot" columnPrefix="depot_"'],
            self::ASSIGN,
        )];
    }

    /** @dataProvider assignments */
    public function testAssignControlsTheRelationAndBackrefIndependentlyOfFieldWrites(string $xml): void
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $sql = [];
        $db = new PdoClient(new SqliteAccess([]));
        $db->setLogger(static function (string $kind, string $statement, ?array $params) use (&$sql): void {
            $sql[] = [trim($statement), array_values($params ?? [])];
        });
        $clients->register('default', static fn() => $db);
        $registry = $mapping->symbols->registry;
        [$shipment] = $registry::create($clients, new SessionContext())->all();
        self::assertSame(10, $shipment->depot->id);
        self::assertSame($shipment, $shipment->depot->shipment);
        self::assertSame(1, $shipment->assignments);
        self::assertSame(1, $shipment->depot->assignments);
        self::assertTrue($shipment->backrefAtAssignment);
        $expected = [['SELECT 1 AS id, 10 AS depot_id', []]];
        if ($xml === self::ASSIGN) {
            $expected[] = ['SELECT :id + 9 AS id', [1]];
        }
        self::assertSame($expected, $sql);
    }

    /** @dataProvider assignments */
    public function testMissingBackrefSetterIsReportedAtTheOwnersRelation(string $xml): void
    {
        try {
            (new MappingCompiler())->compileXml(str_replace('backref="shipment"', 'backref="owner"', $xml));
            self::fail('Missing backref setter');
        } catch (MappingException $error) {
            self::assertSame('Shipment', $error->definitionId);
            self::assertSame(4, $error->xmlLine);
            self::assertStringContainsString('Depot::setOwner()', $error->getMessage());
        }
    }

    /** @dataProvider assignments */
    public function testMissingOwnerSetterIsRejectedBeforeLoadingTheRelation(string $xml): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Shipment::setDestination()');
        (new MappingCompiler())->compileXml(str_replace('property="depot"', 'property="destination"', $xml));
    }

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Shipment" interface="Test\Integration\ShipmentRepository">
              <embeddableMap id="Address" type="Test\Integration\PostalAddress" nullIfAll="true">
                <result property="zip" column="zip"/>
              </embeddableMap>
              <resultMap id="Destination" type="Test\Integration\Destination">
                <result property="name" column="name"/>
                <embeddable property="address" map="Address" columnPrefix="address_"/>
              </resultMap>
              <resultMap id="Depot" type="Test\Integration\Depot">
                <id property="region" column="region" cast="int"/>
                <id property="id" column="id" cast="strict:int"/>
              </resultMap>
              <resultMap id="Shipment" type="Test\Integration\Shipment">
                <id property="id" column="id"/>
                <association property="depot" resultMap="Depot" columnPrefix="depot_" backref="shipment"/>
                <association property="destination" resultMap="Destination" columnPrefix="dest_"/>
              </resultMap>
              <select id="all" resultMap="Shipment">
                SELECT s.id, d.region AS depot_region, d.id AS depot_id, d.name AS dest_name, d.zip AS dest_address_zip
                FROM shipments s LEFT JOIN depots d ON d.id = s.depot_id ORDER BY s.id
              </select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    private function registry(Client $db): MapperRegistry
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $context = new SessionContext();
        return new MapperRegistry([Shipment::class => ShipmentRegistry::create($clients, $context)], $context);
    }

    private function database(): PdoClient
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE shipments (id INT PRIMARY KEY, depot_id INT)');
        $db->update('CREATE TABLE depots (id INT PRIMARY KEY, region INT, name TEXT, zip TEXT)');
        $db->insert('INSERT INTO shipments VALUES (1, 10), (2, NULL)');
        $db->insert("INSERT INTO depots VALUES (10, 5, 'Port', '01234')");
        return $db;
    }

    public static function dynamicOwners(): iterable
    {
        yield 'stdClass' => [\stdClass::class];
        yield 'AllowDynamicProperties' => [DynamicShipment::class];
    }

    private function dynamicMapper(string $type, PdoClient $db, SessionContext $session): object
    {
        $prefix = $type === \stdClass::class ? 'GenericShipment' : 'DynamicShipment';
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\ShipmentRepository">
              <resultMap id="Depot" type="Test\Integration\Depot">
                <id property="id" column="id"/>
              </resultMap>
              <resultMap id="Shipment" type="{$type}" constructor="auto">
                <id property="id" column="id"/>
                <association property="depot" resultMap="Depot" columnPrefix="depot_"/>
              </resultMap>
              <select id="all" resultMap="Shipment">
                SELECT s.id, d.id AS depot_id FROM shipments s LEFT JOIN depots d ON d.id = s.depot_id ORDER BY s.id
              </select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $registry = $mapping->symbols->registry;
        return $registry::create($clients, $session);
    }

    public static function rollbacks(): iterable
    {
        foreach (self::dynamicOwners() as $owner => [$type]) {
            yield $owner . ' outer' => [$type, false];
            yield $owner . ' savepoint' => [$type, true];
        }
    }

    /** @dataProvider rollbacks */
    public function testDynamicLinksRestoreReferenceNullAndAbsencePerInstance(string $type, bool $savepoint): void
    {
        $db = $this->database();
        $db->insert('INSERT INTO shipments VALUES (3, NULL)');
        $session = new SessionContext();
        $mapper = $this->dynamicMapper($type, $db, $session);
        $reads = [];
        $db->setLogger(static function (string $kind, string $sql) use (&$reads): void {
            if (str_contains($sql, 'JOIN depots')) {
                $reads[] = trim($sql);
            }
        });
        [$first, $second, $third] = $mapper->all();
        $depot = $first->depot;
        self::assertSame(10, $depot->id);
        self::assertArrayHasKey('depot', (array) $second);
        self::assertNull($second->depot);
        unset($third->depot);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->update('UPDATE shipments SET depot_id = CASE WHEN id = 1 THEN NULL ELSE 10 END');
        self::assertSame([$first, $second, $third], $mapper->all());
        self::assertNull($first->depot);
        self::assertSame($depot, $second->depot);
        self::assertSame($depot, $third->depot);
        if ($savepoint) {
            $tx->beginTransaction();
            $db->update('UPDATE shipments SET depot_id = CASE WHEN id = 1 THEN 10 END');
            $mapper->all();
            self::assertSame($depot, $first->depot);
            self::assertNull($second->depot);
            $tx->rollBack();
            self::assertNull($first->depot);
            self::assertSame($depot, $second->depot);
            self::assertSame($depot, $third->depot);
        }
        $tx->rollBack();
        self::assertSame($first, $session->identityMap->get($type, '1'));
        self::assertSame($depot, $first->depot);
        self::assertArrayHasKey('depot', (array) $second);
        self::assertNull($second->depot);
        self::assertFalse(property_exists($third, 'depot'));
        self::assertSame(array_fill(0, $savepoint ? 3 : 2, 'SELECT s.id, d.id AS depot_id FROM shipments s LEFT JOIN depots d ON d.id = s.depot_id ORDER BY s.id'), $reads);
        self::assertSame(10, $db->select('SELECT depot_id FROM shipments WHERE id = 1')[0]['depot_id']);
    }

    /** @dataProvider dynamicOwners */
    public function testDynamicLinksRespectNewGraphsLaterAssignmentsClearAndCommit(string $type): void
    {
        $db = $this->database();
        $session = new SessionContext();
        $mapper = $this->dynamicMapper($type, $db, $session);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        [$detached] = $mapper->all();
        $tx->rollBack();
        self::assertSame([], $session->identityMap->getAll());
        self::assertSame(10, $detached->depot->id);

        [$first, $second] = $mapper->all();
        $tx->beginTransaction();
        $db->update('UPDATE shipments SET depot_id = CASE WHEN id = 2 THEN 10 END');
        $mapper->all();
        $manual = new Depot();
        $first->depot = $manual;
        unset($second->depot);
        $tx->rollBack();
        self::assertSame($manual, $first->depot);
        self::assertFalse(property_exists($second, 'depot'));

        $tx->beginTransaction();
        $mapper->all();
        $session->identityMap->clear();
        $session->snapshotMap->clear();
        $tx->rollBack();
        self::assertSame(10, $first->depot->id);
        self::assertArrayHasKey('depot', (array) $second);
        self::assertSame([], $session->identityMap->getAll());

        [$managed] = $mapper->all();
        $tx->beginTransaction();
        $db->update('UPDATE shipments SET depot_id = NULL WHERE id = 1');
        $mapper->all();
        $tx->commit();
        self::assertSame($managed, $session->identityMap->get($type, '1'));
        self::assertArrayHasKey('depot', (array) $managed);
        self::assertNull($managed->depot);
    }

    public function testTrackingAnExistingDynamicPropertyDoesNotRetainTheOwner(): void
    {
        $tx = $this->database()->getTransactionManager();
        $map = (new SessionContext())->identityMap;
        $owner = (object)['depot' => new Depot()];
        $reference = \WeakReference::create($owner);
        $tx->beginTransaction();
        $map->trackRelation($tx, $owner, 'depot', null);
        $owner->depot = null;
        unset($owner);
        self::assertNull($reference->get());
        self::assertTrue($tx->rollBack());
    }

    public function testTrackingAMissingRelationDoesNotCallMagicAccessors(): void
    {
        $owner = new class {
            public array $calls = [];

            public function __get(string $name): mixed { $this->calls[] = __FUNCTION__; return null; }
            public function __isset(string $name): bool { $this->calls[] = __FUNCTION__; return true; }
            public function __set(string $name, mixed $value): void { $this->calls[] = __FUNCTION__; }
            public function __unset(string $name): void { $this->calls[] = __FUNCTION__; }
        };
        $db = $this->database();
        $map = (new SessionContext())->identityMap;
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $map->trackRelation($tx, $owner, 'depot', null);
        $tx->rollBack();
        self::assertSame([], $owner->calls);
    }

    public function testEmptyJoinInitializesNullableProperties(): void
    {
        $mapper = $this->registry($this->database())->getMapper(Shipment::class);
        [, $empty] = $mapper->all();
        self::assertNull($empty->depot);
        self::assertNull($empty->destination);
    }

    public function testDeletedTargetIsClearedOnAnExistingParent(): void
    {
        $db = $this->database();
        $mapper = $this->registry($db)->getMapper(Shipment::class);
        [$first] = $mapper->all();
        self::assertSame(10, $first->depot->id);
        self::assertSame('Port', $first->destination->name);
        $db->update('DELETE FROM depots');
        [$again] = $mapper->all();
        self::assertSame($first, $again);
        self::assertNull($again->depot);
        self::assertNull($again->destination);
    }

    public function testRollbackDetachesANewGraphWithoutDismantlingIt(): void
    {
        $db = $this->database();
        $registry = $this->registry($db);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        [$first] = $registry->getMapper(Shipment::class)->all();
        $depot = $first->depot;
        $tx->rollBack();
        self::assertSame([], $registry->getIdentityMap()->getAll());
        self::assertSame($depot, $first->depot);
        self::assertSame($first, $depot->shipment);
        self::assertSame('01234', $first->destination->address->zip);
    }

    public function testRollbackRestoresLinksOfAPreviouslyManagedParent(): void
    {
        $db = $this->database();
        $registry = $this->registry($db);
        $mapper = $registry->getMapper(Shipment::class);
        [$first, $second] = $mapper->all();
        $depot = $first->depot;
        $destination = $first->destination;
        self::assertSame($first, $depot->shipment);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->update('UPDATE shipments SET depot_id = CASE WHEN id = 1 THEN NULL ELSE 10 END');
        self::assertSame([$first, $second], $mapper->all());
        self::assertNull($first->depot);
        self::assertSame($depot, $second->depot);
        self::assertSame($second, $depot->shipment);
        $outer = $second->destination;
        $tx->beginTransaction();
        $db->update('DELETE FROM depots');
        $mapper->all();
        self::assertNull($second->depot);
        $tx->rollBack();
        self::assertSame($depot, $second->depot);
        self::assertSame($outer, $second->destination);
        $tx->rollBack();
        self::assertSame($first, $registry->getIdentityMap()->get(Shipment::class, '1'));
        self::assertSame($depot, $first->depot);
        self::assertSame($destination, $first->destination);
        self::assertSame($first, $depot->shipment);
        self::assertNull($second->depot);
        self::assertNull($second->destination);
    }

    public function testRollbackRestoresUninitializedLinksOnAnAttachedObject(): void
    {
        $db = $this->database();
        $mapper = $this->registry($db)->getMapper(Shipment::class);
        $attached = new Shipment();
        $attached->id = 1;
        $mapper->attach($attached);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame($attached, $mapper->all()[0]);
        self::assertSame(10, $attached->depot->id);
        $tx->rollBack();
        self::assertFalse((new \ReflectionProperty(Shipment::class, 'depot'))->isInitialized($attached));
        self::assertFalse((new \ReflectionProperty(Shipment::class, 'destination'))->isInitialized($attached));
    }

    public function testRollbackDoesNotReconnectAClearedSession(): void
    {
        $db = $this->database();
        $registry = $this->registry($db);
        $mapper = $registry->getMapper(Shipment::class);
        [$shipment] = $mapper->all();
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->update('DELETE FROM depots');
        $mapper->all();
        $registry->getIdentityMap()->clear();
        $registry->getSnapshotMap()->clear();
        $replacement = new Shipment();
        $replacement->id = 1;
        $mapper->attach($replacement);
        $tx->rollBack();
        self::assertNull($shipment->depot);
        self::assertSame($replacement, $registry->getIdentityMap()->get(Shipment::class, '1'));
        self::assertSame(10, $mapper->all()[0]->depot->id);
    }

    public function testRollbackLeavesLaterApplicationAssignmentsAlone(): void
    {
        $db = $this->database();
        $mapper = $this->registry($db)->getMapper(Shipment::class);
        [$shipment] = $mapper->all();
        $replacement = new Depot();
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->update('DELETE FROM depots');
        $mapper->all();
        $shipment->depot = $replacement;
        $tx->rollBack();
        self::assertSame($replacement, $shipment->depot);
    }

    public function testEmbeddedColumnAloneCanIdentifyAPresentKeylessAssociation(): void
    {
        $db = $this->database();
        $db->update('UPDATE depots SET name = NULL');
        [$first] = $this->registry($db)->getMapper(Shipment::class)->all();
        self::assertSame('01234', $first->destination->address->zip);
    }

    public static function changingKeyParts(): iterable
    {
        yield 'first part' => ['005', '10', 'region'];
        yield 'last part' => ['5', '010', 'id'];
    }

    /** @dataProvider changingKeyParts */
    public function testCompositeJoinCannotPublishALossyKey(string $region, string $id, string $part): void
    {
        $row = ['id' => 1, 'depot_region' => $region, 'depot_id' => $id, 'dest_name' => null, 'dest_address_zip' => null];
        $client = $this->createStub(Client::class);
        $client->method('selectStream')->willReturn([$row]);
        $registry = $this->registry($client);
        try {
            $registry->getMapper(Shipment::class)->all();
            self::fail('An ambiguous composite key must not reach the identity map.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString("identity for {$part}", $error->getMessage());
            self::assertSame([], $registry->getIdentityMap()->getAll());
        }
    }

    public static function requiredAliases(): iterable
    {
        yield 'root' => ['id'];
        yield 'first composite part' => ['depot_region'];
        yield 'second composite part' => ['depot_id'];
        yield 'keyless property' => ['dest_name'];
        yield 'keyless embedded property' => ['dest_address_zip'];
    }

    public function testNestedJoinRejectsAnAliasSharedWithAnEmbeddedField(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Column collision for 'dest_address_zip'");
        (new MappingCompiler())->validateXml(<<<'XML'
            <mapper namespace="Test\Integration\Collision" interface="Test\Integration\ShipmentRepository">
              <embeddableMap id="Address" type="Test\Integration\PostalAddress">
                <result property="zip" column="zip"/>
              </embeddableMap>
              <resultMap id="Destination" type="Test\Integration\Destination">
                <embeddable property="address" map="Address" columnPrefix="address_"/>
              </resultMap>
              <resultMap id="Shipment" type="Test\Integration\Shipment">
                <id property="id" column="dest_address_zip"/>
                <association property="destination" resultMap="Destination" columnPrefix="dest_"/>
              </resultMap>
              <select id="all" resultMap="Shipment">SELECT dest_address_zip FROM shipments</select>
            </mapper>
            XML);
    }

    /** @dataProvider requiredAliases */
    public function testMissingColumnIsNotANullJoin(string $missing): void
    {
        $row = ['id' => 1, 'depot_region' => null, 'depot_id' => null, 'dest_name' => null, 'dest_address_zip' => null];
        unset($row[$missing]);
        $client = $this->createStub(Client::class);
        $client->method('selectStream')->willReturn([$row]);
        $registry = $this->registry($client);
        try {
            $registry->getMapper(Shipment::class)->all();
        } catch (\RuntimeException $error) {
            self::assertSame('Missing column: ' . $missing, $error->getMessage());
            self::assertSame([], $registry->getIdentityMap()->getAll());
            return;
        }
        self::fail('A missing alias must not be mistaken for an empty join.');
    }
}
