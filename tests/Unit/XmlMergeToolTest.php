<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeResult;
use Archetype\Tool\XmlMergeTool;
use PHPUnit\Framework\TestCase;

final class XmlMergeToolTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/merge';
    private string $dir;
    private string $input;
    private string $out;
    private string $report;
    private XmlMergeTool $tool;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'archetype-xml-merge-tool-' . bin2hex(random_bytes(6));
        $this->input = $this->dir . '/in';
        $this->out = $this->dir . '/out';
        $this->report = $this->out . '/report.json';
        $this->tool = new XmlMergeTool($this->dir);
        mkdir($this->input, 0700, true);
        file_put_contents($this->input . '/a.xml', '<mapper namespace="A"><sql id="filter">x = 1</sql></mapper>');
        file_put_contents($this->input . '/b.xml', '<mapper namespace="B"/>');
    }

    protected function tearDown(): void
    {
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            if ($path->isDir() && !$path->isLink()) {
                rmdir($path->getPathname());
            } else {
                unlink($path->getPathname());
            }
        }
        rmdir($this->dir);
    }

    public function testMergeWritesOutputAndJsonReport(): void
    {
        $options = new XmlMergeOptions([self::FIXTURES . '/ok'], 'out', 'artifacts/report.json', pretty: true);
        $result = $this->tool->execute($options);
        self::assertFalse($result->hasConflicts());
        self::assertCount(1, $result->writtenFiles);
        self::assertStringContainsString('active = 1', file_get_contents($result->writtenFiles[0]));
        $json = file_get_contents($this->dir . '/artifacts/report.json');
        self::assertStringContainsString("\n", $json);
        self::assertSame($result->toReportArray(), json_decode($json, true));
        self::assertSame($result->writtenFiles, $this->tool->execute($options)->writtenFiles);
    }

    public function testRebuildReplacesQueriesAndPreservesUnrelatedFiles(): void
    {
        $first = $this->export();
        file_put_contents($this->out . '/README.md', 'keep');
        file_put_contents($this->input . '/override.xml', '<mapper namespace="A"><sql id="filter">x = 2</sql></mapper>');
        $second = $this->export();
        self::assertSame($first->writtenFiles, $second->writtenFiles);
        self::assertStringContainsString('x = 2', file_get_contents($second->writtenFiles[0]));
        unlink($this->input . '/override.xml');
        $third = $this->export();
        self::assertStringContainsString('x = 1', file_get_contents($third->writtenFiles[0]));
        self::assertSame('keep', file_get_contents($this->out . '/README.md'));
        self::assertSame($third->toReportArray(), json_decode(file_get_contents($this->report), true));
    }

    public function testStrictConflictWritesOnlyTheReportAndTheNextRunCanRecover(): void
    {
        $previous = $this->export();
        $before = $this->snapshot();
        try {
            $this->tool->execute(new XmlMergeOptions([self::FIXTURES . '/conflict'], $this->out, $this->report, strict: true));
            self::fail('Expected a merge conflict');
        } catch (ToolException $e) {
            self::assertSame(2, $e->exitCode());
            self::assertStringContainsString('XML merge conflict:', $e->getMessage());
        }
        $report = json_decode(file_get_contents($this->report), true);
        self::assertSame('conflict', $report['status']);
        self::assertNotEmpty($report['conflicts']);
        self::assertSame([], $report['merged']['writtenFiles']);
        $before[realpath($this->report)] = file_get_contents($this->report);
        self::assertSame($before, $this->snapshot());

        $next = $this->tool->execute(new XmlMergeOptions([self::FIXTURES . '/ok'], $this->out, $this->report, strict: true));
        self::assertSame($next->writtenFiles, array_map(realpath(...), glob($this->out . '/*.xml')));
        self::assertFileDoesNotExist($previous->writtenFiles[0]);
        self::assertSame('ok', json_decode(file_get_contents($this->report), true)['status']);
    }

    public function testNonStrictConflictStillExportsTheSelectedStatement(): void
    {
        $result = $this->tool->execute(new XmlMergeOptions([self::FIXTURES . '/conflict'], $this->out, $this->report));
        self::assertTrue($result->hasConflicts());
        self::assertStringContainsString('<select id="getUser"', file_get_contents($result->writtenFiles[0]));
        self::assertSame($result->toReportArray(), json_decode(file_get_contents($this->report), true));
    }

    public function testRebuildChecksBothStaleAndCurrentFilesBeforeWriting(): void
    {
        [, $second] = $this->export()->writtenFiles;
        file_put_contents($this->input . '/a.xml', '<mapper namespace="A"/>');
        file_put_contents($second, 'manual change');
        $options = new XmlMergeOptions([$this->input], $this->out, $this->report);
        $this->assertRejected($options, $second);
        unlink($this->input . '/b.xml');
        $this->assertRejected($options, $second);
    }

    public function testMissingManifestOrMissingXmlBlocksTheEntireUpdate(): void
    {
        [$first, $second] = $this->export()->writtenFiles;
        $manifest = $this->out . '/.archetype-xml-merge.json';
        $options = new XmlMergeOptions([$this->input], $this->out, $this->report);
        unlink($second);
        $this->assertRejected($options, $manifest);
        unlink($manifest);
        $this->assertRejected($options, $first);
    }

    public function testInvalidManifestCannotSupplyDeletionTargets(): void
    {
        $this->export();
        $manifest = $this->out . '/.archetype-xml-merge.json';
        $outside = $this->input . '/a.xml';
        $hashes = json_decode(file_get_contents($manifest), true);
        $hashes['../in/a.xml'] = hash_file('sha256', $outside);
        foreach ([json_encode($hashes, JSON_PRETTY_PRINT) . "\n", '{"0000-A.xml":1e999}', 'broken'] as $json) {
            file_put_contents($manifest, $json);
            $this->assertRejected(new XmlMergeOptions([$this->input], $this->out), $manifest);
        }
    }

    public function testForeignNestedXmlIsDetectedEvenWhenTheRootFilesMatch(): void
    {
        $this->export();
        mkdir($this->out . '/nested');
        $path = $this->out . '/nested/other.XML';
        file_put_contents($path, 'foreign');
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $this->report), $path);
    }

    /** @dataProvider linkedPaths */
    public function testLinkedPathsDoNotTransferOwnership(string $relative, bool $hardLink): void
    {
        $this->export();
        unlink($this->input . '/b.xml');
        $path = $this->out . $relative;
        $outside = $this->dir . '/outside';
        rename($path, $outside);
        if ($hardLink) {
            link($outside, $path);
        } else {
            symlink($outside, $path);
        }
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out), $path);
    }

    public static function linkedPaths(): iterable
    {
        yield 'output directory' => ['', false];
        yield 'current XML' => ['/0000-A.xml', false];
        yield 'obsolete XML' => ['/0001-B.xml', false];
        yield 'hard-linked XML' => ['/0001-B.xml', true];
        yield 'manifest' => ['/.archetype-xml-merge.json', false];
        yield 'hard-linked manifest' => ['/.archetype-xml-merge.json', true];
    }

    public function testEmptyInputIsNotAnInstructionToClearTheLastExport(): void
    {
        $this->export();
        unlink($this->input . '/a.xml');
        unlink($this->input . '/b.xml');
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $this->report), $this->input);
    }

    public function testDifferentNamespacesThatShareAFileNameStemCanChangePlaces(): void
    {
        file_put_contents($this->input . '/a.xml', '<mapper namespace="App\History"/>');
        file_put_contents($this->input . '/b.xml', '<mapper namespace="App_History"/>');
        $first = $this->export();
        self::assertCount(2, $first->writtenFiles);
        unlink($this->input . '/a.xml');
        $second = $this->export();
        self::assertSame([$first->writtenFiles[0]], $second->writtenFiles);
        self::assertStringContainsString('namespace="App_History"', file_get_contents($second->writtenFiles[0]));
        self::assertFileDoesNotExist($first->writtenFiles[1]);
    }

    public function testFirstExportDoesNotAdoptMatchingFilesByNameOrContents(): void
    {
        $first = $this->export()->writtenFiles[0];
        mkdir($this->dir . '/other');
        $path = $this->dir . '/other/' . basename($first);
        copy($first, $path);
        $this->assertRejected(new XmlMergeOptions([$this->input], 'other'), $path);
    }

    public function testRepeatedExportKeepsUnchangedXmlInPlaceAcrossPathSpellings(): void
    {
        $first = $this->export();
        $path = $first->writtenFiles[0];
        touch($path, 1000000000);
        $again = $this->tool->execute(new XmlMergeOptions([$this->input], 'out/./'));
        self::assertSame($first->writtenFiles, $again->writtenFiles);
        clearstatcache();
        self::assertSame(1000000000, filemtime($path));
        self::assertFileExists($this->report);
    }

    public function testReportCannotReplaceANewExportDirectoryOrItsWorkArea(): void
    {
        $this->assertRejected(new XmlMergeOptions([$this->input], 'out', 'out'), $this->out, 30);
        $path = $this->out . '/.archetype-xml-merge.tmp';
        $this->assertRejected(new XmlMergeOptions([$this->input], 'out', $path), $path);
        $this->assertRejected(new XmlMergeOptions([$this->input], reportOut: $path . '/old-0'), $path);
    }

    /** @group security */
    public function testExportAndReportLeaveServicePathsOfBothPublishersAlone(): void
    {
        foreach (['.archetype-codegen.tmp', '.archetype-xml-merge.tmp'] as $stage) {
            $dir = $this->out . '/' . $stage;
            mkdir($dir, 0700, true);
            file_put_contents($dir . '/old-0', 'keep');
            $this->assertRejected(new XmlMergeOptions([$this->input], $dir . '/product'), $stage);
            $this->assertRejected(new XmlMergeOptions([$this->input], reportOut: $dir . '/old-0'), $stage);
            self::assertDirectoryDoesNotExist($dir . '/product');
        }
        foreach (['.archetype-codegen.json', '.archetype-report-' . hash('sha256', 'report.json')] as $name) {
            $path = $this->out . '/' . $name;
            file_put_contents($path, 'keep');
            $this->assertRejected(new XmlMergeOptions([$this->input], reportOut: $path), $name);
        }
    }

    /** @group security */
    public function testReportOnlyRejectsMultipleNamesForTheSameFile(): void
    {
        $original = $this->dir . '/prior.json';
        file_put_contents($original, 'prior');
        $path = $this->dir . '/link.json';
        self::assertTrue(link($original, $path));
        $this->assertRejected(new XmlMergeOptions([$this->input], reportOut: $path), 'link.json');
    }

    /** @group security */
    public function testReportOnlyRejectsSymlinks(): void
    {
        $original = $this->dir . '/prior.json';
        file_put_contents($original, 'prior');
        $path = $this->dir . '/symlink.json';
        self::assertTrue(symlink($original, $path));
        $this->assertRejected(new XmlMergeOptions([$this->input], reportOut: $path), $path);
    }

    public function testBusyExportDoesNotTouchAnUnfinishedBuild(): void
    {
        $this->export();
        unlink($this->input . '/a.xml');
        $path = $this->out . '/.archetype-xml-merge.tmp';
        mkdir($path);
        file_put_contents($path . '/backup', 'keep');
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out), $path, 30);
    }

    public function testInvalidDestinationRestoresPreviouslyMovedFiles(): void
    {
        $this->export();
        unlink($this->input . '/a.xml');
        // The filesystem can stage the XML but cannot install a file with this name.
        file_put_contents($this->input . '/z.xml', '<mapper namespace="' . str_repeat('Z', 300) . '"/>');
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $this->report), '0001-Z', 30);
    }

    public function testExportInTheInputTreeIsRejectedEvenThroughAnAlias(): void
    {
        symlink($this->input, $this->dir . '/alias');
        $this->assertRejected(new XmlMergeOptions([$this->input], 'alias/generated'), $this->input);
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->input), $this->input);
    }

    /** @group security */
    public function testRejectOverlappingExportBeforeCreatingEitherDestination(): void
    {
        $nested = $this->input . '/missing/export';
        $report = $this->dir . '/reports/result.json';
        $this->assertRejected(new XmlMergeOptions([$this->input], $nested, $report), $this->input);
        self::assertDirectoryDoesNotExist(dirname($nested));
        self::assertDirectoryDoesNotExist(dirname($report));
    }

    /** @group security */
    public function testLinkedOutputRootCannotBeSpelledWithTrailingDotComponents(): void
    {
        mkdir($this->out, 0700);
        $alias = $this->dir . '/alias';
        symlink($this->out, $alias);
        foreach (['/', '/.', '/././/'] as $suffix) {
            $this->assertRejected(new XmlMergeOptions([$this->input], $alias . $suffix), 'linked XML export');
        }
    }

    public function testOverlappingInputsUseEachResolvedFileOnceAtItsLastPosition(): void
    {
        $a = $this->input . '/a.xml';
        $b = $this->input . '/b.xml';
        file_put_contents($b, '<mapper namespace="A"><sql id="filter">x = 2</sql></mapper>');
        $alias = $this->dir . '/alias.xml';
        symlink($a, $alias);
        $merge = $this->tool->execute(new XmlMergeOptions([$a, $this->input, $alias], $this->out));
        self::assertSame([$b, $a], $merge->files);
        $origin = array_find($merge->origins, static fn(array $entry): bool => $entry['id'] === 'filter');
        self::assertSame($a, $origin['sourceFile']);
        self::assertStringContainsString('x = 1', file_get_contents($merge->writtenFiles[0]));
    }

    public function testAllInputsAreCheckedBeforeReplacingAnExport(): void
    {
        $files = $this->export()->writtenFiles;
        $this->assertRejected(new XmlMergeOptions([$this->input, $files[0]], $this->out), $files[0]);
        $this->assertRejected(new XmlMergeOptions([$this->input, $this->out], $this->out), $this->out);
        $missing = $this->dir . '/missing.xml';
        $this->assertRejected(new XmlMergeOptions([$missing, $this->input], $this->out), $missing);
        $this->assertRejected(new XmlMergeOptions([$this->input, ''], $this->out), 'position 2');
        $this->assertRejected(new XmlMergeOptions([], $this->out), 'non-empty list');
    }

    public function testUnsafeReportsCannotOverwriteTheExportOrItsInputs(): void
    {
        [$first, $second] = $this->export()->writtenFiles;
        unlink($this->input . '/b.xml');
        foreach ([$first, $second, $this->out . '/.archetype-xml-merge.json', $this->input . '/a.xml'] as $path) {
            $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $path), $path);
        }
        symlink($first, $this->out . '/link.json');
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $this->out . '/link.json'), 'link.json');
    }

    public function testInvalidReportDestinationLeavesTheLastExportIntact(): void
    {
        $this->export();
        unlink($this->input . '/b.xml');
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $this->out), $this->out, 30);
        $longPath = $this->dir . '/' . str_repeat('R', 300) . '.json';
        $this->assertRejected(new XmlMergeOptions([$this->input], $this->out, $longPath), $longPath, 30);
        self::assertCount(1, $this->export()->writtenFiles);
    }

    private function export(): XmlMergeResult
    {
        return $this->tool->execute(new XmlMergeOptions([$this->input], $this->out, $this->report));
    }

    private function assertRejected(XmlMergeOptions $options, string $path, int $exit = 2): void
    {
        $before = $this->snapshot();
        try {
            $this->tool->execute($options);
            self::fail('Expected unsafe output to be rejected for ' . $path);
        } catch (ToolException $e) {
            self::assertSame($exit, $e->exitCode(), $e->getMessage());
            self::assertStringContainsString($path, $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    /** @return array<string,string> */
    private function snapshot(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            $path = $entry->getPathname();
            $files[$path] = is_link($path) ? 'link:' . readlink($path) : file_get_contents($path);
        }
        ksort($files);
        return $files;
    }
}
