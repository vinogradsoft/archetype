<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use PHPUnit\Framework\TestCase;
use Test\Support\PhpTypeGraph;

/** @group architecture */
final class GeneratedDependenciesTest extends TestCase
{
    public function testGeneratedCodeAndRuntimeHelpersAreIndependentOfTheCompiler(): void
    {
        $root = dirname(__DIR__, 2);
        $xml = $root . '/tests/fixtures/xml/';
        $out = sys_get_temp_dir() . '/archetype-dependencies-' . bin2hex(random_bytes(8));
        mkdir($out, 0700);
        try {
            $result = (new CodegenTool())->execute(new CodegenOptions([
                $xml . 'e2e',
                $xml . 'codegen/codegen-bulk-upsert.xml',
                $xml . 'codegen/codegen-static-filters.xml',
                $xml . 'codegen/codegen-post-select-collection-cache-lazy.xml',
                $xml . 'codegen/codegen-post-select-collection-cache-quoted.xml',
            ], $out));
            $files = array_map('basename', $result->generatedPaths);
            self::assertContains('CommentsLazy.php', $files);
            self::assertContains('StationFiltersDataAccess.php', $files);
            self::assertContains('ExampleQuotedCacheRepository.php', $files);
            self::assertContains('ExampleQuotedCacheDataAccess.php', $files);
            $helpers = glob($root . '/src/Codegen/Runtime/*.php');
            self::assertNotEmpty($helpers);
            $graph = new PhpTypeGraph();
            foreach ($result->generatedPaths as $file) {
                $graph->add($file, file_get_contents($file));
            }
            $called = [];
            foreach ($graph->staticCalls() as $class => $methods) {
                if (!str_starts_with($class, 'Archetype\\Codegen\\Runtime\\')
                    && $class !== \Archetype\Query\QueryInterpolation::class
                ) {
                    continue;
                }
                foreach ($methods as $method => $location) {
                    self::assertTrue(is_callable([$class, $method]), "{$location} unknown helper {$class}::{$method}");
                    $called[$class][$method] = true;
                }
            }
            self::assertArrayHasKey('replaceTextParams', $called[\Archetype\Query\QueryInterpolation::class]);
            foreach ($helpers as $file) {
                $graph->add($file, file_get_contents($file));
            }
            self::assertSame([], $this->forbiddenReferences($graph));
        } finally {
            $paths = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($out, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($paths as $path) {
                $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
            }
            rmdir($out);
        }
    }

    public function testKeyAssignmentPlanningHasNoDependencyOnTheGeneratorContext(): void
    {
        $dir = dirname(__DIR__, 2) . '/src/Codegen/';
        foreach (['Planning/InsertKeyPlanner.php', 'Php/GeneratedNames.php'] as $source) {
            $references = $this->compilerReferences(file_get_contents($dir . $source));
            self::assertNotContains('Archetype\Codegen\Generator\GeneratorContext', $references, $source);
        }
    }

    public function testMappingValuesAndDialectContractHaveNoBackReferences(): void
    {
        $dir = dirname(__DIR__, 2) . '/src/Codegen/';
        foreach (['SelectOptionsIr', 'InsertOptionsIr'] as $options) {
            $references = $this->compilerReferences(file_get_contents($dir . 'Ir/' . $options . '.php'));
            self::assertNotContains('Archetype\Codegen\Ir\StatementIr', $references, $options);
        }
        $relation = $this->compilerReferences(file_get_contents($dir . 'Ir/RelationMapIr.php'));
        self::assertNotContains('Archetype\Codegen\Ir\ResultMapIr', $relation);
        $dialect = $this->compilerReferences(file_get_contents($dir . 'Dialect/UpsertDialect.php'));
        self::assertNotContains('Archetype\Codegen\Dialect\PostgresUpsert', $dialect);
        self::assertNotContains('Archetype\Codegen\Dialect\MySqlUpsert', $dialect);
    }

    public function testGuardResolvesAliasesAndQualifiedNamesButIgnoresSqlAndComments(): void
    {
        $source = <<<'PHP'
<?php
namespace App;
use Archetype\Codegen\{Ir\MapperIr as Mapping, Parser\MapperXmlParser as Reader};
use Archetype\Codegen\Planning as Build;
use Archetype\Codegen\Runtime\SqlFragments;
// \Archetype\Codegen\Generator\StubGenerator
function example(Mapping $map, Reader $reader): void {
    SqlFragments::normalizeSql('SELECT "\Archetype\Codegen\Ir\StatementIr"');
    new Build\WriteGraphPlan($map);
    new \Archetype\Codegen\Dialect\PostgresUpsert();
    new \Archetype\Tool\CodegenTool();
    \Archetype\Codegen\Output\GenerationPublisher::publish();
}
PHP;
        $graph = new PhpTypeGraph();
        $graph->add('generated.php', $source);
        self::assertSame([
            'Archetype\Codegen\Runtime\SqlFragments' => ['normalizeSql' => 'generated.php:8'],
            'Archetype\Codegen\Output\GenerationPublisher' => ['publish' => 'generated.php:12'],
        ], $graph->staticCalls());
        self::assertSame([
            'Archetype\Codegen\Ir\MapperIr',
            'Archetype\Codegen\Parser\MapperXmlParser',
            'Archetype\Codegen\Planning\WriteGraphPlan',
            'Archetype\Codegen\Dialect\PostgresUpsert',
            'Archetype\Tool\CodegenTool',
            'Archetype\Codegen\Output\GenerationPublisher',
        ], $this->compilerReferences($source));
    }

    /** @return list<string> */
    private function compilerReferences(string $source): array
    {
        $graph = new PhpTypeGraph();
        $graph->add('generated.php', $source);
        return $this->forbiddenReferences($graph);
    }

    /** @return list<string> */
    private function forbiddenReferences(PhpTypeGraph $graph): array
    {
        $found = [];
        foreach ($graph->edges() as $targets) {
            foreach ($targets as $name => $_) {
                // Application fixtures also use Archetype\Codegen\Post and Archetype\Codegen\Bulk.
                if (preg_match('~^Archetype\\\\(?:Tool|Cli|Diagnostics|XmlMerge|Codegen\\\\(?:Ir|Parser|Generator|Analysis|Dialect|Output|Planning|Validation|Php|MappingCompiler|CompiledMapping|MappingException))(?:\\\\|$)~i', $name)) {
                    $found[$name] = true;
                }
            }
        }
        return array_keys($found);
    }
}
