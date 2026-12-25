<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;

/** @group security */
final class XmlMergeSizeLimitTest extends TestCase
{
    public function testMergeChecksEachFileAndTheCompilerChecksTheSerializedMapper(): void
    {
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        $xml = '<mapper namespace="X"><select id="a" resultType="array">SELECT 1</select></mapper>';
        $limit = strlen($xml);
        $files = [];
        try {
            putenv("ARCHETYPE_MAPPER_MAX_XML_BYTES={$limit}");
            foreach ([$xml, str_replace('id="a"', 'id="b"', $xml)] as $input) {
                $file = tempnam(sys_get_temp_dir(), 'arch_xml_');
                self::assertIsString($file);
                $files[] = $file;
                self::assertSame($limit, file_put_contents($file, $input));
            }
            $service = new XmlMergeService();
            $merged = $service->mergeFiles($files)->mergedXml['X'];
            self::assertSame(2, substr_count($merged, '<select '));
            self::assertGreaterThan($limit, strlen($merged));
            $compiler = new MappingCompiler();
            $compiler->compileXml($xml);
            try {
                $compiler->compileXml($merged);
                self::fail('The merged input exceeds the configured compiler limit');
            } catch (MappingException $error) {
                self::assertStringContainsString(strlen($merged) . " bytes > {$limit} bytes", $error->getMessage());
            }

            file_put_contents($files[1], ' ', FILE_APPEND);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('exceeds max size (' . ($limit + 1) . " bytes > {$limit} bytes): {$files[1]}");
            $service->mergeFiles($files);
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
            if ($prev === false) {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
            } else {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . $prev);
            }
        }
    }
}

