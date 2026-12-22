<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class MapperXmlStructureTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function leaves(): iterable
    {
        $fixtures = [
            'codegen/codegen-user-constructor' => ['resultMap/id', 'resultMap/result'],
            'codegen/codegen-embeddable' => [
                'constructor/arg', 'embeddableMap/result', 'resultMap/embeddable', 'writeMap/field', 'writeMap/embeddable',
            ],
            'codegen/codegen-criteria' => ['criteria/field', 'criteria/sort'],
            'codegen/codegen-projection' => ['projection/field', 'projection/count'],
            'codegen/codegen-pagination-keyset' => ['pagination/field'],
            'codegen/codegen-jti' => ['discriminator/case'],
            'codegen/codegen-secret-policy' => ['propertyMap/property'],
            'codegen/codegen-post-nested-deep' => ['resultMap/association', 'resultMap/collection'],
            'schema/schema-basic' => ['resultMap/index'],
        ];
        foreach ($fixtures as $file => $paths) {
            foreach ($paths as $path) {
                yield $path => [$file, $path];
            }
        }
    }

    /** @dataProvider leaves */
    public function testLeafContentsAreNeverSilentlyDiscarded(string $file, string $path): void
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->load(__DIR__ . "/../fixtures/xml/{$file}.xml", LIBXML_NONET));
        $leaf = (new \DOMXPath($doc))->query('//' . $path)->item(0);
        self::assertInstanceOf(\DOMElement::class, $leaf);
        $parser = new MapperXmlParser();
        $leaf->appendChild($doc->createComment('formatting'));
        $leaf->appendChild($doc->createTextNode("\n  "));
        $parser->parseDraft($doc->saveXML());

        foreach ([$doc->createElement('extra'), $doc->createCDATASection('typo'), $doc->createTextNode('typo')] as $child) {
            $leaf->appendChild($child);
            try {
                $parser->parseDraft($doc->saveXML());
                self::fail("Ignored {$child->nodeName} in {$path}");
            } catch (MappingException $error) {
                self::assertStringContainsString("<{$leaf->tagName}> must be empty", $error->getMessage());
                self::assertStringContainsString('XML line', $error->getMessage());
            }
            $leaf->removeChild($child);
        }
    }

    public function testAccidentallyNestedFieldFailsCompilation(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-user-constructor.xml');
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('<result> must be empty');
        (new MappingCompiler())->compileXml(str_replace(
            ['column="name"/>', 'column="email"/>'],
            ['column="name">', 'column="email"/></result>'],
            $xml,
        ));
    }

    public function testInactiveFetchProfileCannotHideInvalidStructure(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('<collection> must be empty');
        (new MapperXmlParser())->parseDraft(<<<'XML'
<mapper namespace="Probe">
    <resultMap id="Owner" type="Probe\Owner">
        <collection property="items" fetchProfile="detail"><extra/></collection>
    </resultMap>
</mapper>
XML, fetchProfile: 'summary');
    }

    /** @dataProvider strayText */
    public function testOnlySqlMayContainMixedContent(string $body, string $parent): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unexpected content in <{$parent}>");
        (new MapperXmlParser())->parseDraft('<mapper namespace="Probe">' . $body . '</mapper>');
    }

    public static function strayText(): iterable
    {
        yield ['extra', 'mapper'];
        yield ['<criteria id="Names" resultMap="User"><![CDATA[extra]]></criteria>', 'criteria'];
        yield ['<resultMap id="A" type="Probe\A">extra</resultMap>', 'resultMap'];
        yield ['<resultMap id="A" type="Probe\A"><constructor>extra</constructor></resultMap>', 'constructor'];
        yield ['<select id="find">SELECT <?mistake typo?> 1</select>', 'select'];
    }

    public static function brokenUnusedFragments(): iterable
    {
        yield 'typo' => ['<iff test="x"/>', 'Nested tag'];
        yield 'bind content' => ['<bind name="x" value="1"><if test="x"/></bind>', '<bind> must be empty'];
        yield 'bad include' => ['<include refid="typo"/>', 'Unknown <sql> fragment'];
        yield 'recursion' => ['<if test="flag"><include refid="unused"/></if>', 'Circular <include>'];
        yield 'choice' => ['<choose><otherwise>1</otherwise></choose>', 'requires at least one <when>'];
    }

    /** @dataProvider brokenUnusedFragments */
    public function testFragmentsValidateStructureEvenBeforeTheirFirstUse(string $content, string $expected): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($expected);
        (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Probe">
  <sql id="unused">{$content}</sql>
  <select id="read" resultType="array">SELECT 1</select>
</mapper>
XML);
    }

    public function testUnusedTextCanBePartOfAPlaceholderOrLiteral(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Probe">
  <sql id="partial">#{</sql>
  <sql id="another"><include refid="partial"/>'</sql>
  <select id="read" resultType="array">SELECT 1</select>
</mapper>
XML);
        self::assertSame('SELECT 1', $mapping->statement('read')->sql->primary->sql);
    }
}
