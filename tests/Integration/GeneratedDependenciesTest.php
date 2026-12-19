<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class GeneratedDependenciesTest extends TestCase
{
    private Parser $parser;

    protected function setUp(): void
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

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
            foreach ([...$result->generatedPaths, ...$helpers] as $file) {
                self::assertSame([], $this->compilerReferences(file_get_contents($file)), $file);
            }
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
        $dir = dirname(__DIR__, 2) . '/src/Codegen/Generator/';
        foreach (['Planner/InsertKeyPlanner.php', 'GeneratedNames.php'] as $source) {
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
use Archetype\Codegen\Generator as Build;
use Archetype\Codegen\Runtime\SqlHelper;
// \Archetype\Codegen\Generator\StubGenerator
function example(Mapping $map, Reader $reader): void {
    SqlHelper::normalizeSql('SELECT "\Archetype\Codegen\Ir\StatementIr"');
    new Build\Planner\WriteGraphPlan($map);
    new \Archetype\Codegen\Dialect\PostgresUpsert();
    new \Archetype\Tool\CodegenTool();
}
PHP;
        self::assertSame([
            'Archetype\Codegen\Ir\MapperIr',
            'Archetype\Codegen\Parser\MapperXmlParser',
            'Archetype\Codegen\Generator\Planner\WriteGraphPlan',
            'Archetype\Codegen\Dialect\PostgresUpsert',
            'Archetype\Tool\CodegenTool',
        ], $this->compilerReferences($source));
    }

    /** @return list<string> */
    private function compilerReferences(string $source): array
    {
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($source));
        $found = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, FullyQualified::class) as $reference) {
            $name = $reference->toString();
            if (preg_match('~^Archetype\\\\(?:Tool|Codegen\\\\(?:Ir|Parser|Generator|Analysis|Dialect|MappingCompiler|CompiledMapping))(?:\\\\|$)~i', $name)) {
                $found[$name] = true;
            }
        }
        return array_keys($found);
    }
}
