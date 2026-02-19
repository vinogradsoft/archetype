<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class SeedToolPathSafetyTest extends TestCase
{
    public function testDryRunCollectsSqlFilesFromDirectory(): void
    {
        $base = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        $root = $base . '/seeds';
        $nested = $root . '/nested';

        try {
            mkdir($nested, 0775, true);
            file_put_contents($root . '/001_init.sql', "SELECT 1;\n");
            file_put_contents($nested . '/002_data.sql', "SELECT 2;\n");
            file_put_contents($nested . '/README.txt', "ignore\n");

            $tool = new SeedTool(dirname(__DIR__, 2));
            $result = $tool->execute(new SeedOptions(
                inputPath: $root,
                dryRun: true
            ));

            self::assertTrue($result->dryRun);
            self::assertSame(0, $result->totalStatements);
            self::assertCount(2, $result->files);
            self::assertSame(realpath($root . '/001_init.sql'), $result->files[0] ?? null);
            self::assertSame(realpath($nested . '/002_data.sql'), $result->files[1] ?? null);
        } finally {
            $this->rmrf($base);
        }
    }

    public function testDryRunRejectsSymlinkedSqlFileOutsideInputRoot(): void
    {
        $base = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        $root = $base . '/seeds';
        $outside = $base . '/outside.sql';
        $link = $root . '/999_link.sql';

        try {
            mkdir($root, 0775, true);
            file_put_contents($outside, "SELECT 42;\n");
            symlink($outside, $link);

            $tool = new SeedTool(dirname(__DIR__, 2));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('escapes input root via symlink');

            $tool->execute(new SeedOptions(
                inputPath: $root,
                dryRun: true
            ));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testDryRunSingleFileInputResolvesCanonicalPath(): void
    {
        $base = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        $root = $base . '/seeds';
        $outside = $base . '/outside.sql';
        $link = $root . '/entry.sql';

        try {
            mkdir($root, 0775, true);
            file_put_contents($outside, "SELECT 7;\n");
            symlink($outside, $link);

            $tool = new SeedTool(dirname(__DIR__, 2));
            $result = $tool->execute(new SeedOptions(
                inputPath: $link,
                dryRun: true
            ));

            self::assertCount(1, $result->files);
            self::assertSame(realpath($outside), $result->files[0] ?? null);
        } finally {
            $this->rmrf($base);
        }
    }

    public function testSqlFileRevalidationRejectsSymlinkSwapAfterValidation(): void
    {
        $base = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        $root = $base . '/seeds';
        $file = $root . '/001.sql';
        $outside = $base . '/outside.sql';

        try {
            mkdir($root, 0775, true);
            file_put_contents($file, "SELECT 1;\n");
            file_put_contents($outside, "SELECT 999;\n");

            $tool = new SeedTool(dirname(__DIR__, 2));
            $capture = new \ReflectionMethod(SeedTool::class, 'captureSqlFileSignatures');
            $capture->setAccessible(true);
            $real = realpath($file);
            self::assertIsString($real);
            /** @var array<string, array{dev:int,ino:int,hash:string}> $signatures */
            $signatures = $capture->invoke($tool, [$real]);

            @unlink($file);
            symlink($outside, $file);

            $revalidate = new \ReflectionMethod(SeedTool::class, 'revalidateSqlFileBeforeExecution');
            $revalidate->setAccessible(true);

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('changed after validation');
            $revalidate->invoke($tool, $real, $signatures[$real] ?? null);
        } finally {
            $this->rmrf($base);
        }
    }

    public function testSqlFileRevalidationRejectsRegularFileSwapAfterValidation(): void
    {
        $base = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        $root = $base . '/seeds';
        $file = $root . '/001.sql';

        try {
            mkdir($root, 0775, true);
            file_put_contents($file, "SELECT 1;\n");

            $tool = new SeedTool(dirname(__DIR__, 2));
            $capture = new \ReflectionMethod(SeedTool::class, 'captureSqlFileSignatures');
            $capture->setAccessible(true);
            $real = realpath($file);
            self::assertIsString($real);

            /** @var array<string, array{dev:int,ino:int,hash:string}> $signatures */
            $signatures = $capture->invoke($tool, [$real]);

            @unlink($file);
            file_put_contents($file, "SELECT 2;\n");

            $revalidate = new \ReflectionMethod(SeedTool::class, 'revalidateSqlFileBeforeExecution');
            $revalidate->setAccessible(true);

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('changed after validation');
            $revalidate->invoke($tool, $real, $signatures[$real] ?? null);
        } finally {
            $this->rmrf($base);
        }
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
