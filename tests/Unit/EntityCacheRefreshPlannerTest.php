<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\EntityCacheRefreshPlanner;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use PHPUnit\Framework\TestCase;

final class EntityCacheRefreshPlannerTest extends TestCase
{
    private function buildPlanner(): EntityCacheRefreshPlanner
    {
        return new EntityCacheRefreshPlanner(new GeneratorContext());
    }

    private function makeMapper(): MapperIr
    {
        return new MapperIr('App\\Test');
    }

    private function makeResultMap(string $id = 'TestMap', string $type = 'App\\Test\\Entity'): ResultMapIr
    {
        $rm = new ResultMapIr($id, $type, null, null, null, null, 'assigned', 'error', null, null, null);
        $rm->addField(new FieldMapIr('id', 'id', 'id'));
        return $rm;
    }

    public function testPlanFindsEligibleStatement(): void
    {
        $mapper = $this->makeMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $stmt = new StatementIr(StatementIr::KIND_SELECT, 'getTest', 'SELECT id FROM test WHERE id = :id', 'default', 'TestMap');

        $stmt->addParam(new ParamIr('id', 1));
        $mapper->addStatement($stmt);

        $plan = $this->buildPlanner()->plan($mapper, $resultMap);

        $this->assertNotNull($plan);
        $this->assertSame('getTest', $plan->statementId);
        $this->assertCount(1, $plan->paramPropertyMap);
        $this->assertSame('id', $plan->paramPropertyMap[0]['paramName']);
        $this->assertSame('id', $plan->paramPropertyMap[0]['property']);
    }

    public function testPlanReturnsNullWhenNoEligible(): void
    {
        $mapper = $this->makeMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        // Only INSERT — no eligible SELECT
        $stmt = new StatementIr(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (id) VALUES (:id)', 'default');
        $stmt->addParam(new ParamIr('id', 1));
        $mapper->addStatement($stmt);

        $plan = $this->buildPlanner()->plan($mapper, $resultMap);
        $this->assertNull($plan);
    }

    public function testPlanRejectsDynamicStatement(): void
    {
        $mapper = $this->makeMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $stmt = new StatementIr(StatementIr::KIND_SELECT, 'getTest', 'SELECT id FROM test WHERE id = :id', 'default', 'TestMap');

        $stmt->addParam(new ParamIr('id', 1));
        $stmt->setSqlNodes([]); // makes it dynamic
        $mapper->addStatement($stmt);

        $plan = $this->buildPlanner()->plan($mapper, $resultMap);
        $this->assertNull($plan);
    }

    public function testPlanRejectsStreamStatement(): void
    {
        $mapper = $this->makeMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $stmt = new StatementIr(StatementIr::KIND_SELECT, 'getTest', 'SELECT id FROM test WHERE id = :id', 'default', 'TestMap');

        $stmt->setStream(true);
        $stmt->addParam(new ParamIr('id', 1));
        $mapper->addStatement($stmt);

        $plan = $this->buildPlanner()->plan($mapper, $resultMap);
        $this->assertNull($plan);
    }

    public function testParamPropertyMapInOrderedParamsOrder(): void
    {
        $mapper = $this->makeMapper();
        $rm = new ResultMapIr('TestMap', 'App\\Test\\Entity', null, null, null, null, 'assigned', 'error', null, null, null);
        $rm->addField(new FieldMapIr('id', 'id', 'id'));
        $rm->addField(new FieldMapIr('id', 'tenantId', 'tenant_id'));
        $mapper->addResultMap($rm);

        // Statement has params in specific order: tenantId first, then id
        $stmt = new StatementIr(StatementIr::KIND_SELECT, 'getTest', 'SELECT * FROM test WHERE tenant_id = :tenantId AND id = :id', 'default', 'TestMap');

        $stmt->addParam(new ParamIr('tenantId', 1));
        $stmt->addParam(new ParamIr('id', 2));
        $mapper->addStatement($stmt);

        $plan = $this->buildPlanner()->plan($mapper, $rm);

        $this->assertNotNull($plan);
        // Must preserve orderedParams order: tenantId, id
        $this->assertSame('tenantId', $plan->paramPropertyMap[0]['paramName']);
        $this->assertSame('id', $plan->paramPropertyMap[1]['paramName']);
    }

    public function testFirstEligibleWins(): void
    {
        $mapper = $this->makeMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        // First: ineligible (dynamic)
        $stmt1 = new StatementIr(StatementIr::KIND_SELECT, 'getDynamic', 'SELECT id FROM test WHERE id = :id', 'default', 'TestMap');
        $stmt1->addParam(new ParamIr('id', 1));
        $stmt1->setSqlNodes([]);
        $mapper->addStatement($stmt1);

        // Second: eligible
        $stmt2 = new StatementIr(StatementIr::KIND_SELECT, 'getStatic', 'SELECT id FROM test WHERE id = :id', 'default', 'TestMap');
        $stmt2->addParam(new ParamIr('id', 1));
        $mapper->addStatement($stmt2);

        // Third: also eligible but should not be selected
        $stmt3 = new StatementIr(StatementIr::KIND_SELECT, 'getOther', 'SELECT id FROM test WHERE id = :id', 'default', 'TestMap');
        $stmt3->addParam(new ParamIr('id', 1));
        $mapper->addStatement($stmt3);

        $plan = $this->buildPlanner()->plan($mapper, $resultMap);

        $this->assertNotNull($plan);
        $this->assertSame('getStatic', $plan->statementId); // First eligible, not getOther
    }
}
