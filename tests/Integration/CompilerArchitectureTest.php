<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Planning\BatchSelectPlan;
use Archetype\Codegen\Planning\DirectSelectPlan;
use Archetype\Codegen\Planning\LazyRelationPlan;
use Archetype\Codegen\Planning\RelationSelect;
use PHPUnit\Framework\TestCase;
use Test\Support\PhpTypeGraph;

/** @group architecture */
final class CompilerArchitectureTest extends TestCase
{
    public function testSourceRespectsCompilerBoundaries(): void
    {
        $graph = new PhpTypeGraph();
        $graph->addDirectory('src');

        $edges = $graph->edges();
        foreach ([
            'Archetype\Codegen\Ir\MapperIr',
            'Archetype\Codegen\Linking\MapperLinker',
            'Archetype\Codegen\Linking\LinkedMapping',
            'Archetype\Codegen\Validation\MapperValidator',
            'Archetype\Codegen\Planning\SqlPlanner',
            'Archetype\Codegen\Generator\Renderer\SqlNodeRenderer',
            'Archetype\Codegen\Runtime\SqlExecution',
            'Archetype\Database\ClientFactoryProvider',
            'Archetype\Database\PdoClient',
            'Archetype\Mapper\UnitOfWork',
            'Archetype\Query\Query',
            'Archetype\Query\QueryInterpolation',
            'Archetype\Sql\SqlClauses',
            'Archetype\Sql\SqlDialect',
            'Archetype\Sql\SqlParameters',
            'Archetype\Schema\SchemaSqlGenerator',
            'Archetype\Tool\SchemaTool',
            'Archetype\Tool\SchemaMigrationExecutor',
            'Archetype\Cli\SchemaCommand',
        ] as $owner) {
            self::assertArrayHasKey($owner, $edges);
        }
        self::assertSame([], [
            ...$this->violations($graph),
            ...$graph->cycles('Archetype\\'),
        ]);
    }

