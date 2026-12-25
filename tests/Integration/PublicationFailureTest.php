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
        $this->root = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'archetype-publish-' . bin2hex(random_bytes(8));
        $this->input = $this->root . DIRECTORY_SEPARATOR . 'in';
        $this->out = $this->root . DIRECTORY_SEPARATOR . 'out';
        $this->report = $this->root . DIRECTORY_SEPARATOR . 'report.json';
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

    public static function phpModes(): iterable
    {
        yield 'ordinary' => ['additive'];
        yield 'managed' => ['php'];
    }

    /** @dataProvider publishers */
    public function testFirstBuildCanShareNewParentsButNeverAnotherPublishersLock(string $kind): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="App\One"/>');
        $parentCreated = false;
        $other = null;
        PublicationFaults::$mkdir = function (string $path, int $mode) use (&$parentCreated): bool {
            if ($path === $this->out) {
                $parentCreated = mkdir($path, $mode);
                throw new \ErrorException('Directory already created by another build');
            }
            return mkdir($path, $mode);
        };
        PublicationFaults::$write = function ($stream, string $contents) use (&$other, $kind): int|false {
            PublicationFaults::$write = null;
            $other = $this->failure($kind);
            return fwrite($stream, $contents);
        };
        $this->publish($kind);
        self::assertTrue($parentCreated);
        self::assertStringContainsString('.tmp', $other->getMessage());
        $this->assertPublished($kind);
        self::assertSame([], glob($this->out . '/.archetype-*.tmp'));
    }

    /** @dataProvider phpModes */
    public function testReplacedOutputDirectoryIsNeitherPopulatedNorPruned(string $kind): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="App\One"/>');
        $target = $this->out . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'One';
        $original = $this->root . DIRECTORY_SEPARATOR . 'prepared';
        PublicationFaults::$write = static function ($stream, string $data) use ($target, $original): int|false {
            PublicationFaults::$write = null;
            self::assertTrue(rename($target, $original));
            self::assertTrue(mkdir($target));
            return fwrite($stream, $data);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString($target, $error->getMessage());
        self::assertDirectoryExists($target);
        self::assertSame(['.', '..'], scandir($target));
        self::assertSame(['.', '..'], scandir($original));
        self::assertFileDoesNotExist($this->out . '/.archetype-codegen.json');
    }

    /** @dataProvider publishers */
    public function testReplacedStagingDirectoryIsNotUsedForFurtherWritesOrCleanup(string $kind): void
    {
        $before = $this->prepare($kind);
        $displaced = $this->root . DIRECTORY_SEPARATOR . 'displaced';
        $stage = null;
        $writes = 0;
        // Windows may hold the directory in place until the file handle is closed.
        PublicationFaults::$closed = static function (string $path) use (&$stage, &$writes, $displaced): void {
            if (++$writes === 1) {
                $stage = dirname($path);
                self::assertTrue(rename($stage, $displaced));
                self::assertTrue(mkdir($stage));
            }
        };
        $error = $this->failure($kind);
        self::assertStringContainsString($stage, $error->getMessage());
        self::assertSame(1, $writes);
        self::assertDirectoryExists($stage);
        self::assertSame(['.', '..'], scandir($stage));
        $after = $this->snapshot();
        unset($after[$displaced . DIRECTORY_SEPARATOR . 'new-0']);
        self::assertSame($before, $after);
    }

    /** @dataProvider publishers */
    public function testIdenticalReplacementDuringRollbackIsNotTheInstalledFile(string $kind): void
    {
        $before = $this->prepare($kind);
        $original = $this->root . DIRECTORY_SEPARATOR . 'installed';
        $target = $backup = null;
        PublicationFaults::$move = static function (string $from, string $to) use (&$target, &$backup, $original): bool {
            if ($target === null) {
                $target = $from;
                $backup = $to;
            }
            if (basename($from) === 'new-1') {
                self::assertTrue(rename($target, $original));
                self::assertTrue(copy($original, $target));
                self::assertTrue(chmod($target, fileperms($original) & 0777));
                return false;
            }
            return rename($from, $to);
        };
        $error = $this->failure($kind);
        self::assertStringContainsString('Incomplete rollback', $error->getMessage());
        self::assertStringContainsString($backup, $error->getMessage());
        self::assertStringContainsString($target, $error->getMessage());
        self::assertFileEquals($original, $target);
        self::assertSame($before[$target][0], file_get_contents($backup));
    }

    public function testFailedFirstBuildRemovesANumericRelativeRoot(): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="App\One"/>');
        $cwd = getcwd();
        try {
            self::assertTrue(chdir($this->root));
            $this->out = '123';
            PublicationFaults::$write = static fn(): bool => false;
            $error = $this->failure('php');
            self::assertStringContainsString('Incomplete staged file', $error->getMessage());
            self::assertDirectoryDoesNotExist($this->out);
        } finally {
            chdir($cwd);
        }
    }

    public function testNoNewDirectoryInsideAChangedParentDuringFirstBuild(): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="App\One"/>');
        $moved = $this->root . DIRECTORY_SEPARATOR . 'moved';
        $stage = $this->out . DIRECTORY_SEPARATOR . '.archetype-codegen.tmp';
        PublicationFaults::$mkdir = function (string $path, int $mode) use ($stage, $moved): bool {
            $ok = mkdir($path, $mode);
            if ($path === $stage) {
                self::assertTrue(rename($this->out, $moved));
                self::assertTrue(mkdir($this->out));
                self::assertTrue(mkdir($stage));
            }
            return $ok;
        };
        $error = $this->failure('php');
        self::assertStringContainsString($this->out, $error->getMessage());
        self::assertSame(['.', '..', basename($stage)], scandir($this->out));
        self::assertSame(['.', '..'], scandir($stage));
    }

    public function testCleanupDoesNotPruneReplacedParentsOfAnObsoleteClass(): void
    {
        $this->prepare('php');
        unlink($this->input . '/Second.xml');
        $dir = $this->out . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Second';
        $moved = $this->root . DIRECTORY_SEPARATOR . 'obsolete';
        PublicationFaults::$remove = static function (string $path) use ($dir, $moved): bool {
            PublicationFaults::$remove = null;
            self::assertTrue(rename($dir, $moved));
            self::assertTrue(mkdir($dir));
            return unlink($path);
        };
        $error = $this->failure('php');
        self::assertStringContainsString('Published files', $error->getMessage());
        self::assertStringContainsString($dir, $error->getMessage());
        self::assertDirectoryExists($dir);
        self::assertSame(['.', '..'], scandir($dir));
        self::assertStringNotContainsString('Second', file_get_contents($this->out . '/.archetype-codegen.json'));
    }

    public function testFailureToPruneAnEmptyObsoleteDirectoryIsACleanupError(): void
    {
        $this->prepare('php');
        unlink($this->input . '/Second.xml');
        $dir = $this->out . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Second';
        $attempts = 0;
        PublicationFaults::$rmdir = static function (string $path) use ($dir, &$attempts): bool {
            if ($path === $dir) {
                ++$attempts;
                return false;
            }
            return rmdir($path);
        };
        $cli = new CommandTester((new ArchetypeApplication())->find('codegen'));
        self::assertSame(ToolException::EXIT_IO, $cli->execute([
            '--in' => $this->input, '--out' => $this->out, '--managed' => true,
        ]));
        self::assertStringContainsString('Published files', $cli->getDisplay());
        self::assertStringContainsString($dir, $cli->getDisplay());
        self::assertSame(1, $attempts);
        self::assertSame(['.', '..'], scandir($dir));
        self::assertDirectoryDoesNotExist($this->out . '/.archetype-codegen.tmp');
        self::assertStringNotContainsString('Second', file_get_contents($this->out . '/.archetype-codegen.json'));
        $this->assertPublished('php');
    }

    /** @dataProvider publishers */
    public function testFailureToReleaseTheLockOnAbortRetainsTheOriginalCause(string $kind): void
    {
        $before = $this->prepare($kind);
        $stage = $this->out . DIRECTORY_SEPARATOR . ($kind === 'php' ? '.archetype-codegen.tmp' : '.archetype-xml-merge.tmp');
        PublicationFaults::$write = static fn(): bool => false;
        PublicationFaults::$rmdir = static fn(string $path): bool => $path !== $stage && rmdir($path);
        $error = $this->failure($kind);
        self::assertStringContainsString('Incomplete staged file', $error->getMessage());
        self::assertStringContainsString($stage, $error->getMessage());
        self::assertStringNotContainsString('Published files', $error->getMessage());
        self::assertSame(['.', '..'], scandir($stage));
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testShortWriteDoesNotAuthorizeRemovingDifferentContents(string $kind): void
    {
        $before = $this->prepare($kind);
        $temporary = null;
        PublicationFaults::$write = static fn($stream, string $contents): int|false => fwrite($stream, $contents, 1);
        PublicationFaults::$closed = static function (string $path) use (&$temporary): void {
            $temporary = $path;
            file_put_contents($path, 'preserve');
        };
        $error = $this->failure($kind);
        self::assertStringContainsString('Incomplete staged file', $error->getMessage());
        self::assertStringContainsString('Incomplete rollback', $error->getMessage());
        self::assertStringContainsString($temporary, $error->getMessage());
        $before[$temporary] = ['preserve', fileperms($temporary) & 0777];
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testFailureToReleaseTheLockIsReportedAfterCommit(string $kind): void
    {
        $before = $this->prepare($kind);
        $stage = $this->out . DIRECTORY_SEPARATOR . ($kind === 'php' ? '.archetype-codegen.tmp' : '.archetype-xml-merge.tmp');
        PublicationFaults::$rmdir = static fn(string $path): bool => $path !== $stage && rmdir($path);
        $error = $this->failure($kind);
        self::assertStringContainsString('Published files', $error->getMessage());
        self::assertStringContainsString($stage, $error->getMessage());
        self::assertSame(['.', '..'], scandir($stage));
        self::assertNotSame($before, $this->snapshot());
        PublicationFaults::$rmdir = null;
        $this->failure($kind);
        self::assertTrue(rmdir($stage));
        $this->publish($kind);
    }

    /** @dataProvider publishers */
    public function testModifiedStagedFileCannotBeInstalledOrDiscarded(string $kind): void
    {
        $before = $this->prepare($kind);
        $first = null;
        PublicationFaults::$write = static function ($stream, string $data) use (&$first): int|false {
            if ($first === null) {
                $first = stream_get_meta_data($stream)['uri'];
            } else {
                PublicationFaults::$write = null;
                file_put_contents($first, 'changed after staging');
            }
            return fwrite($stream, $data);
        };
        $failure = $this->failure($kind);
        self::assertStringContainsString($first, $failure->getMessage());
        $before[$first] = ['changed after staging', fileperms($first) & 0777];
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testRollbackRetainsABackupChangedAfterVerification(string $kind): void
    {
        $before = $this->prepare($kind);
        $target = $backup = null;
        PublicationFaults::$move = static function (string $from, string $to) use (&$target, &$backup): bool {
            if ($target === null) {
                $target = $from;
                $backup = $to;
            }
            if (basename($from) === 'new-1') {
                file_put_contents($backup, 'keep for inspection');
                return false;
            }
            return rename($from, $to);
        };
        $failure = $this->failure($kind);
        self::assertStringContainsString('Incomplete rollback', $failure->getMessage());
        self::assertStringContainsString('new-1', $failure->getMessage());
        self::assertStringContainsString($target, $failure->getMessage());
        self::assertStringContainsString($backup, $failure->getMessage());
        $before[$backup] = ['keep for inspection', $before[$target][1]];
        unset($before[$target]);
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider publishers */
    public function testCleanupKeepsAnUnexpectedBackupAfterCommit(string $kind): void
    {
        $before = $this->prepare($kind);
        $backup = null;
        PublicationFaults::$move = function (string $from, string $to) use (&$backup, $kind): bool {
            $backup ??= $to;
            $ok = rename($from, $to);
            if ($to === ($kind === 'php' ? $this->out . DIRECTORY_SEPARATOR . '.archetype-codegen.json' : $this->report)) {
                file_put_contents($backup, 'unrelated file');
            }
            return $ok;
        };
        $failure = $this->failure($kind);
        self::assertStringContainsString('Published files', $failure->getMessage());
        self::assertStringContainsString($backup, $failure->getMessage());
        self::assertSame('unrelated file', file_get_contents($backup));
        $after = $this->snapshot();
        unset($after[$backup]);
        self::assertSame(array_keys($before), array_keys($after));
        self::assertNotSame($before, $after);
        $this->assertPublished($kind);
    }

    public static function overlappingMerges(): iterable
    {
        foreach (['first' => false, 'repeat' => true] as $build => $repeat) {
            foreach (['same' => 7, 'different' => 1] as $input => $other) {
                foreach (['none', 'inside', 'outside'] as $placement) {
                    yield "{$build}, {$input} input, report {$placement}" => [$repeat, $other, $placement];
                }
            }
        }
    }

    /** @dataProvider overlappingMerges */
    public function testXmlMergePlansAfterTheOtherPublisherReleasesTheLock(bool $repeat, int $other, string $placement): void
    {
        foreach ([0, 1, 7] as $number) {
            file_put_contents($this->input . DIRECTORY_SEPARATOR . "{$number}.xml", <<<XML
                <mapper namespace="One"><select id="read" resultType="array">SELECT {$number} AS value</select></mapper>
                XML);
        }
        $report = match ($placement) {
            'none' => null,
            'inside' => $this->out . DIRECTORY_SEPARATOR . 'summary.json',
            'outside' => $this->root . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . 'summary.json',
        };
        if ($repeat) {
            $this->mergeAndCheck($other === 7 ? 7 : 0, $report);
        }

        // Give a second CLI its entire turn before the first one acquires the XML lock.
        $completed = false;
        PublicationFaults::$mkdir = function (string $path, int $mode, bool $recursive) use ($other, $report, &$completed): bool {
            if ($path === $this->out . DIRECTORY_SEPARATOR . '.archetype-xml-merge.tmp') {
                PublicationFaults::$mkdir = null;
                $this->mergeAndCheck($other, $report, child: true);
                $completed = true;
            }
            return mkdir($path, $mode, $recursive);
        };
        $this->mergeAndCheck(7, $report);
        self::assertTrue($completed);
    }

    private function mergeAndCheck(int $number, ?string $report, bool $child = false): void
    {
        $input = $this->input . DIRECTORY_SEPARATOR . "{$number}.xml";
        $args = ['--in' => $input, '--out' => $this->out, '--strict' => true];
        if ($report !== null) {
            $args['--report-out'] = $report;
        }
        if ($child) {
            $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/archetype', 'xml:merge'];
            foreach ($args as $option => $value) {
                $command[] = $option;
                if ($value !== true) {
                    $command[] = $value;
                }
            }
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            $message = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process), $message);
        } else {
            $cli = new CommandTester((new ArchetypeApplication())->find('xml:merge'));
            self::assertSame(0, $cli->execute($args), $cli->getDisplay());
            $message = $cli->getDisplay();
        }
        self::assertStringNotContainsString('Cannot remove directory', $message);
        clearstatcache(true);
        $xml = $this->out . DIRECTORY_SEPARATOR . '0000-One.xml';
        $manifest = json_decode(file_get_contents($this->out . '/.archetype-xml-merge.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([basename($xml) => hash_file('sha256', $xml)], $manifest);
        self::assertStringContainsString("SELECT {$number} AS value", file_get_contents($xml));
        self::assertDirectoryDoesNotExist($this->out . '/.archetype-xml-merge.tmp');
        if ($report !== null) {
            $data = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ok', $data['status']);
            self::assertSame([$input], $data['input']['files']);
            self::assertSame([$xml], $data['merged']['writtenFiles']);
            self::assertSame([], glob(dirname($report) . '/.archetype-report-*'));
        }
    }

    public function testXmlMergeLosingTheFirstLockLeavesTheBusyDirectoryAlone(): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="One"/>');
        file_put_contents($this->report, 'previous report');
        $stage = $this->out . DIRECTORY_SEPARATOR . '.archetype-xml-merge.tmp';
        PublicationFaults::$mkdir = static function (string $path, int $mode) use ($stage): bool {
            if ($path === $stage) {
                mkdir($stage, $mode);
                file_put_contents($stage . '/new-0', 'other writer');
            }
            return mkdir($path, $mode);
        };
        $cli = new CommandTester((new ArchetypeApplication())->find('xml:merge'));
        $args = ['--in' => $this->input, '--out' => $this->out, '--report-out' => $this->report];
        self::assertSame(ToolException::EXIT_IO, $cli->execute($args), $cli->getDisplay());
        self::assertStringContainsString('.archetype-xml-merge.tmp', $cli->getDisplay());
        self::assertStringNotContainsString('Cannot remove directory', $cli->getDisplay());
        self::assertSame('other writer', file_get_contents($stage . '/new-0'));
        self::assertSame('previous report', file_get_contents($this->report));
        self::assertSame([], glob($this->root . '/.archetype-report-*'));
    }

    public static function reports(): iterable
    {
        yield 'XML with report' => ['xml'];
        yield 'standalone report' => ['report'];
    }

    /** @dataProvider reports */
    public function testUnexpectedReportDuringParentCreationIsPreserved(string $kind): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="One"/>');
        $this->report = $this->root . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . 'summary.json';
        PublicationFaults::$mkdir = function (string $path, int $mode): bool {
            $created = mkdir($path, $mode);
            if ($path === dirname($this->report)) {
                file_put_contents($this->report, 'independent report');
            }
            return $created;
        };
        $error = $this->failure($kind, ToolException::EXIT_INVALID_INPUT);
        self::assertStringContainsString($this->report, $error->getMessage());
        self::assertStringNotContainsString('Cannot remove directory', implode("\n", $error->messages()));
        self::assertSame('independent report', file_get_contents($this->report));
        self::assertSame([], glob(dirname($this->report) . '/.archetype-report-*'));
        self::assertDirectoryDoesNotExist($this->out);
    }

    /** @dataProvider reports */
    public function testFailedFirstWriteRemovesOnlyNewEmptyParents(string $kind): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="App\One"/>');
        $this->report = $this->root . DIRECTORY_SEPARATOR . 'artifacts' . DIRECTORY_SEPARATOR . 'new' . DIRECTORY_SEPARATOR . 'report.json';
        mkdir(dirname($this->report, 2));
        PublicationFaults::$write = static fn(): bool => false;
        $this->failure($kind);
        self::assertDirectoryExists(dirname($this->report, 2));
        self::assertDirectoryDoesNotExist(dirname($this->report));
        self::assertDirectoryDoesNotExist($this->out);
    }

    public function testFailedReportCanRemoveANewEmptyParentWithoutListingIt(): void
    {
        file_put_contents($this->input . '/one.xml', '<mapper namespace="One"/>');
        $dir = $this->root . DIRECTORY_SEPARATOR . 'reports';
        $this->report = $dir . DIRECTORY_SEPARATOR . 'summary.json';
        PublicationFaults::$mkdir = static fn(string $path): bool => mkdir($path, 0300);
        PublicationFaults::$write = static fn(): bool => false;
        try {
            $failure = $this->failure('report');
            self::assertStringContainsString('Incomplete staged file', $failure->getMessage());
            self::assertDirectoryDoesNotExist($dir);
        } finally {
            if (is_dir($dir)) {
                chmod($dir, 0700);
            }
        }
    }

    /** @dataProvider reports */
    public function testReplacingTheReportParentDoesNotRedirectInstallationOrCleanup(string $kind): void
    {
        $dir = $this->root . DIRECTORY_SEPARATOR . 'separate';
        $moved = $this->root . DIRECTORY_SEPARATOR . 'prior';
        $this->report = $dir . DIRECTORY_SEPARATOR . 'result.json';
        $before = $this->prepare($kind);
        $temporary = null;
        PublicationFaults::$closed = static function (string $path) use ($dir, $moved, &$temporary): void {
            if (dirname($path) === $dir) {
                $temporary = $path;
                self::assertTrue(rename($dir, $moved));
                self::assertTrue(mkdir($dir));
                file_put_contents($path, 'unrelated');
            }
        };
        $failure = $this->failure($kind);
        self::assertStringContainsString($dir, $failure->getMessage());
        self::assertSame('unrelated', file_get_contents($temporary));
        self::assertFileDoesNotExist($this->report);
        self::assertSame($before[$this->report][0], file_get_contents($moved . DIRECTORY_SEPARATOR . 'result.json'));
        unset($before[$this->report]);
        self::assertSame($before, array_intersect_key($this->snapshot(), $before));
    }

    /** @dataProvider reports */
    public function testConcurrentReportPublisherCannotReplaceAReportBeingPrepared(string $kind): void
    {
        $this->prepare($kind);
        $second = null;
        PublicationFaults::$write = function ($stream, string $data) use (&$second): int|false {
            if (dirname(stream_get_meta_data($stream)['uri']) === dirname($this->report)) {
                PublicationFaults::$write = null;
                try {
                    $this->publish('report');
                } catch (ToolException $error) {
                    $second = $error->exitCode();
                }
            }
            return fwrite($stream, $data);
        };
        $this->publish($kind);
        self::assertSame(ToolException::EXIT_IO, $second);
        $report = json_decode(file_get_contents($this->report), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount($kind === 'xml' ? 2 : 0, $report['merged']['writtenFiles']);
        self::assertSame([], glob(dirname($this->report) . '/.archetype-report-*'));
    }

    /** @dataProvider reports */
    public function testChangedReportIsNeverReplacedByTheFinalMove(string $kind): void
    {
        $this->report = $this->root . DIRECTORY_SEPARATOR . 'separate' . DIRECTORY_SEPARATOR . 'result.json';
        $before = $this->prepare($kind);
        PublicationFaults::$write = function ($stream, string $data): int|false {
            if (dirname(stream_get_meta_data($stream)['uri']) === dirname($this->report)) {
                file_put_contents($this->report, 'changed independently');
            }
            return fwrite($stream, $data);
        };
        $failure = $this->failure($kind, ToolException::EXIT_INVALID_INPUT);
        self::assertStringContainsString($this->report, $failure->getMessage());
        $before[$this->report][0] = 'changed independently';
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider reports */
    public function testSameBytesDoNotAuthorizeReplacingADifferentReport(string $kind): void
    {
        $before = $this->prepare($kind);
        $original = $this->root . DIRECTORY_SEPARATOR . 'previous';
        PublicationFaults::$closed = function (string $path) use ($original): void {
            if (dirname($path) === dirname($this->report)) {
                self::assertTrue(rename($this->report, $original));
                self::assertTrue(copy($original, $this->report));
                self::assertTrue(chmod($this->report, fileperms($original) & 0777));
            }
        };
        $failure = $this->failure($kind, ToolException::EXIT_INVALID_INPUT);
        self::assertStringContainsString($this->report, $failure->getMessage());
        $before[$original] = $before[$this->report];
        ksort($before, SORT_STRING);
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider reports */
    public function testUnexpectedReportStopsTheCliAndRestoresAnyExport(string $kind): void
    {
        $before = $this->prepare($kind);
        unlink($this->report);
        PublicationFaults::$closed = function (string $path): void {
            if (dirname($path) === dirname($this->report)) {
                file_put_contents($this->report, 'other report');
            }
        };
        $options = ['--in' => $this->input, '--report-out' => $this->report];
        if ($kind === 'xml') {
            $options['--out'] = $this->out;
        }
        $cli = new CommandTester((new ArchetypeApplication())->find('xml:merge'));
        self::assertSame(ToolException::EXIT_INVALID_INPUT, $cli->execute($options), $cli->getDisplay());
        self::assertStringContainsString($this->report, $cli->getDisplay());
        $before[$this->report] = ['other report', fileperms($this->report) & 0777];
        self::assertSame($before, $this->snapshot());
    }

    /** @dataProvider reports */
    public function testFinalMoveFailurePreservesPreviousReportAndOtherFiles(string $kind): void
    {
        $this->report = $this->root . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . 'result.json';
        $before = $this->prepare($kind);
        $attempted = false;
        PublicationFaults::$move = function (string $from, string $to) use (&$attempted): bool {
            if ($to === $this->report) {
                $attempted = true;
                self::assertSame(dirname($this->report), dirname($from));
                return false;
            }
            return rename($from, $to);
        };
        $this->failure($kind);
        self::assertTrue($attempted);
        self::assertSame($before, $this->snapshot());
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
                $other = $dir . DIRECTORY_SEPARATOR . ($kind === 'php' ? 'old' . DIRECTORY_SEPARATOR . '.archetype-codegen.json' : 'old-2');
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
            if (str_contains($to, '.tmp' . DIRECTORY_SEPARATOR . 'old') && ++$moved === 2) {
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
            if (str_contains($to, '.tmp' . DIRECTORY_SEPARATOR . 'old')) {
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
            if (str_contains($to, '.tmp' . DIRECTORY_SEPARATOR . 'old') && $backup === null) {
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
            if (str_contains($to, '.tmp' . DIRECTORY_SEPARATOR . 'old')) {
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
            if (str_contains($to, '.tmp' . DIRECTORY_SEPARATOR . 'old') && $backup === null) {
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
            if (str_contains($to, '.tmp' . DIRECTORY_SEPARATOR . 'old')) {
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
            if (str_contains($path, '.tmp' . DIRECTORY_SEPARATOR . 'old') && count($retained) < 2) {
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
        $this->assertPublished($kind);
    }

    private function assertPublished(string $kind): void
    {
        if ($kind === 'xml') {
            $hashes = json_decode(file_get_contents($this->out . '/.archetype-xml-merge.json'), true, flags: JSON_THROW_ON_ERROR);
            $report = json_decode(file_get_contents($this->report), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ok', $report['status']);
            self::assertSame(array_keys($hashes), array_map(basename(...), $report['merged']['writtenFiles']));
        } else {
            $manifest = json_decode(file_get_contents($this->out . '/.archetype-codegen.json'), true, flags: JSON_THROW_ON_ERROR);
            $hashes = $manifest['files'];
        }
        self::assertNotEmpty($hashes);
        foreach ($hashes as $path => $hash) {
            self::assertSame($hash, hash_file('sha256', $this->out . '/' . $path));
        }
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
                if ($kind === 'xml' || $kind === 'report') {
                    file_put_contents($this->report, '{"status":"previous"}');
                }
            }
        }
        foreach ($this->snapshot() as $path => $_) {
            if (!str_starts_with($path, $this->input . DIRECTORY_SEPARATOR)) {
                chmod($path, $path === $this->report ? 0600 : 0640);
            }
        }
        return $this->snapshot();
    }

    private function publish(string $kind): void
    {
        if ($kind === 'php' || $kind === 'additive') {
            (new CodegenTool())->execute(new CodegenOptions([$this->input], $this->out, managed: $kind === 'php'));
            return;
        }
        (new XmlMergeTool())->execute(new XmlMergeOptions([$this->input], $kind === 'report' ? null : $this->out, $this->report));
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
