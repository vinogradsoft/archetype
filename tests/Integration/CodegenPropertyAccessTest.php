<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\PdoTransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

class ReviewPerson
{
    public int $id;
    public string $name;
}

final class ValidReviewPerson extends ReviewPerson
{
    public int $calls = 0;

    public function recordName(string $name): void
    {
        ++$this->calls;
        $this->name = $name;
    }
}

final class ConstructedPerson extends ReviewPerson
{
    public function __construct(string $name)
    {
        $this->name = strtoupper($name);
    }
}

final class NamedProjection
{
    public int $id;
    public string $name { get => $this->text; }
    private string $text;

    public function __construct(string $name)
    {
        $this->text = $name;
    }
}

interface PartialPeople
{
    public function read(): array;
}

final class ReviewAssignment
{
    public int $id;
    public ConstructedPerson $reviewer;
}

class PersonWithProtectedSetter extends ReviewPerson
{
    public int $calls = 0;

    protected function recordName(string $name, string $suffix = '!'): void
    {
        ++$this->calls;
        $this->name = $name . $suffix;
    }
}

final class ChildPerson extends PersonWithProtectedSetter {}

final class RefreshPerson extends ReviewPerson
{
    public array $events = [];

    public function __construct(string $name)
    {
        $this->events[] = 'construct';
        $this->name = $name;
    }

    private function recordName(string ...$names): void
    {
        $this->events[] = 'set';
        $this->name = $names[0];
    }

    public function getName(string $suffix = ''): string
    {
        $this->events[] = 'get';
        return $this->name . $suffix;
    }
}

final class DynamicPerson extends ReviewPerson
{
    public array $events = [];
    public array $values = [];

    private function getName(): string
    {
        throw new \LogicException('A public snapshot read must dispatch through __call');
    }

    private function readKey(int $offset): int
    {
        return $this->id + $offset;
    }

    public function __call(string $method, array $args): string
    {
        $this->events[] = $method;
        return match ($method) {
            'recordName' => $this->name = $args[0],
            'getName' => $this->name,
        };
    }

    public function __set(string $property, mixed $value): void
    {
        $this->events[] = "set {$property}";
        $this->values[$property] = $value;
    }

    public function __get(string $property): mixed
    {
        $this->events[] = "get {$property}";
        return $this->values[$property];
    }
}

interface ReviewPersonRepo
{
    public function read(int $id): ?ReviewPerson;
}

final class ReportFailure extends \Exception {}

interface FailureRepo
{
    public function read(): array;
}

interface ValidReviewPersonRepo
{
    public function read(int $id): ?ValidReviewPerson;
}

interface ChildPersonRepo
{
    public function read(int $id): ?ChildPerson;
}

interface ConstructedPersonRepo
{
    public function read(int $id): ?ConstructedPerson;
}

interface RefreshPersonRepo
{
    public function read(int $id): ?RefreshPerson;
}

interface DynamicPersonRepo
{
    public function read(int $id): ?DynamicPerson;
}

final class ReferencedPerson extends ReviewPerson
{
    public function __construct(int &$id)
    {
        $this->id = ++$id;
    }

    public function setId(int &$id): void
    {
        $this->id = ++$id;
    }
}

interface ReferencedPersonRepo
{
    public function read(int $id): ?ReferencedPerson;
}

final class CodegenPropertyAccessTest extends TestCase
{
    private function xml(string $type, string $map = '', string $select = ''): string
    {
        $prefix = (new \ReflectionClass($type))->getShortName();
        return <<<XML
            <mapper namespace="Test\Access" classPrefix="{$prefix}" interface="{$type}Repo">
              <resultMap id="Person" type="{$type}" {$map}>
                <id column="id" property="id"/>
                <result column="name" property="name" writeAccess="setter" setter="recordName"/>
              </resultMap>
              <select id="read" resultMap="Person" {$select}>
                SELECT #{id} AS id, 'test' AS name
              </select>
            </mapper>
            XML;
    }

