<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\SchemaCommand;
use Archetype\Tool\MappingInput;
use Archetype\Tool\SchemaFiles;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** @group security */
final class SchemaFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/archetype-plans-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            if (!$entry->isLink() && $entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function testVerifyChainTreatsExistingDirectoryNameLiterally(): void
    {
        $dir = $this->root . '/plans[dev]';
        mkdir($dir);
        $from = $this->root . '/from.json';
        $to = $this->root . '/to.json';
        file_put_contents($from, '{"driver":"pgsql","tables":{}}');
        file_put_contents($to, '{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
        file_put_contents($dir . '/.ignored.json', 'hidden');
        file_put_contents($dir . '/notes.txt', 'notes');
        $tool = new SchemaTool();
        $tool->execute(new SchemaOptions(action: 'plan', from: $from, to: $to, out: $dir . '/001.json'));
        $verify = $tool->execute(new SchemaOptions(action: 'plan', verifyChain: $dir));
        self::assertTrue($verify->planInfo['verified']);
        self::assertSame(1, $verify->planInfo['filesTotal']);
        $command = new CommandTester(new SchemaCommand());
        $arguments = ['action' => 'plan', '--verify-chain' => $dir];
        self::assertSame(0, $command->execute($arguments));
        self::assertStringContainsString('Migration chain verified: 1 file(s)', $command->getDisplay());
        self::assertSame(0, $command->execute($arguments + ['--json' => true]));
        $json = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($verify->planInfo, $json['planInfo']);
    }

    public function testGlobMatchesInCanonicalOrderAndCoalescesLocalAliases(): void
    {
        $dir = $this->root . '/plans';
        mkdir($dir);
        file_put_contents($dir . '/002.json', '{}');
        file_put_contents($dir . '/001.json', '{}');
        mkdir($dir . '/000.json');
        symlink($dir . '/002.json', $dir . '/0001.json');
        $expected = [realpath($dir . '/001.json'), realpath($dir . '/002.json')];
        self::assertSame($expected, SchemaFiles::plans(" {$dir} "));
        self::assertSame($expected, SchemaFiles::plans($dir . '/*.json'));
        self::assertSame($expected, SchemaFiles::plans($this->root . '/pl?ns/*.json'));
        self::assertSame([$expected[1]], SchemaFiles::plans($dir . '/002.json'));
    }

    /** @dataProvider chainPatterns */
    public function testChainRejectsASiblingWithTheSamePrefix(string $pattern): void
    {
        $dir = $this->root . '/plans';
        mkdir($dir);
        mkdir($dir . '-old');
        file_put_contents($dir . '-old/001.json', '{}');
        symlink($dir . '-old/001.json', $dir . '/001.json');
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('escapes input root');
        (new SchemaTool())->execute(new SchemaOptions(action: 'plan', verifyChain: $dir . $pattern));
    }

    public static function chainPatterns(): array
    {
        return [[''], ['/*.json'], ['/[0-9]*.json']];
    }

    /** @dataProvider invalidOutputs */
    public function testOnlyUnlinkedLocalOutputsAreReplaced(string $kind): void
    {
        $file = $this->root . '/reviewed.json';
        $alias = $this->root . '/plan.json';
        file_put_contents($file, 'reviewed');
        match ($kind) {
            'symlink' => symlink($file, $alias),
            'hardlink' => link($file, $alias),
            'wrapper' => $alias = 'file://' . $file,
            'nul' => $alias = $file . "\0",
            'directory' => mkdir($alias),
        };
        try {
            SchemaFiles::write($alias, '{}', 'plan');
            self::fail('Expected the invalid output to be rejected');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertSame('reviewed', file_get_contents($file));
        }
    }

    public static function invalidOutputs(): array
    {
        return [['symlink'], ['hardlink'], ['wrapper'], ['nul'], ['directory']];
    }

    public function testExistingOutputKeepsTheMappingInputDiagnostic(): void
    {
        $output = $this->root . '/plan.json';
        file_put_contents($output, '{}');
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Invalid mapping path at position 1');
        (new SchemaTool())->execute(new SchemaOptions(action: 'plan', fromMapping: [false], to: 'db', out: $output));
    }

    public function testWriteReplacesAnOrdinaryFileAndTerminatesJson(): void
    {
        $path = $this->root . '/plan.json';
        SchemaFiles::write($path, '{"step":1}', 'plan');
        self::assertSame('{"step":1}' . PHP_EOL, file_get_contents($path));
        SchemaFiles::write($path, '{}', 'plan');
        self::assertSame('{}' . PHP_EOL, file_get_contents($path));
    }

    public function testMappingDirectoryCanAlsoContainAnExistingJsonPlan(): void
    {
        $plan = $this->root . '/plan.json';
        file_put_contents($plan, '{}');
        SchemaFiles::checkOutput($plan, [new MappingInput([$this->root])]);
        self::assertSame('{}', file_get_contents($plan));
    }

    public function testMappingAliasProtectsTargetRegardlessOfItsExtension(): void
    {
        $target = $this->root . '/sample.mapping';
        $xml = '<mapper namespace="Demo"><select id="read" resultType="int">SELECT 1</select></mapper>';
        file_put_contents($target, $xml);
        symlink($target, $this->root . '/sample.xml');
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                action: 'plan', from: 'db', toMapping: [$this->root], out: $target,
            ));
            self::fail('Expected the actual mapping file to be protected');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString('would overwrite an input', $error->getMessage());
            self::assertSame($xml, file_get_contents($target));
        }
    }

    /** @dataProvider collidingTargets */
    public function testOutputCannotReplaceInputsBeforeConnecting(string $kind): void
    {
        $file = $this->root . ($kind === 'mapping' ? '/mapper.XML' : '/snapshot.json');
        $output = $this->root . '/./' . basename($file);
        $original = '{"driver":"pgsql","tables":{}}';
        file_put_contents($file, $original);
        $options = match ($kind) {
            'snapshot' => new SchemaOptions(action: 'plan', from: $file, to: 'db', out: $output),
            'report' => new SchemaOptions(action: 'apply', from: 'db', to: $file, dryRun: true, reportOut: $output),
            'approval' => new SchemaOptions(
                action: 'apply', from: 'db', to: 'db', dryRun: true, reportOut: $output, manualApprovalPlan: $file,
            ),
            'mapping' => new SchemaOptions(action: 'plan', fromMapping: [$this->root], to: 'db', out: $output),
        };
        try {
            (new SchemaTool())->execute($options);
            self::fail('Expected the overlapping destination to be rejected');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString('would overwrite an input', $error->getMessage());
            self::assertSame($original, file_get_contents($file));
        }
    }

    public static function collidingTargets(): array
    {
        return [['snapshot'], ['report'], ['approval'], ['mapping']];
    }

    public function testReportDryRunLeavesTheSnapshotUnchanged(): void
    {
        $from = $this->root . '/from.json';
        $to = $this->root . '/to.json';
        $snapshot = '{"driver":"pgsql","tables":{}}';
        file_put_contents($from, $snapshot);
        file_put_contents($to, '{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                action: 'apply', from: $from, to: $to, dryRun: true, reportOut: $this->root . '/./from.json',
            ));
            self::fail('Expected the snapshot to be protected');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertSame($snapshot, file_get_contents($from));
        }
    }

    public function testMissingOutputDirectoryIsAnIoError(): void
    {
        try {
            SchemaFiles::write($this->root . '/missing/report.json', '{}', 'report', ToolException::EXIT_IO);
            self::fail('Expected the write to fail');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_IO, $error->exitCode());
            self::assertStringContainsString('Schema output directory not found', $error->getMessage());
        }
    }

    /** @dataProvider invalidSources */
    public function testInvalidPlanSourceRaisesToolError(string $source, string $message): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage(str_replace('{root}', $this->root, $message));
        SchemaFiles::plans(str_replace('{root}', $this->root, $source));
    }

    public static function invalidSources(): array
    {
        return [
            ['   ', 'Missing value'],
            ['file://{root}', 'Expected a local plan chain source'],
            ['{root}/missing', 'Plan chain source not found: {root}/missing'],
            ['{root}', 'No plan files found for --verify-chain: {root}'],
            ['{root}/plan-*.json', 'No plan files found'],
        ];
    }
}
