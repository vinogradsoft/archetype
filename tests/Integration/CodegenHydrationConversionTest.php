<?php
declare(strict_types=1);

namespace Test\Integration\Hydration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\ScalarType;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\PropertyAccessHelper;
use Archetype\Codegen\Runtime\ResultMapHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\SqliteAccess;

final class Observation
{
    public int $id;
    public ?float $temperature;
    public ?string $code;
    public ?bool $active;
    public ?Reading $reading;
}

final class Reading
{
    public ?string $label;
    public ?int $count;
}

final class LabelConverter
{
    public static array $calls = [];

    public function from(string $value): ?string
    {
        self::$calls[] = ['from', $value, $this];
        return $value === '-' ? null : strtoupper($value);
    }

    public function to(?string $value): string
    {
        self::$calls[] = ['to', $value, $this];
        return strtolower($value ?? 'empty');
    }
}

interface Observations
{
    public function read(string $id): Observation;
    public function active(?string $value): ?bool;
    public function bind(Reading $reading): array;
    public function flag(Observation $item): int;
    public function threshold(Observation $item): float;
}

final class CodegenHydrationConversionTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\Hydration" classPrefix="Weather" interface="Test\Integration\Hydration\Observations">
          <embeddableMap id="Reading" type="Test\Integration\Hydration\Reading" nullIfAll="true">
            <result property="label" column="label" converter="Test\Integration\Hydration\LabelConverter"/>
            <result property="count" column="total" cast="int" required="true"/>
          </embeddableMap>
          <resultMap id="Observation" type="Test\Integration\Hydration\Observation">
            <id property="id" column="id" cast="int"/>
            <result property="temperature" column="temp" cast="float"/>
            <result property="code" column="station" cast="string"/>
            <result property="active" column="flag" cast="bool"/>
            <embeddable property="reading" map="Reading" columnPrefix="r_"/>
          </resultMap>
          <propertyMap id="Input" type="Test\Integration\Hydration\Reading">
            <property name="label" converter="Test\Integration\Hydration\LabelConverter"/>
          </propertyMap>
          <propertyMap id="Filter" type="Test\Integration\Hydration\Observation">
            <property name="active" cast="int"/>
            <property name="temperature" cast="strict:float"/>
          </propertyMap>
          <select id="read" resultMap="Observation">
            SELECT #{id} AS id, '12.5' AS temp, 24 AS station, 'false' AS flag, NULL AS r_label, NULL AS r_total
          </select>
          <select id="active" resultType="bool">SELECT #{value}</select>
          <select id="bind" resultType="array">SELECT #{reading.label} AS label</select>
          <select id="flag" resultType="int">SELECT #{item.active}</select>
          <select id="threshold" resultType="float">SELECT #{item.temperature}</select>
        </mapper>
        XML;

    private const array ROW = ['id' => '7', 'temp' => null, 'station' => null, 'flag' => null, 'r_label' => null, 'r_total' => null];

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml(self::XML)));
    }

    private function mapper(?SessionContext $context = null, ?callable $logger = null): WeatherMapper
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([]), $logger));
        return WeatherRegistry::create($clients, $context ?? new SessionContext());
    }

    public function testOnlySimpleCastsAreInlinedInTheHydratorAndEmbeddedBuilder(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $fields = $mapping->objects->results['Observation']->properties;
        self::assertSame(ScalarType::Bool, $mapping->select('active')->scalarCast);
        self::assertSame($mapping->select('active')->scalarCast, $fields['active']->scalarCast);
        self::assertNull($mapping->select('bind')->scalarCast);
        self::assertSame(ScalarType::Int, $mapping->objects->embedded['Reading']->properties['count']->scalarCast);
        self::assertNull($mapping->objects->embedded['Reading']->properties['label']->scalarCast);
        $files = (new StubGenerator())->generate($mapping)->all();
        $source = new GeneratedClassSource(
            $files['Test/Integration/Hydration/WeatherObjectConstructor.php'], $mapping->symbols->objectConstructor,
        );
        $hydrator = $source->privateMethod('hydratorObservation');
        self::assertStringNotContainsString('ResultMapHelper', $hydrator);
        foreach (['id' => 'int', 'temperature' => 'float', 'code' => 'string', 'active' => 'bool'] as $field => $type) {
            self::assertStringContainsString("\$val_{$field} = ({$type})(\$val_{$field});", $hydrator);
        }
        $part = $source->privateMethod('buildEmbeddableForReading');
        self::assertStringContainsString('new \Test\Integration\Hydration\Reading()', $part);
        self::assertStringContainsString('$val_count = (int)($val_count);', $part);
        self::assertStringContainsString('ResultMapHelper::convertValue(', $part);
        self::assertStringNotContainsString('::castValue(', $part);
    }

    /** @requires extension pdo_sqlite */
    public function testScalarCastsPreserveKeysAndSnapshotsThroughTheMapper(): void
    {
        $queries = [];
        $context = new SessionContext();
        $mapper = $this->mapper($context, static function (string $kind, string $sql, ?array $bindings) use (&$queries): void {
            $queries[] = [$kind, $bindings];
        });
        foreach (['007', 'invalid', '0'] as $invalid) {
            try {
                $mapper->read($invalid);
                self::fail('A lossy cast must not publish an identity.');
            } catch (\UnexpectedValueException $error) {
                self::assertSame('Conversion changes identity for id', $error->getMessage());
            }
            self::assertSame([], $context->identityMap->getAll());
            self::assertNull($context->snapshotMap->get(Observation::class, $invalid));
        }
        $item = $mapper->read('7');
        self::assertSame($item, $mapper->read('7'));
        self::assertSame($item, $context->identityMap->get(Observation::class, '7'));
        $values = ['id' => 7, 'temperature' => 12.5, 'code' => '24', 'active' => true];
        self::assertSame($values + ['reading' => null], (array)$item);
        self::assertSame($values, $context->snapshotMap->get(Observation::class, '7'));
        self::assertSame($item->active, $mapper->active('false'));
        self::assertFalse($mapper->active('0'));
        self::assertNull($mapper->active(null));
        self::assertSame([
            ['select', ['id' => '007']], ['select', ['id' => 'invalid']], ['select', ['id' => '0']],
            ['select', ['id' => '7']], ['select', ['id' => '7']], ['select', ['value' => 'false']],
            ['select', ['value' => '0']], ['select', ['value' => null]],
        ], $queries);
    }

    /** @requires extension pdo_sqlite */
    public function testRawNullsRequiredValuesAndConverterStateInBothDirections(): void
    {
        LabelConverter::$calls = [];
        $builder = new WeatherObjectConstructor();
        $item = $builder->buildForObservation(self::ROW);
        self::assertSame([7, null, null, null, null], array_values((array)$item));
        $row = ['r_label' => 'ok', 'flag' => '0'] + self::ROW;
        unset($row['r_total']);
        try {
            $builder->hydrateForObservation($item, $row);
            self::fail('A missing alias must fail even in an optional embeddable.');
        } catch (\RuntimeException $error) {
            self::assertSame('Missing column: r_total', $error->getMessage());
        }
        self::assertNull($item->active);
        self::assertSame([], LabelConverter::$calls);

        // A non-null label converted to null must not turn the entire object into null.
        try {
            $builder->hydrateForObservation($item, ['r_label' => '-'] + self::ROW);
            self::fail('The count is required on a non-empty row.');
        } catch (\RuntimeException $error) {
            self::assertSame('Missing required field: count', $error->getMessage());
        }
        $builder->hydrateForObservation($item, $row + ['r_total' => '0']);
        self::assertFalse($item->active);
        self::assertSame(['OK', 0], [$item->reading->label, $item->reading->count]);

        $mapper = $this->mapper();
        self::assertSame([['label' => 'ok']], $mapper->bind($item->reading));
        $builder->hydrateForObservation($item, ['r_total' => '8'] + self::ROW);
        self::assertNull($item->reading->label);
        self::assertSame([['label' => 'empty']], $mapper->bind($item->reading));
        $read = LabelConverter::$calls[0][2];
        $write = LabelConverter::$calls[2][2];
        self::assertNotSame($read, $write);
        self::assertSame([
            ['from', '-', $read], ['from', 'ok', $read], ['to', 'OK', $write], ['to', null, $write],
        ], LabelConverter::$calls);
    }

    /** @requires extension pdo_sqlite */
    public function testSqlParameterCastsReceiveNullEvenWhenHydrationSkipsIt(): void
    {
        $mapper = $this->mapper();
        $item = (new WeatherObjectConstructor())->buildForObservation(self::ROW);
        self::assertNull($item->active);
        self::assertSame(0, $mapper->flag($item));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Strict float cast failed for value: null');
        $mapper->threshold($item);
    }

    public function testReadAcceptsAWriteOnlyConverterButRejectsMissingMethods(): void
    {
        $oneWay = new class {
            public function to(string $value): string { return strtoupper($value); }
        };
        self::assertSame('VALUE', ResultMapHelper::convertValue($oneWay::class, 'value'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Converter 'stdClass' must define from() or to()");
        ResultMapHelper::convertValue(\stdClass::class, 'value');
    }

    public function testWriteRequiresToEvenWhenFromIsAvailable(): void
    {
        $readOnly = new class {
            public function from(?string $value): ?string { return $value; }
        };
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('::to()');
        PropertyAccessHelper::convertValue($readOnly::class, null);
    }
}
