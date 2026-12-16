<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use PHPUnit\Framework\TestCase;

/** @group security */
final class XmlToolInputPathSafetyTest extends TestCase
{
    public function testCodegenRejectsSymlinkedXmlOutsideInputRoot(): void
    {
        [$base, $root] = $this->prepareSymlinkedXmlFixture();

        try {
            $tool = new CodegenTool(dirname(__DIR__, 2));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('XML file escapes input root via symlink');
            $tool->execute(new CodegenOptions(
                inPath: $root,
                outDir: $base . '/out',
                dryRun: true
            ));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testDiagnosticsRejectsSymlinkedXmlOutsideInputRoot(): void
    {
        [$base, $root] = $this->prepareSymlinkedXmlFixture();

        try {
            $tool = new DiagnosticsTool(dirname(__DIR__, 2));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('XML file escapes input root via symlink');
            $tool->execute(new DiagnosticsOptions(
                inPath: $root,
                noSql: true
            ));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testXmlMergeRejectsSymlinkedXmlOutsideInputRoot(): void
    {
        [$base, $root] = $this->prepareSymlinkedXmlFixture();

        try {
            $tool = new XmlMergeTool(dirname(__DIR__, 2));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('XML file escapes input root via symlink');
            $tool->execute(new XmlMergeOptions(
                inPath: $root,
                strict: false
            ));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testDiagnosticsSingleFileInputIsCanonicalized(): void
    {
        $base = sys_get_temp_dir() . '/archetype-xml-path-' . bin2hex(random_bytes(6));
        $root = $base . '/in';
        $outside = $base . '/outside.xml';
        $link = $root . '/single.xml';

        try {
            mkdir($root, 0775, true);
            file_put_contents($outside, $this->sampleXml());
            symlink($outside, $link);

            $tool = new DiagnosticsTool(dirname(__DIR__, 2));
            $result = $tool->execute(new DiagnosticsOptions(
                inPath: $link,
                noSql: true
            ));

            self::assertCount(1, $result->files);
            self::assertSame(realpath($outside), $result->files[0] ?? null);
        } finally {
            $this->rmrf($base);
        }
    }

    /**
     * @return array{0:string,1:string}
     */
    private function prepareSymlinkedXmlFixture(): array
    {
        $base = sys_get_temp_dir() . '/archetype-xml-path-' . bin2hex(random_bytes(6));
        $root = $base . '/in';
        $outside = $base . '/outside.xml';
        $link = $root . '/escape.xml';

        mkdir($root, 0775, true);
        file_put_contents($outside, $this->sampleXml());
        symlink($outside, $link);

        return [$base, $root];
    }

    private function sampleXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Safe\Repository" interface="App\Safe\Repository\Repo">
  <select id="ping" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;
    }

    private function rmrf(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->rmrf($path . DIRECTORY_SEPARATOR . $item);
        }
        @rmdir($path);
    }
}
