<?php
declare(strict_types=1);

namespace Test\Integration;

use PHPUnit\Framework\TestCase;

final class CodegenCliCollisionTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public static function conflictingInputs(): iterable
    {
        yield 'two query classes' => [
            'App\Posts', 'Page',
            '<projection id="page"><field name="id" column="id"/></projection>',
        ];
        yield 'query class and entity' => [
            'Archetype\E2E\PolicyScopeKeyset', 'Post',
            '<resultMap id="Row" type="Archetype\E2E\PolicyScopeKeyset\Post"><id property="id" column="id"/></resultMap>',
        ];
    }

    /** @dataProvider conflictingInputs */
    public function testCliChecksTheEntireOutputBeforeWritingOrListing(string $ns, string $id, string $definition): void
    {
        $root = dirname(__DIR__, 2);
        $in = $this->mkdirPath('two-inputs');
        $out = $this->mkdirPath('output');
        $dir = $this->mkdirPath('output/' . str_replace('\\', '/', $ns));
        $file = $dir . '/' . $id . '.php';
        file_put_contents($file, 'previous output');
        file_put_contents($in . '/a.xml', <<<XML
<mapper namespace="{$ns}" classPrefix="One">
  <pagination id="{$id}"/>
  <select id="ids" resultType="array">SELECT 1</select>
</mapper>
XML);
        file_put_contents($in . '/b.xml', <<<XML
<mapper namespace="App\posts" classPrefix="Two">
  {$definition}
  <select id="listRows" resultType="array">SELECT 2</select>
</mapper>
XML);
        $command = sprintf(
            '%s %s codegen --in %s --out %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/bin/archetype'),
            escapeshellarg($in),
            escapeshellarg($out)
        );
        foreach (['', ' --dry-run --list'] as $mode) {
            $output = [];
            exec($command . $mode . ' 2>&1', $output, $status);
            $message = implode("\n", $output);
            self::assertNotSame(0, $status, $message);
            self::assertStringContainsString('Generation collision', $message);
            $compact = preg_replace('/\s+/', '', $message);
            self::assertStringContainsString('a.xml', $compact);
            self::assertStringContainsString('b.xml', $compact);
            self::assertSame('previous output', file_get_contents($file));
            self::assertSame(['.', '..', $id . '.php'], scandir($dir));
            self::assertFileDoesNotExist($out . '/App/posts/TwoMapper.php');
        }
    }

    public function testCliMergesOverridesInsteadOfGenerationCollision(): void
    {
        $root = dirname(__DIR__, 2);
        $cli = $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'archetype';
        $in = $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'collisions';
        $out = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'collision-out';

        $cmd = sprintf(
            '%s %s codegen --in %s --out %s --dry-run',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($cli),
            escapeshellarg($in),
            escapeshellarg($out)
        );

        $output = [];
        $exitCode = 0;
        exec($cmd . ' 2>&1', $output, $exitCode);

        $joined = implode("\n", $output);
        $this->assertSame(0, $exitCode, "Expected CLI to merge mapper overrides.\n{$joined}");
        $this->assertStringContainsString('Would generate', $joined);
        $this->assertStringNotContainsString('Generation collision:', $joined);
    }

    public function testCliFailsOnXmlMergeTypeConflict(): void
    {
        $root = dirname(__DIR__, 2);
        $cli = $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'archetype';
        $in = $this->mkdirPath('merge-conflict-in');
        $out = $this->mkdirPath('merge-conflict-out');

        $base = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Conflict\Repository">
  <select id="syncRow">
    SELECT 1
  </select>
</mapper>
XML;
        $override = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Conflict\Repository">
  <update id="syncRow">
    UPDATE t SET a = 1
  </update>
</mapper>
XML;

        file_put_contents($in . DIRECTORY_SEPARATOR . 'base.xml', $base);
        file_put_contents($in . DIRECTORY_SEPARATOR . 'override.xml', $override);

        $cmd = sprintf(
            '%s %s codegen --in %s --out %s --dry-run',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($cli),
            escapeshellarg($in),
            escapeshellarg($out)
        );

        $output = [];
        $exitCode = 0;
        exec($cmd . ' 2>&1', $output, $exitCode);

        $joined = implode("\n", $output);
        $this->assertNotSame(0, $exitCode, "Expected CLI to fail on XML merge type conflict.\n{$joined}");
        $this->assertStringContainsString('XML merge conflict:', $joined);
        $this->assertStringContainsString('App\\Conflict\\Repository|statement|syncRow', $joined);
    }

    private function mkdirPath(string $name): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-cli-merge-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0775, true);
        }

        $path = $this->tmpDir . DIRECTORY_SEPARATOR . $name;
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
            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->deleteDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }
}
