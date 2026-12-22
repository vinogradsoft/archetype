<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;

/** @group security */
final class XmlMergeDoctypeTest extends TestCase
{
    public function testMergeRejectsDoctype(): void
    {
        $dir = sys_get_temp_dir();
        $path = $dir . DIRECTORY_SEPARATOR . 'archetype_xml_merge_doctype_' . bin2hex(random_bytes(8)) . '.xml';

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE mapper [
  <!ENTITY sample SYSTEM "urn:archetype:sample">
]>
<mapper namespace="App\Audit\DoctypeMerge">
  <select id="noop">SELECT 1</select>
</mapper>
XML;

        file_put_contents($path, $xml);
        try {
            $service = new XmlMergeService();

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('DOCTYPE is not allowed');

            $service->mergeFiles([$path]);
        } finally {
            @unlink($path);
        }
    }
}

