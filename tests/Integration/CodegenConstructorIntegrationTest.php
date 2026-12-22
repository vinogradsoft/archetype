<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final readonly class LabelPair
{
    public function __construct(public string $displayName, public string $display_name) {}
}

final readonly class LabelRecord
{
    public function __construct(public string $displayName, public string $display_name, public LabelPair $labels) {}
}

interface LabelRepository
{
    public function labels(): array;
}

final class CountedLabel
{
    public static array $calls = [];
    public string $source = 'default';

    public function __construct(public string $second, public string $first)
    {
        self::$calls[] = [$second, $first];
        $this->source = 'constructor';
    }
}

class EmptyConstructor
{
    public static int $calls = 0;
    public int $id;

    public function __construct()
    {
        ++self::$calls;
    }
}

final class InheritedConstructor extends EmptyConstructor {}

final class Receipt
{
    public readonly int $id;
    public array $events = ['initial'];
    public string $name {
        set {
            $this->events[] = 'hook';
            $this->name = $value;
        }
    }

    private function setName(string $value): void
    {
        $this->events[] = 'setter';
        $this->name = $value;
    }
}

interface ReceiptRepository
{
    public function issue(string $name): Receipt;
}

interface ReportRowRepository
{
    public function read(string $id): ?\stdClass;
    public function issue(string $label): \stdClass;
}

final class CodegenConstructorIntegrationTest extends TestCase
{
    public static function constructorModes(): iterable
    {
        yield 'bypass' => ['none', null, []];
        yield 'signature order' => ['auto', ['second', 'first'], [['B', 'A']]];
        yield 'mapping order' => ['explicit', ['first', 'second'], [['A', 'B']]];
    }