    public function testEveryConcreteSqlNodeHasAVisitorHandler(): void
    {
        $visitor = new \ReflectionClass(\Archetype\Codegen\Analysis\SqlVisitor::class);
        $handlers = [];
        foreach ($visitor->getMethods(\ReflectionMethod::IS_ABSTRACT) as $method) {
            $type = $method->getParameters()[0]->getType();
            foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
                $handlers[] = $member->getName();
            }
        }
        $nodes = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Codegen/Ir/Sql/*.php') as $source) {
            $name = 'Archetype\\Codegen\\Ir\\Sql\\' . basename($source, '.php');
            if (is_subclass_of($name, \Archetype\Codegen\Ir\Sql\SqlNode::class)) {
                $nodes[] = $name;
            }
        }
        self::assertNotEmpty($nodes);
        self::assertEqualsCanonicalizing($nodes, $handlers);
    }

    public function testFullGenerationRequiresACompiledMapping(): void
    {
        $method = new \ReflectionMethod(StubGenerator::class, 'generate');
        self::assertCount(1, $method->getParameters());
        self::assertSame(CompiledMapping::class, (string)$method->getParameters()[0]->getType());
        self::assertSame(GeneratedFiles::class, (string)$method->getReturnType());
        self::assertFalse(method_exists(StubGenerator::class, 'write'));
        self::assertFalse(method_exists(StubGenerator::class, 'writeFiles'));
    }

    public function testGeneratorsCannotPublishFiles(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('publish.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Generator\Renderer;
use Archetype\Codegen\Output\GenerationPublisher as Publisher;
class Render { public function save($files, $dir) { return Publisher::publish($files, $dir); } }
namespace Archetype\Tool;
class Tool { public function save($files, $dir) { return \Archetype\Codegen\Output\GenerationPublisher::publish($files, $dir); } }
PHP);
        $errors = $this->violations($graph);
        self::assertCount(1, $errors);
        self::assertStringContainsString('publish.php:4 Generation depends on publication', $errors[0]);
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
namespace Archetype\Codegen\Planning;
use Archetype\Codegen\Generator\Renderer as Render;
class Invalid { use Render\SqlNodeRenderer; }
namespace Archetype\Database;
class BadClient { public function call(): void { new \Archetype\Tool\CodegenTool(); } }
namespace Archetype\Codegen\Generator\Renderer;
class Leaky {
    public \ReflectionMethod $reflection;
    public \Archetype\Codegen\Planning\InsertKeyPlanner $planner;
}
namespace Archetype\Codegen\Planning;
class BackReference { public \Archetype\Codegen\Parser\SqlNodeBuilder $parser; }
namespace Archetype\Codegen\Parser;
class EarlyPlanning { public \Archetype\Codegen\Planning\SqlPlan $plan; }
namespace Archetype\Codegen\Generator;
class Unplanned { public \Archetype\Codegen\Ir\StatementIr $query; }
namespace Archetype\Codegen\Ir;
class Reversed { public \Archetype\Codegen\Planning\CompiledSelect $select; }
PHP);
        $errors = $this->violations($graph);
        self::assertCount(10, $errors);
        foreach ([4, 6, 9, 11, 14, 15, 18, 20, 22, 24] as $index => $line) {
            self::assertStringContainsString("bad.php:{$line} ", $errors[$index]);
        }
    }

    public function testXmlNodesStayOutsideTheIr(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('source.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Ir;
class OldNode { public \DOMElement $source; }
class NewNode { public \Dom\Element $source; }
namespace Archetype\Codegen\Parser;
class Allowed { public \DOMElement $source; }
PHP);
        self::assertSame([
            'source.php:3 IR depends on DOM: Archetype\Codegen\Ir\OldNode -> DOMElement',
            'source.php:4 IR depends on DOM: Archetype\Codegen\Ir\NewNode -> Dom\Element',
        ], $this->violations($graph));
    }

    public function testOnlyTheCompilerMayStartLinkingAndContractChecksCannotModifyTheInput(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('link.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Parser;
class Parser { public \Archetype\Codegen\Linking\MapperLinker $linker; }
namespace Archetype\Codegen\Linking;
class Premature {
    public \Archetype\Codegen\Validation\MapperValidator $validator;
    public \Archetype\Codegen\Planning\SqlPlanner $planner;
    public \Archetype\Codegen\Parser\MapperDraft $draft;
}
namespace Archetype\Codegen\Validation;
class Mutating {
    public \Archetype\Codegen\Linking\LinkedMapping $input;
    public \Archetype\Codegen\Planning\ParameterBindingPlanner $planner;
    public function check($statement, $target): void {
        $statement->bindSignature(null);
        $target?->inheritIdentity(null);
        $this->input->mapper->seal();
    }
}
namespace Archetype\Codegen\Planning;
class Again { public \Archetype\Codegen\Linking\StatementLinker $linker; }
namespace Archetype\Codegen\Generator;
class TooEarly { public \Archetype\Codegen\Linking\LinkedMapping $input; }
PHP);
        $errors = $this->violations($graph);
        self::assertCount(10, $errors);
        foreach ([3, 6, 7, 8, 13, 21, 23, 15, 16, 17] as $index => $line) {
            self::assertStringContainsString("link.php:{$line} ", $errors[$index]);
        }
    }

    public function testSqlDependenciesPointTowardsTheSharedKernel(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('sql.php', <<<'PHP'
<?php
namespace Archetype\Sql;
use Archetype\Query\BindableQuery as Source;
class Parameters { public Source $query; }
class Syntax { public \Archetype\Database\Client $client; }
class Grammar { public \Archetype\Codegen\Ir\StatementIr $statement; }
namespace Archetype\Database;
class Client { public const CALL = \Archetype\Codegen\Runtime\SqlExecution::class; }
namespace Archetype\Query;
class Query { public const CALL = \Archetype\Codegen\Runtime\SqlClauses::class; }
class Allowed { public \Archetype\Sql\SqlDialect $dialect; }
PHP);
        self::assertSame([
            'sql.php:4 SQL kernel depends on another layer: Archetype\Sql\Parameters -> Archetype\Query\BindableQuery',
            'sql.php:5 SQL kernel depends on another layer: Archetype\Sql\Syntax -> Archetype\Database\Client',
            'sql.php:6 SQL kernel depends on another layer: Archetype\Sql\Grammar -> Archetype\Codegen\Ir\StatementIr',
            'sql.php:8 Database or query depends on Codegen: Archetype\Database\Client -> Archetype\Codegen\Runtime\SqlExecution',
            'sql.php:10 Database or query depends on Codegen: Archetype\Query\Query -> Archetype\Codegen\Runtime\SqlClauses',
        ], $this->violations($graph));
    }

    public function testSchemaLogicAndToolsDoNotDependOnTheirCallers(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('schema.php', <<<'PHP'
<?php
namespace Archetype\Schema;
class Generator { public \Archetype\Tool\SchemaHooks $hooks; }
class Reader { public const PATH = \Archetype\Util\LocalPath::class; }
class Reporter { public \Symfony\Component\Console\Output\OutputInterface $output; }
class Exporter { public \Archetype\Database\Client $client; }
namespace Archetype\Tool;
class Planner { public \Archetype\Cli\SchemaCommand $command; }
class Allowed { public \Archetype\Schema\Generator $generator; }
namespace Archetype\Mapper;
class Mapper { public \Archetype\Schema\Generator $generator; }
PHP);
        self::assertSame([
            'schema.php:3 Schema depends on tooling or files: Archetype\Schema\Generator -> Archetype\Tool\SchemaHooks',
            'schema.php:4 Schema depends on tooling or files: Archetype\Schema\Reader -> Archetype\Util\LocalPath',
            'schema.php:5 Schema or tool depends on CLI: Archetype\Schema\Reporter -> Symfony\Component\Console\Output\OutputInterface',
            'schema.php:8 Schema or tool depends on CLI: Archetype\Tool\Planner -> Archetype\Cli\SchemaCommand',
            'schema.php:11 Runtime depends on build tooling: Archetype\Mapper\Mapper -> Archetype\Schema\Generator',
        ], $this->violations($graph));
    }

    public function testIndirectStatementLookupsCannotBypassTheIndex(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('lookup.php', <<<'PHP'
<?php
namespace Archetype\Diagnostics;
class Repeat { public function read($source) { return $source?->getStatements(); } }
namespace Archetype\Codegen\Generator;
class Repeat { public function read($source) { return $source->getStatement('id'); } }
namespace Archetype\Codegen\Planning;
class Allowed { public function read($source) { return $source->getStatements(); } }
PHP);
        $errors = $this->violations($graph);
        self::assertCount(2, $errors);
        self::assertStringContainsString('lookup.php:3 Archetype\Diagnostics\Repeat', $errors[0]);
        self::assertStringContainsString('lookup.php:5 Archetype\Codegen\Generator\Repeat', $errors[1]);
    }

    public function testSecondaryReadsExposeOneLoadAndNoUnplannedStatements(): void
    {
        $variants = [DirectSelectPlan::class, BatchSelectPlan::class, LazyRelationPlan::class];
        $load = new \ReflectionProperty(RelationSelect::class, 'load');
        $type = $load->getType();
        self::assertInstanceOf(\ReflectionUnionType::class, $type);
        self::assertFalse($type->allowsNull());
        self::assertEqualsCanonicalizing($variants, array_map(
            static fn(\ReflectionNamedType $member): string => $member->getName(), $type->getTypes(),
        ));
        foreach ([RelationSelect::class, ...$variants] as $plan) {
            $class = new \ReflectionClass($plan);
            foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $field) {
                $type = $field->getType();
                $label = $plan . '::$' . $field->getName();
                self::assertNotNull($type, $label);
                foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
                    self::assertNotContains($member->getName(), [StatementIr::class, RelationQuery::class, 'mixed', 'object'], $label);
                }
            }
        }
    }

    public function testUnplannedRelationQueriesStayOutOfRenderingAndDiagnostics(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('loads.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Generator\Renderer;
use Archetype\Codegen\Analysis\RelationQuery as Query;
class Loader { public function load(Query $source) {} }
namespace Archetype\Diagnostics;
class Explain { public \Archetype\Codegen\Analysis\RelationQuery $source; }
namespace Archetype\Codegen\Planning;
class Plan { public function plan(\Archetype\Codegen\Analysis\RelationQuery $input) {} }
PHP);
        $errors = $this->violations($graph);
        self::assertCount(2, $errors);
        self::assertStringContainsString('loads.php:4 Generation or diagnostics depends on an unplanned relation', $errors[0]);
        self::assertStringContainsString('loads.php:6 Generation or diagnostics depends on an unplanned relation', $errors[1]);
    }

    public function testGeneratorsCannotResolveMapIdsThroughIntermediateVariables(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('maps.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Generator\Renderer;
class Repeat {
    public function read($context, $base) {
        $mapper = $context->mapping->mapper;
        $ids = $base->getDiscriminatorCases();
        return $mapper?->getResultMap($ids['dog']);
    }
}
class Planned { public function read($objects, $id) { return $objects->discriminators[$id]->targets; } }
namespace Archetype\Codegen\Linking;
class Resolve { public function read($mapper, $id) { return $mapper->getResultMap($id); } }
PHP);
        self::assertSame([
            'maps.php:6 Archetype\Codegen\Generator\Renderer\Repeat repeats map resolution via getDiscriminatorCases',
            'maps.php:7 Archetype\Codegen\Generator\Renderer\Repeat repeats map resolution via getResultMap',
        ], $this->violations($graph));
    }

    public function testEmbeddedReferencesMustReachGeneratorsAsPlans(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('embedded.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Generator;
class Builder {
    public function build($context, $map) {
        $mapper = $context->mapping->mapper;
        $refs = $map->getEmbeddables();
        $ref = $map?->findEmbeddable('price');
        $id = $ref->getMapId();
        return $mapper->getEmbeddableMap($id);
    }
}
namespace Archetype\Codegen\Generator\Renderer;
class Repeat { public function read($mapper) { return [$mapper->getResultMaps(), $mapper->getEmbeddableMaps()]; } }
class Planned { public function read($plan) { return [$plan->embedded, $plan->paths['price.amount']]; } }
namespace Archetype\Codegen\Linking;
class Resolve { public function read($mapper, $ref) { return $mapper->getEmbeddableMap($ref->getMapId()); } }
PHP);
        self::assertSame([
            'embedded.php:6 Archetype\Codegen\Generator\Builder repeats map resolution via getEmbeddables',
            'embedded.php:7 Archetype\Codegen\Generator\Builder repeats map resolution via findEmbeddable',
            'embedded.php:8 Archetype\Codegen\Generator\Builder repeats map resolution via getMapId',
            'embedded.php:9 Archetype\Codegen\Generator\Builder repeats map resolution via getEmbeddableMap',
            'embedded.php:13 Archetype\Codegen\Generator\Renderer\Repeat repeats map resolution via getResultMaps',
            'embedded.php:13 Archetype\Codegen\Generator\Renderer\Repeat repeats map resolution via getEmbeddableMaps',
        ], $this->violations($graph));
    }

    public function testGeneratorsReadPlannedTargetsAndBoundsWithoutResolvingRelations(): void
    {
        $graph = new PhpTypeGraph();
        $graph->add('relations.php', <<<'PHP'
<?php
namespace Archetype\Codegen\Generator;
class Criteria { public function read($map) { return $map?->hasJoinedCollection('Owner'); } }
namespace Archetype\Codegen\Generator\Renderer;
class Write {
    public function read($map, $relation) {
        $map->relationTarget($relation);
        return $map?->RelationTargets($relation);
    }
}
class Planned { public function read($step, $plan) { return [$step->target->map->getId(), $plan->canPage]; } }
namespace Archetype\Codegen\Analysis;
class Resolve { public function read($map, $relation) { return $map->relationTargets($relation); } }
namespace Archetype\Codegen\Planning;
class Resolve { public function read($map, $relation) { return $map?->relationTarget($relation); } }
namespace Archetype\Diagnostics;
class Inspect { public function read($map) { return $map->hasJoinedCollection('Owner'); } }
PHP);
        self::assertSame([
            'relations.php:3 Archetype\Codegen\Generator\Criteria repeats relation analysis via hasJoinedCollection',
            'relations.php:7 Archetype\Codegen\Generator\Renderer\Write repeats relation analysis via relationTarget',
            'relations.php:8 Archetype\Codegen\Generator\Renderer\Write repeats relation analysis via relationTargets',
        ], $this->violations($graph));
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

    public function testProviderContractsAndImplementationsCannotDependOnTheConcreteClientRegistry(): void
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
            'providers.php:4 Database implementation depends on the concrete registry: Archetype\Database\ClientProviderInterface -> Archetype\Database\ClientRegistry',
            'providers.php:6 Database implementation depends on the concrete registry: Archetype\Database\Coupled -> Archetype\Database\ClientRegistry',
        ], $this->violations($graph));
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
        $mutators = $this->irMutators();
        foreach ($graph->methodCalls() as $owner => $methods) {
            if (preg_match('~^Archetype\\\\Codegen\\\\(?:Validation|Planning)\\\\~i', $owner)) {
                foreach (array_intersect_key($methods, $mutators) as $method => $location) {
                    $errors[] = "{$location} {$owner} modifies linked IR via {$method}";
                }
            }
            if (str_starts_with(strtolower($owner), 'archetype\\codegen\\generator\\')) {
                foreach ([
                    'getDiscriminatorCases', 'getDiscriminatorDefault', 'getResultMap', 'getResultMaps',
                    'getWriteMap', 'getWriteMaps',
                    'getEmbeddables', 'findEmbeddable', 'getMapId', 'getEmbeddableMap', 'getEmbeddableMaps',
                ] as $method) {
                    $location = $methods[strtolower($method)] ?? null;
                    if ($location !== null) {
                        $errors[] = "{$location} {$owner} repeats map resolution via {$method}";
                    }
                }
                foreach (['relationTarget', 'relationTargets', 'hasJoinedCollection'] as $method) {
                    $location = $methods[strtolower($method)] ?? null;
                    if ($location !== null) {
                        $errors[] = "{$location} {$owner} repeats relation analysis via {$method}";
                    }
                }
            }
            // Inferred variables can reach MapperIr through CompiledMapping without naming StatementIr.
            if (!$this->consumesStatements(strtolower($owner))) {
                continue;
            }
            foreach (['getstatement', 'getstatements', 'repositorystatements'] as $method) {
                if (isset($methods[$method])) {
                    $errors[] = "{$methods[$method]} {$owner} bypasses the compiled statement index via {$method}";
                }
            }
        }
        return $errors;
    }

    /** @return array<string, true> Public commands on sealable IR types, including newly added ones. */
    private function irMutators(): array
    {
        $methods = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Codegen/Ir/*.php') as $path) {
            $type = new \ReflectionClass('Archetype\\Codegen\\Ir\\' . basename($path, '.php'));
            if (!$type->hasMethod('seal')) {
                continue;
            }
            foreach ($type->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ((string)$method->getReturnType() === 'void') {
                    $methods[strtolower($method->getName())] = true;
                }
            }
        }
        return $methods;
    }

    private function consumesStatements(string $owner): bool
    {
        return str_starts_with($owner, 'archetype\\codegen\\generator\\')
            || str_starts_with($owner, 'archetype\\diagnostics\\')
            || $owner === 'archetype\\tool\\explaintool';
    }

    private function forbidden(string $owner, string $target): ?string
    {
        $codegen = 'archetype\\codegen\\';
        $isGenerator = str_starts_with($owner, $codegen . 'generator\\');
        $isPlan = str_starts_with($owner, $codegen . 'planning\\');
        $isParser = str_starts_with($owner, $codegen . 'parser\\');
        $isLinker = str_starts_with($owner, $codegen . 'linking\\');
        $isValidator = str_starts_with($owner, $codegen . 'validation\\');
        if ($isGenerator && str_starts_with($target, $codegen . 'output\\')) {
            return 'Generation depends on publication';
        }
        if (str_starts_with($target, $codegen . 'linking\\') && !$isLinker && $owner !== $codegen . 'mappingcompiler') {
            $value = in_array($target, [$codegen . 'linking\\linkedmapping', $codegen . 'linking\\linkedstatement'], true);
            if (!$value || (!$isValidator && !$isPlan)) {
                return 'Only the compiler runs linking and only contracts and plans consume its results';
            }
        }
        if ($this->consumesStatements($owner) && $target === $codegen . 'ir\\statementir') {
            return 'Generation or diagnostics depends on an unplanned statement';
        }
        if ($this->consumesStatements($owner) && $target === $codegen . 'analysis\\relationquery') {
            return 'Generation or diagnostics depends on an unplanned relation';
        }
        if (($isGenerator || $owner === $codegen . 'compiledmapping' || str_starts_with($owner, 'archetype\\diagnostics\\'))
            && (str_ends_with($target, 'planner') || ($isGenerator && str_starts_with($target, 'reflection'))
                || str_starts_with($target, $codegen . 'parser\\') || str_starts_with($target, $codegen . 'validation\\')
                || $target === $codegen . 'mappingcompiler')
        ) {
            return 'Generation or diagnostics repeats compilation';
        }
        if (($isParser || $isLinker || $isValidator || $isPlan)
            && (str_starts_with($target, $codegen . 'generator\\') || str_starts_with($target, $codegen . 'output\\')
                || $target === $codegen . 'mappingcompiler' || $target === $codegen . 'compiledmapping')
        ) {
            return 'Compiler stage depends on rendering, publication or orchestration';
        }
        if (($isLinker || $isPlan || $isValidator) && str_starts_with($target, $codegen . 'parser\\')) {
            return 'Linking, validation or planning depends on parsing';
        }
        if ((($isParser || $isLinker || $isValidator) && str_starts_with($target, $codegen . 'planning\\'))
            || (($isPlan || $isLinker || $isParser) && str_starts_with($target, $codegen . 'validation\\'))
        ) {
            return 'Contract checks and planning must remain separate from each other and earlier stages';
        }
        $sql = 'archetype\\sql\\';
        if (str_starts_with($owner, $sql) && str_starts_with($target, 'archetype\\')
            && !str_starts_with($target, $sql)
        ) {
            return 'SQL kernel depends on another layer';
        }
        $schema = str_starts_with($owner, 'archetype\\schema\\');
        if ($schema && (str_starts_with($target, 'archetype\\tool\\') || $target === 'archetype\\util\\localpath')) {
            return 'Schema depends on tooling or files';
        }
        if (($schema || str_starts_with($owner, 'archetype\\tool\\'))
            && (str_starts_with($target, 'archetype\\cli\\') || str_starts_with($target, 'symfony\\component\\console\\'))
        ) {
            return 'Schema or tool depends on CLI';
        }
        $database = 'archetype\\database\\';
        if ((str_starts_with($owner, $database) || str_starts_with($owner, 'archetype\\query\\'))
            && str_starts_with($target, $codegen)
        ) {
            return 'Database or query depends on Codegen';
        }
        if (str_starts_with($owner, $database)
            && $target === $database . 'clientregistry'
        ) {
            return 'Database implementation depends on the concrete registry';
        }
        if (str_starts_with($owner, $codegen . 'ir\\')) {
            if (str_starts_with($target, 'archetype\\') && !str_starts_with($target, $codegen . 'ir\\')) {
                return 'IR depends on another layer';
            }
            static $domTypes = array_map('strtolower', (new \ReflectionExtension('dom'))->getClassNames());
            if (in_array($target, $domTypes, true)) {
                return 'IR depends on DOM';
            }
        }
        if (preg_match('~^archetype\\\\(?:cache|database|event|mapper|mapping|policy|query|util|codegen\\\\runtime)\\\\~', $owner)
            && ((str_starts_with($target, $codegen) && !str_starts_with($target, $codegen . 'runtime\\'))
                || preg_match('~^archetype\\\\(?:cli|tool|schema|diagnostics|xmlmerge)\\\\~', $target))
        ) {
            return 'Runtime depends on build tooling';
        }
        if (str_starts_with($owner, $codegen) && preg_match('~^archetype\\\\(?:cli|tool)\\\\~', $target)) {
            return 'Compiler depends on its caller';
        }
        return null;
    }
}
