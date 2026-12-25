<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\PhpClassWriter;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Output\OutputException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class CodegenPublicationTest extends TestCase
{
    private string $root;
    private string $out;
    private string $weather;
    private string $alerts;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/archetype-codegen-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/in', 0775, true);
        $this->out = $this->root . '/out';
        $this->weather = $this->root . '/in/weather.xml';
        $this->alerts = $this->root . '/in/alerts.xml';
        file_put_contents($this->weather, '<mapper namespace="App\Weather"><select id="temperature" resultType="array">SELECT 12 AS t</select></mapper>');
        file_put_contents($this->alerts, '<mapper namespace="App\Alerts"><select id="alert" resultType="array">SELECT 1 AS alert</select></mapper>');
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
    }

    public function testDefaultPreflightsEveryDestinationBeforeWritingOrListing(): void
    {
        $tool = new CodegenTool();
        $tool->execute(new CodegenOptions([$this->weather], $this->out));
        file_put_contents($this->weather, str_replace('12 AS', '15 AS', file_get_contents($this->weather)));
        mkdir($this->out . '/App/Alerts/AlertsRegistry.php', 0775, true);
        $before = $this->snapshot($this->out);
        foreach ([true, false] as $dryRun) {
            try {
                $tool->execute(new CodegenOptions([$this->weather, $this->alerts], $this->out, list: true, dryRun: $dryRun));
                self::fail('Directory instead of a PHP file must fail preflight');
            } catch (ToolException $e) {
                self::assertStringContainsString('AlertsRegistry.php', $e->getMessage());
            }
            self::assertSame($before, $this->snapshot($this->out));
        }
    }

    public function testRebuildWithoutModuleEqualsCleanBuildAndDryRunPredictsIt(): void
    {
        $this->cli('--in in --managed --out out --dry-run --list', 0, 'create out/App/Alerts/AlertsMapper.php');
        self::assertDirectoryDoesNotExist($this->out);
        $this->cli('--in in --managed --out out', 0, 'Generated 8 files');
        $before = $this->snapshot($this->out);
        $this->cli('--in in/weather.xml --managed --out out --list --dry-run', 0, 'remove out/App/Alerts/AlertsMapper.php');
        self::assertSame($before, $this->snapshot($this->out));
        $this->cli('--in in/weather.xml --managed --out out --list', 0, 'keep out/App/Weather/WeatherMapper.php');
        $this->cli('--in in/weather.xml --managed --out fresh', 0, 'Generated 4 files');
        self::assertSame($this->snapshot($this->root . '/fresh'), $this->snapshot($this->out));
    }

    public function testDefaultKeepsOtherOutputsAndHasNoManifest(): void
    {
        $tool = new CodegenTool();
        $tool->execute(new CodegenOptions([$this->weather, $this->alerts], $this->out));
        file_put_contents($this->out . '/Manual.php', 'handwritten');
        $result = $tool->execute(new CodegenOptions([$this->weather], $this->out, list: true));
        self::assertCount(4, $result->listedPaths);
        self::assertSame($this->out . '/App/Weather/WeatherDataAccess.php', $result->listedPaths[0]);
        self::assertFileExists($this->out . '/App/Alerts/AlertsRegistry.php');
        self::assertSame(['.', '..', 'App', 'Manual.php'], scandir($this->out));
        self::assertSame('handwritten', file_get_contents($this->out . '/Manual.php'));
    }

    public function testNonportableOutputNeverReplacesTheManagedGeneration(): void
    {
        $tool = new CodegenTool();
        $inputs = [$this->weather, $this->alerts];
        $tool->execute(new CodegenOptions($inputs, $this->out, managed: true));
        $before = $this->snapshot($this->out);
        self::assertArrayHasKey('.archetype-codegen.json', $before);
        file_put_contents($this->weather, '<mapper namespace="App\Weather"><pagination id="NewPage"/></mapper>');
        file_put_contents($this->alerts, <<<'XML'
            <mapper namespace="App\Weather">
                <pagination id="Page_NuL"/>
            </mapper>
            XML);
        foreach ([true, false] as $preview) {
            try {
                $tool->execute(new CodegenOptions($inputs, $this->out, dryRun: $preview, managed: true));
                self::fail('Reserved file name reached publication');
            } catch (ToolException $error) {
                self::assertStringContainsString('alerts.xml:2:', $error->getMessage());
                self::assertStringContainsString("'NuL.php'", $error->getMessage());
            }
            self::assertSame($before, $this->snapshot($this->out));
        }
    }

    public function testInvalidMergedNamespaceReportsItsOriginalRootAndKeepsThePublication(): void
    {
        $this->cli('--in in --managed --out out', 0, 'Generated 8 files');
        $before = $this->snapshot($this->out);
        file_put_contents($this->alerts, '<mapper namespace="App\Bad-Name"/>');
        file_put_contents($this->weather, <<<'XML'
<?xml version="1.0"?>
<!-- The merger serializes the root on another line. -->

<mapper namespace=" \App\Bad-Name\ "/>
XML);
        foreach ([' --dry-run', ''] as $mode) {
            $this->cli('--in in --managed --out out' . $mode, 1, $this->weather . ":4: Invalid namespace ' \\App\\Bad-Name\\ '");
            self::assertSame($before, $this->snapshot($this->out));
        }
    }

    public static function invalidMapperDeclarations(): iterable
    {
        yield 'attributes' => ["#[Mapper('App\\Bad-Name')]", "Invalid namespace 'App\\Bad-Name'"];
        yield 'hybrid' => ["#[Mapper('App\\Bad-Name', xml: 'weather.xml')]", "Invalid namespace 'App\\Bad-Name'"];
        yield 'missing name' => ['#[Mapper]', ''];
    }

    /** @dataProvider invalidMapperDeclarations */
    public function testAnInvalidMapperAttributeCannotReplaceAManagedPublication(string $declaration, string $reason): void
    {
        $this->cli('--in in --managed --out out', 0, 'Generated 8 files');
        $before = $this->snapshot($this->out);
        file_put_contents($this->weather, '<mapper namespace="App\Weather"/>');
        file_put_contents($this->root . '/in/queries.php', <<<PHP
<?php
namespace App;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

{$declaration}
interface Queries {
    #[Select('SELECT 1')]
    public function value(): int;
}
PHP);
        foreach ([' --dry-run', ''] as $mode) {
            $this->cli('--in in --managed --out out --autoload in/queries.php --autoload-policy any' . $mode,
                1, "App\\Queries #[Mapper] {$reason}");
            self::assertSame($before, $this->snapshot($this->out));
        }
    }

    public function testFormattingAnAttributedInterfaceCannotRemoveManagedClasses(): void
    {
        $file = $this->root . '/in/ScalarReturnRepository.php';
        $source = file_get_contents(__DIR__ . '/../Support/Interfaces/ScalarReturnRepository.php');
        file_put_contents($file, $source);
        $tool = new CodegenTool();
        $options = new CodegenOptions([$this->root . '/in'], $this->out, managed: true);
        self::assertSame(13, $tool->execute($options)->totalFiles);
        $before = $this->snapshot($this->out);

        file_put_contents($file, str_replace("]\ninterface ", '] interface /* mapper */ ', $source));
        $preview = $tool->execute(new CodegenOptions($options->inputPaths, $this->out, dryRun: true, managed: true));
        self::assertSame(['keep' => 13], array_count_values($preview->changes));
        self::assertSame($preview->changes, $tool->execute($options)->changes);
        self::assertSame($before, $this->snapshot($this->out));
    }

    public function testManagedBuildStopsBeforeRemovalOnBrokenPhpInputOrMissingAutoload(): void
    {
        $file = $this->root . '/in/Stats.php';
        $source = file_get_contents(__DIR__ . '/../Support/Interfaces/ScalarReturnRepository.php');
        file_put_contents($file, $source);
        file_put_contents($this->root . '/in/Other.php', '<?php namespace Unmapped; interface Plain {}');
        $tool = new CodegenTool();
        $inputs = [$this->root . '/in'];
        self::assertSame(13, $tool->execute(new CodegenOptions($inputs, $this->out, managed: true))->totalFiles);
        $before = $this->snapshot($this->out);
        foreach ([
            'Invalid PHP' => '<?php /* incomplete edit',
            'Cannot autoload' => str_replace('Test\Support\Interfaces;', 'Unmapped;', $source),
        ] as $reason => $changed) {
            file_put_contents($file, $changed);
            foreach ([true, false] as $dryRun) {
                try {
                    $tool->execute(new CodegenOptions($inputs, $this->out, dryRun: $dryRun, managed: true));
                    self::fail('Incomplete mapping discovery should block removal');
                } catch (ToolException $failure) {
                    self::assertSame(ToolException::EXIT_INVALID_INPUT, $failure->exitCode());
                    self::assertStringContainsString($reason, $failure->getMessage());
                    self::assertStringContainsString($file, $failure->getMessage());
                }
                self::assertSame($before, $this->snapshot($this->out));
            }
        }
        self::assertSame(8, $tool->execute(new CodegenOptions($inputs, $this->root . '/other', dryRun: true))->totalFiles);
    }

    public function testOneGenerationSupportsInspectionPreviewAndPublication(): void
    {
        $mapping = (new MappingCompiler())->compileFile($this->weather);
        $before = $this->snapshot($this->root);
        $generator = new StubGenerator();
        $output = $generator->generate($mapping);
        $expected = $output->all();
        self::assertCount(4, $expected);
        self::assertSame($expected, $generator->generate($mapping)->all());
        self::assertSame($before, $this->snapshot($this->root));
        $preview = GenerationPublisher::publish($output, $this->out, dryRun: true);
        self::assertSame($before, $this->snapshot($this->root));
        $published = GenerationPublisher::publish($output, $this->out);
        self::assertSame($preview->paths, $published->paths);
        foreach ($expected as $relative => $php) {
            self::assertSame($php, file_get_contents($this->out . '/' . $relative));
        }
        self::assertSame($expected, $output->all());
    }

    public static function modes(): iterable
    {
        yield 'ordinary' => [false];
        yield 'managed' => [true];
    }

    /** @dataProvider modes */
    public function testPortableFirstBuildPreviewReplacementAndLoad(bool $managed): void
    {
        $tool = new CodegenTool();
        $root = $this->out . '/nested';
        $namespace = $managed ? 'Test\Portable\Managed' : 'Test\Portable\Ordinary';
        $registry = $namespace . ($managed ? '\ManagedRegistry' : '\OrdinaryRegistry');
        $inputs = [$this->weather, $this->alerts];
        foreach ([12, 12, 15] as $index => $value) {
            if ($index === 2) {
                $inputs = [$this->weather];
            }
            file_put_contents($this->weather, <<<XML
                <mapper namespace="{$namespace}">
                    <select id="temperature" resultType="array">SELECT {$value} AS t</select>
                </mapper>
                XML);
            $before = $this->snapshot($this->root);
            $plan = $tool->execute(new CodegenOptions($inputs, $root, dryRun: true, managed: $managed));
            self::assertSame($before, $this->snapshot($this->root));
            $actual = $tool->execute(new CodegenOptions($inputs, $root, managed: $managed));
            self::assertSame($plan->generatedPaths, $actual->generatedPaths);
            self::assertSame($plan->changes, $actual->changes);
            self::assertSame($managed, is_file($root . '/.archetype-codegen.json'));
            self::assertDirectoryDoesNotExist($root . '/.archetype-codegen.tmp');
            if ($index === 1) {
                self::assertSame($before, $this->snapshot($this->root));
            }
        }
        self::assertSame(!$managed, is_file($root . '/App/Alerts/AlertsMapper.php'));
        if ($managed) {
            self::assertContains('update', $actual->changes);
            self::assertContains('remove', $actual->changes);
            self::assertDirectoryDoesNotExist($root . '/App/Alerts');
        }
        foreach ($actual->generatedPaths as $path) {
            require_once $path;
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        self::assertSame([['t' => 15]], $registry::create($clients, new SessionContext())->temperature());
    }

    public function testCollisionsIdentifyBothSourcesBeforeAnyFileCanBeReplaced(): void
    {
        $output = new GeneratedFiles();
        $output->add('weather.xml', ['App/Reading.php' => 'first']);
        foreach (['App/Reading.php', 'app\\./READING.php'] as $path) {
            try {
                $output->add('alerts.xml', [$path => 'second']);
                self::fail('Duplicate path silently replaced the first file.');
            } catch (MappingException $error) {
                self::assertStringContainsString('App/Reading.php from weather.xml', $error->description);
                self::assertStringContainsString($path . ' from alerts.xml', $error->description);
            }
            self::assertSame(['App/Reading.php' => 'first'], $output->all());
        }
    }

    public function testAdditiveWritesCompareTheWholeFileAndPreserveUnchangedFiles(): void
    {
        $output = new GeneratedFiles();
        $output->add('custom', ['First.php' => 'keep', 'Second.php' => 'replace', 'Empty.php' => '']);
        $paths = GenerationPublisher::publish($output, $this->out)->paths;
        foreach ($paths as $path) {
            touch($path, 946684800);
        }
        file_put_contents($paths[1], 'replace' . str_repeat('x', 10000));
        self::assertSame($paths, GenerationPublisher::publish($output, $this->out, dryRun: true)->paths);
        self::assertSame(10007, filesize($paths[1]));
        self::assertSame($paths, GenerationPublisher::publish($output, $this->out)->paths);
        self::assertSame('replace', file_get_contents($paths[1]));
        self::assertSame(946684800, filemtime($paths[0]));
        self::assertSame(946684800, filemtime($paths[2]));
    }

    public function testRejectedGroupCanBeRetriedAndClonesHaveIndependentClaims(): void
    {
        $output = new GeneratedFiles();
        $output->add('mapper', ['Weather.php' => 'first']);
        foreach (['weather.PHP', 'model.php'] as $collision) {
            try {
                $output->add('plugin', ['Model.php' => 'model', $collision => 'invalid']);
                self::fail('The entire group must be rejected.');
            } catch (MappingException $error) {
                self::assertStringContainsString('Generation collision', $error->getMessage());
            }
            self::assertSame(['Weather.php' => 'first'], $output->all());
        }
        $copy = clone $output;
        $copy->add('other', ['Model.php' => 'variant']);
        $output->add('plugin', ['Model.php' => 'model', 'Other.php' => 'other']);
        self::assertSame('variant', $copy->all()['Model.php']);
        self::assertSame('model', $output->all()['Model.php']);
        self::assertCount(3, $output->all());
    }

    public function testManagedOutputChecksExtensionsBeforeTheFirstPublicationAndOnRebuild(): void
    {
        $output = new GeneratedFiles();
        $output->add('custom', ['Config.PHP' => '<?php return [];']);
        $invalid = clone $output;
        $invalid->add('custom', ['names.json' => '[]']);
        foreach ([true, false] as $preview) {
            try {
                GenerationPublisher::publish($invalid, $this->out, $preview, [$this->weather]);
                self::fail('Non-PHP file accepted into a managed generation.');
            } catch (OutputException $error) {
                self::assertStringContainsString('names.json', $error->getMessage());
            }
            self::assertDirectoryDoesNotExist($this->out);
        }
        $published = GenerationPublisher::publish($output, $this->out, managedInputs: [$this->weather]);
        $repeat = GenerationPublisher::publish($output, $this->out, managedInputs: [$this->weather]);
        self::assertSame($published->paths, $repeat->paths);
        self::assertSame([], $repeat->writes);
    }

    /** @dataProvider modes */
    public function testConcurrentFirstBuildsLeaveOneCompletePublication(bool $managed): void
    {
        $worker = <<<'PHP'
require $argv[1];
$tool = new \Archetype\Tool\CodegenTool();
fwrite(STDOUT, "ready\n");
if (fgets(STDIN) === false) {
    exit(1);
}
try {
    $tool->execute(new \Archetype\Tool\CodegenOptions([$argv[2]], $argv[3], managed: $argv[4] === 'managed'));
} catch (\Archetype\Tool\ToolException $error) {
    fwrite(STDERR, $error->getMessage());
    exit($error->exitCode());
}
PHP;
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $jobs = $expected = $completed = [];
        foreach ([$this->weather, $this->alerts, $this->root . '/in'] as $index => $input) {
            if (!$managed) {
                // Ordinary builds replace the same paths. Each contender supplies two different queries.
                $input = $this->root . '/set-' . $index;
                mkdir($input);
                foreach ([$this->weather, $this->alerts] as $file) {
                    $xml = preg_replace('/SELECT \d+/', 'SELECT ' . ($index + 20), file_get_contents($file));
                    file_put_contents($input . '/' . basename($file), $xml);
                }
            }
            $clean = $this->root . '/clean-' . $index;
            (new CodegenTool())->execute(new CodegenOptions([$input], $clean, managed: $managed));
            $expected[] = $this->snapshot($clean);
            $proc = proc_open(
                [PHP_BINARY, '-r', $worker, $autoload, $input, $this->out, $managed ? 'managed' : 'ordinary'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($proc);
            self::assertSame("ready\n", fgets($pipes[1]));
            $jobs[] = [$proc, $pipes];
        }
        foreach ($jobs as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }
        $results = [];
        foreach ($jobs as [$proc, $pipes]) {
            $message = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $results[] = [proc_close($proc), $message];
        }
        foreach ($results as $index => [$status, $message]) {
            // Sequential completions are also valid when the scheduler runs one process at a time.
            self::assertContains($status, [0, ToolException::EXIT_IO], $message);
            if ($status === 0) {
                self::assertSame('', $message);
                $completed[] = $expected[$index];
            } else {
                self::assertStringContainsString('.archetype-codegen.tmp', $message);
            }
        }
        self::assertContains($this->snapshot($this->out), $completed);
    }

    public function testLateFailureRestoresBothReplacedAndNewFiles(): void
    {
        file_put_contents($this->root . '/First.php', 'old');
        $before = $this->snapshot($this->root);
        $output = new GeneratedFiles();
        $output->add('custom', [
            'First.php' => 'updated',
            'App/Second.php' => 'new',
            str_repeat('X', 300) . '.php' => 'exceeds filesystem name limit',
        ]);
        try {
            GenerationPublisher::publish($output, $this->root);
            self::fail('Could not publish last filename');
        } catch (OutputException $e) {
            self::assertStringContainsString('XXXX', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot($this->root));
    }

    public function testLateManagedFailureRestoresRemovedClassesAndManifest(): void
    {
        $tool = new CodegenTool();
        $tool->execute(new CodegenOptions([$this->weather, $this->alerts], $this->out, managed: true));
        $before = $this->snapshot($this->out);
        $original = file_get_contents($this->weather);
        file_put_contents($this->weather, str_replace('<mapper ', '<mapper classPrefix="' . str_repeat('X', 300) . '" ', $original));
        try {
            $tool->execute(new CodegenOptions([$this->weather], $this->out, managed: true));
            self::fail('Expected to fail during publication');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_IO, $error->exitCode(), $error->getMessage());
        }
        self::assertSame($before, $this->snapshot($this->out));
        file_put_contents($this->weather, $original);
        $retry = $tool->execute(new CodegenOptions([$this->weather], $this->out, managed: true));
        self::assertSame('remove', $retry->changes[$this->out . '/App/Alerts/AlertsMapper.php']);
    }

    public function testManagedRebuildSkipsUnchangedFilesAndReplacesRenamedClasses(): void
    {
        $tool = new CodegenTool();
        $options = new CodegenOptions([$this->weather], $this->out, managed: true);
        $first = $tool->execute($options);
        self::assertSame(['create' => 4], array_count_values($first->changes));
        $data = $this->out . '/App/Weather/WeatherDataAccess.php';
        $mapper = $this->out . '/App/Weather/WeatherMapper.php';
        $manifest = $this->out . '/.archetype-codegen.json';
        foreach ([$manifest, $data, $mapper] as $path) {
            touch($path, 946684800);
        }
        self::assertSame(['keep' => 4], array_count_values($tool->execute($options)->changes));
        foreach ([$manifest, $data, $mapper] as $path) {
            self::assertSame(946684800, filemtime($path));
        }
        chmod($data, 0600);
        file_put_contents($this->weather, str_replace('12 AS', '15 AS', file_get_contents($this->weather)));
        $changed = $tool->execute($options);
        self::assertSame('update', $changed->changes[$data]);
        self::assertSame('keep', $changed->changes[$mapper]);
        self::assertSame(946684800, filemtime($mapper));
        self::assertSame(0600, fileperms($data) & 0777);
        self::assertStringContainsString('SELECT 15', file_get_contents($data));

        file_put_contents($this->weather, str_replace('<mapper ', '<mapper classPrefix="Now" ', file_get_contents($this->weather)));
        $renamed = $tool->execute($options);
        self::assertSame('remove', $renamed->changes[$data]);
        self::assertSame('create', $renamed->changes[$this->out . '/App/Weather/NowDataAccess.php']);
        self::assertFileDoesNotExist($mapper);
        $tool->execute(new CodegenOptions([$this->weather], $this->root . '/fresh', managed: true));
        self::assertSame($this->snapshot($this->root . '/fresh'), $this->snapshot($this->out));
    }

    public static function unsafeOutputs(): iterable
    {
        yield 'changed obsolete PHP' => ['edit', 'AlertsMapper.php'];
        yield 'missing PHP' => ['missing', 'AlertsMapper.php'];
        yield 'extra PHP' => ['extra', 'Manual.php'];
        yield 'unrelated text' => ['text', 'README'];
        yield 'forged path in JSON' => ['path', 'manifest'];
        yield 'damaged JSON' => ['json', 'manifest'];
        yield 'missing manifest' => ['unowned', 'empty directory'];
        yield 'manifest symlink' => ['manifestLink', '.archetype-codegen.json'];
        yield 'linked file' => ['link', 'AlertsMapper.php'];
        yield 'hard link' => ['hardlink', 'AlertsMapper.php'];
        yield 'linked directory' => ['directory', 'Alias'];
        yield 'another writer or unfinished recovery' => ['lock', 'unfinished', ToolException::EXIT_IO];
    }

    /**
     * @group security
     * @dataProvider unsafeOutputs
     */
    public function testManagedRefusesUnverifiedContents(string $case, string $needle, int $status = ToolException::EXIT_INVALID_INPUT): void
    {
        $tool = new CodegenTool();
        $tool->execute(new CodegenOptions([$this->root . '/in'], $this->out, managed: true));
        $file = $this->out . '/App/Alerts/AlertsMapper.php';
        $manifest = $this->out . '/.archetype-codegen.json';
        $external = $this->root . '/Manual.php';
        file_put_contents($external, 'handwritten');
        match ($case) {
            'edit' => file_put_contents($file, 'manually changed'),
            'missing' => unlink($file),
            'extra' => copy($external, $this->out . '/Manual.php'),
            'text' => file_put_contents($this->out . '/README', 'notes'),
            'path' => file_put_contents($manifest, str_replace('App/Alerts/AlertsMapper.php', '../Manual.php', file_get_contents($manifest))),
            'json' => file_put_contents($manifest, '{'),
            'unowned' => unlink($manifest),
            'manifestLink' => unlink($manifest) && symlink($external, $manifest),
            'link' => unlink($file) && symlink($external, $file),
            'hardlink' => link($file, $this->root . '/shared.php'),
            'directory' => symlink($this->root . '/in', $this->out . '/Alias'),
            'lock' => mkdir($this->out . '/.archetype-codegen.tmp'),
        };
        $before = $this->snapshot($this->root);
        foreach ([true, false] as $dryRun) {
            try {
                $tool->execute(new CodegenOptions([$this->weather], $this->out, dryRun: $dryRun, managed: true));
                self::fail('Expected to reject ' . $case);
            } catch (ToolException $e) {
                self::assertSame($status, $e->exitCode(), $e->getMessage());
                self::assertStringContainsString($needle, $e->getMessage());
            }
            self::assertSame($before, $this->snapshot($this->root));
        }
    }

    /** @group security */
    public function testManagedCannotClaimInputsOrUntrackedFilesAndRequiresExplicitOut(): void
    {
        $this->cli('--in in --managed', 2, 'explicit --out');
        $this->cli('--in in --managed --out in/generated', 2, 'separate');
        $this->cli('--in in/weather.xml --managed --out in', 2, 'separate');
        self::assertDirectoryDoesNotExist($this->root . '/in/generated');
        $this->cli('--in in --out out', 0, 'Generated 8 files');
        $before = $this->snapshot($this->root);
        $this->cli('--in in --managed --out out', 2, 'empty directory');
        self::assertSame($before, $this->snapshot($this->root));
    }

    /** @group security */
    public function testPreviewRejectsTheSameLinkedCreationParentAsTheFirstBuild(): void
    {
        mkdir($this->root . '/builds', 0700);
        symlink($this->root . '/builds', $this->root . '/trusted');
        $destination = $this->root . '/trusted/first';
        $files = new GeneratedFiles();
        $files->add('sample', ['App/Example.php' => '<?php return 1;']);
        foreach ([true, false] as $preview) {
            try {
                GenerationPublisher::publish($files, $destination, $preview, [$this->weather]);
                self::fail('The linked parent must not be used to create the output directory');
            } catch (OutputException $failure) {
                self::assertStringContainsString('trusted', $failure->getMessage());
            }
            self::assertDirectoryDoesNotExist($destination);
        }
    }

    /** @group security */
    public function testOrdinaryPublicationCannotOverwriteManagedFilesOrFollowLinks(): void
    {
        (new CodegenTool())->execute(new CodegenOptions([$this->weather], $this->out, managed: true));
        symlink($this->root . '/in', $this->root . '/alias');
        $before = $this->snapshot($this->root);
        foreach ([
            ['out', 'Other.php'],
            ['out/App', 'Other.php'],
            ['.', 'out/App/Other.php'],
            ['.', 'alias/Other.php'],
            ['alias', 'Other.php'],
            ['alias/.', 'Other.php'],
            ['.', '.archetype-codegen.tmp/extra'],
            ['.', '.archetype-codegen.json'],
            ['.', '.archetype-xml-merge.tmp/extra'],
            ['.', '.archetype-xml-merge.json'],
            ['.archetype-xml-merge.tmp', 'Other.php'],
            ['.', 'nested/.archetype-codegen.tmp/extra'],
        ] as [$base, $name]) {
            $output = new GeneratedFiles();
            $output->add('custom', [$name => 'new']);
            try {
                GenerationPublisher::publish($output, $this->root . '/' . $base);
                self::fail("Unsafe target accepted: {$base}/{$name}");
            } catch (OutputException $e) {
                self::assertNotSame('', $e->getMessage());
            }
            self::assertSame($before, $this->snapshot($this->root));
        }
    }

    private function cli(string $arguments, int $expected, string $needle): void
    {
        $command = 'cd ' . escapeshellarg($this->root) . ' && ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/archetype') . ' codegen ' . $arguments;
        exec($command . ' 2>&1', $lines, $status);
        $message = implode("\n", $lines);
        self::assertSame($expected, $status, $message);
        self::assertStringContainsString($needle, $message);
    }

    /** @return array<string,string> Includes empty directories and hidden files. */
    private function snapshot(string $root): array
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            $files[substr($path, strlen($root) + 1)] = $entry->isLink()
                ? 'link:' . readlink($path)
                : ($entry->isDir() ? 'dir' : hash_file('sha256', $path));
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    public function testPhpSyntaxIsCheckedBeforeAdditivePublicationAndPreview(): void
    {
        $output = new GeneratedFiles();
        $output->add('custom', [
            'Good.php' => "<?php\nclass Good {}",
            'Nested/Bad.php' => "<?php\nclass Bad { public function broken( }",
        ]);
        foreach ([true, false] as $preview) {
            try {
                GenerationPublisher::publish($output, $this->out, dryRun: $preview);
                self::fail('Malformed PHP reached publication');
            } catch (OutputException $e) {
                self::assertStringContainsString('Nested/Bad.php:2', $e->getMessage());
            }
            self::assertDirectoryDoesNotExist($this->out);
        }
    }

    public function testInvalidCustomOutputPreservesTheWholeManagedGeneration(): void
    {
        $normal = new CodegenTool();
        $normal->execute(new CodegenOptions([$this->weather, $this->alerts], $this->out, managed: true));
        $before = $this->snapshot($this->out);
        $writer = new class extends PhpClassWriter {
            public function render(
                string $namespace,
                string $name,
                string $body,
                ?string $parent = null,
                array $interfaces = [],
                array $imports = [],
            ): string {
                if ($name === 'WeatherMapper') {
                    $body .= "\n    public function broken( {";
                }
                return parent::render($namespace, $name, $body, $parent, $interfaces, $imports);
            }
        };
        $custom = new CodegenTool(classes: $writer);
        foreach ([true, false] as $preview) {
            try {
                $custom->execute(new CodegenOptions([$this->weather], $this->out, dryRun: $preview, managed: true));
                self::fail('Invalid class should stop the entire generation');
            } catch (ToolException $error) {
                self::assertStringContainsString('App/Weather/WeatherMapper.php:', $error->getMessage());
            }
            self::assertSame($before, $this->snapshot($this->out));
        }
        $normal->execute(new CodegenOptions([$this->weather, $this->alerts], $this->out, managed: true));
        self::assertSame($before, $this->snapshot($this->out));
    }
}