    public function testMissingSetterIsReportedAtTheFieldBeforeGeneration(): void
    {
        try {
            (new MappingCompiler())->compileXml($this->xml(ReviewPerson::class));
            self::fail('Generation would call an undefined setter');
        } catch (MappingException $error) {
            self::assertSame('resultMap', $error->definitionKind);
            self::assertSame('Person', $error->definitionId);
            self::assertSame(4, $error->xmlLine);
            self::assertSame(2, $error->lineOffset);
            self::assertStringContainsString('Person', $error->getMessage());
            self::assertStringContainsString('name', $error->getMessage());
            self::assertStringContainsString('ReviewPerson::recordName() does not exist', $error->getMessage());
        }
    }

    public function testConfiguredSetterReceivesTheColumnOnce(): void
    {
        $person = $this->read($this->xml(ValidReviewPerson::class));
        self::assertInstanceOf(ValidReviewPerson::class, $person);
        self::assertSame(42, $person->id);
        self::assertSame('test', $person->name);
        self::assertSame(1, $person->calls);
    }

    public function testBoundHydrationCanCallAnInheritedProtectedSetter(): void
    {
        $person = $this->read($this->xml(ChildPerson::class));
        self::assertInstanceOf(ChildPerson::class, $person);
        self::assertSame('test!', $person->name);
        self::assertSame(1, $person->calls);
    }

    public static function inaccessibleInternalProperties(): iterable
    {
        yield 'protected write with public getter' => [\Exception::class, 'message', 'none', 'readAccess="getter"', 'write'];
        yield 'protected write on completion' => [\Exception::class, 'message', 'explicit', 'readAccess="getter"', 'write'];
        yield 'protected read after construction' => [\Exception::class, 'message', 'explicit', '', 'read'];
        yield 'public readonly property' => [\Deprecated::class, 'message', 'none', '', 'write'];
        yield 'private parent property' => [ReportFailure::class, 'previous', 'none', 'readAccess="getter"', 'write'];
    }

    /** @dataProvider inaccessibleInternalProperties */
    public function testInternalPropertyNeedsPublicAccess(
        string $type, string $property, string $mode, string $access, string $operation,
    ): void {
        try {
            (new MappingCompiler())->compileXml($this->failureXml($type, $property, $mode, $access, $operation === 'read'));
            self::fail('A closure cannot access this internal property');
        } catch (MappingException $error) {
            self::assertSame('Failure', $error->definitionId);
            self::assertSame($property, $error->definitionProperty);
            self::assertSame(4, $error->xmlLine);
            self::assertStringContainsString("Cannot {$operation} instance property {$type}::\${$property}", $error->getMessage());
        }
    }

    /** @requires extension pdo_sqlite */
    public function testInternalConstructorAndBoundSubclassCanUseTheSamePublicGetter(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        foreach (['explicit' => \Exception::class, 'none' => ReportFailure::class] as $mode => $type) {
            $xml = $this->failureXml($type, 'message', $mode, 'readAccess="getter"', $mode === 'explicit');
            $failure = $this->mapper($xml, $db)->read()[0];
            self::assertSame($type, $failure::class);
            self::assertSame('failed', $failure->getMessage());
        }
    }

    private function failureXml(string $type, string $property, string $mode, string $access, bool $detached): string
    {
        $options = $detached ? 'noIdentity="true"' : '';
        $constructor = $mode === 'explicit' ? '<constructor><arg property="message"/></constructor>' : '';
        return <<<XML
            <mapper namespace="Test\Access" classPrefix="Internal{$mode}" interface="Test\Integration\FailureRepo">
              <resultMap id="Failure" type="{$type}" constructor="{$mode}">
                {$constructor}
                <id property="{$property}" column="message" {$access}/>
              </resultMap>
              <select id="read" resultMap="Failure" {$options}>SELECT 'failed' AS message</select>
            </mapper>
            XML;
    }

    public function testSetterAfterConstructionNeedsPublicAccess(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('ChildPerson::recordName()');
        (new MappingCompiler())->compileXml($this->xml(ChildPerson::class, 'constructor="auto"'));
    }

