<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\ArchetypeApplication;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class XmlMergeCommandTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/merge';

    public function testMappingInputsRejectInvalidLists(): void
    {
        $app = new ArchetypeApplication();
        foreach (['diagnostics' => 1, 'xml:merge' => 2] as $command => $code) {
            $tester = new CommandTester($app->find($command));
            foreach ([
                [[false], 'Invalid mapping path at position 1'],
                [[''], 'Invalid mapping path at position 1'],
                [[2 => self::FIXTURES], 'Expected a non-empty list of mapping paths'],
            ] as [$paths, $message]) {
                self::assertSame($code, $tester->execute(['--in' => $paths, '--json' => true]));
                $output = $tester->getDisplay();
                $actual = $command === 'xml:merge' ? json_decode($output, true)['error']['message'] : trim($output);
                self::assertSame($message, $actual);
            }
        }
    }

    public function testZeroIsAValidMappingPathForBothCommands(): void
    {
        $app = new ArchetypeApplication();
        $cwd = getcwd();
        $dir = sys_get_temp_dir() . '/archetype-zero-input-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            file_put_contents($dir . '/0', '<mapper namespace="Test\Zero"><select id="one" resultType="int">SELECT 1</select></mapper>');
            self::assertTrue(chdir($dir));
            foreach (['diagnostics' => ['--no-sql' => true], 'xml:merge' => []] as $command => $options) {
                $tester = new CommandTester($app->find($command));
                self::assertSame(0, $tester->execute(['--in' => ['0']] + $options), $tester->getDisplay());
                self::assertStringContainsString('1 mapper', $tester->getDisplay());
            }
        } finally {
            chdir($cwd);
            unlink($dir . '/0');
            rmdir($dir);
        }
    }

    public function testJsonOutputContainsMergedSummary(): void
    {
        $tester = new CommandTester((new ArchetypeApplication())->find('xml:merge'));
        $exit = $tester->execute(['--in' => self::FIXTURES . '/ok', '--json' => true, '--pretty' => true]);

        self::assertSame(0, $exit);
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertSame('ok', $decoded['status']);
        self::assertSame(1, $decoded['merged']['count']);
        self::assertSame([], $decoded['merged']['writtenFiles']);
        self::assertSame([], $decoded['conflicts']);
    }

    public function testStrictModeReturnsErrorJsonOnConflict(): void
    {
        $tester = new CommandTester((new ArchetypeApplication())->find('xml:merge'));
        $exit = $tester->execute([
            '--in' => self::FIXTURES . '/conflict',
            '--strict' => true,
            '--json' => true,
            '--pretty' => true,
        ]);

        self::assertSame(2, $exit);
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertFalse($decoded['ok']);
        self::assertStringContainsString('XML merge conflict:', $decoded['error']['message']);
    }

    public function testJsonNamesUnmanagedOutputAndListOnlyIncludesCurrentXml(): void
    {
        $dir = sys_get_temp_dir() . '/archetype-xml-merge-command-<info>' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $file = $dir . '/custom.XML';
        $tester = new CommandTester((new ArchetypeApplication())->find('xml:merge'));
        $args = ['--in' => self::FIXTURES . '/ok', '--out' => $dir];
        try {
            file_put_contents($file, 'manual');
            self::assertSame(2, $tester->execute($args + ['--json' => true]));
            $error = json_decode($tester->getDisplay(), true);
            self::assertFalse($error['ok']);
            self::assertSame(2, $error['error']['code']);
            self::assertStringContainsString($file, $error['error']['message']);
            self::assertSame('manual', file_get_contents($file));
            self::assertSame([], glob($dir . '/*.xml'));
            self::assertSame(2, $tester->execute($args));
            self::assertStringContainsString($file, $tester->getDisplay());

            unlink($file);
            self::assertSame(0, $tester->execute($args + ['--list' => true]));
            self::assertStringStartsWith(glob($dir . '/*.xml')[0] . "\nMerged 1 mapper", $tester->getDisplay(true));
            self::assertSame(0, $tester->execute($args + ['--json' => true]));
            $summary = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(glob($dir . '/*.xml'), $summary['merged']['writtenFiles']);
        } finally {
            foreach (new \FilesystemIterator($dir) as $entry) {
                unlink($entry->getPathname());
            }
            rmdir($dir);
        }
    }
}
