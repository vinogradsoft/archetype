<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\Planner\CurrentKeyPlan;
use Archetype\Codegen\Generator\Planner\BatchEmissionPath;
use Archetype\Codegen\Generator\Planner\BatchEmissionPlan;
use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;
use Archetype\Codegen\Generator\Planner\RelationMutationEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudCurrentKeyPlan;
use Archetype\Codegen\Generator\Planner\CrudCurrentKeySourceKind;
use Archetype\Codegen\Generator\Planner\CrudEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudEmissionPlan;
use Archetype\Codegen\Generator\Planner\CrudResolutionAvailability;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\CurrentKeyMode;
use Archetype\Codegen\Generator\Planner\EvictionStrategy;
use Archetype\Codegen\Generator\Planner\WriteGraphEmissionPath;
use Archetype\Codegen\Generator\Planner\WriteGraphEvictionPlan;
use Archetype\Codegen\Generator\Planner\WhereOldKeyPlan;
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

    // -------------------------------------------------------------------------
    // Original planner tests (eviction strategy)
    // -------------------------------------------------------------------------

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

    // -------------------------------------------------------------------------
    // CRUD emission path tests
    // -------------------------------------------------------------------------

    private function makeMinimalMapper(): MapperIr
    {
        return new MapperIr('App\\Test');
    }

    private function makeResultMap(
        string $id = 'TestMap',
        string $type = 'App\\Test\\Entity',
        ?string $updateId = null,
    ): ResultMapIr {
        $rm = new ResultMapIr($id, $type, null, null, null, null, 'assigned', 'error', null, $updateId, null);
        $rm->addField(new FieldMapIr('id', 'id', 'id'));
        return $rm;
    }

    private function makeStatement(string $kind, string $id, string $sql): StatementIr
    {
        return new StatementIr($kind, $id, $sql, 'default');
    }

    private function makeConfig(string $relationId = 'testRelation'): array
    {
        return [
            'relationId' => $relationId,
            'paramOrder' => ['user_id'],
            'paramColumns' => ['user_id' => 'user_id'],
            'ownerProperties' => ['user_id' => 'userId'],
        ];
    }

    private function availability(
        bool $current = false,
        bool $snapshot = false,
        bool $snapshotOld = false,
        bool $whereOld = false,
        bool $lookupOld = false,
    ): CrudResolutionAvailability {
        return new CrudResolutionAvailability($current, $snapshot, $snapshotOld, $whereOld, $lookupOld);
    }

    private function planCrudEmission(
        string $kind,
        CrudResolutionAvailability $availability,
        CrudSide $side = CrudSide::OWNER,
        ?string $sql = null,
        bool $dynamic = false,
        bool $withFieldsParam = false,
    ): CrudEmissionPlan {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $statementSql = $sql ?? match ($kind) {
            StatementIr::KIND_INSERT => 'INSERT INTO test (user_id) VALUES (:user_id)',
            StatementIr::KIND_UPDATE => 'UPDATE test SET name = :name WHERE id = :id',
            StatementIr::KIND_DELETE => 'DELETE FROM test WHERE id = :id',
        };

        $statement = $this->makeStatement($kind, 'testStmt', $statementSql);
        $statement->addParam(new ParamIr('user_id', 1));
        $statement->addParam(new ParamIr('id', 2));
        if ($withFieldsParam) {
            $statement->addParam(new ParamIr('fields', 3));
        }
        if ($dynamic) {
            $statement->setSqlNodes([]);
        }
        $mapper->addStatement($statement);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeConfig();

        return $planner->planCrudEmission(
            $mapper, $statement, $resultMap, $config, $availability, $side,
        );
    }

    // -- INSERT tests --

    public function testInsertCurrentResolved(): void
    {
        $plan = $this->planCrudEmission(StatementIr::KIND_INSERT, $this->availability(current: true));
        $this->assertSame(CrudEmissionPath::INSERT_CURRENT, $plan->path);
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
    }

    public function testInsertCurrentUnresolved(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('insert key recovery');
        $this->planCrudEmission(StatementIr::KIND_INSERT, $this->availability(current: false));
    }

    // -- UPDATE tests --

    public function testUpdateSnapshotDualFallbackWhere(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshot: true, snapshotOld: true, whereOld: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE, $plan->path);
    }

    public function testUpdateSnapshotDualFallbackLookup(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshot: true, snapshotOld: true, lookupOld: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, $plan->path);
    }

    public function testUpdateSnapshotDualFallbackGuarded(): void
    {
        // Dynamic statement with 'fields' param → GUARDED → fallback guarded
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshot: true, snapshotOld: true),
            dynamic: true,
            withFieldsParam: true,
        );
        $this->assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED, $plan->path);
        $this->assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        $this->assertNotNull($plan->guardFields);
    }

    public function testUpdateWhereDual(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, whereOld: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_WHERE_DUAL, $plan->path);
    }

    public function testUpdateLookupDual(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, lookupOld: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_LOOKUP_DUAL, $plan->path);
    }

    public function testUpdateGuardedCurrent(): void
    {
        // Static statement that doesn't mutate key → STABLE → guarded current
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_GUARDED_CURRENT, $plan->path);
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
    }

    public function testUpdateFail(): void
    {
        // Dynamic statement without 'fields' → UNAVAILABLE, no old-key recovery
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('update without deterministic current key');
        $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true),
            dynamic: true,
            withFieldsParam: false,
        );
    }

    // -- DELETE owner tests --

    public function testDeleteOwnerSnapshotDualFallbackWhere(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, snapshot: true, snapshotOld: true, whereOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE, $plan->path);
    }

    public function testDeleteOwnerSnapshotDualFallbackLookup(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, snapshot: true, snapshotOld: true, lookupOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, $plan->path);
    }

    public function testDeleteOwnerSnapshotDualFallbackCurrent(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, snapshot: true, snapshotOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT, $plan->path);
    }

    public function testDeleteOwnerWhereDual(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, whereOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_WHERE_DUAL, $plan->path);
    }

    public function testDeleteOwnerLookupDual(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, lookupOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_LOOKUP_DUAL, $plan->path);
    }

    public function testDeleteOwnerCurrentOnly(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_CURRENT_ONLY, $plan->path);
    }

    public function testDeleteOwnerWhereOnly(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(whereOld: true),
            CrudSide::OWNER,
        );
        $this->assertSame(CrudEmissionPath::DELETE_WHERE_ONLY, $plan->path);
    }

    public function testDeleteOwnerLookupOnly(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(lookupOld: true),
            CrudSide::OWNER,
        );
        $this->assertSame(CrudEmissionPath::DELETE_LOOKUP_ONLY, $plan->path);
    }

    // -- DELETE target tests (different fallback ordering) --

    public function testDeleteTargetLookupOnlyBeforeWhere(): void
    {
        // Target checks lookup before WHERE when both unavailable
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(lookupOld: true),
            CrudSide::TARGET,
        );
        $this->assertSame(CrudEmissionPath::DELETE_LOOKUP_ONLY, $plan->path);
    }

    public function testDeleteTargetWhereOnly(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(whereOld: true),
            CrudSide::TARGET,
        );
        $this->assertSame(CrudEmissionPath::DELETE_WHERE_ONLY, $plan->path);
    }

    public function testDeleteTargetFallbackOrderingLookupBeforeWhere(): void
    {
        // When both lookup and where are available (no current, no snapshot),
        // target prefers lookup; owner prefers where
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(lookupOld: true, whereOld: true),
            CrudSide::TARGET,
        );
        $this->assertSame(CrudEmissionPath::DELETE_LOOKUP_ONLY, $plan->path);

        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(lookupOld: true, whereOld: true),
            CrudSide::OWNER,
        );
        $this->assertSame(CrudEmissionPath::DELETE_WHERE_ONLY, $plan->path);
    }

    // -- CurrentKeyMode tests --

    public function testStaticUpdateNonMutatingProducesStable(): void
    {
        // Static UPDATE that doesn't mutate the collection key
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true),
            sql: 'UPDATE test SET name = :name WHERE id = :id',
        );
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
        $this->assertNull($plan->guardFields);
    }

    public function testDynamicUpdateWithFieldsProducesGuarded(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshot: true, snapshotOld: true),
            dynamic: true,
            withFieldsParam: true,
        );
        $this->assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        $this->assertNotEmpty($plan->guardFields);
    }

    public function testDynamicUpdateWithoutFieldsProducesUnavailable(): void
    {
        // Dynamic without 'fields' param and no old-key recovery → FAIL
        $this->expectException(\RuntimeException::class);
        $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true),
            dynamic: true,
            withFieldsParam: false,
        );
    }

    public function testDeleteAlwaysProducesStableKeyMode(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true),
        );
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
    }

    public function testInsertAlwaysProducesStableKeyMode(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_INSERT,
            $this->availability(current: true),
        );
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
    }

    // -------------------------------------------------------------------------
    // Write-graph emission path tests
    // -------------------------------------------------------------------------

    private function makeWriteGraphConfig(
        string $relationId = 'testRelation',
        CrudSide $side = CrudSide::OWNER,
    ): array {
        $config = [
            'relationId' => $relationId,
            'paramOrder' => ['user_id'],
            'paramColumns' => ['user_id' => 'user_id'],
        ];
        if ($side === CrudSide::OWNER) {
            $config['ownerProperties'] = ['user_id' => 'userId'];
        } else {
            $config['targetProperties'] = ['user_id' => 'userId'];
        }
        return $config;
    }

    private function planWriteGraphEmission(
        string $mutationKind,
        bool $snapshotAvailable = false,
        bool $whereOldResolved = false,
        bool $lookupOldResolved = false,
        CrudSide $side = CrudSide::OWNER,
        ?string $fieldsVar = null,
        bool $addDynamicUpdate = false,
        bool $withFieldsParam = false,
        bool $addStaticMutatingUpdate = false,
    ): WriteGraphEvictionPlan {
        $mapper = $this->makeMinimalMapper();
        $updateIds = [];

        if ($addDynamicUpdate) {
            $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateTest', 'UPDATE test SET name = :name WHERE id = :id');
            $stmt->addParam(new ParamIr('name', 1));
            $stmt->addParam(new ParamIr('id', 2));
            if ($withFieldsParam) {
                $stmt->addParam(new ParamIr('fields', 3));
            }
            $stmt->setSqlNodes([]);
            $mapper->addStatement($stmt);
            $updateIds[] = 'updateTest';
        }

        if ($addStaticMutatingUpdate) {
            $stmt = $this->makeStatement(
                StatementIr::KIND_UPDATE,
                'updateMutating',
                'UPDATE test SET user_id = :user_id WHERE id = :id',
            );
            $stmt->addParam(new ParamIr('user_id', 1));
            $stmt->addParam(new ParamIr('id', 2));
            $mapper->addStatement($stmt);
            $updateIds[] = 'updateMutating';
        }

        $resultMap = $this->makeResultMap(updateId: $updateIds !== [] ? implode(',', $updateIds) : null);
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeWriteGraphConfig(side: $side);

        return $planner->planWriteGraphEmission(
            $mapper, $resultMap, $config,
            $snapshotAvailable, $whereOldResolved, $lookupOldResolved,
            $side, $mutationKind, $fieldsVar,
        );
    }

    public function testWriteGraphNoSnapshotEvictCurrent(): void
    {
        $plan = $this->planWriteGraphEmission(StatementIr::KIND_UPDATE);
        $this->assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT, $plan->path);
    }

    public function testWriteGraphNoSnapshotDeleteLookupDual(): void
    {
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_DELETE,
            snapshotAvailable: false,
            lookupOldResolved: true,
            side: CrudSide::TARGET,
        );
        $this->assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_DELETE_LOOKUP_DUAL, $plan->path);
    }

    public function testWriteGraphNoSnapshotDeleteOwnerNotDual(): void
    {
        // Owner side DELETE with lookup does NOT get the dual path
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_DELETE,
            snapshotAvailable: false,
            lookupOldResolved: true,
            side: CrudSide::OWNER,
        );
        $this->assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT, $plan->path);
    }

    public function testWriteGraphSnapshotMissWhereDual(): void
    {
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_UPDATE,
            snapshotAvailable: true,
            whereOldResolved: true,
        );
        $this->assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL, $plan->path);
    }

    public function testWriteGraphSnapshotMissLookupDual(): void
    {
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_UPDATE,
            snapshotAvailable: true,
            lookupOldResolved: true,
        );
        $this->assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL, $plan->path);
    }

    public function testWriteGraphSnapshotMissWherePrecedesLookup(): void
    {
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_UPDATE,
            snapshotAvailable: true,
            whereOldResolved: true,
            lookupOldResolved: true,
        );
        $this->assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL, $plan->path);
    }

    public function testWriteGraphSnapshotMissGuarded(): void
    {
        // No WHERE/lookup, key is stable (non-mutating static update)
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateTest', 'UPDATE test SET name = :name WHERE id = :id');
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('id', 2));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeWriteGraphConfig();

        $plan = $planner->planWriteGraphEmission(
            $mapper, $resultMap, $config,
            true, false, false,
            CrudSide::OWNER, StatementIr::KIND_UPDATE, null,
        );
        $this->assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED, $plan->path);
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
    }

    public function testWriteGraphSnapshotMissGuardedDynamic(): void
    {
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_UPDATE,
            snapshotAvailable: true,
            fieldsVar: '$fields',
            addDynamicUpdate: true,
            withFieldsParam: true,
        );
        $this->assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED, $plan->path);
        $this->assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        $this->assertNotEmpty($plan->guardFields);
    }

    public function testWriteGraphSnapshotFailNoRecovery(): void
    {
        // Snapshot available, no WHERE/lookup, key unstable (static mutating update)
        $this->expectException(\RuntimeException::class);
        $this->planWriteGraphEmission(
            StatementIr::KIND_UPDATE,
            snapshotAvailable: true,
            addStaticMutatingUpdate: true,
        );
    }

    public function testWriteGraphKeyModeStableForNonMutating(): void
    {
        // Static UPDATE that doesn't mutate the key → STABLE
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateTest', 'UPDATE test SET name = :name WHERE id = :id');
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('id', 2));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeWriteGraphConfig();

        $plan = $planner->planWriteGraphEmission(
            $mapper, $resultMap, $config,
            false, false, false,
            CrudSide::OWNER, StatementIr::KIND_UPDATE, null,
        );
        $this->assertSame(CurrentKeyMode::STABLE, $plan->currentKeyMode);
    }

    public function testWriteGraphKeyModeUnavailableForEmptyUpdateIds(): void
    {
        // No update statements → UNAVAILABLE (matches renderer parity)
        $plan = $this->planWriteGraphEmission(StatementIr::KIND_INSERT);
        $this->assertSame(CurrentKeyMode::UNAVAILABLE, $plan->currentKeyMode);
    }

    public function testWriteGraphKeyModeUnavailableForStaticMutation(): void
    {
        // Static UPDATE that mutates the key → UNAVAILABLE (fail-fast)
        $plan = $this->planWriteGraphEmission(
            StatementIr::KIND_UPDATE,
            addStaticMutatingUpdate: true,
        );
        $this->assertSame(CurrentKeyMode::UNAVAILABLE, $plan->currentKeyMode);
    }

    // -------------------------------------------------------------------------
    // Write-graph WHERE old-key recovery tests
    // -------------------------------------------------------------------------

    public function testWhereOldRecoveryWithSingleDeterministicToken(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'updateTest',
            'UPDATE test SET name = :name WHERE user_id = :oldUserId',
        );
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('oldUserId', 2));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphWhereOldRecovery(
            $mapper, $resultMap,
            ['user_id'],
            ['user_id' => 'user_id'],
            ['user_id' => 'userId'],
        );

        $this->assertNotNull($plan);
        $this->assertArrayHasKey('user_id', $plan->paramTokens);
        $this->assertNotEmpty($plan->paramTokens['user_id']);
        $this->assertSame('oldUserId', $plan->paramTokens['user_id'][0]['token']);
        $this->assertSame('updateTest', $plan->paramTokens['user_id'][0]['statementId']);
    }

    public function testWhereOldRecoveryCurrentPropertyTokenExcluded(): void
    {
        // WHERE clause contains token matching the current property → must be filtered out
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'updateTest',
            'UPDATE test SET name = :name WHERE user_id = :userId',
        );
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('userId', 2));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphWhereOldRecovery(
            $mapper, $resultMap,
            ['user_id'],
            ['user_id' => 'user_id'],
            ['user_id' => 'userId'],
        );

        // 'userId' is the current-property token → filtered out, no usable tokens left
        $this->assertNull($plan);
    }

    public function testWhereOldRecoveryNoTokensReturnsNull(): void
    {
        // UPDATE without WHERE clause → no tokens
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'updateTest',
            'UPDATE test SET name = :name',
        );
        $stmt->addParam(new ParamIr('name', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphWhereOldRecovery(
            $mapper, $resultMap,
            ['user_id'],
            ['user_id' => 'user_id'],
            ['user_id' => 'userId'],
        );

        $this->assertNull($plan);
    }

    public function testWhereOldRecoveryEmptyUpdateIdsReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap(); // no updateId
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphWhereOldRecovery(
            $mapper, $resultMap,
            ['user_id'],
            ['user_id' => 'user_id'],
            ['user_id' => 'userId'],
        );

        $this->assertNull($plan);
    }

    public function testWhereOldRecoveryPreservesDiscoveryOrder(): void
    {
        // Two update statements, tokens found in traversal order
        $mapper = $this->makeMinimalMapper();
        $stmt1 = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'update1',
            'UPDATE test SET name = :name WHERE user_id = :oldId1',
        );
        $stmt1->addParam(new ParamIr('name', 1));
        $stmt1->addParam(new ParamIr('oldId1', 2));
        $mapper->addStatement($stmt1);

        $stmt2 = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'update2',
            'UPDATE test SET title = :title WHERE user_id = :oldId2',
        );
        $stmt2->addParam(new ParamIr('title', 1));
        $stmt2->addParam(new ParamIr('oldId2', 2));
        $mapper->addStatement($stmt2);

        $resultMap = $this->makeResultMap(updateId: 'update1,update2');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphWhereOldRecovery(
            $mapper, $resultMap,
            ['user_id'],
            ['user_id' => 'user_id'],
            ['user_id' => 'userId'],
        );

        $this->assertNotNull($plan);
        $tuples = $plan->paramTokens['user_id'];
        $this->assertCount(2, $tuples);
        // Order preserved: update1 first, update2 second
        $this->assertSame('update1', $tuples[0]['statementId']);
        $this->assertSame('oldId1', $tuples[0]['token']);
        $this->assertSame('update2', $tuples[1]['statementId']);
        $this->assertSame('oldId2', $tuples[1]['token']);
    }

    // -------------------------------------------------------------------------
    // Write-graph lookup old-key recovery tests
    // -------------------------------------------------------------------------

    public function testLookupOldRecoveryWithValidConfig(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphLookupOldRecovery(
            $mapper, $resultMap,
            ['post_id'],
            ['post_id' => 'post_id'],
            ['post_id' => 'postId'],
            ['statementId' => 'lookupOldPost', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'id']],
        );

        $this->assertNotNull($plan);
        $this->assertSame('lookupOldPost', $plan->statementId);
        $this->assertCount(1, $plan->lookupArgs);
        $this->assertSame('id', $plan->lookupArgs[0]['paramName']);
        $this->assertSame('id', $plan->lookupArgs[0]['property']);
        $this->assertArrayHasKey('post_id', $plan->rowCandidates);
        $this->assertNotEmpty($plan->rowCandidates['post_id']);
        $this->assertSame('post_id', $plan->rowCandidates['post_id'][0]);
    }

    public function testLookupOldRecoveryNullConfigReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphLookupOldRecovery(
            $mapper, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            null,
        );

        $this->assertNull($plan);
    }

    public function testLookupOldRecoveryInvalidStatementIdReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphLookupOldRecovery(
            $mapper, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            ['statementId' => '', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'id']],
        );

        $this->assertNull($plan);
    }

    public function testLookupOldRecoveryIdColumnMismatchReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        // lookup paramColumn 'nonexistent' doesn't match any id column in resultMap
        $plan = $planner->planWriteGraphLookupOldRecovery(
            $mapper, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            ['statementId' => 'lookupOldPost', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'nonexistent']],
        );

        $this->assertNull($plan);
    }

    public function testLookupOldRecoveryRowCandidatesPreserveOrder(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planWriteGraphLookupOldRecovery(
            $mapper, $resultMap,
            ['post_id'],
            ['post_id' => 'post_id'],
            ['post_id' => 'postId'],
            ['statementId' => 'lookupOldPost', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'id']],
        );

        $this->assertNotNull($plan);
        $candidates = $plan->rowCandidates['post_id'];
        // First candidate is always the direct column name
        $this->assertSame('post_id', $candidates[0]);
    }

    // -------------------------------------------------------------------------
    // Batch emission path tests
    // -------------------------------------------------------------------------

    private function planBatch(
        string $mutationType,
        bool $currentResolved = false,
        bool $lookupResolved = false,
        bool $staticMutatesKey = false,
        bool $dynamic = false,
    ): BatchEmissionPlan {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $sql = $staticMutatesKey
            ? 'UPDATE test SET user_id = :user_id WHERE id = :id'
            : 'UPDATE test SET name = :name WHERE id = :id';
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'batchStmt', $sql);
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('id', 2));
        if ($staticMutatesKey) {
            $stmt->addParam(new ParamIr('user_id', 3));
        }
        if ($dynamic) {
            $stmt->setSqlNodes([]);
        }
        $mapper->addStatement($stmt);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeWriteGraphConfig();
        $config['mutationType'] = $mutationType;

        return $planner->planBatchEmission(
            $mapper, $stmt, $resultMap, $config,
            $currentResolved, $lookupResolved, $mutationType,
        );
    }

    public function testBatchInsertCurrentPath(): void
    {
        $plan = $this->planBatch('insert_batch', currentResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_CURRENT, $plan->path);
    }

    public function testBatchDeleteCurrentPath(): void
    {
        $plan = $this->planBatch('delete_batch', currentResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_CURRENT, $plan->path);
    }

    public function testBatchDeleteLookupFallback(): void
    {
        $plan = $this->planBatch('delete_batch', lookupResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_LOOKUP, $plan->path);
    }

    public function testBatchNonUpdateCurrentPrecedesLookup(): void
    {
        $plan = $this->planBatch('delete_batch', currentResolved: true, lookupResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_CURRENT, $plan->path);
    }

    public function testBatchUpdateDualPath(): void
    {
        $plan = $this->planBatch('update_batch', currentResolved: true, lookupResolved: true);
        $this->assertSame(BatchEmissionPath::UPDATE_DUAL, $plan->path);
    }

    public function testBatchUpdateStableCurrentPath(): void
    {
        // Static non-mutating → key stable → current-only OK
        $plan = $this->planBatch('update_batch', currentResolved: true);
        $this->assertSame(BatchEmissionPath::UPDATE_STABLE_CURRENT, $plan->path);
    }

    public function testBatchUpdateStableLookupPath(): void
    {
        // Static non-mutating → key stable → lookup-only OK
        $plan = $this->planBatch('update_batch', lookupResolved: true);
        $this->assertSame(BatchEmissionPath::UPDATE_STABLE_LOOKUP, $plan->path);
    }

    public function testBatchUpdateUnstableNoLookupFails(): void
    {
        // Dynamic → key unstable, only current → cannot prove deterministic
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot prove deterministic');
        $this->planBatch('update_batch', currentResolved: true, dynamic: true);
    }

    public function testBatchNoRecoveryFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing deterministic key recovery');
        $this->planBatch('insert_batch');
    }

    public function testBatchUpdateStaticMutatingNoLookupFails(): void
    {
        // Static mutating key → unstable, only current → fail
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot prove deterministic');
        $this->planBatch('update_batch', currentResolved: true, staticMutatesKey: true);
    }

    // -------------------------------------------------------------------------
    // Batch current-key discovery tests
    // -------------------------------------------------------------------------

    public function testBatchCurrentKeyValidProperties(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCurrentKey(
            $mapper, $resultMap, ['user_id'], ['user_id' => 'userId'],
        );

        $this->assertNotNull($plan);
        $this->assertSame(['user_id' => 'userId'], $plan->paramProperties);
    }

    public function testBatchCurrentKeyMissingPropertyReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCurrentKey(
            $mapper, $resultMap, ['user_id'], ['other_param' => 'otherProp'],
        );

        $this->assertNull($plan);
    }

    public function testBatchCurrentKeyNullPropertiesReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCurrentKey($mapper, $resultMap, ['user_id'], null);

        $this->assertNull($plan);
    }

    // -------------------------------------------------------------------------
    // Batch lookup old-key discovery tests
    // -------------------------------------------------------------------------

    public function testBatchLookupValidConfig(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateBatch', 'UPDATE test SET name = :name WHERE id = :id');
        $mapper->addStatement($stmt);
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planLookupOldRecovery(
            $mapper, $stmt, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            ['statementId' => 'lookupOldPost', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'id']],
        );

        $this->assertNotNull($plan);
        $this->assertSame('lookupOldPost', $plan->statementId);
        $this->assertCount(1, $plan->lookupArgs);
        $this->assertSame('id', $plan->lookupArgs[0]['paramName']);
        $this->assertSame('id', $plan->lookupArgs[0]['property']);
        $this->assertArrayHasKey('post_id', $plan->rowCandidates);
        $this->assertSame('post_id', $plan->rowCandidates['post_id'][0]);
    }

    public function testBatchLookupNullConfigReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateBatch', 'UPDATE test SET name = :name');
        $mapper->addStatement($stmt);
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planLookupOldRecovery(
            $mapper, $stmt, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            null,
        );

        $this->assertNull($plan);
    }

    public function testBatchLookupIdColumnMismatchReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateBatch', 'UPDATE test SET name = :name');
        $mapper->addStatement($stmt);
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planLookupOldRecovery(
            $mapper, $stmt, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            ['statementId' => 'lookupOldPost', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'nonexistent']],
        );

        $this->assertNull($plan);
    }

    public function testBatchLookupRowCandidatesPreserveOrder(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $stmt = $this->makeStatement(StatementIr::KIND_UPDATE, 'updateBatch', 'UPDATE test SET name = :name');
        $mapper->addStatement($stmt);
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planLookupOldRecovery(
            $mapper, $stmt, $resultMap,
            ['post_id'], ['post_id' => 'post_id'], ['post_id' => 'postId'],
            ['statementId' => 'lookupOldPost', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'id']],
        );

        $this->assertNotNull($plan);
        $candidates = $plan->rowCandidates['post_id'];
        $this->assertSame('post_id', $candidates[0]);
    }

    // -------------------------------------------------------------------------
    // Non-batch relation mutation emission path tests
    // -------------------------------------------------------------------------

    public function testRelationMutationOwnerCurrentPath(): void
    {
        $planner = $this->buildPlanner($this->makeMinimalMapper());
        $path = $planner->planRelationMutationEmission(true, false, false, 'insert', 'rel1');
        $this->assertSame(RelationMutationEmissionPath::OWNER_CURRENT, $path);
    }

    public function testRelationMutationOwnerCurrentPrecedesTarget(): void
    {
        $planner = $this->buildPlanner($this->makeMinimalMapper());
        $path = $planner->planRelationMutationEmission(true, true, true, 'insert', 'rel1');
        $this->assertSame(RelationMutationEmissionPath::OWNER_CURRENT, $path);
    }

    public function testRelationMutationTargetCurrentFallback(): void
    {
        $planner = $this->buildPlanner($this->makeMinimalMapper());
        $path = $planner->planRelationMutationEmission(false, true, false, 'insert', 'rel1');
        $this->assertSame(RelationMutationEmissionPath::TARGET_CURRENT, $path);
    }

    public function testRelationMutationTargetLookupFallback(): void
    {
        $planner = $this->buildPlanner($this->makeMinimalMapper());
        $path = $planner->planRelationMutationEmission(false, false, true, 'delete', 'rel1');
        $this->assertSame(RelationMutationEmissionPath::TARGET_LOOKUP, $path);
    }

    public function testRelationMutationNoRecoveryFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key recovery');
        $planner = $this->buildPlanner($this->makeMinimalMapper());
        $planner->planRelationMutationEmission(false, false, false, 'insert', 'rel1');
    }

    // -------------------------------------------------------------------------
    // CRUD WHERE old-key discovery tests
    // -------------------------------------------------------------------------

    public function testCrudWhereOldRecoveryWithToken(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'updateTest',
            'UPDATE test SET name = :name WHERE user_id = :oldUserId',
        );
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('oldUserId', 2));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudWhereOldRecovery(
            $mapper, $stmt, $resultMap,
            ['user_id'], ['user_id' => 'user_id'], ['user_id' => 'userId'],
        );

        $this->assertNotNull($plan);
        $this->assertArrayHasKey('user_id', $plan->paramTokens);
        $this->assertSame('oldUserId', $plan->paramTokens['user_id'][0]['token']);
    }

    public function testCrudWhereOldRecoveryCurrentPropertyExcluded(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'updateTest',
            'UPDATE test SET name = :name WHERE user_id = :userId',
        );
        $stmt->addParam(new ParamIr('name', 1));
        $stmt->addParam(new ParamIr('userId', 2));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudWhereOldRecovery(
            $mapper, $stmt, $resultMap,
            ['user_id'], ['user_id' => 'user_id'], ['user_id' => 'userId'],
        );

        $this->assertNull($plan);
    }

    public function testCrudWhereOldRecoveryNoWhereClause(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE,
            'updateTest',
            'UPDATE test SET name = :name',
        );
        $stmt->addParam(new ParamIr('name', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudWhereOldRecovery(
            $mapper, $stmt, $resultMap,
            ['user_id'], ['user_id' => 'user_id'], ['user_id' => 'userId'],
        );

        $this->assertNull($plan);
    }

    // -------------------------------------------------------------------------
    // CRUD current-key discovery tests
    // -------------------------------------------------------------------------

    public function testCrudOwnerCurrentKeyScalarParam(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (user_id) VALUES (:user_id)');
        $stmt->addParam(new ParamIr('user_id', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudOwnerCurrentKey(
            $mapper, $stmt, $resultMap, ['user_id'], ['user_id' => 'userId'],
        );

        $this->assertNotNull($plan);
        $this->assertCount(1, $plan->paramSources);
        $this->assertSame(CrudCurrentKeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
        $this->assertSame('user_id', $plan->paramSources[0]['sourceParam']);
        $this->assertNull($plan->paramSources[0]['property']);
    }

    public function testCrudOwnerCurrentKeyMissingPropertyReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (user_id) VALUES (:user_id)');
        $stmt->addParam(new ParamIr('user_id', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudOwnerCurrentKey(
            $mapper, $stmt, $resultMap, ['user_id'], ['missing_param' => 'userId'],
        );

        $this->assertNull($plan);
    }

    public function testCrudTargetCurrentKeyScalarColumnFallback(): void
    {
        // No property, but column is in statement params
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (post_id) VALUES (:post_id)');
        $stmt->addParam(new ParamIr('post_id', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudTargetCurrentKey(
            $mapper, $stmt, $resultMap,
            ['post_id'], null, ['post_id' => 'post_id'],
        );

        $this->assertNotNull($plan);
        $this->assertSame(CrudCurrentKeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
    }

    public function testCrudTargetCurrentKeyMissingColumnReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (x) VALUES (:x)');
        $stmt->addParam(new ParamIr('x', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudTargetCurrentKey(
            $mapper, $stmt, $resultMap,
            ['post_id'], null, [],  // empty paramColumns
        );

        $this->assertNull($plan);
    }

    public function testCrudTargetCurrentKeyPropertyPrecedesColumn(): void
    {
        // When property is set AND matches a scalar param, it should be chosen
        // over column-based fallback
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (post_id) VALUES (:postId)');
        $stmt->addParam(new ParamIr('postId', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudTargetCurrentKey(
            $mapper, $stmt, $resultMap,
            ['post_id'], ['post_id' => 'postId'], ['post_id' => 'post_id'],
        );

        $this->assertNotNull($plan);
        // paramName 'post_id' is not in statement params, but 'postId' (property) IS
        $this->assertSame(CrudCurrentKeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
        $this->assertSame('postId', $plan->paramSources[0]['sourceParam']);
    }
}