    public function testDetachedConstructorDoesNotNeedASetterButLockedRefreshDoes(): void
    {
        $person = $this->read($this->xml(ConstructedPerson::class, 'constructor="auto"', 'noIdentity="true"'));
        self::assertSame('TEST', $person->name);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('ConstructedPerson::recordName()');
        (new MappingCompiler())->compileXml($this->xml(ConstructedPerson::class, 'constructor="auto"', 'lock="update"'));
    }

    private function fullRead(string $type, string $mode, string $write): string
    {
        $args = $mode === 'explicit' ? '<constructor><arg property="name"/></constructor>' : '';
        return <<<XML
            <mapper namespace="Test\Access" classPrefix="Complete{$mode}" interface="Test\Integration\PartialPeople">
              <resultMap id="Full" type="{$type}" constructor="{$mode}">
                {$args}
                <id property="id" column="id"/>
                <result property="name" column="name" {$write}/>
              </resultMap>
              <select id="read" resultMap="Full">SELECT 3 AS id, 'Ann' AS name</select>
            </mapper>
            XML;
    }

    public static function partialConstructors(): iterable
    {
        foreach (['auto', 'explicit'] as $mode) {
            yield "{$mode} missing setter" => [$mode, ConstructedPerson::class,
                'writeAccess="setter" setter="recordName"', 'ConstructedPerson::recordName()'];
            yield "{$mode} get-only" => [$mode, NamedProjection::class, '', 'NamedProjection::$name'];
        }
    }

    /** @dataProvider partialConstructors */
    public function testTrackedReadsRequireWritableConstructorFieldsEvenWithoutALock(
        string $mode, string $type, string $write, string $message,
    ): void {
        try {
            (new MappingCompiler())->compileXml($this->fullRead($type, $mode, $write));
        } catch (MappingException $error) {
            self::assertSame('Full', $error->definitionId);
            self::assertSame('name', $error->definitionProperty);
            self::assertStringContainsString($message, $error->getMessage());
            return;
        }
        self::fail('Identity completion would write an inaccessible field');
    }

