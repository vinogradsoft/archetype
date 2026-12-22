<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Planning\PropertyReadKind;
use PHPUnit\Framework\TestCase;

interface AccessRows
{
    public function rows(): array;
}

interface AccessInputs
{
    public function values(AccessRow $known, \Application\ExternalRow $other): array;
}

class AccessParent
{
    private function hidden(string $value): void {}
}

final class AccessRow extends AccessParent
{
    public int $id;
    public string $value;
    public static string $shared;
    public string $computed { get => $this->value; }
    public string $input { set { $this->value = $value; } }

    public static function writeStatic(string $value): void {}
    public function writeNone(): void {}
    public function writeTwo(string $value, int $other): void {}
    public function readOne(string $argument): string { return $argument; }
    protected function readHidden(): string { return $this->value; }
    private function setValue(string ...$parts): void { $this->value = implode('', $parts); }
    public function getValue(string $suffix = ''): string { return $this->value . $suffix; }
}

final class AccessEnvelope
{
    public int $id;
    public AccessRow $row;
}

final class PropertyAccessPlanTest extends TestCase
{
    private function compile(string $field, string $map = '', string $mapper = '', string $type = AccessRow::class): CompiledMapping
    {
        return (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\Access" interface="Test\Unit\AccessRows" {$mapper}>
              <resultMap id="Row" type="{$type}" {$map}>
                <id column="id" property="id" readAccess="reflection" writeAccess="reflection"/>
                <result column="v" {$field}/>
              </resultMap>
              <select id="rows" resultMap="Row">SELECT 1 AS id, 'v' AS v</select>
            </mapper>
            XML);
    }

    public static function invalidFields(): iterable
    {
        foreach (['hidden', 'writeStatic', 'writeNone', 'writeTwo'] as $method) {
            yield $method => ['property="value" writeAccess="setter" setter="' . $method . '"', "::{$method}()"];
        }
        foreach (['absent', 'readOne', 'readHidden', 'writeStatic'] as $method) {
            yield 'read ' . $method => ['property="value" readAccess="getter" getter="' . $method . '"', "::{$method}()"];
        }
        yield 'unknown field' => ['property="missing"', '::$missing'];
        yield 'static field' => ['property="shared"', '::$shared'];
        yield 'get-only hook' => ['property="computed"', '::$computed'];
        yield 'set-only hook in snapshot' => ['property="input"', '::$input'];
    }

    /** @dataProvider invalidFields */
    public function testRejectsImpossibleAccessOnTheSelectedPath(string $field, string $member): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(AccessRow::class . $member);
        $this->compile($field);
    }

    public function testMapAndFieldOverridesSelectOnlyTheRequiredMethods(): void
    {
        $mapper = 'readAccess="getter" writeAccess="setter"';
        $plan = $this->compile('property="value"', mapper: $mapper)->objects->results['Row'];
        self::assertSame('setValue', $plan->properties['value']->setter);
        self::assertSame('getValue', $plan->paths['value']->method);
        self::assertNull($plan->properties['id']->setter);
        self::assertNull($plan->paths['id']->method);

        $reflection = 'readAccess="reflection" writeAccess="reflection"';
        $plan = $this->compile('property="value"', $reflection, $mapper)->objects->results['Row'];
        self::assertNull($plan->properties['value']->setter);
        self::assertNull($plan->paths['value']->method);
    }

    public function testUnknownTypeKeepsItsExplicitMethods(): void
    {
        $plan = $this->compile(
            'property="value" readAccess="getter" getter="read" writeAccess="setter" setter="record"',
            type: 'Application\ExternalRow',
        )->objects->results['Row'];
        self::assertSame('read', $plan->paths['value']->method);
        self::assertSame('record', $plan->properties['value']->setter);
    }

    public function testSqlInferenceAndUnknownArgumentsKeepTheirOwnAccessRules(): void
    {
        $compiled = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Access" interface="Test\Unit\AccessInputs">
              <resultMap id="Known" type="Test\Unit\AccessRow">
                <result property="value" column="v"/>
              </resultMap>
              <resultMap id="Other" type="Application\ExternalRow">
                <result property="value" column="v" readAccess="getter" getter="read"/>
              </resultMap>
              <select id="values" resultMap="Known">SELECT #{known.value} AS v WHERE #{other.value} IS NOT NULL</select>
            </mapper>
            XML);
        $inputs = $compiled->select('values')->bindings->inputs;
        $plans = $compiled->objects->results;
        self::assertSame('getValue', $inputs['known.value']->read->method);
        self::assertSame(PropertyReadKind::Property, $plans['Known']->paths['value']->kind);
        self::assertSame(PropertyReadKind::Reflection, $plans['Known']->paths['value']->access(typeKnown: false));
        self::assertSame(PropertyReadKind::Dynamic, $inputs['other.value']->read->kind);
        self::assertSame('read', $plans['Other']->paths['value']->method);
        self::assertSame(PropertyReadKind::Getter, $plans['Other']->paths['value']->access(typeKnown: false));
    }

    public function testEmbeddedBuilderCallsItsSetterOutsideTheClass(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Access" interface="Test\Unit\AccessRows">
              <embeddableMap id="Nested" type="Test\Unit\AccessRow" readAccess="getter">
                <result column="v" property="value" writeAccess="setter"/>
              </embeddableMap>
              <resultMap id="Envelope" type="Test\Unit\AccessEnvelope">
                <id column="id" property="id"/>
                <embeddable property="row" map="Nested"/>
              </resultMap>
              <select id="rows" resultMap="Envelope">SELECT 1 AS id, 'v' AS v</select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        try {
            $compiler->compileXml($xml);
            self::fail('The nested builder cannot call a private method');
        } catch (MappingException $error) {
            self::assertSame('embeddableMap', $error->definitionKind);
            self::assertSame('Nested', $error->definitionId);
            self::assertSame(3, $error->xmlLine);
            self::assertStringContainsString('AccessRow::setValue()', $error->getMessage());
        }
        $unusedGetter = str_replace('writeAccess="setter"', 'readAccess="getter" getter="absent"', $xml);
        $plan = $compiler->compileXml($unusedGetter)->objects->embedded['Nested'];
        self::assertNull($plan->properties['value']->setter);
        self::assertSame([], $plan->paths);
    }
}
