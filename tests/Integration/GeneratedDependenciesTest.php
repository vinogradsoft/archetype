<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Runtime\SqlExecution;
use Archetype\Query\QueryInterpolation;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlParameters;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use PHPUnit\Framework\TestCase;
use Test\Support\PhpTypeGraph;

/** @group architecture */
final class GeneratedDependenciesTest extends TestCase
{
    public function testGeneratedCodeCallsAvailableHelpersWithoutTheCompiler(): void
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
            $generated = new PhpTypeGraph();
            foreach ($result->generatedPaths as $file) {
                $generated->add($file, file_get_contents($file));
            }
            $this->assertRuntimeDependencies($generated, [
                SqlExecution::class => 'appendLock',
                SqlBoundaries::class => 'assertPortable',
                SqlClauses::class => 'appendWhereClause',
                SqlFragments::class => 'normalizeSql',
                QueryInterpolation::class => 'formatTextParams',
            ]);
            self::assertArrayNotHasKey('replaceParamKeys', $generated->staticCalls()[SqlParameters::class] ?? []);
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

    public function testRuntimeHelpersCallOnlyAvailableMethodsWithoutTheCompiler(): void
    {
        $graph = new PhpTypeGraph();
        foreach (['src/Codegen/Runtime', 'src/Sql', 'src/Query'] as $directory) {
            self::assertGreaterThan(0, $graph->addDirectory($directory), $directory);
        }
        $this->assertRuntimeDependencies($graph, [
            QueryInterpolation::class => 'embedQuery',
            SqlClauses::class => 'appendLockClause',
            SqlIdentifiers::class => 'identifier',
            SqlLexer::class => 'scan',
            SqlParameters::class => 'replaceParamKeys',
        ]);
    }

    /** @param array<class-string, string> $expectedCalls */
    private function assertRuntimeDependencies(PhpTypeGraph $graph, array $expectedCalls): void
    {
        self::assertSame([], $this->forbiddenReferences($graph));
        $called = [];
        foreach ($graph->staticCalls() as $class => $methods) {
            if (!preg_match('~^Archetype\\\\(?:Codegen\\\\Runtime|Sql|Query)\\\\~i', $class)) {
                continue;
            }
            foreach ($methods as $method => $location) {
                self::assertTrue(is_callable([$class, $method]), "{$location} unknown helper {$class}::{$method}");
                $called[$class][$method] = true;
            }
        }
        foreach ($expectedCalls as $class => $method) {
            self::assertArrayHasKey($method, $called[$class] ?? [], "Missing helper call {$class}::{$method}");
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
use Archetype\Sql\SqlFragments;
// \Archetype\Codegen\Generator\StubGenerator
function example(Mapping $map, Reader $reader): void {
    SqlFragments::normalizeSql('SELECT "\Archetype\Codegen\Ir\StatementIr"');
    new Build\SqlPlanner($map);
    new \Archetype\Codegen\Dialect\PostgresUpsert();
    new \Archetype\Tool\CodegenTool();
    \Archetype\Codegen\Output\GenerationPublisher::publish();
    new \Archetype\Codegen\Linking\MapperLinker();
}
PHP;
        $graph = new PhpTypeGraph();
        $graph->add('generated.php', $source);
        self::assertSame([
            'Archetype\Sql\SqlFragments' => ['normalizeSql' => 'generated.php:8'],
            'Archetype\Codegen\Output\GenerationPublisher' => ['publish' => 'generated.php:12'],
        ], $graph->staticCalls());
        self::assertSame([
            'Archetype\Codegen\Ir\MapperIr',
            'Archetype\Codegen\Parser\MapperXmlParser',
            'Archetype\Codegen\Planning\SqlPlanner',
            'Archetype\Codegen\Dialect\PostgresUpsert',
            'Archetype\Tool\CodegenTool',
            'Archetype\Codegen\Output\GenerationPublisher',
            'Archetype\Codegen\Linking\MapperLinker',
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
                if (preg_match('~^Archetype\\\\(?:Tool|Cli|Diagnostics|XmlMerge|Codegen\\\\(?:Ir|Parser|Generator|Analysis|Dialect|Output|Planning|Linking|Validation|Php|MappingCompiler|CompiledMapping|MappingException))(?:\\\\|$)~i', $name)) {
                    $found[$name] = true;
                }
            }
        }
        return array_keys($found);
    }
}
