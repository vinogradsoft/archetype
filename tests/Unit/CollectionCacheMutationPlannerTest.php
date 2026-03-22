<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\EvictionStrategy;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CollectionCacheMutationPlannerTest extends TestCase
{
    private function rootPath(string $relative): string
    {
        return dirname(__DIR__, 2) . '/' . $relative;
    }

    private function parseDomain(string $fixturePath): MapperIr
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath($fixturePath);
        $this->assertFileExists($path, "Fixture not found: {$path}");
        return $parser->parseFile($path);
    }

    private function buildPlanner(MapperIr $mapper): CollectionCacheMutationPlanner
    {
        $context = new GeneratorContext();
        $cachePlanner = new L2CollectionCachePlanner($context);
        return new CollectionCacheMutationPlanner($cachePlanner, $context);
    }

    public function testDeleteProducesCurrentOnlyStrategy(): void
    {
        $mapper = $this->parseDomain('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml');
        $planner = $this->buildPlanner($mapper);

        $deleteStatements = [];
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_DELETE) {
                $deleteStatements[] = $statement;
            }
        }

        $this->assertNotEmpty($deleteStatements, 'Need at least one delete statement');

        foreach ($mapper->getResultMaps() as $resultMap) {
            $plans = $planner->planCrudOwnerEvictions($mapper, $deleteStatements[0], $resultMap);
            foreach ($plans as $plan) {
                $this->assertSame(
                    EvictionStrategy::CURRENT_ONLY,
                    $plan->strategy,
                    "Delete should produce CURRENT_ONLY for {$plan->relationId}"
                );
            }
        }
    }

    public function testPlannerReturnsEmptyForNonCachedMapper(): void
    {
        $mapper = new MapperIr('App\\Test');
        $resultMap = new ResultMapIr('TestMap', 'App\\Test\\Entity', null, null, null, null, 'assigned', 'error', null, null, null);
        $resultMap->addField(new FieldMapIr('id', 'id', 'id'));
        $mapper->addResultMap($resultMap);

        $statement = new StatementIr(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (id) VALUES (:id)', 'default');
        $statement->addParam(new ParamIr('id', 1));
        $mapper->addStatement($statement);

        $planner = $this->buildPlanner($mapper);
        $plans = $planner->planCrudOwnerEvictions($mapper, $statement, $resultMap);

        $this->assertSame([], $plans);
    }

    public function testStrategyEnumValues(): void
    {
        $this->assertSame('current_only', EvictionStrategy::CURRENT_ONLY->value);
        $this->assertSame('dual_key', EvictionStrategy::DUAL_KEY->value);
        $this->assertSame('guarded_fallback', EvictionStrategy::GUARDED_FALLBACK->value);
        $this->assertSame('fail', EvictionStrategy::FAIL->value);
    }
}
