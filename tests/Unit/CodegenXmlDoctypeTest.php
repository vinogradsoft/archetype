<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\XmlLoader;
use PHPUnit\Framework\TestCase;

/** @group security */
final class CodegenXmlDoctypeTest extends TestCase
{
    public function testRootConvertsCdataAndIndexesOnlyDefinitionDescendants(): void
    {
        $root = MapperXmlDocument::root('<mapper><sql/><select><![CDATA[SELECT 1]]><where><if/></where><if/></select></mapper>');
        $select = $root->lastElementChild;
        self::assertSame(XML_TEXT_NODE, $select->firstChild->nodeType);
        self::assertNull(MapperXmlDocument::memberIndex($select));
        self::assertSame(0, MapperXmlDocument::memberIndex($select->firstElementChild));
        self::assertSame(1, MapperXmlDocument::memberIndex($select->firstElementChild->firstElementChild));
        self::assertSame(2, MapperXmlDocument::memberIndex($select->lastElementChild));
    }

    public function testRejectsOtherRootElements(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Root element must be <mapper>');
        MapperXmlDocument::root('<report/>');
    }

    public function testAllParserModesKeepResourceRestrictions(): void
    {
        $required = LIBXML_NONET | (defined('LIBXML_NO_XXE') ? LIBXML_NO_XXE : 0);
        foreach ([false, true] as $cdata) {
            foreach ([false, true] as $bigLines) {
                $flags = XmlLoader::flags($cdata, $bigLines);
                self::assertSame($required, $flags & ~(LIBXML_NOCDATA | LIBXML_BIGLINES));
                self::assertSame(!$cdata, (bool)($flags & LIBXML_NOCDATA));
                self::assertSame($bigLines, (bool)($flags & LIBXML_BIGLINES));
                self::assertSame(0, $flags & (LIBXML_NOENT | LIBXML_DTDLOAD | LIBXML_DTDATTR | LIBXML_DTDVALID | LIBXML_PARSEHUGE));
            }
        }
    }

    public function testExternalSubsetDoesNotReachTheResolver(): void
    {
        $previous = libxml_get_external_entity_loader();
        $requests = 0;
        libxml_set_external_entity_loader(static function () use (&$requests) {
            ++$requests;
            return null;
        });
        try {
            (new MappingCompiler())->validateXml('<!DOCTYPE mapper SYSTEM "urn:archetype:test"><mapper/>');
            self::fail('Expected the external subset to be rejected');
        } catch (MappingException $error) {
            self::assertStringContainsString('DOCTYPE is not allowed', $error->getMessage());
            self::assertSame(0, $requests);
        } finally {
            libxml_set_external_entity_loader($previous);
        }
    }

    public function testXmlErrorsDoNotLeakIntoSubsequentParses(): void
    {
        $previous = libxml_use_internal_errors(false);
        try {
            foreach (['', '<mapper>'] as $invalid) {
                try {
                    XmlLoader::parse($invalid);
                    self::fail('Expected invalid XML');
                } catch (MappingException $error) {
                    self::assertStringContainsString('Invalid XML:', $error->getMessage());
                }
                self::assertFalse(libxml_use_internal_errors());
            }
            libxml_use_internal_errors(true);
            (new \DOMDocument())->loadXML('<stale>');
            try {
                XmlLoader::parse('<fresh>');
                self::fail('Expected invalid XML');
            } catch (MappingException $error) {
                self::assertStringContainsString('fresh', $error->getMessage());
                self::assertSame(trim($error->getMessage()), $error->getMessage());
                self::assertSame([], libxml_get_errors());
            }
            $xml = '<mapper><![CDATA[<name>]]></mapper>';
            $doc = XmlLoader::parse($xml);
            self::assertSame(XML_TEXT_NODE, $doc->documentElement->firstChild->nodeType);
            self::assertSame('<name>', $doc->documentElement->textContent);
            self::assertFalse($doc->resolveExternals);
            self::assertFalse($doc->substituteEntities);
            self::assertFalse($doc->validateOnParse);
            $doc = XmlLoader::parse($xml, preserveCdata: true);
            self::assertSame(XML_CDATA_SECTION_NODE, $doc->documentElement->firstChild->nodeType);
            self::assertTrue(libxml_use_internal_errors());
            self::assertSame([], libxml_get_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    public function testParserRejectsDoctype(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE mapper [
  <!ENTITY sample SYSTEM "urn:archetype:sample">
]>
<mapper namespace="App\Audit\Doctype">
  <select id="noop">SELECT 1</select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('DOCTYPE is not allowed');

        $parser->validateXml($xml);
    }
}

