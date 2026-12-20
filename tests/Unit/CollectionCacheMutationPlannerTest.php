<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Planning\BatchEmissionPath;
use Archetype\Codegen\Planning\BatchEmissionPlan;
use Archetype\Codegen\Planning\CollectionCacheMutationPlanner;
use Archetype\Codegen\Planning\CollectionCachePlan;
use Archetype\Codegen\Planning\CollectionKeyResolver;
use Archetype\Codegen\Planning\CrudEmissionPath;
use Archetype\Codegen\Planning\CrudEmissionPlan;
use Archetype\Codegen\Planning\CrudResolutionAvailability;
use Archetype\Codegen\Planning\CrudSide;
use Archetype\Codegen\Planning\CurrentKeyMode;
use Archetype\Codegen\Planning\KeySourceKind;
use Archetype\Codegen\Linking\ParameterReferences;
use Archetype\Codegen\Planning\ParameterBindingPlanner;
use Archetype\Codegen\Planning\RelationMutationEmissionPath;
use Archetype\Codegen\Planning\SqlParameterNames;
use Archetype\Codegen\Planning\StatementKeyPlanner;
use Archetype\Codegen\Planning\WriteGraphEmissionPath;
use Archetype\Codegen\Planning\WriteGraphEvictionPlan;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

final class CollectionCacheMutationPlannerTest extends TestCase
{
    private function buildPlanner(?MapperIr $mapper = null): CollectionCacheMutationPlanner
    {
        $plans = [];
        foreach ($mapper?->getStatements() ?? [] as $statement) {
            $references = [];
            // These unit fixtures construct statements from SQL directly, without the XML parser.
            $signature = $statement->getMethodSignature();
            foreach (SqlParameterNames::paths($statement->getSql(), SqlDialect::PgSql) as $path => $_) {
                if ($signature === null || isset($signature->parameters[explode('.', $path)[0]])) {
                    $references[$path] = array_pad(explode('.', $path, 2), 2, null);
                }
            }
            $plans[$statement->getId()] = (new ParameterBindingPlanner($mapper))->plan(
                $statement, new ParameterReferences($references, []),
            );
        }
        return new CollectionCacheMutationPlanner(new CollectionKeyResolver($plans));
    }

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

    private function maskedKeyUpdate(StatementIr $statement): void
    {
        $statement->setSqlNodes([
            new SqlTextNode('UPDATE items ', []),
            new SqlSetNode([new SqlIfNode(
                SqlExpression::path(0, 'fields.user_id'),
                [new SqlTextNode('user_id = :user_id,', ['user_id'])],
            )]),
            new SqlTextNode(' WHERE id = :id', ['id']),
        ]);
    }

    private function makeConfig(string $relationId = 'testRelation'): array
    {
        return [
            'relationId' => $relationId,
            'paramOrder' => ['user_id'],
            'paramColumns' => ['user_id' => 'user_id'],
            'ownerProperties' => ['user_id' => 'userId'],
            'targetProperties' => ['user_id' => 'authorId'],
        ];
    }

    private function availability(
        bool $current = false,
        bool $snapshotOld = false,
        bool $whereOld = false,
        bool $lookupOld = false,
    ): CrudResolutionAvailability {
        return new CrudResolutionAvailability($current, $snapshotOld, $whereOld, $lookupOld);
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
            $this->maskedKeyUpdate($statement);
        }
        $mapper->addStatement($statement);

