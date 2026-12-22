<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;

/** @group security */
final class XmlMergeSizeLimitTest extends TestCase
{
    public function testMergeRejectsOversizedMapperXml(): void
    {
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=10');

        $tmp = tempnam(sys_get_temp_dir(), 'arch_xml_');
        if ($tmp === false) {
            $this->fail('tempnam() failed');
        }

        try {
            file_put_contents($tmp, '<mapper namespace="X"><select id="a">SELECT 1</select></mapper>');

            $service = new XmlMergeService();

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('exceeds max size');

            $service->mergeFiles([$tmp]);
        } finally {
            @unlink($tmp);
            if ($prev === false) {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
            } else {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . $prev);
            }
        }
    }
}

