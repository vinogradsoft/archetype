<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\SeedCommand;
use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** @group security */
final class SeedToolPathSafetyTest extends TestCase
{
    public function testMissingAndInvalidInputsFailBeforeConnecting(): void
    {
        $tester = new CommandTester(new SeedCommand());
        self::assertSame(1, $tester->execute([]));
        self::assertSame("Missing required option --in\n", $tester->getDisplay(true));
        foreach ([
            ['', 'Missing input path'],
            ['file://' . __FILE__, 'Input not found'],
            [__DIR__, 'No SQL files found for input: ' . __DIR__],
        ] as [$input, $message]) {
            try {
                (new SeedTool())->execute(new SeedOptions(inputPath: $input, pattern: 'no-such-file', dryRun: true));
                self::fail('Expected invalid input');
            } catch (ToolException $error) {
                self::assertSame(ToolException::EXIT_GENERIC, $error->exitCode());
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    public function testExplicitPatternCannotFallBackToAllSqlFiles(): void
    {
        $root = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        mkdir($root);
        try {
            file_put_contents($root . '/0', 'SELECT 0;');
            file_put_contents($root . '/other.sql', 'SELECT 1;');
            $tester = new CommandTester(new SeedCommand());
            $options = ['--in' => $root, '--dry-run' => true];
            self::assertSame(0, $tester->execute($options + ['--pattern' => '0']));
            self::assertSame("Found 1 file(s):\n  - " . realpath($root . '/0') . "\n", $tester->getDisplay(true));
            self::assertStringNotContainsString('other.sql', $tester->getDisplay());
            self::assertNotSame(0, $tester->execute($options + ['--pattern' => '']));
            self::assertStringContainsString('pattern must not be empty', $tester->getDisplay());
            self::assertSame(0, $tester->execute($options));
            self::assertStringContainsString('other.sql', $tester->getDisplay());
        } finally {
            $this->rmrf($root);
        }
    }

    public function testEmptyTruncateTargetNeverFallsBackToTheDefaultSchema(): void
    {
        $tester = new CommandTester(new SeedCommand());
        foreach (['', ' ', "a\0b"] as $schema) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $tester->execute([
                '--in' => __FILE__,
                '--schema' => $schema,
                '--truncate' => true,
                '--dry-run' => true,
            ]));
            self::assertStringContainsString('Invalid schema', $tester->getDisplay());
        }
        self::assertSame(0, $tester->execute([
            '--in' => __FILE__, '--schema' => '0', '--truncate' => true, '--dry-run' => true,
        ]));
    }

    public function testDryRunCollectsSqlFilesFromDirectory(): void
    {
        $base = sys_get_temp_dir() . '/archetype-seed-' . bin2hex(random_bytes(6));
        $root = $base . '/seeds';
        $nested = $root . '/nested';

        try {
            mkdir($nested, 0775, true);
            file_put_contents($root . '/001_init.sql', "SELECT 1;\n");
            file_put_contents($root . '/000_first.sql', "SELECT 0;\n");
            file_put_contents($nested . '/002_data.sql', "SELECT 2;\n");
            file_put_contents($nested . '/README.txt', "ignore\n");
            symlink($root . '/001_init.sql', $nested . '/copy.sql');

            $tool = new SeedTool();
            $result = $tool->execute(new SeedOptions(
                inputPath: $root,
                dryRun: true
            ));

            self::assertTrue($result->dryRun);
            self::assertSame(0, $result->totalStatements);
            self::assertSame([
                realpath($root . '/000_first.sql'),
                realpath($root . '/001_init.sql'),
                realpath($nested . '/002_data.sql'),
            ], $result->files);
            $capture = new \ReflectionMethod(SeedTool::class, 'captureSqlFileSignatures');
            $signatures = $capture->invoke($tool, $result->files);
            self::assertSame($result->files, array_keys($signatures));
            self::assertSame(hash('sha256', "SELECT 2;\n"), $signatures[$result->files[2]]['hash']);
            foreach (['nested' . DIRECTORY_SEPARATOR . '*.sql', '002*.sql'] as $pattern) {
                $filtered = $tool->execute(new SeedOptions(inputPath: $root, pattern: $pattern, dryRun: true));
                self::assertSame([realpath($nested . '/002_data.sql')], $filtered->files);
            }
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

            $tool = new SeedTool();
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('SQL file escapes input root via symlink: ' . $link);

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

            $tool = new SeedTool();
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

    public function testExecutionUsesTheExactBytesCheckedByRevalidation(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'archetype-seed-');
        self::assertIsString($file);
        try {
            $path = realpath($file);
            self::assertIsString($path);
            file_put_contents($path, 'SELECT 1;');
            $tool = new SeedTool();
            $capture = new \ReflectionMethod(SeedTool::class, 'captureSqlFileSignatures');
            $expected = $capture->invoke($tool, [$path])[$path];
            $validate = new \ReflectionMethod(SeedTool::class, 'revalidateSqlFileBeforeExecution');
            self::assertSame('SELECT 1;', $validate->invoke($tool, $path, $expected));
            file_put_contents($path, 'SELECT 2;');
            self::assertSame($expected['ino'], fileinode($path));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('SQL file changed after validation: ' . $path);
            $validate->invoke($tool, $path, $expected);
        } finally {
            unlink($file);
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

            $tool = new SeedTool();
            $capture = new \ReflectionMethod(SeedTool::class, 'captureSqlFileSignatures');
            $real = realpath($file);
            self::assertIsString($real);
            /** @var array<string, array{dev:int,ino:int,hash:string}> $signatures */
            $signatures = $capture->invoke($tool, [$real]);

            @unlink($file);
            symlink($outside, $file);

            $revalidate = new \ReflectionMethod(SeedTool::class, 'revalidateSqlFileBeforeExecution');

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('SQL file changed after validation: ' . $real);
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

            $tool = new SeedTool();
            $capture = new \ReflectionMethod(SeedTool::class, 'captureSqlFileSignatures');
            $real = realpath($file);
            self::assertIsString($real);

            /** @var array<string, array{dev:int,ino:int,hash:string}> $signatures */
            $signatures = $capture->invoke($tool, [$real]);

            // Keep the old inode allocated. The replacement has exactly the same digest.
            rename($file, $file . '.old');
            file_put_contents($file, "SELECT 1;\n");

            $revalidate = new \ReflectionMethod(SeedTool::class, 'revalidateSqlFileBeforeExecution');

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('SQL file changed after validation: ' . $real);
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
