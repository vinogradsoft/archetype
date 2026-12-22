<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\ArchetypeApplication;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Support\PublicationFaults;

/**
 * The files, manifests and all successful operations use the real filesystem.
 * Isolate the namespaced I/O functions even when PHPUnit runs the whole suite.
 *
 * @group security
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PublicationFailureTest extends TestCase
{
    private string $root;
    private string $input;
    private string $out;
    private string $report;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Support/PublicationFaults.php';
        $this->root = realpath(sys_get_temp_dir()) . '/archetype-publish-' . bin2hex(random_bytes(8));
        $this->input = $this->root . '/in';
        $this->out = $this->root . '/out';
        $this->report = $this->root . '/report.json';
        mkdir($this->input, 0775, true);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
    }

    public static function publishers(): iterable
    {
        yield 'managed PHP' => ['php'];
        yield 'merged XML and separate report' => ['xml'];
    }

    /** @dataProvider publishers */
    public function testReplacementsKeepPermissionsIncludingManifestAndReport(string $kind): void
    {
        $before = $this->prepare($kind);
        $mask = umask(0022);
        try {
            $this->publish($kind);
        } finally {
            umask($mask);
        }
        $after = $this->snapshot();
        self::assertNotSame(array_column($before, 0), array_column($after, 0));
        self::assertSame(array_keys($before), array_keys($after));
        self::assertSame(array_column($before, 1), array_column($after, 1));
    }

    /** @dataProvider publishers */
    public function testShortWriteNeverReplacesAnyFile(string $kind): void
    {
        $before = $this->prepare($kind);
        $writes = 0;
        PublicationFaults::$write = static function ($stream, string $data) use (&$writes): int|false {
            return ++$writes === 2 ? fwrite($stream, $data, 1) : fwrite($stream, $data);
        };
        $this->failure($kind);
        self::assertSame(2, $writes);
        self::assertSame($before, $this->snapshot());
        $this->publish($kind);
        self::assertNotSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testFailedExclusiveOpenDoesNotRemoveSomeoneElsesFile(string $kind): void
    {
        $this->prepare($kind);
        $other = null;
        PublicationFaults::$write = static function ($stream, string $data) use (&$other): int|false {
            $other = dirname(stream_get_meta_data($stream)['uri']) . '/new-1';
            file_put_contents($other, 'keep');
            return fwrite($stream, $data);
        };
        $this->failure($kind);
        self::assertFileExists($other);
        self::assertSame('keep', file_get_contents($other));
    }

    /** @dataProvider publishers */
    public function testOccupiedBackupIsNeverOverwritten(string $kind): void
    {
        $before = $this->prepare($kind);
        $other = null;
        PublicationFaults::$write = static function ($stream, string $data) use (&$other, $kind): int|false {
            if ($other === null) {
                $dir = dirname(stream_get_meta_data($stream)['uri']);
                $other = $dir . ($kind === 'php' ? '/old/.archetype-codegen.json' : '/old-2');
                file_put_contents($other, 'keep');
            }
            return fwrite($stream, $data);
        };
        $this->failure($kind, ToolException::EXIT_INVALID_INPUT);
        $before[$other] = ['keep', fileperms($other) & 0777];
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
    }

    public static function moves(): iterable
    {
        foreach (self::publishers() as $key => [$kind]) {
            yield "{$key} second backup" => [$kind, 'backup'];
            yield "{$key} second installation" => [$kind, 'install'];
            yield "{$key} external edit before backup" => [$kind, 'edit'];
        }
        yield 'report after XML and manifest' => ['xml', 'report'];
    }

    /** @dataProvider moves */
    public function testInterruptedMoveRestoresEarlierFilesAndKeepsExternalEdit(string $kind, string $fault): void
    {
        $before = $this->prepare($kind);
        $moved = 0;
        PublicationFaults::$move = function (string $from, string $to) use ($fault, &$before, &$moved): bool {
            if ($fault === 'report' && $to === $this->report) {
                return false;
            }
            if ($fault === 'install' && basename($from) === 'new-1') {
                return false;
            }
            if (str_contains($to, '.tmp/old') && ++$moved === 2) {
                if ($fault === 'backup') {
                    return false;
                }
                if ($fault === 'edit') {
                    file_put_contents($from, 'external edit');
                    $before[$from][0] = 'external edit';
                }
            }
            return rename($from, $to);
        };
        $this->failure($kind, $fault === 'edit' ? ToolException::EXIT_INVALID_INPUT : ToolException::EXIT_IO);
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testEveryFailedRestoreIsReportedAndOtherRestoresContinue(string $kind): void
    {
        $before = $this->prepare($kind);
        $backups = [];
        PublicationFaults::$move = static function (string $from, string $to) use (&$backups): bool {
            if (str_contains($to, '.tmp/old')) {
                $backups[$from] = $to;
            }
            if (basename($from) === 'new-1' || in_array($from, array_slice($backups, 0, 2), true)) {
                return false;
            }
            return rename($from, $to);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString('new-1', $error->getMessage());
        self::assertStringContainsString('Incomplete rollback', $error->getMessage());
        self::assertGreaterThanOrEqual(3, count($backups));
        foreach (array_slice($backups, 0, 2) as $path => $backup) {
            self::assertStringContainsString($backup, $error->getMessage());
            self::assertStringContainsString($path, $error->getMessage());
            self::assertFileDoesNotExist($path);
            $before[$backup] = $before[$path];
            unset($before[$path]);
        }
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
        $this->failure($kind); // The next writer must not discard the abandoned backups.
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testRollbackNeverOverwritesAnUnexpectedDestination(string $kind): void
    {
        $this->prepare($kind);
        $backup = $target = null;
        PublicationFaults::$move = static function (string $from, string $to) use (&$backup, &$target): bool {
            if (str_contains($to, '.tmp/old') && $backup === null) {
                $backup = $to;
                $target = $from;
            }
            if (basename($from) === 'new-1') {
                file_put_contents($target, 'external edit');
                return false;
            }
            return rename($from, $to);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString($target, $error->getMessage());
        self::assertStringContainsString($backup, $error->getMessage());
        self::assertFileExists($backup);
        self::assertSame('external edit', file_get_contents($target));
    }

    /** @dataProvider publishers */
    public function testThrowingMoveStillAttemptsEveryRestoreAndRetainsTheCause(string $kind): void
    {
        $before = $this->prepare($kind);
        $backups = [];
        $cause = new \RuntimeException('failed I/O');
        PublicationFaults::$move = static function (string $from, string $to) use ($cause, &$backups): bool {
            if (str_contains($to, '.tmp/old')) {
                $backups[$from] = $to;
            }
            if (basename($from) === 'new-1') {
                throw $cause;
            }
            if ($from === reset($backups)) {
                throw new \RuntimeException('failed restore');
            }
            return rename($from, $to);
        };
        // With a retained backup the staging directory is nonempty. Even a handler that
        // throws for suppressed cleanup warnings must not hide the original move failure.
        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, severity: $level);
        });
        try {
            $error = $this->failure($kind);
        } finally {
            restore_error_handler();
        }
        $first = array_key_first($backups);
        self::assertStringContainsString($first, $error->getMessage());
        self::assertStringContainsString($backups[$first], $error->getMessage());
        $root = $error;
        while ($root->getPrevious() !== null) {
            $root = $root->getPrevious();
        }
        self::assertSame($cause, $root);
        $before[$backups[$first]] = $before[$first];
        unset($before[$first]);
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testFailedRemovalDoesNotDestroyTheRemainingBackup(string $kind): void
    {
        $before = $this->prepare($kind);
        $backup = $target = null;
        PublicationFaults::$move = static function (string $from, string $to) use (&$backup, &$target): bool {
            if (str_contains($to, '.tmp/old') && $backup === null) {
                $backup = $to;
                $target = $from;
            }
            return basename($from) !== 'new-1' && rename($from, $to);
        };
        PublicationFaults::$remove = static function (string $path) use (&$target): bool {
            return $path !== $target && unlink($path);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString($target, $error->getMessage());
        self::assertStringContainsString($backup, $error->getMessage());
        $after = $this->snapshot();
        self::assertNotSame($before[$target][0], $after[$target][0]);
        self::assertSame($before[$target], $after[$backup]);
    }

    /** @dataProvider publishers */
    public function testLongRecoveryListReachesTheConsoleWithoutLosingTheFinalPaths(string $kind): void
    {
        $this->out .= str_repeat('/' . str_repeat('x', 180), 12);
        $this->prepare($kind);
        $backups = [];
        PublicationFaults::$move = static function (string $from, string $to) use (&$backups): bool {
            if (str_contains($to, '.tmp/old')) {
                $backups[$from] = $to;
            }
            return basename($from) !== 'new-1' && ($backups[$to] ?? null) !== $from && rename($from, $to);
        };

        $tester = new CommandTester((new ArchetypeApplication())->find($kind === 'php' ? 'codegen' : 'xml:merge'));
        $options = ['--in' => $this->input, '--out' => $this->out];
        if ($kind === 'php') {
            $options['--managed'] = true;
        }
        self::assertSame(ToolException::EXIT_IO, $tester->execute($options));
        $text = $tester->getDisplay(true);
        self::assertStringContainsString('Incomplete rollback', $text);
        self::assertGreaterThan(4096, strlen($text));
        foreach (explode("\n", $text) as $line) {
            self::assertLessThanOrEqual(4099, strlen($line));
        }
        foreach ($backups as $path => $backup) {
            self::assertStringContainsString($path, $text);
            self::assertStringContainsString($backup, $text);
        }
    }

    /** @dataProvider publishers */
    public function testThrowingIoHandlerWithCleanRollbackHasTheOrdinaryIoExitCode(string $kind): void
    {
        $before = $this->prepare($kind);
        PublicationFaults::$move = static function (string $from, string $to): bool {
            if (basename($from) === 'new-1') {
                throw new \ErrorException('I/O error');
            }
            return rename($from, $to);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString('I/O error', $error->getMessage());
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testCleanupFailureAfterPublicationDoesNotRollBackCommittedFiles(string $kind): void
    {
        $before = $this->prepare($kind);
        $retained = [];
        PublicationFaults::$remove = static function (string $path) use (&$retained): bool {
            if (str_contains($path, '.tmp/old') && count($retained) < 2) {
                $retained[] = $path;
                return false;
            }
            return unlink($path);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString('Published files', $error->getMessage());
        self::assertCount(2, $retained);
        $after = $this->snapshot();
        foreach ($retained as $backup) {
            self::assertStringContainsString($backup, $error->getMessage());
            self::assertContains($after[$backup], $before);
            unset($after[$backup]);
        }
        self::assertSame(array_keys($before), array_keys($after));
        self::assertNotSame(array_column($before, 0), array_column($after, 0));
    }

    /** @return array<string,array{string,int}> */
    private function prepare(string $kind): array
    {
        foreach ([1, 2] as $version) {
            foreach (['First', 'Second'] as $name) {
                file_put_contents($this->input . "/{$name}.xml", <<<XML
                    <mapper namespace="App\\{$name}">
                        <select id="read" resultType="array">SELECT {$version} AS t</select>
                    </mapper>
                    XML);
            }
            if ($version === 1) {
                $this->publish($kind);
            }
        }
        foreach ($this->snapshot() as $path => $_) {
            if (!str_starts_with($path, $this->input . '/')) {
                chmod($path, $path === $this->report ? 0600 : 0640);
            }
        }
        return $this->snapshot();
    }

    private function publish(string $kind): void
    {
        if ($kind === 'php') {
            (new CodegenTool())->execute(new CodegenOptions([$this->input], $this->out, managed: true));
            return;
        }
        (new XmlMergeTool())->execute(new XmlMergeOptions([$this->input], $this->out, $this->report));
    }

    private function failure(string $kind, int $exit = ToolException::EXIT_IO): ToolException
    {
        try {
            $this->publish($kind);
            self::fail('Publication should have stopped');
        } catch (ToolException $error) {
            self::assertSame($exit, $error->exitCode(), $error->getMessage());
            return $error;
        }
    }

    /** @return array<string,array{string,int}> */
    private function snapshot(): array
    {
        clearstatcache();
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            $files[$path] = [file_get_contents($path), $entry->getPerms() & 0777];
        }
        ksort($files, SORT_STRING);
        return $files;
    }
}