    public function testJoinedReadChecksConstructorFieldsOfTheManagedChild(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('ConstructedPerson::recordName() does not exist');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Access" classPrefix="Joined" interface="Test\Integration\PartialPeople">
              <resultMap id="Assignment" type="Test\Integration\ReviewAssignment">
                <id property="id" column="id"/>
                <association property="reviewer" resultMap="Reviewer" columnPrefix="r_"/>
              </resultMap>
              <resultMap id="Reviewer" type="Test\Integration\ConstructedPerson" constructor="auto">
                <id property="id" column="id"/>
                <result property="name" column="name" writeAccess="setter" setter="recordName"/>
              </resultMap>
              <select id="read" resultMap="Assignment">SELECT 1 AS id, 3 AS r_id, 'Ann' AS r_name</select>
            </mapper>
            XML);
    }

    public function testNonLockingCompletionUsesTheBoundSetterOnlyForMissingFields(): void
    {
        foreach (['auto', 'explicit'] as $mode) {
            $db = new PdoClient(new SqliteAccess([]));
            $session = new SessionContext();
            $narrow = $this->mapper(<<<XML
                <mapper namespace="Test\Access" classPrefix="Narrow{$mode}" interface="Test\Integration\PartialPeople">
                  <resultMap id="IdOnly" type="Test\Integration\RefreshPerson">
                    <id property="id" column="id"/>
                  </resultMap>
                  <select id="read" resultMap="IdOnly">SELECT 3 AS id</select>
                </mapper>
                XML, $db, $session);
            $xml = $this->fullRead(RefreshPerson::class, $mode, 'writeAccess="setter" setter="recordName"');
            $mapper = $this->mapper($xml, $db, $session);
            $person = $narrow->read()[0];
            self::assertSame([], $person->events);
            self::assertSame($person, $mapper->read()[0]);
            self::assertSame('Ann', $person->name);
            $person->name = 'edited';
            self::assertSame($person, $mapper->read()[0]);
            self::assertSame('edited', $person->name);
            self::assertSame(['set'], $person->events);
        }
    }

    public function testRefreshUsesTheBoundSetterOnceAndSnapshotsEachReadOnce(): void
    {
        $tx = new PdoTransactionExecutor('default', new \PDO('sqlite::memory:'));
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->expects(self::exactly(2))->method('select')->willReturnOnConsecutiveCalls(
            [['id' => 42, 'name' => 'first']], [['id' => 42, 'name' => 'second']],
        );
        $xml = $this->xml(RefreshPerson::class, 'constructor="auto"', 'lock="update"');
        $mapper = $this->mapper(str_replace('setter="recordName"', 'setter="recordName" readAccess="getter"', $xml), $client);
        $tx->beginTransaction();
        try {
            $person = $mapper->read(42);
            self::assertSame(['construct', 'get'], $person->events);
            self::assertSame($person, $mapper->read(42));
            self::assertSame('second', $person->name);
            self::assertSame(['construct', 'get', 'get', 'set', 'get'], $person->events);
        } finally {
            $tx->rollBack();
        }
    }

    public function testExplicitAndImplicitMagicAccessDoNotFallBackToOtherMethods(): void
    {
        $xml = str_replace(
            ['setter="recordName"', '</resultMap>', 'AS name'],
            ['setter="recordName" readAccess="getter"', '<result column="v" property="extra"/></resultMap>', 'AS name, 7 AS v'],
            $this->xml(DynamicPerson::class),
        );
        $person = $this->read($xml);
        self::assertSame('test', $person->name);
        self::assertSame(['extra' => 7], $person->values);
        self::assertSame(['recordName', 'set extra', 'getName', 'get extra'], $person->events);
    }

    public function testBoundIdCheckSeesThePrivateMethodBeforeMagicDispatch(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('DynamicPerson::readKey() must be callable without arguments');
        (new MappingCompiler())->compileXml(str_replace(
            'property="id"', 'property="id" readAccess="getter" getter="readKey"', $this->xml(DynamicPerson::class),
        ));
    }

    public static function referenceCalls(): iterable
    {
        yield 'bound setter' => ['BySetter', '', 'writeAccess="setter"'];
        yield 'constructor' => ['ByConstructor', 'constructor="auto"', ''];
        yield 'cast then bound setter' => ['CastBySetter', '', 'cast="int" writeAccess="setter"'];
        yield 'cast then constructor' => ['CastByConstructor', 'constructor="auto"', 'cast="int"'];
    }

    /** @dataProvider referenceCalls */
    public function testByReferenceArgumentsCannotReplaceTheIdentityBeingChecked(string $prefix, string $map, string $id): void
    {
        $xml = str_replace(
            ['classPrefix="ReferencedPerson"', 'property="id"', 'writeAccess="setter" setter="recordName"'],
            ['classPrefix="' . $prefix . '"', 'property="id" ' . $id, ''],
            $this->xml(ReferencedPerson::class, $map),
        );
        if (str_contains($id, 'cast=')) {
            $xml = str_replace('#{id} AS id', 'CAST(#{id} AS TEXT) AS id', $xml);
        }
        $mapper = $this->mapper($xml, new PdoClient(new SqliteAccess([])));
        $registry = new MapperRegistry([ReferencedPerson::class => $mapper], $mapper->sessionContext());
        try {
            $registry->getMapper(ReferencedPerson::class)->read(42);
            self::fail('The caller must retain the original 42 for the identity check');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('changes identity for id', $error->getMessage());
        }
        self::assertSame([], $registry->getIdentityMap()->getAll());
    }

    private function read(string $xml): ReviewPerson
    {
        $person = $this->mapper($xml, new PdoClient(new SqliteAccess([])))->read(42);
        self::assertInstanceOf(ReviewPerson::class, $person);
        return $person;
    }

    private function mapper(string $xml, Client $client, SessionContext $session = new SessionContext()): object
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $registry = $mapping->symbols->registry;
        return $registry::create($clients, $session);
    }
}
