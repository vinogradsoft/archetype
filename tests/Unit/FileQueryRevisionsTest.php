<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\FileQueryRevisions;
use PHPUnit\Framework\TestCase;
use Test\Support\RevisionMetadata;

final class FileQueryRevisionsTest extends TestCase
{
    private string $dir;
    private FileQueryRevisions $writer;
    private FileQueryRevisions $reader;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/archetype-revisions-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->writer = new FileQueryRevisions($this->dir, ' app ');
        $this->reader = new FileQueryRevisions($this->dir, 'app');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testReadersBypassOnlyThePendingRegionAndRollbackCanRestoreIt(): void
    {
        $other = new FileQueryRevisions($this->dir, 'other');
        $stamp = $this->reader->current('0');
        $untouched = $this->reader->current('01');
        $isolated = $other->current('0');
        $release = $this->writer->beginInvalidation(' 0 ');
        self::assertNull($this->reader->current('0'));
        self::assertSame($untouched, $this->reader->current('01'));
        self::assertSame($isolated, $other->current('0'));
        $release(false);
        self::assertSame($stamp, $this->reader->current('0'));
    }

    public function testColdReadWhileWritingCannotPublishDataFromBeforeCommit(): void
    {
        $release = $this->writer->beginInvalidation('0');
        self::assertNull($this->reader->current('0'));
        $release(true);
        $next = $this->reader->current('0');
        self::assertIsString($next);
        self::assertSame($next, $this->writer->current('0'));
    }

    public function testAReaderBypassesAnExclusivePublisherWithoutChangingItsVersion(): void
    {
        $stamp = $this->reader->current('users');
        $file = fopen($this->revisionFile(), 'r+b');
        try {
            self::assertTrue(flock($file, LOCK_EX | LOCK_NB));
            self::assertNull($this->reader->current('users'));
        } finally {
            fclose($file);
        }
        self::assertSame($stamp, $this->reader->current('users'));
    }

    public function testRollbackCannotTruncateADifferentMarkerAtTheSameOffset(): void
    {
        $stamp = $this->reader->current('users');
        $release = $this->writer->beginInvalidation('users');
        // A lock upgrade can release the shared lock. Simulate a replacement
        // of the tail before the rolling-back writer gets exclusive access.
        $file = fopen($this->revisionFile(), 'r+b');
        try {
            fseek($file, -1, SEEK_END);
            fwrite($file, 'x');
        } finally {
            fclose($file);
        }
        $release(false);
        $replacement = $this->reader->current('users');
        self::assertIsString($replacement);
        self::assertNotSame($stamp, $replacement);
    }

    public function testARegularFileIsNotARevisionDirectory(): void
    {
        $this->reader->current('users');
        $revisions = new FileQueryRevisions($this->revisionFile(), 'app');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('directory is unavailable');
        $revisions->beginInvalidation('users');
    }

    /** @group security */
    public function testDirectoryPermissionsAreRecheckedBeforeEachOpen(): void
    {
        $revision = $this->writer->current('users');
        $path = $this->revisionFile();
        $before = file_get_contents($path);
        foreach ([0770, 0702] as $mode) {
            chmod($this->dir, $mode);
            try {
                $this->writer->beginInvalidation('users');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('private', $error->getMessage());
                self::assertSame($before, file_get_contents($path));
                continue;
            } finally {
                chmod($this->dir, 0700);
            }
            self::fail('Expected a private directory');
        }
        self::assertSame($revision, $this->reader->current('users'));
    }

    public static function unsafeFiles(): iterable
    {
        foreach ([0664, 0602, 0666] as $mode) {
            foreach (['current', 'beginInvalidation'] as $operation) {
                yield sprintf('%s %04o', $operation, $mode) => [$operation, $mode];
            }
        }
    }

