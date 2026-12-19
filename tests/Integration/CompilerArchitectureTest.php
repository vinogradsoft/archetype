<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use PHPUnit\Framework\TestCase;
use Test\Support\PhpTypeGraph;

/** @group architecture */
final class CompilerArchitectureTest extends TestCase
{
    // Omit only the registry-to-interface edge required by registerProvider(). Keep the reverse edge to detect
    // a longer cycle if the registry starts constructing provider implementations.
    private const array PROVIDER_COMPATIBILITY = [
        'Archetype\Database\ClientRegistry' => ['Archetype\Database\ClientProviderInterface'],
    ];

    public function testSourceRespectsCompilerBoundaries(): void
    {
        $root = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)
        );
        $graph = new PhpTypeGraph();
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $path = $file->getPathname();
                $graph->add(substr($path, strlen($root) + 1), file_get_contents($path));
            }
        }

        $edges = $graph->edges();
        foreach ([
            'Archetype\Codegen\Ir\MapperIr',
            'Archetype\Codegen\Generator\Planner\SqlPlanner',
            'Archetype\Codegen\Generator\Renderer\SqlNodeRenderer',
            'Archetype\Codegen\Runtime\SqlHelper',
            'Archetype\Database\ClientFactoryProvider',
            'Archetype\Mapper\UnitOfWork',
        ] as $owner) {
            self::assertArrayHasKey($owner, $edges);
        }
        self::assertSame([], [
            ...$this->violations($graph),
            ...$graph->cycles('Archetype\\Codegen\\'),
            ...$graph->cycles('Archetype\\Database\\', self::PROVIDER_COMPATIBILITY),
        ]);
    }

    public function testFullGenerationRequiresACompiledMapping(): void
    {
        foreach (['generate', 'write'] as $method) {
            $input = (new \ReflectionMethod(StubGenerator::class, $method))->getParameters()[0];
            self::assertSame(CompiledMapping::class, (string)$input->getType());
        }
    }

    public function testCycleReportsOrderedTypesAndLocationsAndIgnoresSelfReferences(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('first.php', <<<'PHP'
<?php
namespace Archetype\Codegen;
use Archetype\Codegen\{B as Next, Unused};
class A { public function to(Next $next): A { return $this; } }
enum B { public const TARGET = C::class; }
PHP);
        $graph->add('second.php', <<<'PHP'
<?php
namespace Archetype\Codegen;
#[\archetype\codegen\a]
class C {}
PHP);
        self::assertSame([
            'Archetype\Codegen\A (first.php:4) -> Archetype\Codegen\B (first.php:5) -> Archetype\Codegen\C (second.php:3) -> Archetype\Codegen\A',
        ], $graph->cycles('Archetype\\Codegen\\'));
        self::assertSame(['Archetype\Codegen\B' => 'first.php:4'], $graph->edges()['Archetype\Codegen\A']);
    }

    public function testForbiddenEdgesDoNotRequireACycle(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('bad.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Ir;
use Archetype\Codegen\Parser\MapperXmlParser;
interface Invalid extends MapperXmlParser {}
namespace Archetype\Codegen\Runtime;
trait Invalid { public \Archetype\Codegen\Output\GenerationPlan $plan; }
namespace Archetype\Codegen\Generator\Planner;
use Archetype\Codegen\Generator\Renderer as Render;
class Invalid { use Render\SqlNodeRenderer; }
namespace Archetype\Database;
class BadClient { public function call(): void { new \Archetype\Tool\CodegenTool(); } }
PHP);
        $errors = $this->violations($graph);
        self::assertCount(4, $errors);
        foreach ([4, 6, 9, 11] as $index => $line) {
            self::assertStringContainsString("bad.php:{$line} ", $errors[$index]);
        }
    }

    public function testFunctionsConstantsStringsCommentsAndUnusedImportsAreNotTypeReferences(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('ok.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Runtime;
use Archetype\Codegen\Parser\MapperXmlParser;
use function Archetype\Codegen\Generator\render;
use const Archetype\Codegen\Generator\FLAG;
class Example {
    /** @var \Archetype\Tool\CodegenTool */
    public function sql(): string {
        render(FLAG);
        return 'SELECT "\Archetype\Codegen\Ir\MapperIr"';
    }
}
PHP);
        self::assertSame(['Archetype\Codegen\Runtime\Example' => []], $graph->edges());
    }

    public function testOnlyTheExistingProviderContractMayDependOnTheConcreteClientRegistry(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('providers.php', <<<'PHP'
<?php
namespace Archetype\Database;
use Archetype\Database\ClientRegistry as Registry;
interface ClientProviderInterface { public function register(Registry $registry): void; }
class Narrow { public function register(ClientRegistrarInterface $registrar): void {} }
class Coupled { public function register(Registry $registry): void {} }
PHP);
        self::assertSame([
            'providers.php:6 Database implementation depends on the concrete registry: Archetype\Database\Coupled -> Archetype\Database\ClientRegistry',
        ], $this->violations($graph));
    }

    public function testTheCompatibilityExceptionDoesNotHideACycleThroughAProvider(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('registry.php', <<<'PHP'
<?php
namespace Archetype\Database;
interface ClientProviderInterface { public function register(ClientRegistry $registry): void; }
class ClientRegistry implements ClientRegistrarInterface {
    public function registerProvider(ClientProviderInterface $provider): void {}
    public function defaults(): void { new CustomProvider(); }
}
class CustomProvider implements ClientProviderInterface {
    public function register(ClientRegistrarInterface $registry): void {}
}
interface ClientRegistrarInterface {}
PHP);
        self::assertSame([], $this->violations($graph));
        self::assertSame([
            'Archetype\Database\ClientProviderInterface (registry.php:3) -> Archetype\Database\ClientRegistry (registry.php:6)'
            . ' -> Archetype\Database\CustomProvider (registry.php:8) -> Archetype\Database\ClientProviderInterface',
        ], $graph->cycles('Archetype\\Database\\', self::PROVIDER_COMPATIBILITY));
    }

    /** @return list<string> */
    private function violations(PhpTypeGraph $graph): array
    {
        $errors = [];
        foreach ($graph->edges() as $owner => $targets) {
            foreach ($targets as $target => $location) {
                $reason = $this->forbidden(strtolower($owner), strtolower($target));
                if ($reason !== null) {
                    $errors[] = "{$location} {$reason}: {$owner} -> {$target}";
                }
            }
        }
        return $errors;
    }

    private function forbidden(string $owner, string $target): ?string
    {
        $codegen = 'archetype\\codegen\\';
        if (in_array($owner, [
            $codegen . 'generator\\stubgenerator',
            $codegen . 'generator\\dataaccessgenerator',
            'archetype\\diagnostics\\sqldiagnostics',
        ], true) && (str_ends_with($target, 'planner') || $target === $codegen . 'parser\\mapperdraft')) {
            return 'Generation or diagnostics repeats compilation';
        }
        // ClientProviderInterface::register(ClientRegistry ...) is a public compatibility boundary.
        $database = 'archetype\\database\\';
        if (str_starts_with($owner, $database)
            && $target === $database . 'clientregistry'
            && $owner !== $database . 'clientproviderinterface'
        ) {
            return 'Database implementation depends on the concrete registry';
        }
        if (str_starts_with($owner, $codegen . 'ir\\') && str_starts_with($target, 'archetype\\')
            && !str_starts_with($target, $codegen . 'ir\\')
        ) {
            return 'IR depends on another layer';
        }
        if (preg_match('~^archetype\\\\(?:cache|database|event|mapper|mapping|policy|query|util|codegen\\\\runtime)\\\\~', $owner)
            && ((str_starts_with($target, $codegen) && !str_starts_with($target, $codegen . 'runtime\\'))
                || preg_match('~^archetype\\\\(?:cli|tool|diagnostics|xmlmerge)\\\\~', $target))
        ) {
            return 'Runtime depends on build tooling';
        }
        if (str_starts_with($owner, $codegen) && preg_match('~^archetype\\\\(?:cli|tool)\\\\~', $target)) {
            return 'Compiler depends on its caller';
        }
        if (str_starts_with($owner, $codegen . 'generator\\planner\\')
            && (str_starts_with($target, $codegen . 'output\\')
                || preg_match('~^archetype\\\\codegen\\\\generator\\\\(?:renderer\\\\|[^\\\\]*(?:generator|renderer)$|codewriter$|generatorcontext$)~', $target))
        ) {
            return 'Planner depends on rendering or publication';
        }
        return null;
    }
}
