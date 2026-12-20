<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

interface AccessRows
{
    public function rows(): array;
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
        self::assertSame('getValue', $plan->properties['value']->getter);
        self::assertNull($plan->properties['id']->setter);
        self::assertNull($plan->properties['id']->getter);

        $reflection = 'readAccess="reflection" writeAccess="reflection"';
        $plan = $this->compile('property="value"', $reflection, $mapper)->objects->results['Row'];
        self::assertNull($plan->properties['value']->setter);
        self::assertNull($plan->properties['value']->getter);
    }

    public function testUnknownTypeKeepsItsExplicitMethods(): void
    {
        $plan = $this->compile(
            'property="value" readAccess="getter" getter="read" writeAccess="setter" setter="record"',
            type: 'Application\ExternalRow',
        )->objects->results['Row'];
        self::assertSame('read', $plan->properties['value']->getter);
        self::assertSame('record', $plan->properties['value']->setter);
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
        self::assertNull($compiler->compileXml($unusedGetter)->objects->embedded['Nested']->properties['value']->setter);
    }
}