    /**
     * @group security
     * @dataProvider unsafeFiles
     */
    public function testFilePermissionsAreRecheckedBeforeEachOpen(string $operation, int $mode): void
    {
        $revision = $this->reader->current('users');
        $path = $this->revisionFile();
        $before = file_get_contents($path);
        self::assertTrue(chmod($path, $mode));
        clearstatcache(true, $path);
        self::assertSame($mode, fileperms($path) & 0777);
        $error = null;
        try {
            $this->reader->$operation('users');
        } catch (\RuntimeException $failure) {
            $error = $failure;
        }
        self::assertNotNull($error, 'Accepted a writable revision file');
        self::assertStringContainsString('group or other', $error->getMessage());
        clearstatcache(true, $path);
        self::assertSame($mode, fileperms($path) & 0777);
        self::assertSame($before, file_get_contents($path));
        $file = fopen($path, 'r+b');
        try {
            self::assertTrue(flock($file, LOCK_EX | LOCK_NB));
        } finally {
            fclose($file);
        }
        self::assertTrue(chmod($path, 0600));
        self::assertSame($revision, $this->reader->current('users'));
    }

    public static function firstAccess(): iterable
    {
        foreach ([0077, 0022, 0002] as $mask) {
            foreach (['current', 'beginInvalidation'] as $operation) {
                yield sprintf('%s umask %04o', $operation, $mask) => [$operation, $mask];
            }
        }
    }

    /**
     * @group security
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBothPermissionChecksAreRequiredAndCloseRejectedHandles(): void
    {
        require_once __DIR__ . '/../Support/RevisionMetadata.php';
        RevisionMetadata::$mode = 0600;
        $stamp = $this->reader->current('users');
        $path = $this->revisionFile();
        foreach ([[0600, 0664], [0602, 0600]] as [$entry, $opened]) {
            self::assertTrue(chmod($path, $entry));
            RevisionMetadata::$mode = $opened;
            try {
                $this->writer->beginInvalidation('users');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('group or other', $error->getMessage());
                self::assertFalse(is_resource(RevisionMetadata::$handle));
                continue;
            }
            self::fail('One of the two permission checks was skipped');
        }
        self::assertTrue(chmod($path, 0600));
        self::assertSame($stamp, $this->reader->current('users'));
    }

    /**
     * @group security
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider firstAccess
     */
    public function testFirstOpenChecksTheActualModeBeforeUsingTheFile(string $operation, int $mask): void
    {
        umask($mask);
        $neighbor = $this->dir . '/neighbor';
        file_put_contents($neighbor, 'untouched');
        $mode = fileperms($neighbor) & 0777;
        $error = null;
        try {
            $result = $this->writer->$operation('users');
        } catch (\RuntimeException $error) {
            $result = null;
        }
        $path = $this->revisionFile();
        clearstatcache();
        self::assertSame($mask, umask());
        self::assertSame($mode, fileperms($neighbor) & 0777);
        self::assertSame('untouched', file_get_contents($neighbor));
        self::assertSame($mode, fileperms($path) & 0777);
        if (($mode & 0022) !== 0) {
            self::assertNotNull($error, 'Used an unsafe new file');
            self::assertStringContainsString('group or other', $error->getMessage());
            self::assertSame('', file_get_contents($path));
            return;
        }
        self::assertNull($error);
        if ($operation === 'beginInvalidation') {
            self::assertInstanceOf(\Closure::class, $result);
            self::assertNull($this->reader->current('users'));
            $result(true);
        } else {
            self::assertIsString($result);
            self::assertSame($result, $this->reader->current('users'));
        }
        $stamp = $this->writer->current('users');
        self::assertIsString($stamp);
        $this->writer->beginInvalidation('users')(true);
        self::assertNotSame($stamp, $this->reader->current('users'));
        self::assertSame($mode, fileperms($path) & 0777);
    }

    /** @group security */
    public function testLinkedRevisionRootIsRejectedEvenWithATrailingDot(): void
    {
        $alias = $this->dir . '/alias';
        symlink($this->dir, $alias);
        $this->expectException(\RuntimeException::class);
        (new FileQueryRevisions($alias . '/.', 'app'))->current('users');
    }

