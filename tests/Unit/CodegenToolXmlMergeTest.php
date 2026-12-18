<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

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
