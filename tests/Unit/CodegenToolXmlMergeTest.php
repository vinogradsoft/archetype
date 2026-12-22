<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\ArchetypeApplication;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CodegenToolXmlMergeTest extends TestCase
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

    public static function phpInputs(): iterable
    {
        yield 'codegen' => ['codegen', ['--dry-run' => true], 1, true];
        yield 'explain' => ['explain', ['--statement' => 'countUsers'], 1, true];
        yield 'diagnostics' => ['diagnostics', ['--strict' => true, '--no-sql' => true], 1, false];
        yield 'xml:merge' => ['xml:merge', ['--json' => true], 2, false];
        yield 'schema' => ['schema', ['action' => 'diff', '--to-mapping' => [self::FIXTURES . '/ok']], 2, false];
    }

    /** @dataProvider phpInputs */
    public function testExplicitPhpFileGetsAnActionableHintWithoutExecutingIt(
        string $command, array $options, int $code, bool $attributes,
    ): void {
        $dir = $this->mkdirPath('inputs');
        $file = $dir . '/Stats.PHP';
        file_put_contents($file, "\xEF\xBB\xBF<?php\ntouch(__DIR__ . '/ran');");
        $tester = new CommandTester((new ArchetypeApplication())->find($command));
        $input = $command === 'schema' ? '--from-mapping' : '--in';
        self::assertSame($code, $tester->execute([$input => [self::FIXTURES . '/ok', $file]] + $options));
        self::assertFileDoesNotExist($dir . '/ran');
        $message = $tester->getDisplay();
        if ($command === 'xml:merge') {
            $result = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $result['error']['code']);
            $message = $result['error']['message'];
        }
        self::assertStringContainsString($file, $message);
        self::assertStringContainsString('PHP', $message);
        if ($attributes) {
            self::assertStringContainsString('directory', $message);
            self::assertStringContainsString('--in', $message);
            self::assertStringContainsString('autoload', $message);
        } else {
            self::assertStringContainsString('XML mappings only', $message);
            self::assertStringNotContainsString('--in', $message);
        }
    }

    public function testDirectoryHintWorksForAnAutoloadableMapper(): void
    {
        $dir = $this->mkdirPath('contracts');
        $name = 'ScalarReturnRepository.php';
        copy(__DIR__ . '/../Support/Interfaces/' . $name, $dir . '/' . $name);
        $cli = new ArchetypeApplication();
        $codegen = new CommandTester($cli->find('codegen'));
        self::assertSame(0, $codegen->execute(['--in' => [$dir], '--dry-run' => true, '--list' => true]));
        self::assertStringContainsString('StatsDataAccess.php', $codegen->getDisplay());
        $explain = new CommandTester($cli->find('explain'));
        self::assertSame(0, $explain->execute(['--in' => [$dir], '--statement' => 'countUsers', '--json' => true]));
        $report = json_decode($explain->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('attribute', $report['source']['type']);
        self::assertSame('countUsers', $report['statement']);
    }

    public function testExplicitXmlWithPhpExtensionStillUsesXmlRules(): void
    {
        $path = $this->mkdirPath('input') . '/mapping.php';
        $tester = new CommandTester((new ArchetypeApplication())->find('codegen'));
        $args = ['--in' => [$path], '--dry-run' => true];
        file_put_contents($path, '<mapper namespace="App\Demo"><select id="one" resultType="int">SELECT 1</select></mapper>');
        self::assertSame(0, $tester->execute($args), $tester->getDisplay());
        file_put_contents($path, '<mapper namespace="App\Demo">');
        self::assertSame(1, $tester->execute($args));
        self::assertStringContainsString('Invalid XML', $tester->getDisplay());
        self::assertStringNotContainsString('PHP attributes', $tester->getDisplay());
    }

    public function testCodegenUsesMergedOverrideForSameMapper(): void
    {
        $inDir = realpath(self::FIXTURES . '/ok');
        self::assertIsString($inDir);
        $outDir = $this->mkdirPath('out');
        $tool = new CodegenTool(dirname(__DIR__, 2));
        $result = $tool->execute(new CodegenOptions(
            inputPaths: [$inDir],
            outDir: $outDir,
            list: true,
            dryRun: false
        ));

        self::assertGreaterThan(0, $result->totalFiles);
        $dataAccessPath = $outDir . '/Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        self::assertFileExists($dataAccessPath);
        $code = (string)file_get_contents($dataAccessPath);
        self::assertStringContainsString('active = 1', $code);
        self::assertStringContainsString('INSERT INTO users', $code);
        self::assertStringContainsString('UPDATE users', $code);
        self::assertStringContainsString('DELETE FROM users', $code);
    }

    public function testCodegenFailsWhenXmlMergeTypeConflictDetected(): void
    {
        $inDir = realpath(self::FIXTURES . '/conflict');
        self::assertIsString($inDir);
        $outDir = $this->mkdirPath('out');
        $tool = new CodegenTool(dirname(__DIR__, 2));

        try {
            $tool->execute(new CodegenOptions(
                inputPaths: [$inDir],
                outDir: $outDir,
                list: true,
                dryRun: false
            ));
            $this->fail('Expected ToolException was not thrown');
        } catch (ToolException $e) {
            self::assertSame(ToolException::EXIT_GENERIC, $e->exitCode());
            self::assertSame(['.', '..'], scandir($outDir));
            self::assertStringContainsString('XML merge conflict:', $e->getMessage());
            self::assertStringContainsString('Archetype\\Codegen\\User\\ExampleUser|statement|getUser', $e->getMessage());
            self::assertStringContainsString($inDir . '/10-vendor/user.xml', $e->getMessage());
            self::assertStringContainsString($inDir . '/20-app/user-conflict.xml', $e->getMessage());
        }
    }

    public function testAttributesWithoutXmlRemainValidAlongsideUnrelatedXml(): void
    {
        $input = $this->mkdirPath('input');
        copy(__DIR__ . '/../Support/Interfaces/ScalarReturnRepository.php', $input . '/Stats.php');
        $tool = new CodegenTool();
        $attrs = $tool->execute(new CodegenOptions([$input], dryRun: true));
        self::assertSame(5, $attrs->totalFiles);
        file_put_contents($input . '/weather.xml', <<<'XML'
<mapper namespace="App\Weather">
  <select id="count" resultType="int">SELECT COUNT(*) FROM stations</select>
</mapper>
XML);
        $mixed = $tool->execute(new CodegenOptions([$input], dryRun: true));
        self::assertSame(9, $mixed->totalFiles);
        self::assertSame([], array_diff($attrs->generatedPaths, $mixed->generatedPaths));
    }

    public function testHybridInterfacesCannotClaimTheSameMergedMapperTwice(): void
    {
        $input = $this->mkdirPath('input');
        mkdir($input . '/hybrid');
        copy(__DIR__ . '/../fixtures/xml/hybrid/hybrid-order-mapper.xml', $input . '/hybrid/hybrid-order-mapper.xml');
        foreach (['HybridOrderRepository', 'HybridDuplicateRepository'] as $name) {
            copy(__DIR__ . '/../Support/Interfaces/' . $name . '.php', $input . '/' . $name . '.php');
        }
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('conflict with hybrid interface');
        (new CodegenTool())->execute(new CodegenOptions([$input], dryRun: true));
    }

    private function mkdirPath(string $name): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-codegen-merge-' . bin2hex(random_bytes(6));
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