    public static function commitOrder(): iterable
    {
        yield 'commit finishes first' => [true];
        yield 'rollback finishes first' => [false];
    }

    /** @dataProvider commitOrder */
    public function testRollbackCannotCancelAnotherWritersCommit(bool $commitFirst): void
    {
        $stamp = $this->reader->current('users');
        $first = $this->writer->beginInvalidation('users');
        $second = $this->reader->beginInvalidation('users');
        $first($commitFirst);
        self::assertNull($this->reader->current('users'));
        $second(!$commitFirst);
        $next = $this->reader->current('users');
        self::assertIsString($next);
        self::assertNotSame($stamp, $next);
        self::assertSame($next, $this->writer->current('users'));
    }

    public function testRepeatedWritesWithoutReadsKeepOneBoundedFile(): void
    {
        $stamp = $this->reader->current('users');
        for ($i = 0; $i < 200; $i++) {
            $this->writer->beginInvalidation('users')(true);
        }
        $path = $this->revisionFile();
        self::assertLessThan(4096, filesize($path));
        self::assertNotSame($stamp, $this->reader->current('users'));
    }

    public function testCompactionNeverRestoresAnOldToken(): void
    {
        $seen = [];
        for ($i = 0; $i < 100; $i++) {
            $stamp = $this->reader->current('users');
            self::assertIsString($stamp);
            self::assertArrayNotHasKey($stamp, $seen);
            $seen[$stamp] = true;
            $this->writer->beginInvalidation('users')(true);
        }
        self::assertLessThan(4096, filesize($this->revisionFile()));
    }

    public function testMissingOrIncompleteMetadataNeverReusesARevision(): void
    {
        $stamp = $this->reader->current('users');
        $path = $this->revisionFile();
        file_put_contents($path, 'broken');
        $replacement = $this->reader->current('users');
        self::assertIsString($replacement);
        self::assertNotSame($stamp, $replacement);
        file_put_contents($path, 'R' . str_repeat('x', strlen($replacement)));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $this->reader->current('users'));
        unlink($path);
        self::assertNotSame($replacement, $this->reader->current('users'));
    }

    /** @group security */
    public function testRegionNamesNeverBecomePaths(): void
    {
        $name = '../users/list';
        self::assertIsString($this->reader->current($name));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}\.revision$/D', basename($this->revisionFile()));
    }

    public static function invalidDirectories(): iterable
    {
        yield 'stream' => ['php://memory'];
        yield 'working directory dependent' => ['var/revisions'];
        yield 'current drive dependent' => ['\relative\revisions'];
        if (DIRECTORY_SEPARATOR === '/') {
            yield 'Windows drive on Unix' => ['C:/relative/revisions'];
        }
    }

    /**
     * @group security
     * @dataProvider invalidDirectories
     */
    public function testDirectoryMustBeAbsoluteAndLocal(string $directory): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FileQueryRevisions($directory, 'app');
    }

    public static function links(): iterable
    {
        yield 'symbolic link' => [true];
        yield 'hard link' => [false];
    }

    /**
     * @group security
     * @dataProvider links
     */
    public function testAnExistingLinkCannotRedirectWrites(bool $symbolic): void
    {
        $this->reader->current('users');
        $path = $this->revisionFile();
        unlink($path);
        $target = $this->dir . '/target';
        file_put_contents($target, 'unchanged');
        self::assertTrue($symbolic ? symlink($target, $path) : link($target, $path));
        try {
            $this->writer->beginInvalidation('users');
            self::fail('Unsafe revision file accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('regular', $error->getMessage());
        }
        self::assertSame('unchanged', file_get_contents($target));
    }

    private function revisionFile(): string
    {
        $files = glob($this->dir . '/*.revision');
        self::assertCount(1, $files);
        return $files[0];
    }
}
