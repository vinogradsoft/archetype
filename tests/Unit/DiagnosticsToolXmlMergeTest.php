<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class DiagnosticsToolXmlMergeTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/merge';
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testDiagnosticsUsesMergedOverrideForSameMapper(): void
    {
        $inDir = realpath(self::FIXTURES . '/ok');
        self::assertIsString($inDir);
        $tool = new DiagnosticsTool(dirname(__DIR__, 2));
        $result = $tool->execute(new DiagnosticsOptions(
            inputPaths: [$inDir],
            noSql: true
        ));

        self::assertSame(1, $result->parsedCount);
        self::assertSame([], $result->parseErrors);
        self::assertFalse($result->hasErrors());
        self::assertCount(2, $result->files);
    }

    public function testDiagnosticsFailsWhenXmlMergeTypeConflictDetected(): void
    {
        $inDir = realpath(self::FIXTURES . '/conflict');
        self::assertIsString($inDir);
        $tool = new DiagnosticsTool(dirname(__DIR__, 2));

        try {
            $tool->execute(new DiagnosticsOptions(
                inputPaths: [$inDir],
                noSql: true
            ));
            $this->fail('Expected ToolException was not thrown');
        } catch (ToolException $e) {
            self::assertSame(ToolException::EXIT_GENERIC, $e->exitCode());
            self::assertStringContainsString('XML merge conflict:', $e->getMessage());
            self::assertStringContainsString('Archetype\\Codegen\\User\\ExampleUser|statement|getUser', $e->getMessage());
            self::assertStringContainsString($inDir . '/10-vendor/user.xml', $e->getMessage());
            self::assertStringContainsString($inDir . '/20-app/user-conflict.xml', $e->getMessage());
        }
    }

    public function testStrictModeStopsAtTheFirstInvalidMapperInKeyOrder(): void
    {
        $dir = $this->mkdirPath('mappers');
        file_put_contents($dir . '/10.xml', '<mapper namespace="Z"><select id="read" resultMap="Missing">SELECT 1</select></mapper>');
        file_put_contents($dir . '/20.XML', '<mapper namespace="B" />');
        file_put_contents($dir . '/30.xml', '<mapper namespace="C" invalid="true" />');
        $tool = new DiagnosticsTool();
        $all = $tool->execute(new DiagnosticsOptions([$dir], noSql: true));
        self::assertCount(3, $all->files);
        self::assertSame(1, $all->parsedCount);
        self::assertCount(2, $all->parseErrors);
        self::assertStringContainsString('/30.xml', $all->parseErrors[0]);
        self::assertStringContainsString('/10.xml', $all->parseErrors[1]);
        self::assertStringContainsString('Missing', $all->parseErrors[1]);
        self::assertFalse($all->strictStopped);

        $strict = $tool->execute(new DiagnosticsOptions([$dir], noSql: true, strict: true));
        self::assertTrue($strict->strictStopped);
        self::assertSame(1, $strict->parsedCount);
        self::assertSame([$all->parseErrors[0]], $strict->parseErrors);
        self::assertSame($all->files, $strict->files);
    }

    public function testInvalidNumericNamespaceIsReportedWithItsPath(): void
    {
        $file = $this->mkdirPath('mappers') . '/bad.xml';
        file_put_contents($file, '<mapper namespace="123"/>');
        $result = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$file], noSql: true));
        self::assertSame(2, $result->exitCode());
        self::assertStringContainsString($file, $result->parseErrors[0]);
        self::assertStringContainsString("Invalid namespace '123'", $result->parseErrors[0]);
    }

    public function testAutomaticDialectExplainsWhyAnArraySlicePreventsTenantScoping(): void
    {
        $dir = $this->mkdirPath('mappers');
        file_put_contents($dir . '/10.xml', '<mapper namespace="Test\Slice" tenantColumn="tenant_id" tenantParam="tenant"/>');
        $file = $dir . '/20.xml';
        file_put_contents($file, <<<'XML'
<mapper namespace="Test\Slice">
  <select id="read" resultType="array">
    SELECT (ARRAY[1,2,3])[1:array_length(ARRAY[7],1)] AS a FROM samples WHERE id = #{id}
  </select>
</mapper>
XML);
        $tool = new DiagnosticsTool();
        foreach (['auto', 'sqlite', 'pg'] as $dialect) {
            $result = $tool->execute(new DiagnosticsOptions([$dir], noSql: true, strict: true, dialect: $dialect));
            if ($dialect === 'pg') {
                self::assertSame([], $result->parseErrors);
                self::assertSame(1, $result->parsedCount);
                continue;
            }
            self::assertTrue($result->strictStopped);
            self::assertCount(1, $result->parseErrors);
            $message = $result->parseErrors[0];
            self::assertStringContainsString($file . ':2:', $message);
            self::assertStringContainsString("Cannot locate WHERE in ambiguous sqlite SQL at byte 47 in 'read'", $message);
            if ($dialect === 'auto') {
                self::assertStringContainsString('auto', $message);
                self::assertStringContainsString('--dialect pg', $message);
            } else {
                self::assertStringNotContainsString('--dialect', $message);
            }
        }
    }

    public function testInterfaceOnlyFragmentDoesNotMoveTheInvalidNamespace(): void
    {
        $dir = $this->mkdirPath('mappers');
        $base = $dir . '/10-base.xml';
        file_put_contents($base, <<<'XML'
<?xml version="1.0"?>
<!-- Both documents use the interface as their merge key. -->
<mapper namespace="" interface="App\Queries"/>
XML);
        file_put_contents($dir . '/20-extra.xml', '<mapper interface="App\Queries"><sql id="all">1</sql></mapper>');
        $result = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$dir], noSql: true));
        self::assertCount(1, $result->parseErrors);
        self::assertStringContainsString($base . ":3: Invalid namespace ''", $result->parseErrors[0]);
    }

    public function testDiagnosticsValidatesTheSelectedProfileAfterMerge(): void
    {
        $dir = $this->mkdirPath('profiles');
        file_put_contents($dir . '/base.xml', <<<'XML'
<mapper namespace="Weather">
  <select id="count" profile="pg" resultMap="UnknownMap">SELECT COUNT(*) FROM stations</select>
  <select id="count" resultType="int">SELECT COUNT(*) FROM stations</select>
</mapper>
XML);
        $tool = new DiagnosticsTool();
        $default = $tool->execute(new DiagnosticsOptions([$dir], noSql: true));
        self::assertSame([], $default->parseErrors);
        $pg = $tool->execute(new DiagnosticsOptions([$dir], profile: 'pg', noSql: true));
        self::assertStringContainsString('UnknownMap', $pg->parseErrors[0]);
    }

    private function mkdirPath(string $name): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-diagnostics-merge-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0775, true);
        }

        $path = $this->tmpDir . '/' . $name;
        if (!is_dir($path)) {
            mkdir($path, 0775, true);
        }
        return $path;
    }

    private function deleteDir(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->deleteDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }
}
