<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

class ShelterAnimal
{
    public int $id;
    public string $kind;
    public string $name;
}

final class ShelterDog extends ShelterAnimal
{
    public array $toys = [];
}

final class ShelterCat extends ShelterAnimal {}

final class ShelterToy
{
    public int $id;
}

interface ShelterQueries
{
    public function animals(): array;
    public function find(int $id): ?ShelterAnimal;
    public function dog(int $id): ShelterDog;
    public function toys(int $id): array;
    public function missing(): ShelterAnimal;
    public function unknown(): ShelterAnimal;
    public function save(ShelterDog $dog): void;
    public function clearToys(ShelterDog $dog): void;
    public function addToy(ShelterDog $dog, ShelterToy $toy): void;
}

final class CodegenDiscriminatorRelationsTest extends TestCase
{
    private PdoClient $db;
    private SessionContext $context;
    private ClientRegistry $clients;

    public static function setUpBeforeClass(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $fields = '<id property="id" column="id" cast="int"/><result property="kind" column="kind"/><result property="name" column="name"/>';
        foreach (['JoinedShelter', 'SelectedShelter', 'FlatShelter'] as $prefix) {
            $join = $prefix === 'JoinedShelter';
            $relation = $join ? 'resultMap="Toy" columnPrefix="t_"' : 'select="toys" column="id"';
            $toys = $prefix === 'FlatShelter' ? '' :
                '<collection property="toys" ' . $relation . ' ownership="link" link="addToy" unlinkByOwner="clearToys"/>';
            $source = $join ? ', t.toy_id AS t_id FROM pets p LEFT JOIN links t ON p.id=t.pet_id' : ' FROM pets p';
            $sql = "SELECT p.id,p.kind,p.name{$source}";
            $order = $join ? 'ORDER BY p.id,t.toy_id' : 'ORDER BY p.id';
            $mapping = $compiler->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\ShelterQueries">
                  <resultMap id="Animal" type="Test\Integration\ShelterAnimal">
                    {$fields}
                    <discriminator column="kind" default="error">
                      <case value="dog" resultMap="Dog"/>
                      <case value="hound" resultMap="Dog"/>
                      <case value="cat" resultMap="Cat"/>
                    </discriminator>
                  </resultMap>
                  <resultMap id="Dog" type="Test\Integration\ShelterDog" update="save">{$fields}{$toys}</resultMap>
                  <resultMap id="Cat" type="Test\Integration\ShelterCat">{$fields}</resultMap>
                  <resultMap id="Toy" type="Test\Integration\ShelterToy"><id property="id" column="id" cast="int"/></resultMap>
                  <select id="animals" resultMap="Animal">{$sql} {$order}</select>
                  <select id="find" resultMap="Animal">{$sql} WHERE p.id=#{id} {$order}</select>
                  <select id="dog" resultMap="Dog">{$sql} WHERE p.id=#{id} {$order}</select>
                  <select id="missing" resultMap="Animal">SELECT p.id,p.name {$source}</select>
                  <select id="unknown" resultMap="Animal">SELECT p.id,p.name,'other' AS kind {$source}</select>
                  <select id="toys" resultMap="Toy">SELECT toy_id AS id FROM links WHERE pet_id=#{id} ORDER BY toy_id</select>
                  <update id="save">UPDATE pets SET name=#{dog.name} WHERE id=#{dog.id}</update>
                  <delete id="clearToys">DELETE FROM links WHERE pet_id=#{dog.id}</delete>
                  <insert id="addToy">INSERT INTO links VALUES (#{dog.id},#{toy.id})</insert>
                </mapper>
                XML);
            GeneratedClasses::load($generator->generate($mapping));
        }
    }

    protected function setUp(): void
    {
        $this->context = new SessionContext();
        $this->clients = new ClientRegistry();
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->clients->register('default', fn() => $this->db);
        $this->db->update('CREATE TABLE pets (id INTEGER PRIMARY KEY, kind TEXT, name TEXT)');
        $this->db->update('CREATE TABLE links (pet_id INT, toy_id INT, PRIMARY KEY(pet_id,toy_id))');
        $this->db->insert("INSERT INTO pets VALUES (1,'dog','Bim')");
        $this->db->insert('INSERT INTO links VALUES (1,10),(1,11)');
    }

