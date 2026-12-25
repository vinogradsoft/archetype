<?php
declare(strict_types=1);

namespace Test\Integration\PartialRead;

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

final class Contact
{
    public int $id;
    public string $name;
    public ?string $label;

    public function setName(string $value): void
    {
        $this->name = $value;
        $this->label = strtoupper($value);
    }
}

interface Names
{
    public function read(int $id): Contact;
}

interface Contacts
{
    public function lookup(int $id): Contact;
    public function save(Contact $user, array $fields): bool;
}

interface IndependentReads
{
    public function lookup(int $id): \stdClass;
}

final class CodegenPartialReadTest extends TestCase
{
    private ClientRegistry $clients;
    private SessionContext $context;
    private PdoClient $db;
    private UnitOfWork $work;
    private WriterMapper $contacts;
    /** @var list<array{string, array<string, mixed>|null}> */
    private array $updates = [];

    public static function setUpBeforeClass(): void
    {
        $compile = static function (string $xml): void {
            GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml($xml)));
        };
        $setter = '<result property="name" column="name" writeAccess="setter"/>';
        $label = '<result property="label" column="label"/>';
        foreach ([
            'Keys' => ['id', ''],
            'Plain' => ['id, name', '<result property="name" column="name"/>'],
            'Labels' => ['id, label', $label],
            'WithSetter' => ['id, name', $setter],
            'AllWithSetter' => ['id, name, label', $setter . $label],
        ] as $prefix => [$columns, $extra]) {
            $compile(<<<XML
                <mapper namespace="Test\Integration\PartialRead" classPrefix="{$prefix}" interface="Test\Integration\PartialRead\Names">
                  <resultMap id="Contact" type="Test\Integration\PartialRead\Contact">
                    <id property="id" column="id" cast="int"/>
                    {$extra}
                  </resultMap>
                  <select id="read" resultMap="Contact">SELECT {$columns} FROM contacts WHERE id=#{id}</select>
                </mapper>
                XML);
        }
        $compile(<<<'XML'
            <mapper namespace="Test\Integration\PartialRead" classPrefix="Writer" interface="Test\Integration\PartialRead\Contacts">
              <resultMap id="Contact" type="Test\Integration\PartialRead\Contact" update="save">
                <id property="id" column="id" cast="int"/>
                <result property="name" column="name"/>
                <result property="label" column="label"/>
              </resultMap>
              <select id="lookup" resultMap="Contact" lookup="primaryKey">SELECT * FROM contacts WHERE id=#{id}</select>
              <update id="save">
                UPDATE contacts
                <set>
                  <if test="fields.name">name=#{user.name},</if>
                  <if test="fields.label">label=#{user.label},</if>
                </set>
                WHERE id=#{user.id}
              </update>
            </mapper>
            XML);
        $compile(<<<'XML'
            <mapper namespace="Test\Integration\PartialRead" classPrefix="Other" interface="Test\Integration\PartialRead\IndependentReads">
              <resultMap id="Other" type="stdClass">
                <id property="id" column="id" cast="int"/>
                <result property="name" column="name"/>
              </resultMap>
              <select id="lookup" resultMap="Other">SELECT id,name FROM independent_rows WHERE id=#{id}</select>
            </mapper>
            XML);
    }

    protected function setUp(): void
    {
        $this->context = new SessionContext();
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->db->update('CREATE TABLE contacts (id INTEGER PRIMARY KEY, name TEXT, label TEXT)');
        $this->db->insert("INSERT INTO contacts VALUES (1,'Ada','Custom label')");
        $this->contacts = WriterRegistry::create($this->clients, $this->context);
        $this->work = new UnitOfWork(
            new MapperRegistry([Contact::class => $this->contacts], $this->context),
            $this->db->getTransactionManager()
        );
        $this->db->setLogger(function (string $kind, string $sql, ?array $bindings): void {
            if ($kind === 'update' && str_starts_with($sql, 'UPDATE ')) {
                $this->updates[] = [$sql, $bindings];
            }
        });
    }

    private function contact(): array
    {
        return $this->db->select('SELECT name,label FROM contacts WHERE id=1')[0];
    }

    public static function setterOrder(): iterable
    {
        yield 'control - initial read' => [false];
        yield 'wider read using the same setter' => [true];
    }

    /** @dataProvider setterOrder */
    public function testHydrationOnlyDoesNotReplaceCustomLabel(bool $startWithKey): void
    {
        $first = $startWithKey ? KeysRegistry::create($this->clients, $this->context)->read(1) : null;
        $contact = WithSetterRegistry::create($this->clients, $this->context)->read(1);
        if ($first !== null) {
            self::assertSame($first, $contact);
        }
        self::assertSame('ADA', $contact->label);
        $this->work->flush();
        self::assertSame('Custom label', $this->contact()['label']);
        self::assertSame([], $this->updates);
        self::assertSame($contact, $this->contacts->lookup(1));
        self::assertSame('Custom label', $contact->label);
    }

    public function testASetterCannotReplaceALocalEditWhenCompletingTheName(): void
    {
        $contact = KeysRegistry::create($this->clients, $this->context)->read(1);
        $contact->label = 'Local';
        self::assertSame($contact, WithSetterRegistry::create($this->clients, $this->context)->read(1));
        self::assertSame('Local', $contact->label);
        $this->work->flush();
        self::assertSame('Local', $this->contact()['label']);
        self::assertCount(1, $this->updates);
    }

    public function testASetterCannotReplaceAnAlreadyLoadedOverlappingField(): void
    {
        $contact = LabelsRegistry::create($this->clients, $this->context)->read(1);
        self::assertSame($contact, AllWithSetterRegistry::create($this->clients, $this->context)->read(1));
        self::assertSame('Ada', $contact->name);
        self::assertSame('Custom label', $contact->label);
        $this->work->flush();
        self::assertSame([], $this->updates);
    }

    public static function attachment(): iterable
    {
        yield 'control - original projection' => [null];
        yield 'reattach' => ['attach'];
        yield 'merge' => ['merge'];
        yield 'explicit snapshot' => ['snapshot'];
    }

    /** @dataProvider attachment */
    public function testAssigningNullToAnUninitializedFieldIsAnEdit(?string $operation): void
    {
        $contact = PlainRegistry::create($this->clients, $this->context)->read(1);
        if ($operation !== null) {
            if ($operation !== 'snapshot') {
                $this->work->clearManagedState();
            }
            $this->work->{$operation}($contact);
        }
        self::assertFalse((new \ReflectionProperty(Contact::class, 'label'))->isInitialized($contact));
        $this->work->flush();
        self::assertSame([], $this->updates);
        $contact->label = null;
        $this->work->flush();
        self::assertNull($this->contact()['label']);
        self::assertCount(1, $this->updates);
    }

    public function testReattachedNullEditRequiresAWriter(): void
    {
        $contact = PlainRegistry::create($this->clients, $this->context)->read(1);
        $this->work->clearManagedState();
        $this->work->attach($contact);
        $other = new UnitOfWork(new MapperRegistry([], $this->context), $this->db->getTransactionManager());
        $other->flush();
        $contact->label = null;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(Contact::class);
        $other->flush();
    }

    public static function initialQueue(): iterable
    {
        yield 'empty queue' => [false];
        yield 'explicit masked update' => [true];
    }

    /** @dataProvider initialQueue */
    public function testRetryRecalculatesDetectedFieldsAfterAMissingWriter(bool $explicit): void
    {
        $this->db->update('CREATE TABLE independent_rows (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->insert("INSERT INTO independent_rows VALUES (2,'Bob')");
        if ($explicit) {
            $this->db->insert("INSERT INTO contacts VALUES (3,'Pat','Keep')");
            $queued = $this->contacts->lookup(3);
            $queued->name = 'Queued';
            $queued->label = 'Later';
            $this->work->markDirty($queued, ['name']);
        }
        $first = $this->contacts->lookup(1);
        $other = OtherRegistry::create($this->clients, $this->context)->lookup(2);
        $first->name = 'New name';
        $other->name = 'Also changed';
        self::assertSame((int)$explicit, $this->work->pendingCount());
        try {
            $this->work->flush();
            self::fail('A missing writer should have been reported before any write.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not registered', $e->getMessage());
        }
        self::assertSame([], $this->updates);
        self::assertSame((int)$explicit, $this->work->pendingCount());
        $other->name = 'Bob';
        $first->name = 'Ada';
        $first->label = 'New label';
        $this->work->flush();
        self::assertSame(['name' => 'Ada', 'label' => 'New label'], $this->contact());
        self::assertCount($explicit ? 2 : 1, $this->updates);
        self::assertArrayNotHasKey('user__name', $this->updates[(int)$explicit][1]);
        if ($explicit) {
            self::assertSame(['name' => 'Queued', 'label' => 'Keep'],
                $this->db->select('SELECT name,label FROM contacts WHERE id=3')[0]);
        }
    }
}