    /** @dataProvider constructorModes */
    public function testConstructorRunsOnlyForCreationInPlannedOrder(string $mode, ?array $arguments, array $calls): void
    {
        $args = $mode === 'explicit'
            ? '<constructor><arg property="first"/><arg property="second"/></constructor>'
            : '';
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\Integration" classPrefix="Counted{$mode}" constructor="auto">
              <resultMap id="Label" type="Test\Integration\CountedLabel" constructor="{$mode}">
                {$args}
                <result property="first" column="a" cast="string"/>
                <result property="second" column="b" cast="string"/>
              </resultMap>
              <resultMap id="Empty" type="Test\Integration\EmptyConstructor">
                <id property="id" column="id" cast="int"/>
              </resultMap>
            </mapper>
            XML);
        self::assertSame($arguments, $mapping->objects->results['Label']->constructor);
        self::assertSame([], $mapping->objects->results['Empty']->constructor);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $builder = new ($mapping->symbols->objectConstructor)();
        CountedLabel::$calls = [];
        EmptyConstructor::$calls = 0;
        $label = $builder->buildForCountedLabel(['a' => 'A', 'b' => 'B']);
        self::assertSame($mode === 'none' ? 'default' : 'constructor', $label->source);
        self::assertSame($mode === 'explicit' ? ['B', 'A'] : ['A', 'B'], [$label->first, $label->second]);
        $builder->hydrateForCountedLabel($label, ['a' => 1, 'b' => 2]);
        self::assertSame(['1', '2'], [$label->first, $label->second]);
        self::assertSame($calls, CountedLabel::$calls);
        $empty = $builder->buildForEmptyConstructor(['id' => '7']);
        $builder->hydrateForEmptyConstructor($empty, ['id' => '8']);
        self::assertSame(8, $empty->id);
        self::assertSame(1, EmptyConstructor::$calls);
    }

    /** @requires extension pdo_sqlite */
    public function testReturningKeepsBoundAccessDefaultsAndHooksWithoutAConstructor(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Issue" interface="Test\Integration\ReceiptRepository">
              <resultMap id="Receipt" type="Test\Integration\Receipt">
                <id property="id" column="id" cast="int"/>
                <result property="name" column="name" writeAccess="setter" cast="string"/>
              </resultMap>
              <insert id="issue" returning="*" resultMap="Receipt">
                INSERT INTO receipts(name) VALUES (#{name})
              </insert>
            </mapper>
            XML);
        self::assertNull($mapping->objects->results['Receipt']->constructor);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE receipts(id INTEGER PRIMARY KEY, name TEXT)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $item = IssueRegistry::create($clients, new SessionContext())->issue('first');
        self::assertSame([1, 'first', ['initial', 'setter', 'hook']], [$item->id, $item->name, $item->events]);
        $builder = new IssueObjectConstructor();
        $builder->hydrateForReceipt($item, ['id' => '1', 'name' => 'second']);
        self::assertSame('second', $item->name);
        self::assertSame(['initial', 'setter', 'hook', 'setter', 'hook'], $item->events);
        try {
            $builder->hydrateForReceipt($item, ['id' => '2', 'name' => 'third']);
            self::fail('A readonly conflict must precede setter calls.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('Receipt::$id', $error->getMessage());
        }
        self::assertSame([1, 'second', 5], [$item->id, $item->name, count($item->events)]);
    }

    public function testDirectAllocationRequiresAKnownConcreteUserClassWithoutAConstructor(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Allocation">
              <resultMap id="Simple" type="Test\Integration\Receipt"><id property="id" column="id"/></resultMap>
              <resultMap id="Unknown" type="Future\Unloaded"><id property="id" column="id"/></resultMap>
              <resultMap id="Internal" type="stdClass"><id property="id" column="id"/></resultMap>
              <resultMap id="Bypass" type="Test\Integration\EmptyConstructor"><id property="id" column="id"/></resultMap>
              <resultMap id="Child" type="Test\Integration\InheritedConstructor"><id property="id" column="id"/></resultMap>
            </mapper>
            XML);
        $generated = (new StubGenerator())->generate($mapping);
        $code = $generated->all()['Test/Integration/AllocationObjectConstructor.php'];
        $source = new GeneratedClassSource($code, $mapping->symbols->objectConstructor);
        $simple = $source->publicMethod('buildForReceipt');
        self::assertStringContainsString('new \Test\Integration\Receipt()', $simple);
        self::assertStringContainsString('($this->hydratorReceipt())', $simple);
        self::assertStringNotContainsString('ReflectionClass', $simple);
        foreach (['Unloaded', 'stdClass', 'EmptyConstructor', 'InheritedConstructor'] as $name) {
            self::assertStringContainsString('newInstanceWithoutConstructor()', $source->publicMethod('buildFor' . $name));
        }

        GeneratedClasses::load($generated);
        EmptyConstructor::$calls = 0;
        $builder = new AllocationObjectConstructor();
        self::assertSame(1, $builder->buildForEmptyConstructor(['id' => 1])->id);
        self::assertSame(2, $builder->buildForInheritedConstructor(['id' => 2])->id);
        self::assertSame(0, EmptyConstructor::$calls);
    }

    public static function stdClassModes(): iterable
    {
        yield 'bypass' => ['none'];
        yield 'no arguments' => ['auto'];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider stdClassModes
     */
    public function testStdClassSupportsReadReturningAndRefill(string $mode): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\Integration" classPrefix="Report{$mode}" interface="Test\Integration\ReportRowRepository">
              <resultMap id="Row" type="stdClass" constructor="{$mode}">
                <id property="id" column="id" cast="int"/>
                <result property="label" column="label" cast="string"/>
              </resultMap>
              <select id="read" resultMap="Row">SELECT id, label FROM reports WHERE id = #{id}</select>
              <insert id="issue" returning="*" resultMap="Row">INSERT INTO reports(label) VALUES (#{label})</insert>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE reports(id INTEGER PRIMARY KEY, label TEXT)');
        $db->insert("INSERT INTO reports VALUES (1, 'first')");
        $queries = [];
        $db->setLogger(static function (string $kind, string $sql) use (&$queries): void {
            $queries[] = $sql;
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $session = new SessionContext();
        $repository = ($mapping->symbols->registry)::create($clients, $session);
        $row = $repository->read('1');
        self::assertInstanceOf(\stdClass::class, $row);
        self::assertSame(['id' => 1, 'label' => 'first'], (array)$row);
        self::assertSame($row, $repository->read('1'));
        self::assertSame($row, $session->identityMap->get(\stdClass::class, '1'));
        self::assertSame((array)$row, $session->snapshotMap->get(\stdClass::class, '1'));
        $issued = $repository->issue('second');
        self::assertSame(['id' => 2, 'label' => 'second'], (array)$issued);
        self::assertCount(3, $queries);
        self::assertStringContainsString('RETURNING *', $queries[2]);

        $builder = new ($mapping->symbols->objectConstructor)();
        $values = ['r_id' => '2', 'r_label' => 42];
        $builder->hydrateForstdClass($issued, $values, 'r_', ['label' => true]);
        self::assertSame('second', $issued->label);
        $builder->hydrateForstdClass($issued, $values, 'r_');
        self::assertSame(['id' => 2, 'label' => '42'], (array)$issued);
        try {
            $builder->hydrateForstdClass($issued, ['id' => '002', 'label' => 'changed']);
            self::fail('Lossy conversion must fail before assignment');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('identity for id', $error->getMessage());
            self::assertSame(['id' => 2, 'label' => '42'], (array)$issued);
        }
    }

    public function testStdClassHydratorCanCallThePrivateEmbeddableBuilder(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="ReportPair">
              <embeddableMap id="Pair" type="Test\Integration\LabelPair" constructor="auto" nullIfAll="true">
                <result property="displayName" column="primary_name"/>
                <result property="display_name" column="alternate_name"/>
              </embeddableMap>
              <resultMap id="Report" type="\stdClass">
                <id property="id" column="id"/>
                <embeddable property="labels" map="Pair" columnPrefix="label_"/>
              </resultMap>
            </mapper>
            XML);
        $generated = (new StubGenerator())->generate($mapping);
        GeneratedClasses::load($generated);
        $builder = new ReportPairObjectConstructor();
        $row = $builder->buildForstdClass(['id' => 1, 'label_primary_name' => 'a', 'label_alternate_name' => 'b']);
        self::assertEquals(new LabelPair('a', 'b'), $row->labels);
        $builder->hydrateForstdClass($row, ['id' => 1, 'label_primary_name' => null, 'label_alternate_name' => null]);
        self::assertNull($row->labels);
        $source = new GeneratedClassSource(
            $generated->all()['Test/Integration/ReportPairObjectConstructor.php'], $mapping->symbols->objectConstructor,
        );
        self::assertStringNotContainsString('Closure::bind', $source->privateMethod('hydratorstdClass'));
    }

    public function testDistinctPropertiesKeepTheirValuesInConstructorsAndEmbeddables(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Label" interface="Test\Integration\LabelRepository" constructor="auto">
              <embeddableMap id="Pair" type="Test\Integration\LabelPair">
                <result property="displayName" column="primary_name"/>
                <result property="display_name" column="alternate_name"/>
              </embeddableMap>
              <resultMap id="Record" type="Test\Integration\LabelRecord">
                <result property="displayName" column="name"/>
                <result property="display_name" column="alias"/>
                <embeddable property="labels" map="Pair" columnPrefix="label_"/>
              </resultMap>
              <select id="labels" resultMap="Record">SELECT * FROM records</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $record = (new LabelObjectConstructor())->buildForLabelRecord([
            'name' => 'a', 'alias' => 'b', 'label_primary_name' => 'c', 'label_alternate_name' => 'd',
        ]);
        self::assertSame(['a', 'b'], [$record->displayName, $record->display_name]);
        self::assertSame(['c', 'd'], [$record->labels->displayName, $record->labels->display_name]);
    }

    public function testConstructorAutoBuildsWithNew(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-constructor.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $objectConstructorPath = 'Archetype/Codegen/User/ExampleConstructor/ExampleConstructorObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);

        $code = $files[$objectConstructorPath];

        $this->assertStringContainsString('private static ?\\Closure $builderUser = null;', $code);
        $this->assertStringContainsString('return ($this->builderUser())($row, $prefix);', $code);
        $this->assertStringContainsString('new \\Archetype\\Codegen\\User\\ExampleConstructor\\User($val_id, $val_name);', $code);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, 'email', \$val_email);",
            $code
        );
    }
}