    public static function loaders(): iterable
    {
        yield 'select' => [SelectedShelterRegistry::class, 2];
        yield 'join' => [JoinedShelterRegistry::class, 1];
    }

    /** @dataProvider loaders */
    public function testSubtypeLinksSurviveRenameAndCanBeClearedExplicitly(string $registry, int $expected): void
    {
        $this->db->insert("INSERT INTO pets VALUES (2,'cat','Mimi')");
        $mapper = $registry::create($this->clients, $this->context);
        $work = new UnitOfWork(new MapperRegistry([ShelterDog::class => $mapper], $this->context), $this->db->getTransactionManager());
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        $animals = $mapper->animals();
        self::assertCount(2, $animals);
        self::assertInstanceOf(ShelterCat::class, $animals[1]);
        self::assertSame(array_fill(0, $expected, 'select'), $calls);
        $dog = $animals[0];
        self::assertInstanceOf(ShelterDog::class, $dog);
        self::assertSame([10, 11], array_column($dog->toys, 'id'));
        $dog->name = 'Rex';
        $work->flush();
        self::assertSame('Rex', $this->db->select('SELECT name FROM pets WHERE id=1')[0]['name']);
        self::assertSame([10, 11], array_column($this->db->select('SELECT toy_id FROM links ORDER BY toy_id'), 'toy_id'));
        $dog->toys = [];
        $work->persist($dog);
        $work->flush();
        self::assertSame([], $this->db->select('SELECT * FROM links'));
        self::assertNull($mapper->find(99));
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Incomplete root identity');
        $this->db->insert("INSERT INTO pets VALUES (0,'hound','Pip')");
        $mapper->find(0);
    }

    public function testUnloadedLinksCannotBeReplacedWithThePropertyDefault(): void
    {
        $reader = FlatShelterRegistry::create($this->clients, $this->context);
        $writer = SelectedShelterRegistry::create($this->clients, $this->context);
        $dog = $reader->find(1);
        $dog->name = 'Grace';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame($dog, $writer->find(1));
        self::assertSame([10, 11], array_column($dog->toys, 'id'));
        $tx->rollBack();
        self::assertSame([], $dog->toys);
        try {
            $writer->updateGraph($dog);
            self::fail('The link collection has not been loaded.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('toys', $error->getMessage());
        }
        self::assertSame('Bim', $this->db->select('SELECT name FROM pets')[0]['name']);
        self::assertSame($dog, $writer->find(1));
        self::assertSame([10, 11], array_column($dog->toys, 'id'));
        self::assertSame('Grace', $dog->name);
    }

    public function testEverySqlRowIsCheckedBeforeReusingAManagedInstance(): void
    {
        $mapper = FlatShelterRegistry::create($this->clients, $this->context);
        $base = new ShelterAnimal();
        $base->id = 1;
        $base->name = 'local';
        $base->kind = 'dog';
        $mapper->attach($base);
        foreach (['find', 'dog'] as $method) {
            try {
                $mapper->{$method}(1);
                self::fail('A cached base instance cannot satisfy a subtype read.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('discriminator', $error->getMessage());
            }
            self::assertSame($base, $this->context->identityMap->get(ShelterAnimal::class, '1'));
            self::assertSame('local', $base->name);
        }
        $mapper = FlatShelterRegistry::create($this->clients, new SessionContext());
        $dog = $mapper->find(1);
        $dog->name = 'local';
        foreach (['missing' => 'Missing column: kind', 'unknown' => 'Unknown discriminator'] as $method => $message) {
            try {
                $mapper->{$method}();
                self::fail('Invalid discriminator ignored on a repeated read.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        self::assertSame($dog, $mapper->dog(1));
        self::assertSame('local', $dog->name);
    }
}
