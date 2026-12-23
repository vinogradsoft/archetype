<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\ArchetypeApplication;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlFile;
use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Support\XmlReadFaults;

/**
 * @group security
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class XmlInputReadTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="App\Weather">

  <select id="wind" resultType="array">SELECT 1 AS speed</select>
</mapper>
XML;
    private string $root;
    private string $input;
    private string $path;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Support/XmlReadFaults.php';
        $this->root = realpath(sys_get_temp_dir()) . '/archetype-read-' . bin2hex(random_bytes(8));
        $this->input = $this->root . '/input';
        self::assertTrue(mkdir($this->input, 0700, true));
        $this->path = $this->input . '/b.xml';
        file_put_contents($this->path, self::XML);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public static function phases(): iterable
    {
        yield 'digest' => [1];
        yield 'load' => [2];
    }

    /** @dataProvider phases */
    public function testWrongHandleIsRejectedEvenWhenTheBytesMatch(int $phase): void
    {
        $copy = $this->root . '/copy.xml';
        self::assertTrue(copy($this->path, $copy));
        self::assertNotSame(fileinode($this->path), fileinode($copy));
        $opened = [];
        XmlReadFaults::$open = static function (string $path, string $mode) use ($phase, $copy, &$opened) {
            return $opened[] = fopen(count($opened) + 1 === $phase ? $copy : $path, $mode);
        };
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('XML file changed after validation: ' . $this->path);
        try {
            (new XmlMergeService())->mergeFiles([$this->path]);
        } finally {
            self::assertCount($phase, $opened);
            self::assertSame([], array_filter($opened, is_resource(...)));
        }
    }

    public function testDirectCompilerRejectsAMissingHandleIdentity(): void
    {
        XmlReadFaults::$stat = static fn($stream): false => false;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($this->path);
        (new MappingCompiler())->validateFile($this->path);
    }

    public function testDirectCompilerReadsAnOrdinaryFileOnceAndReportsAnEmptyDocument(): void
    {
        $opens = 0;
        XmlReadFaults::$open = static function (string $path, string $mode) use (&$opens) {
            ++$opens;
            return fopen($path, $mode);
        };
        $compiler = new MappingCompiler();
        chmod($this->path, 0701);
        self::assertSame('App\Weather', $compiler->validateFile($this->path)->getNamespace());
        self::assertSame(1, $opens);
        file_put_contents($this->path, '');
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid XML: empty document');
        $compiler->validateFile($this->path);
    }

    public function testSizeAndCanonicalNameAreCheckedBeforeOpening(): void
    {
        $opens = 0;
        XmlReadFaults::$open = static function (string $path, string $mode) use (&$opens) {
            ++$opens;
            return fopen($path, $mode);
        };
        $size = strlen(self::XML);
        try {
            MapperXmlFile::capture($this->path, $size - 1);
            self::fail('The size limit must apply before the digest pass');
        } catch (MappingException $error) {
            self::assertStringContainsString('exceeds max size', $error->getMessage());
        }
        self::assertSame(0, $opens);
        $file = MapperXmlFile::capture($this->path, $size);
        // Same device, inode, length and digest. Only the canonical path changed.
        $target = $this->input . '/original.xml';
        self::assertTrue(rename($this->path, $target));
        self::assertTrue(symlink($target, $this->path));
        try {
            $file->read();
            self::fail('A changed path cannot be reopened');
        } catch (MappingException $error) {
            self::assertStringContainsString('changed after validation', $error->getMessage());
        }
        self::assertSame(1, $opens);
    }

    public function testOpenHandleMustDescribeARegularFileWithAKnownSize(): void
    {
        foreach ([['mode' => 0040700], ['size' => -1]] as $change) {
            XmlReadFaults::$stat = static fn($stream): array => $change + fstat($stream);
            try {
                MapperXmlFile::readFile($this->path);
                self::fail('Expected an invalid open file to be rejected');
            } catch (MappingException $error) {
                self::assertStringContainsString('Failed to read XML file', $error->getMessage());
            }
        }
    }

    public function testGrowthInvalidatesCachedMetadataBeforeReopening(): void
    {
        // Model a cached result that survives writes by another process.
        XmlReadFaults::$statCache = [];
        $size = strlen(self::XML);
        $writer = fopen($this->path, 'r+b');
        try {
            $file = MapperXmlFile::capture($this->path, $size);
            self::assertSame($size, stat($this->path)['size']);
            self::assertTrue(ftruncate($writer, $size + 1));
            XmlReadFaults::$open = static fn() => self::fail('An oversized file must not be reopened');
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('exceeds max size');
            $file->read();
        } finally {
            fclose($writer);
        }
    }

    public function testDigestReadAheadSaturatesAtThePlatformIntegerLimit(): void
    {
        // Report a synthetic size to both metadata checks. No large file or buffer is needed.
        foreach ([PHP_INT_MAX - 1, PHP_INT_MAX] as $size) {
            XmlReadFaults::$pathStat = static fn(string $path): array => ['size' => $size] + stat($path);
            XmlReadFaults::$stat = static fn($stream): array => ['size' => $size] + fstat($stream);
            XmlReadFaults::$hash = static function (\HashContext $hash, $stream, int $length): int {
                self::assertSame(PHP_INT_MAX, $length);
                return 0;
            };
            try {
                MapperXmlFile::capture($this->path, PHP_INT_MAX);
                self::fail('The digest pass must reject a short read');
            } catch (MappingException $error) {
                self::assertStringContainsString('Failed to read complete XML file', $error->getMessage());
            }
        }
    }

    public function testBothReadsAreBoundedAndOnlyValidatedBytesReachDom(): void
    {
        $size = strlen(self::XML);
        putenv("ARCHETYPE_MAPPER_MAX_XML_BYTES={$size}");
        $lengths = [];
        XmlReadFaults::$hash = static function (\HashContext $hash, $stream, int $length) use (&$lengths): int {
            $lengths[] = $length;
            return hash_update_stream($hash, $stream, $length);
        };
        XmlReadFaults::$read = static function ($stream, int $length) use (&$lengths): string {
            $lengths[] = $length;
            return stream_get_contents($stream, $length);
        };
        $merged = (new XmlMergeService())->mergeFiles([$this->path, $this->path]);
        self::assertSame([$size + 1, $size + 1], $lengths);
        $origin = $merged->origin('App\Weather', 'statement', 'wind');
        self::assertSame($this->path, $origin->sourceFile);
        self::assertSame(3, $origin->line);
        self::assertStringContainsString('SELECT 1 AS speed', $merged->mergedXml['App\Weather']);

        // A same-size replacement delivered by the read must fail before XML parsing.
        XmlReadFaults::$read = static fn($stream, int $length): string => str_replace('<select', '!select', stream_get_contents($stream, $length));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('XML file changed after validation: ' . $this->path);
        (new XmlMergeService())->mergeFiles([$this->path]);
    }

    public static function faults(): iterable
    {
        yield 'open failed' => ['open', 'Failed to read'];
        yield 'short digest' => ['short hash', 'Failed to read'];
        yield 'short load' => ['short read', 'Failed to read'];
        yield 'failed load' => ['read', 'Failed to read'];
        yield 'growth on first pass' => ['growth', 'exceeds max size'];
        yield 'growth on second pass' => ['growth on read', 'exceeds max size'];
        yield 'replacement during load' => ['replace on read', 'changed after validation'];
        yield 'same-size edit between passes' => ['edit', 'changed after validation'];
        yield 'different file with identical content' => ['replace', 'changed after validation'];
        yield 'over limit' => ['limit', 'exceeds max size'];
    }

    /** @dataProvider faults */
    public function testCommandsRejectIncompleteInputsWithoutPublishing(string $fault, string $message): void
    {
        $out = $this->root . '/output';
        $commands = [
            'xml:merge' => [2, ['--out' => $out . '/xml', '--report-out' => $this->root . '/report.json', '--strict' => true]],
            'codegen' => [1, ['--out' => $out . '/php', '--managed' => true]],
            'diagnostics' => [1, ['--no-sql' => true, '--strict' => true]],
        ];
        $app = new ArchetypeApplication();
        $args = ['--in' => [$this->input]];
        foreach ($commands as $name => [, $options]) {
            $command = new CommandTester($app->find($name));
            self::assertSame(0, $command->execute($options + $args), $command->getDisplay());
        }
        $before = $this->published();
        self::assertGreaterThan(3, count($before));
        // A good earlier entry would change the output if any part of this run were published.
        file_put_contents($this->input . '/a.xml', str_replace('wind', 'rain', self::XML));
        foreach ($commands as $name => [$code, $options]) {
            file_put_contents($this->path, self::XML);
            $this->failRead($fault);
            $command = new CommandTester($app->find($name));
            self::assertSame($code, $command->execute($options + $args), $name . ': ' . $command->getDisplay());
            self::assertStringContainsString($message, $command->getDisplay());
            self::assertStringContainsString($this->path, $command->getDisplay());
            self::assertSame($before, $this->published());
        }
    }

    private function failRead(string $fault): void
    {
        putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . strlen(self::XML));
        $path = $this->path;
        $loads = 0;
        XmlReadFaults::$open = static function (string $file, string $mode) use ($fault, $path, &$loads) {
            if ($file === $path && ++$loads === 2) {
                if ($fault === 'open') {
                    return false;
                }
                if ($fault === 'edit') {
                    file_put_contents($file, str_replace('SELECT 1', 'SELECT 2', self::XML));
                }
                if ($fault === 'replace') {
                    rename($file, $file . '.old');
                    file_put_contents($file, self::XML);
                }
            }
            return fopen($file, $mode);
        };
        XmlReadFaults::$hash = static function (\HashContext $hash, $stream, int $length) use ($fault, $path): int {
            if (stream_get_meta_data($stream)['uri'] === $path) {
                if ($fault === 'growth') {
                    file_put_contents($path, '  ', FILE_APPEND);
                } elseif ($fault === 'short hash') {
                    $length = 5;
                }
            }
            return hash_update_stream($hash, $stream, $length);
        };
        XmlReadFaults::$read = static function ($stream, int $length) use ($fault, $path): string|false {
            if (stream_get_meta_data($stream)['uri'] === $path) {
                if ($fault === 'read') {
                    return false;
                }
                if ($fault === 'short read') {
                    $length = 5;
                } elseif ($fault === 'growth on read') {
                    file_put_contents($path, '  ', FILE_APPEND);
                } elseif ($fault === 'replace on read') {
                    rename($path, $path . '.old');
                    file_put_contents($path, self::XML);
                }
            }
            return stream_get_contents($stream, $length);
        };
        if ($fault === 'limit') {
            file_put_contents($path, ' ', FILE_APPEND);
        }
    }

    private function published(): array
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            if (!str_starts_with($path, $this->input . '/')) {
                $files[$path] = hash_file('sha256', $path);
            }
        }
        ksort($files);
        return $files;
    }
}
