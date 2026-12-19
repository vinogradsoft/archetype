<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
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
                inputPaths: [$root],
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
                inputPaths: [$root],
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
                inputPaths: [$root],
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
                inputPaths: [$link],
                noSql: true
            ));

            self::assertCount(1, $result->files);
            self::assertSame(realpath($outside), $result->files[0] ?? null);
        } finally {
            $this->rmrf($base);
        }
    }

    public function testSchemaRejectsSymlinkedXmlOutsideInputRoot(): void
    {
        [$base, $root] = $this->prepareSymlinkedXmlFixture();
        try {
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('XML file escapes input root via symlink');
            (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: [$root], toMapping: [$root]));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testHybridReferenceCannotFollowADirectoryLinkOutsideTheInputRoot(): void
    {
        $base = sys_get_temp_dir() . '/archetype-hybrid-path-' . bin2hex(random_bytes(6));
        $root = $base . '/input';
        mkdir($root, 0700, true);
        try {
            copy(__DIR__ . '/../Support/Interfaces/HybridOrderRepository.php', $root . '/HybridOrderRepository.php');
            symlink(realpath(__DIR__ . '/../fixtures/xml/hybrid'), $root . '/hybrid');
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('XML file escapes input root via symlink');
            (new CodegenTool())->execute(new CodegenOptions([$root], dryRun: true));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testInternalAliasCannotReapplyAnEarlierOverride(): void
    {
        $root = sys_get_temp_dir() . '/archetype-alias-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        try {
            $base = $root . '/10.XML';
            $override = $root . '/20.xml';
            file_put_contents($base, '<mapper namespace="Weather"><sql id="scope">1 = 1</sql></mapper>');
            file_put_contents($override, '<mapper namespace="Weather"><sql id="scope">temperature &gt; 0</sql></mapper>');
            symlink($base, $root . '/30.xml');
            $merge = (new XmlMergeTool())->execute(new XmlMergeOptions([$root], strict: true));
            self::assertSame([realpath($base), realpath($override)], $merge->files);
            $origin = array_find($merge->origins, static fn(array $entry): bool => $entry['id'] === 'scope');
            self::assertSame(realpath($override), $origin['sourceFile']);
            $diagnostics = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$root], noSql: true));
            self::assertSame($merge->files, $diagnostics->files);
            self::assertSame(1, $diagnostics->parsedCount);
        } finally {
            $this->rmrf($root);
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