        $planner = $this->buildPlanner();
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
            $this->availability(current: true, snapshotOld: true, whereOld: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE, $plan->path);
    }

    public function testUpdateSnapshotDualFallbackLookup(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshotOld: true, lookupOld: true),
        );
        $this->assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, $plan->path);
    }

    public function testUpdateSnapshotDualFallbackGuarded(): void
    {
        // Dynamic statement with 'fields' param → GUARDED → fallback guarded
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshotOld: true),
            dynamic: true,
            withFieldsParam: true,
        );
        $this->assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED, $plan->path);
        $this->assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        $this->assertNotEmpty($plan->maskFields);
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

    public function testUpdateWithoutCurrentKeyRequiresACurrentSource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('update without deterministic current key');
        $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: false, whereOld: true),
        );
    }

    public function testUpdateWithoutOldKeyOrGuardRequiresAnOldSource(): void
    {
        // Dynamic statement without 'fields' → UNAVAILABLE, no old-key recovery
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('update without deterministic old-key source');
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
            $this->availability(current: true, snapshotOld: true, whereOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE, $plan->path);
    }

    public function testDeleteOwnerSnapshotDualFallbackLookup(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, snapshotOld: true, lookupOld: true),
        );
        $this->assertSame(CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, $plan->path);
    }

    public function testDeleteOwnerSnapshotDualFallbackCurrent(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, snapshotOld: true),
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
        $this->assertSame([], $plan->maskFields);
    }

    public function testDynamicUpdateWithFieldsProducesGuarded(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshotOld: true),
            dynamic: true,
            withFieldsParam: true,
        );
        $this->assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        $this->assertSame(['user_id' => ['user_id', 'userId']], $plan->maskFields);
    }

    public function testTargetUpdateGuardUsesOnlyTheTargetPropertyFromTheSharedRelation(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshotOld: true),
            CrudSide::TARGET,
            dynamic: true,
            withFieldsParam: true,
        );
        self::assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        self::assertSame(['user_id' => ['user_id', 'authorId']], $plan->maskFields);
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

    private function graphCache(ResultMapIr $map, ?CrudSide $side, bool $lookup, bool $composite = false): CollectionCachePlan
    {
        $config = $this->makeConfig();
        if ($composite) {
            array_unshift($config['paramOrder'], 'tenant');
            $config['paramColumns']['tenant'] = 'tenant_id';
            $config['ownerProperties']['tenant'] = $config['targetProperties']['tenant'] = 'tenantId';
        }
        $config['ownerLookup'] = $config['targetLookup'] = $lookup ? [
            'statementId' => 'findById', 'paramOrder' => ['id'], 'paramColumns' => ['id' => 'id'],
        ] : null;
        $ids = [ltrim($map->getType(), '\\') => ['testRelation']];
        return new CollectionCachePlan(
            ['testRelation' => $config],
            $side === CrudSide::TARGET ? [] : $ids,
            $side === CrudSide::OWNER ? [] : $ids,
            [], [], [],
        );
    }

    public static function graphSides(): iterable
    {
        yield 'owner' => [CrudSide::OWNER, 'userId'];
        yield 'target' => [CrudSide::TARGET, 'authorId'];
    }

    /** @dataProvider graphSides */
    public function testGraphWithoutSnapshotOnlyLooksUpDeletedTargets(CrudSide $side, string $property): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = $this->makeResultMap();
        $planner = $this->buildPlanner();
        $cache = $this->graphCache($map, $side, true);

        foreach ([StatementIr::KIND_INSERT, StatementIr::KIND_UPDATE] as $kind) {
            self::assertSame([], $planner->planWriteGraphEmission($mapper, $map, $cache, $kind));
        }

        [$delete] = $planner->planWriteGraphEmission($mapper, $map, $cache, StatementIr::KIND_DELETE);
        self::assertSame($property, $delete->currentProperties['user_id']);
        if ($side === CrudSide::TARGET) {
            self::assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_DELETE_LOOKUP_DUAL, $delete->path);
            self::assertSame('findById', $delete->lookup->statementId);
        } else {
            self::assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT, $delete->path);
            self::assertNull($delete->lookup);
        }
    }

    public function testSelfRelationPlansOwnerAndTargetSeparatelyInParameterOrder(): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = $this->makeResultMap(type: '\App\Test\Entity');
        $cache = $this->graphCache($map, null, false, composite: true);
        $plans = $this->buildPlanner($mapper)->planWriteGraphEmission($mapper, $map, $cache, StatementIr::KIND_DELETE);

        self::assertSame([CrudSide::OWNER, CrudSide::TARGET], array_column($plans, 'side'));
        self::assertSame(['tenant', 'user_id'], array_keys($plans[0]->currentProperties));
        self::assertSame(['tenantId', 'userId'], array_values($plans[0]->currentProperties));
        self::assertSame(['tenantId', 'authorId'], array_values($plans[1]->currentProperties));
        self::assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT, $plans[1]->path);
    }

    /** @dataProvider graphSides */
    public function testGraphRequiresIdentityToReadTheSnapshot(CrudSide $side): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = new ResultMapIr('Test', 'App\Test\Entity', updateId: 'write');
        $cache = $this->graphCache($map, $side, false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection {$side->value} type '{$map->getType()}' requires deterministic write-graph key eviction context."
        );
        $this->buildPlanner($mapper)->planWriteGraphEmission($mapper, $map, $cache, StatementIr::KIND_UPDATE);
    }

    public function testGraphInsertOnlyRevisitsTheSideThatReceivesTheGeneratedKey(): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = new ResultMapIr('Test', 'App\Test\Entity', idStrategy: ResultMapIr::ID_STRATEGY_GENERATED, insertId: 'add');
        $map->addField(new FieldMapIr('id', 'userId', 'user_id'));
        $mapper->addStatement($this->makeStatement(StatementIr::KIND_INSERT, 'add', 'INSERT INTO users DEFAULT VALUES'));
        $cache = $this->graphCache($map, null, false);
        $plans = $this->buildPlanner($mapper)->planWriteGraphEmission($mapper, $map, $cache, StatementIr::KIND_INSERT);
        self::assertCount(1, $plans);
        self::assertSame(CrudSide::OWNER, $plans[0]->side);
        self::assertSame(WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT, $plans[0]->path);
    }

    /** @dataProvider graphSides */
    public function testGraphResolvesWriteMapAliasesBeforeComparingOldKeys(CrudSide $side, string $property): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = $this->makeResultMap(updateId: 'write');
        $write = new WriteMapIr('item', $map->getType(), null);
        $write->addField(new WriteFieldIr($property, 'current_id', WriteFieldIr::WRITE_BOTH));
        $write->addField(new WriteFieldIr('oldId', 'old_id', WriteFieldIr::WRITE_NEVER));
        $mapper->addWriteMap($write);
        $statement = $this->makeStatement(
            StatementIr::KIND_UPDATE, 'write',
            'UPDATE items SET user_id = :entity.current_id '
            . 'WHERE user_id = :entity.current_id OR user_id = :entity.old_id OR user_id = :entity.oldId',
        );
        $statement->setMethodSignature(new MethodSignatureIr(
            ['entity' => new SignatureTypeIr($map->getType(), false, false)],
            new SignatureTypeIr('int', false, true),
            'object $entity',
        ));
        $statement->setWriteMapId('item');
        $statement->setWriteParam('entity');
        $mapper->addStatement($statement);
        $cache = $this->graphCache($map, $side, true);
        [$plan] = $this->buildPlanner($mapper)->planWriteGraphEmission($mapper, $map, $cache, StatementIr::KIND_UPDATE);
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL, $plan->path);
        self::assertSame(['user_id' => 'oldId'], $plan->whereProperties);
    }

    /** @param list<string> $queries */
    private function graphUpdate(
        CrudSide $side,
        array $queries,
        bool $lookup = false,
        bool $composite = false,
        bool $dynamic = false,
        bool $fields = true,
    ): WriteGraphEvictionPlan {
        $mapper = $this->makeMinimalMapper();
        $ids = [];
        foreach ($queries as $index => $sql) {
            $id = 'update' . $index;
            $ids[] = $id;
            $statement = $this->makeStatement(StatementIr::KIND_UPDATE, $id, $sql);
            $parameters = ['entity' => new SignatureTypeIr('App\Test\Entity', false, false)];
            if ($dynamic) {
                $this->maskedKeyUpdate($statement);
                if ($fields) {
                    $parameters['fields'] = new SignatureTypeIr('array', false, true);
                }
            }
            $statement->setMethodSignature(new MethodSignatureIr($parameters, new SignatureTypeIr('int', false, true), ''));
            $mapper->addStatement($statement);
        }

        $map = $this->makeResultMap(updateId: implode(',', $ids));
        $mapper->addResultMap($map);
        $cache = $this->graphCache($map, $side, $lookup, $composite);
        return $this->buildPlanner($mapper)->planWriteGraphEmission($mapper, $map, $cache, StatementIr::KIND_UPDATE)[0];
    }

    /** @dataProvider graphSides */
    public function testGraphPrefersCompleteWhereKeyToLookup(CrudSide $side, string $property): void
    {
        $plan = $this->graphUpdate($side, [
            "UPDATE items SET user_id = :entity.{$property} WHERE user_id = :entity.oldId",
            'UPDATE extra SET name = :entity.name WHERE user_id = :entity.oldId AND tenant_id = :entity.oldTenant',
        ], lookup: true, composite: true);
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL, $plan->path);
        self::assertSame(['tenant' => 'oldTenant', 'user_id' => 'oldId'], $plan->whereProperties);
        self::assertNull($plan->lookup);
    }

    /** @dataProvider graphSides */
    public function testGraphUsesLookupForAmbiguousIncompleteOrCurrentWhereKey(CrudSide $side, string $property): void
    {
        foreach ([
            ['UPDATE items SET name = :entity.name WHERE user_id = :entity.oldId'],
            ["UPDATE items SET name = :entity.name WHERE user_id = :entity.{$property} AND tenant_id = :entity.oldTenant"],
            ['UPDATE items SET name = :entity.name WHERE user_id = :other.userId AND tenant_id = :entity.oldTenant'],
            ["UPDATE items SET user_id = :entity.{$property} WHERE (user_id = :entity.{$property} OR user_id = :entity.oldId) AND tenant_id = :entity.oldTenant"],
            [
                'UPDATE items SET name = :entity.name WHERE user_id = :entity.oldId AND tenant_id = :entity.oldTenant',
                'UPDATE extra SET name = :entity.name WHERE user_id = :entity.otherId',
            ],
        ] as $sql) {
            $plan = $this->graphUpdate($side, $sql, lookup: true, composite: true);
            self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL, $plan->path);
            self::assertSame('findById', $plan->lookup->statementId);
            self::assertSame(['tenant', 'user_id'], array_keys($plan->lookup->rowCandidates));
            self::assertSame([], $plan->whereProperties);
        }
    }

    /** @dataProvider graphSides */
    public function testGraphNeedsAFieldGuardOnlyForDynamicUpdates(CrudSide $side, string $property): void
    {
        $queries = ['UPDATE items SET name = :entity.name WHERE id = :entity.id'];
        $stable = $this->graphUpdate($side, $queries);
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED, $stable->path);
        self::assertSame([], $stable->maskFields);

        $guarded = $this->graphUpdate($side, $queries, composite: true, dynamic: true);
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED, $guarded->path);
        self::assertSame([
            'tenant' => ['tenant', 'tenant_id', 'tenantId'],
            'user_id' => ['user_id', $property],
        ], $guarded->maskFields);
    }

    /** @dataProvider graphSides */
    public function testGraphRejectsUnrecoverableKeyChangesDuringPlanning(CrudSide $side, string $property): void
    {
        foreach ([true, false] as $dynamic) {
            try {
                $this->graphUpdate($side, [
                    "UPDATE items SET user_id = :entity.{$property} WHERE user_id = :entity.{$property}",
                ], dynamic: $dynamic, fields: false);
                self::fail('An update without a deterministic old key was accepted.');
            } catch (\RuntimeException $error) {
                self::assertSame(
                    "Cached collection relation 'testRelation' requires deterministic collection-key invalidation for {$side->value} write-graph update without deterministic old-key source.",
                    $error->getMessage(),
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // Write-graph lookup old-key recovery tests
    // -------------------------------------------------------------------------

    public function testLookupOldRecoveryWithValidConfig(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner();
        $plan = $planner->planLookupOldRecovery(
            $mapper, null, $resultMap,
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

        $planner = $this->buildPlanner();
        $plan = $planner->planLookupOldRecovery(
            $mapper, null, $resultMap,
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

        $planner = $this->buildPlanner();
        $plan = $planner->planLookupOldRecovery(
            $mapper, null, $resultMap,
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

        $planner = $this->buildPlanner();
        // lookup paramColumn 'nonexistent' doesn't match any id column in resultMap
        $plan = $planner->planLookupOldRecovery(
            $mapper, null, $resultMap,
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

        $planner = $this->buildPlanner();
        $plan = $planner->planLookupOldRecovery(
            $mapper, null, $resultMap,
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

        $planner = $this->buildPlanner();
        $config = $this->makeConfig();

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

        $planner = $this->buildPlanner();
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

        $planner = $this->buildPlanner();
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

        $planner = $this->buildPlanner();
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

        $planner = $this->buildPlanner();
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

        $planner = $this->buildPlanner();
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

        $planner = $this->buildPlanner();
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

        $planner = $this->buildPlanner();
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
        $this->assertArrayHasKey('user_id', $plan->inputs);
        $this->assertSame('oldUserId', $plan->inputs['user_id']->path);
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
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (user_id) VALUES (:user_id)');
        $stmt->addParam(new ParamIr('user_id', 1));
        $resultMap = $this->makeResultMap();

        $planner = new StatementKeyPlanner($this->makeMinimalMapper(), $stmt, $resultMap);
        $plan = $planner->current(['user_id'], ['user_id' => 'userId']);

        $this->assertNotNull($plan);
        $this->assertCount(1, $plan->paramSources);
        $this->assertSame(KeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
        $this->assertSame('user_id', $plan->paramSources[0]['sourceParam']);
        $this->assertNull($plan->paramSources[0]['property']);
    }

    public function testCrudOwnerCurrentKeyMissingPropertyReturnsNull(): void
    {
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (user_id) VALUES (:user_id)');
        $stmt->addParam(new ParamIr('user_id', 1));
        $resultMap = $this->makeResultMap();

        $planner = new StatementKeyPlanner($this->makeMinimalMapper(), $stmt, $resultMap);
        $plan = $planner->current(['user_id'], ['missing_param' => 'userId']);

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

        $planner = new StatementKeyPlanner($mapper, $stmt, $resultMap);
        $plan = $planner->current(
            ['post_id'], null, ['post_id' => 'post_id'],
        );

        $this->assertNotNull($plan);
        $this->assertSame(KeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
    }

    public function testCrudTargetCurrentKeyMissingColumnReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (x) VALUES (:x)');
        $stmt->addParam(new ParamIr('x', 1));
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = new StatementKeyPlanner($mapper, $stmt, $resultMap);
        $plan = $planner->current(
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

        $planner = new StatementKeyPlanner($mapper, $stmt, $resultMap);
        $plan = $planner->current(
            ['post_id'], ['post_id' => 'postId'], ['post_id' => 'post_id'],
        );

        $this->assertNotNull($plan);
        // paramName 'post_id' is not in statement params, but 'postId' (property) IS
        $this->assertSame(KeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
        $this->assertSame('postId', $plan->paramSources[0]['sourceParam']);
    }
}
