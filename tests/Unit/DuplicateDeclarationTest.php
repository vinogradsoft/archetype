<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\DuplicateDeclarationException;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class DuplicateDeclarationTest extends TestCase
{
    public static function members(): iterable
    {
        $type = 'type="Test\Support\WeatherStation"';
        $field = '<result property="id" column="id"/>';
        foreach (['resultMap', 'embeddableMap'] as $kind) {
            yield "{$kind} property" => [
                $kind, $type, $field, '<result property="id" column="t"/>', 'id', "Duplicate {$kind} property: id",
            ];
            yield "{$kind} column" => [
                $kind, $type, $field, '<result property="temperature" column="id"/>', 'temperature', "Duplicate {$kind} column: id",
            ];
            yield "{$kind} constructor" => [
                $kind, $type, '<constructor/>', '<constructor/>', null, 'Duplicate <constructor>',
            ];
            yield "{$kind} argument" => [
                $kind, $type, '<constructor><arg property="id"/>', '<arg property="id"/></constructor>', 'id',
                "Duplicate constructor property 'id'",
            ];
        }
        foreach ([
            'association' => '<association property="id" resultMap="Related"/>',
            'collection' => '<collection property="id" resultMap="Related"/>',
            'embeddable' => '<embeddable property="id" map="Related"/>',
        ] as $kind => $relation) {
            yield "field then {$kind}" => ['resultMap', $type, $field, $relation, 'id', 'Duplicate resultMap property: id'];
            yield "{$kind} then field" => ['resultMap', $type, $relation, $field, 'id', 'Duplicate resultMap property: id'];
        }
        $case = '<case value="a" resultMap="Related"/>';
        $discriminator = '<discriminator column="kind">' . $case . '</discriminator>';
        yield 'discriminator' => ['resultMap', $type, $discriminator, $discriminator, null, 'Duplicate <discriminator>'];
        yield 'case' => [
            'resultMap', $type, '<discriminator column="kind">' . $case, $case . '</discriminator>', null,
            "Duplicate discriminator case 'a'",
        ];
        yield 'relation parameter' => [
            'resultMap', $type, $field, '<collection property="items" select="read" column="{x=id,x=t}"/>',
            'items', "Duplicate column mapping param 'x'",
        ];
        yield 'propertyMap property' => [
            'propertyMap', $type, '<property name="id"/>', '<property name="id"/>', 'id', "Duplicate property 'id'",
        ];
        $write = '<field property="id" column="id"/>';
        yield 'write field' => [
            'writeMap', $type, $write, '<field property="id" column="t"/>', 'id', "Duplicate writeMap property 'id'",
        ];
        yield 'write embeddable' => [
            'writeMap', $type, $write, '<embeddable property="id" map="Related"/>', 'id', "Duplicate writeMap property 'id'",
        ];
        yield 'write column' => [
            'writeMap', $type, $write, '<field property="temperature" column="id"/>', 'temperature', "Duplicate writeMap column 'id'",
        ];
        $filter = '<field name="id" column="id" ops="eq"/>';
        $sort = '<sort name="id" column="id"/>';
        yield 'criteria field' => ['criteria', 'resultMap="Map"', $filter, $filter, 'id', 'Duplicate criteria field: id'];
        yield 'criteria sort' => ['criteria', 'resultMap="Map"', $sort, $sort, 'id', 'Duplicate criteria sort: id'];
        $column = '<field name="id" column="id"/>';
        yield 'projection name' => ['projection', '', $column, '<count name="id" column="*"/>', 'id', "Duplicate name 'id'"];
        yield 'pagination name' => ['pagination', 'mode="keyset"', $column, $column, 'id', "duplicate field name 'id'"];
        yield 'pagination column' => [
            'pagination', 'mode="keyset"', $column, '<field name="temperature" column="id"/>', 'temperature',
            "duplicate column 'id'",
        ];
    }

    /** @dataProvider members */
    public function testMemberConflictIdentifiesTheSecondElement(
        string $kind,
        string $attributes,
        string $first,
        string $second,
        ?string $property,
        string $reason,
    ): void {
        $xml = <<<XML
            <mapper namespace="Demo">
              <{$kind} id="Station" {$attributes}>
                {$first}

                {$second}
              </{$kind}>
            </mapper>
            XML;
        $error = $this->compileError($xml);
        self::assertStringContainsString($reason, $error->description);
        self::assertStringContainsString('Station', $error->description);
        self::assertSame($kind, $error->definitionKind);
        self::assertSame('Station', $error->definitionId);
        self::assertSame($property, $error->definitionProperty);
        self::assertSame(5, $error->xmlLine);
        self::assertSame(3, $error->lineOffset);
    }

    public static function definitions(): iterable
    {
        yield 'resultMap' => ['resultMap', '<resultMap id="Station" type="Test\Support\WeatherStation"/>'];
        yield 'embeddableMap' => ['embeddableMap', '<embeddableMap id="Station" type="Test\Support\WeatherStation"/>'];
        yield 'propertyMap' => ['propertyMap', '<propertyMap id="Station" type="Test\Support\WeatherStation"/>'];
        yield 'writeMap' => ['writeMap', '<writeMap id="Station" type="Test\Support\WeatherStation"/>'];
        yield 'criteria' => ['criteria', '<criteria id="Station" resultMap="Related"/>'];
        yield 'projection' => ['projection', '<projection id="Station"><count name="n" column="*"/></projection>'];
        yield 'pagination' => ['pagination', '<pagination id="Station"/>'];
        yield 'sql' => ['sql', '<sql id="Station">id</sql>'];
    }

    /** @dataProvider definitions */
    public function testDirectCompilationRejectsARepeatedDefinition(string $kind, string $definition): void
    {
        $error = $this->compileError("<mapper namespace=\"Demo\">\n{$definition}\n\n{$definition}\n</mapper>");
        self::assertSame($kind, $error->definitionKind);
        self::assertSame('Station', $error->definitionId);
        self::assertSame(2, $error->definitionOccurrence);
        self::assertSame(4, $error->xmlLine);
        self::assertSame(0, $error->lineOffset);
        self::assertStringContainsString('Duplicate', $error->description);
        self::assertStringContainsString($kind, $error->description);
        self::assertStringContainsString('Station', $error->description);
    }

    public static function profiles(): iterable
    {
        yield 'fallback' => [null];
        yield 'named' => ['pg'];
    }

    /** @dataProvider profiles */
    public function testDirectCompilationRejectsOnlyARepeatedStatementVariant(?string $profile): void
    {
        $attribute = $profile === null ? '' : ' profile="pg"';
        $xml = <<<XML
            <mapper namespace="Demo">
              <select id="read" resultType="array">SELECT 1</select>
              <select id="read" profile="pg" resultType="array">SELECT 2</select>
              <select id="read"{$attribute} resultType="array">SELECT 3</select>
            </mapper>
            XML;
        $error = $this->compileError($xml);
        self::assertSame('read', $error->statementId);
        self::assertSame($profile, $error->statementProfile);
        self::assertSame(4, $error->xmlLine);
        self::assertSame(0, $error->lineOffset);
        self::assertStringContainsString('Duplicate statement id: read (profile ' . ($profile ?? 'fallback') . ')', $error->description);
        $cause = $error->getPrevious();
        self::assertInstanceOf(DuplicateDeclarationException::class, $cause);
        self::assertSame($profile, $cause->profile);
        self::assertSame('read', $cause->value);
    }

    private function compileError(string $xml): MappingException
    {
        try {
            (new MappingCompiler())->compileXml($xml);
            self::fail('Duplicate declaration accepted.');
        } catch (MappingException $error) {
            return $error;
        }
    }
}
