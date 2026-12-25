<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\SqlInputsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Ir\WriteOptionsIr;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\BatchEmissionPath;
use Archetype\Codegen\Planning\GraphInsertPlan;
use Archetype\Codegen\Planning\CollectionCacheMutationPlanner;
use Archetype\Codegen\Planning\CollectionCachePlan;
use Archetype\Codegen\Planning\CrudEmissionPath;
use Archetype\Codegen\Planning\CrudEvictionPlan;
use Archetype\Codegen\Planning\CrudSide;
use Archetype\Codegen\Planning\CurrentKeyMode;
use Archetype\Codegen\Planning\KeySourceKind;
use Archetype\Codegen\Planning\LookupOldKeyPlan;
use Archetype\Codegen\Planning\ParameterBindingPlanner;
use Archetype\Codegen\Planning\PropertyReadKind;
use Archetype\Codegen\Planning\RelationMutationEmissionPath;
use Archetype\Codegen\Planning\SqlParameterNames;
use Archetype\Codegen\Planning\StatementKeyPlan;
use Archetype\Codegen\Planning\StatementKeyPlanner;
use Archetype\Codegen\Planning\StatementPlanException;
use Archetype\Codegen\Planning\WhereOldKeyPlan;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

final class CollectionCacheMutationPlannerTest extends TestCase
{
    private function buildPlanner(MapperIr $mapper): CollectionCacheMutationPlanner
    {
        $linked = (new MapperLinker())->link($mapper);
        $planner = new ParameterBindingPlanner($mapper);
        return new CollectionCacheMutationPlanner($linked, array_map($planner->plan(...), $linked->statements));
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

    private function makeStatement(
        string $kind,
        string $id,
        string $sql,
        ?array $params = null,
        ?array $nodes = null,
        ?WriteOptionsIr $write = null,
    ): StatementIr {
        $inputs = new SqlInputsIr($params ?? array_keys(SqlParameterNames::paths($sql, SqlDialect::PgSql)));
        return new StatementIr($kind, $id, $sql, write: $write, inputs: $inputs, sqlNodes: $nodes);
    }

    private function maskedKeyUpdate(): array
    {
        return [
            new SqlTextNode('UPDATE items ', []),
            new SqlSetNode([new SqlIfNode(
                SqlExpression::path(0, 'fields.user_id'),
                [new SqlTextNode('user_id = :user_id,', ['user_id'])],
            )]),
            new SqlTextNode(' WHERE id = :id', ['id']),
        ];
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
    ): array {
        $scalar = static fn(string $param): array => [
            'paramName' => $param, 'sourceKind' => KeySourceKind::SCALAR_PARAM, 'sourceParam' => $param, 'property' => null,
        ];
        return [
            'current' => $current ? new StatementKeyPlan([$scalar('user_id')]) : null,
            'identity' => $snapshotOld ? new StatementKeyPlan([$scalar('id')]) : null,
            'snapshotFields' => $snapshotOld ? ['user_id' => ['userId']] : null,
            'where' => $whereOld ? new StatementKeyPlan([$scalar('previousId')]) : null,
            'lookup' => $lookupOld ? new StatementKeyPlan(
                [['paramName' => 'wanted'] + $scalar('id')], new LookupOldKeyPlan($this->lookup(), ['user_id' => 'user_id']),
            ) : null,
        ];
    }

    private function planCrudEmission(
        string $kind,
        array $availability,
        CrudSide $side = CrudSide::OWNER,
        ?string $sql = null,
        bool $dynamic = false,
        bool $withFieldsParam = false,
    ): CrudEvictionPlan {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $statementSql = $sql ?? match ($kind) {
            StatementIr::KIND_INSERT => 'INSERT INTO test (user_id) VALUES (:user_id)',
            StatementIr::KIND_UPDATE => 'UPDATE test SET name = :name WHERE id = :id',
            StatementIr::KIND_DELETE => 'DELETE FROM test WHERE id = :id',
        };

        $statement = $this->makeStatement(
            $kind, 'testStmt', $statementSql,
            $withFieldsParam ? ['user_id', 'id', 'fields'] : ['user_id', 'id'],
            $dynamic ? $this->maskedKeyUpdate() : null,
        );
        $mapper->addStatement($statement);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeConfig();

        return $planner->planCrudEmission(
            $statement, $resultMap, $config, $side, ...$availability,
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
        $inputs = $this->availability(current: true, lookupOld: true);
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE, $inputs,
            sql: 'UPDATE items SET user_id = :user_id WHERE id = :id',
        );
        self::assertSame(CrudEmissionPath::UPDATE_LOOKUP_DUAL, $plan->path);
        self::assertSame($inputs['current'], $plan->current);
        self::assertSame($inputs['lookup'], $plan->recovery);
    }

    public function testAFieldGuardSharedBySeveralComponentsAppearsOnceInCallOrder(): void
    {
        $current = StatementKeyPlan::forEntity(['tenant' => 'tenantId', 'owner' => 'ownerId']);
        $plan = CrudEvictionPlan::resolve(
            StatementIr::KIND_UPDATE, $this->makeResultMap(), CrudSide::TARGET,
            [
                'relationId' => 'items', 'paramOrder' => ['tenant', 'owner'],
                'paramColumns' => ['tenant' => 'tenant_id', 'owner' => 'owner_id'],
            ],
            $current, snapshotFields: null, where: null, lookup: null,
            writes: ['tenant' => ['tenantId'], 'owner' => ['tenantId', 'ownerId']],
        );
        self::assertSame(['tenantId', 'ownerId'], $plan->guardFields);
        self::assertSame([], $plan->unchanged);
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
        // A dynamic statement without a field mask requires a previous key.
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
        $withCurrent = $this->planCrudEmission(
            StatementIr::KIND_DELETE,
            $this->availability(current: true, lookupOld: true, whereOld: true),
            CrudSide::TARGET,
        );
        self::assertSame(CrudEmissionPath::DELETE_WHERE_DUAL, $withCurrent->path);
        self::assertNull($withCurrent->lookup);

        // Without a current key only the target prefers the lookup.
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
        $this->assertSame(['user_id' => ['user_id']], $plan->maskFields);
    }

    public function testTargetUpdateGuardUsesTheConditionInSetInsteadOfThePropertyAlias(): void
    {
        $plan = $this->planCrudEmission(
            StatementIr::KIND_UPDATE,
            $this->availability(current: true, snapshotOld: true),
            CrudSide::TARGET,
            dynamic: true,
            withFieldsParam: true,
        );
        self::assertSame(CurrentKeyMode::GUARDED, $plan->currentKeyMode);
        self::assertSame(['user_id' => ['user_id']], $plan->maskFields);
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

    private function lookup(string $map = 'TestMap', ?array $columns = null, string $client = 'default'): PrimaryKeyLookup
    {
        $id = $map === 'Item' ? 'item_id' : 'id';
        return new PrimaryKeyLookup(
            'findById', $map, $client, null, false, ['wanted' => 'id'],
            [['paramName' => 'wanted', 'property' => 'id', 'column' => $id, 'type' => 'int']],
            'items', $columns, [$id],
        );
    }

    private function graphCache(ResultMapIr $map, ?CrudSide $side, bool $lookup, bool $composite = false): CollectionCachePlan
    {
        $config = $this->makeConfig();
        $config['targetKeyColumns'] = null;
        $config['idColumns'] = $map->getIdColumns();
        if ($composite) {
            array_unshift($config['paramOrder'], 'tenant');
            $config['paramColumns']['tenant'] = 'tenant_id';
            $config['ownerProperties']['tenant'] = $config['targetProperties']['tenant'] = 'tenantId';
        }
        $config['ownerLookup'] = $config['targetLookup'] = $lookup ? $this->lookup($map->getId()) : null;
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
        $mapper->addResultMap($map);
        $insert = $this->makeStatement('insert', 'add', 'INSERT INTO items DEFAULT VALUES');
        $remove = $this->makeStatement('delete', 'remove', 'DELETE FROM items WHERE id = :id');
        $mapper->addStatement($insert);
        $mapper->addStatement($remove);
        $planner = $this->buildPlanner($mapper);
        $cache = $this->graphCache($map, $side, true);
        self::assertSame([], $planner->planWriteGraphEmission($map, $cache, []));
        self::assertSame([], $planner->planWriteGraphEmission($map, $cache, [$insert]));
        [$delete] = $planner->planWriteGraphEmission($map, $cache, [$remove]);
        self::assertSame($property, $delete->current->paramSources[0]['property']);
        if ($side === CrudSide::TARGET) {
            self::assertSame(CrudEmissionPath::DELETE_LOOKUP_DUAL, $delete->path);
            self::assertSame('findById', $delete->lookup->source->statementId);
        } else {
            self::assertSame(CrudEmissionPath::DELETE_CURRENT_ONLY, $delete->path);
            self::assertNull($delete->lookup);
        }
    }

    public function testSelfRelationPlansOwnerAndTargetSeparatelyInParameterOrder(): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = $this->makeResultMap(type: '\App\Test\Entity');
        $mapper->addResultMap($map);
        $cache = $this->graphCache($map, null, false, composite: true);
        $remove = $this->makeStatement('delete', 'remove', 'DELETE FROM items WHERE id = :id');
        $mapper->addStatement($remove);
        $plans = $this->buildPlanner($mapper)->planWriteGraphEmission($map, $cache, [$remove]);

        self::assertSame([CrudSide::OWNER, CrudSide::TARGET], array_column($plans, 'side'));
        self::assertSame(['tenant', 'user_id'], array_column($plans[0]->current->paramSources, 'paramName'));
        self::assertSame(['tenantId', 'userId'], array_column($plans[0]->current->paramSources, 'property'));
        self::assertSame(['tenantId', 'authorId'], array_column($plans[1]->current->paramSources, 'property'));
        self::assertSame(CrudEmissionPath::DELETE_CURRENT_ONLY, $plans[1]->path);
    }

    /** @dataProvider graphSides */
    public function testGraphRequiresIdentityToReadTheSnapshot(CrudSide $side): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = new ResultMapIr('Test', 'App\Test\Entity', updateId: 'write');
        $mapper->addResultMap($map);
        $cache = $this->graphCache($map, $side, false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection {$side->value} type '{$map->getType()}' requires deterministic write-graph key eviction context."
        );
        $write = $this->makeStatement('update', 'write', 'UPDATE items SET name = :name WHERE id = :id');
        $mapper->addStatement($write);
        $this->buildPlanner($mapper)->planWriteGraphEmission($map, $cache, [$write]);
    }

    public function testGraphInsertOnlyRevisitsTheSideThatReceivesTheGeneratedKey(): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = new ResultMapIr('Test', 'App\Test\Entity', idStrategy: ResultMapIr::ID_STRATEGY_GENERATED, insertId: 'add');
        $map->addField(new FieldMapIr('id', 'userId', 'user_id'));
        $mapper->addStatement($this->makeStatement(StatementIr::KIND_INSERT, 'add', 'INSERT INTO users DEFAULT VALUES'));
        $mapper->addResultMap($map);
        $cache = $this->graphCache($map, null, false);
        $insert = new GraphInsertPlan('userId', null, true, false, [], ['userId']);
        $plans = $this->buildPlanner($mapper)->planWriteGraphEmission($map, $cache, [$mapper->getStatement('add')], $insert);
        self::assertCount(1, $plans);
        self::assertSame(CrudSide::OWNER, $plans[0]->side);
        self::assertSame(CrudEmissionPath::INSERT_CURRENT, $plans[0]->path);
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
            write: new WriteOptionsIr('item', 'entity'),
        );
        $statement->bindSignature(new MethodSignatureIr(
            ['entity' => new SignatureTypeIr($map->getType(), false, false)],
            new SignatureTypeIr('int', false, true),
            'object $entity',
        ));
        $mapper->addStatement($statement);
        $mapper->addResultMap($map);
        $cache = $this->graphCache($map, $side, true);
        [$plan] = $this->buildPlanner($mapper)->planWriteGraphEmission($map, $cache, [$statement]);
        self::assertSame(CrudEmissionPath::UPDATE_WHERE_DUAL, $plan->path);
        self::assertSame(['user_id' => 'oldId'], array_column($plan->recovery->paramSources, 'property', 'paramName'));
    }

    /** @param list<string> $queries */
    private function graphUpdate(
        CrudSide $side,
        array $queries,
        bool $lookup = false,
        bool $composite = false,
        bool $dynamic = false,
        bool $fields = true,
    ): CrudEvictionPlan {
        $mapper = $this->makeMinimalMapper();
        $ids = $statements = [];
        foreach ($queries as $index => $sql) {
            $id = 'update' . $index;
            $ids[] = $id;
            $statement = $this->makeStatement(
                StatementIr::KIND_UPDATE, $id, $sql, nodes: $dynamic ? $this->maskedKeyUpdate() : null,
            );
            $parameters = ['entity' => new SignatureTypeIr('App\Test\Entity', false, false)];
            if (str_contains($sql, ':other.')) {
                $parameters['other'] = new SignatureTypeIr('App\Test\Other', false, false);
            }
            if ($dynamic) {
                if ($fields) {
                    $parameters['fields'] = new SignatureTypeIr('array', false, true);
                }
            }
            $statement->bindSignature(new MethodSignatureIr($parameters, new SignatureTypeIr('int', false, true), ''));
            $mapper->addStatement($statement);
            $statements[] = $statement;
        }

        $map = $this->makeResultMap(updateId: implode(',', $ids));
        $mapper->addResultMap($map);
        $cache = $this->graphCache($map, $side, $lookup, $composite);
        return $this->buildPlanner($mapper)->planWriteGraphEmission($map, $cache, $statements)[0];
    }

    /** @dataProvider graphSides */
    public function testGraphPrefersCompleteWhereKeyToLookup(CrudSide $side, string $property): void
    {
        $plan = $this->graphUpdate($side, [
            "UPDATE items SET user_id = :entity.{$property} WHERE user_id = :entity.oldId",
            'UPDATE extra SET name = :entity.name WHERE user_id = :entity.oldId AND tenant_id = :entity.oldTenant',
        ], lookup: true, composite: true);
        self::assertSame(CrudEmissionPath::UPDATE_WHERE_DUAL, $plan->path);
        self::assertSame(['tenant' => 'oldTenant', 'user_id' => 'oldId'], array_column($plan->recovery->paramSources, 'property', 'paramName'));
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
            self::assertSame(CrudEmissionPath::UPDATE_LOOKUP_DUAL, $plan->path);
            self::assertSame('findById', $plan->lookup->source->statementId);
            self::assertSame(['tenant' => 'tenant_id', 'user_id' => 'user_id'], $plan->lookup->rowColumns);
            self::assertSame(['wanted' => 'id'], array_column($plan->recovery->paramSources, 'property', 'paramName'));
        }
    }

    /** @dataProvider graphSides */
    public function testGraphNeedsAFieldGuardOnlyForDynamicUpdates(CrudSide $side, string $property): void
    {
        $queries = ['UPDATE items SET name = :entity.name WHERE id = :entity.id'];
        $stable = $this->graphUpdate($side, $queries);
        self::assertSame(CrudEmissionPath::UPDATE_GUARDED_CURRENT, $stable->path);
        self::assertSame([], $stable->maskFields);

        $guarded = $this->graphUpdate($side, $queries, composite: true, dynamic: true);
        self::assertSame(CrudEmissionPath::UPDATE_GUARDED_CURRENT, $guarded->path);
        self::assertSame(['user_id' => ['user_id']], $guarded->maskFields);
        self::assertSame(['user_id'], $guarded->guardFields);
        self::assertSame(['tenant'], $guarded->unchanged);
        self::assertSame(['tenant', 'user_id'], array_column($guarded->current->paramSources, 'paramName'));
        $static = $this->graphUpdate($side, [
            "UPDATE items SET user_id = :entity.{$property} WHERE id = :entity.id",
        ], lookup: true, composite: true);
        self::assertSame([], $static->maskFields);
        self::assertSame(['tenant'], $static->unchanged);
        self::assertSame(CurrentKeyMode::REQUIRES_RECOVERY, $static->currentKeyMode);
        self::assertSame([$property], array_column($static->current->paramSources, 'property'));
        self::assertSame([0], array_keys($static->current->paramSources));

        $tenantOnly = $this->graphUpdate($side, [
            'UPDATE items SET tenant_id = :entity.tenantId WHERE id = :entity.id',
        ], lookup: true, composite: true);
        self::assertSame(['user_id'], $tenantOnly->unchanged);
        self::assertSame(['tenant'], array_column($tenantOnly->current->paramSources, 'paramName'));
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
            } catch (MappingException $error) {
                self::assertNull($error->statementId);
                self::assertSame('resultMap', $error->definitionKind);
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

    public static function lookupProjections(): iterable
    {
        yield 'star' => [null, 'post_id'];
        yield 'physical' => [['post_id' => 'post_id'], 'post_id'];
        yield 'output alias' => [['owner' => 'post_id'], 'owner'];
        yield 'missing owner' => [['body' => 'body'], null];
        yield 'misleading alias' => [['post_id' => 'other_id'], null];
    }

    /** @dataProvider lookupProjections */
    public function testOwnerRecoveryRequiresTheActualColumnForBothStatementAndGraph(?array $projection, ?string $output): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = $this->makeResultMap();
        $mapper->addResultMap($map);
        $write = $this->makeStatement(StatementIr::KIND_UPDATE, 'move', 'UPDATE items SET post_id = :postId WHERE id = :id');
        $mapper->addStatement($write);
        $planner = $this->buildPlanner($mapper);
        $lookup = $this->lookup(columns: $projection === null ? null : ['id' => 'id'] + $projection);
        foreach ([[], [$write]] as $statements) {
            $plan = $planner->planLookupOldRecovery(
                $statements, $map, ['post'], ['post' => 'post_id'], ['post' => 'postId'], $lookup,
            );
            if ($output === null) {
                self::assertNull($plan);
            } else {
                self::assertSame($lookup, $plan->source);
                self::assertSame(['post' => $output], $plan->rowColumns);
                self::assertSame('wanted', $plan->source->arguments[0]['paramName']);
            }
        }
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
    ): BatchEmissionPath {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $sql = $staticMutatesKey
            ? 'UPDATE test SET user_id = :user_id WHERE id = :id'
            : 'UPDATE test SET name = :name WHERE id = :id';
        $stmt = $this->makeStatement(
            StatementIr::KIND_UPDATE, 'batchStmt', $sql,
            $staticMutatesKey ? ['name', 'id', 'user_id'] : ['name', 'id'],
            $dynamic ? [] : null,
        );
        $mapper->addStatement($stmt);

        $planner = $this->buildPlanner($mapper);
        $config = $this->makeConfig();

        return $planner->planBatchEmission(
            $stmt, $resultMap, $config,
            $currentResolved, $lookupResolved, $mutationType,
        );
    }

    public function testBatchInsertCurrentPath(): void
    {
        $plan = $this->planBatch('insert_batch', currentResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_CURRENT, $plan);
    }

    public function testBatchDeleteCurrentPath(): void
    {
        $plan = $this->planBatch('delete_batch', currentResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_CURRENT, $plan);
    }

    public function testBatchDeleteLookupFallback(): void
    {
        $plan = $this->planBatch('delete_batch', lookupResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_LOOKUP, $plan);
    }

    public function testBatchNonUpdateCurrentPrecedesLookup(): void
    {
        $plan = $this->planBatch('delete_batch', currentResolved: true, lookupResolved: true);
        $this->assertSame(BatchEmissionPath::SINGLE_CURRENT, $plan);
    }

    public function testBatchUpdateDualPath(): void
    {
        $plan = $this->planBatch('update_batch', currentResolved: true, lookupResolved: true);
        $this->assertSame(BatchEmissionPath::UPDATE_DUAL, $plan);
    }

    public function testBatchUpdateStableCurrentPath(): void
    {
        // Static non-mutating → key stable → current-only OK
        $plan = $this->planBatch('update_batch', currentResolved: true);
        $this->assertSame(BatchEmissionPath::UPDATE_STABLE_CURRENT, $plan);
    }

    public function testBatchUpdateStableLookupPath(): void
    {
        // Static non-mutating → key stable → lookup-only OK
        $plan = $this->planBatch('update_batch', lookupResolved: true);
        $this->assertSame(BatchEmissionPath::UPDATE_STABLE_LOOKUP, $plan);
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
            $resultMap, ['user_id'], ['user_id' => 'userId'],
        );

        $this->assertNotNull($plan);
        $this->assertSame(['user_id' => 'userId'], $plan->paramProperties);
    }

    public function testBatchCurrentKeyRequiresTheLeafOfTheEmbeddedPath(): void
    {
        $mapper = (new MapperXmlParser())->parseDraft(<<<'XML'
            <mapper namespace="App\Items">
              <embeddableMap id="Region" type="App\Region"><result property="code" column="code"/></embeddableMap>
              <resultMap id="Item" type="App\Item"><embeddable property="tenant" map="Region"/></resultMap>
            </mapper>
            XML)->mapper;
        $map = $mapper->getResultMap('Item');
        $planner = $this->buildPlanner($mapper);
        foreach (['tenant.typo', 'missing.code', 'tenant.code.extra', 'tenant.'] as $path) {
            self::assertNull($planner->planCurrentKey($map, ['key'], ['key' => $path]), $path);
        }
        self::assertSame(
            ['key' => 'tenant.code'],
            $planner->planCurrentKey($map, ['key'], ['key' => 'tenant.code'])->paramProperties,
        );
    }

    public function testGraphLookupExcludesAnAmbiguousPhysicalColumnEvenWhenTheFirstWriteMapReturns(): void
    {
        $mapper = (new MapperXmlParser())->parseDraft(<<<'XML'
            <mapper namespace="App\Items">
              <resultMap id="Item" type="App\Item" update="first,second,third">
                <id property="id" column="item_id"/>
                <result property="tenant" column="read_alias"/>
              </resultMap>
              <writeMap id="A" type="App\Item"><field property="tenant" column="physical"/></writeMap>
              <writeMap id="B" type="App\Item"><field property="other" column="physical"/></writeMap>
              <update id="first" writeMap="A">UPDATE items SET physical = #{physical}</update>
              <update id="second" writeMap="B">UPDATE items SET physical = #{physical}</update>
              <update id="third" writeMap="A">UPDATE items SET physical = #{physical}</update>
            </mapper>
            XML)->mapper;
        $planner = $this->buildPlanner($mapper);
        $map = $mapper->getResultMap('Item');
        $lookup = $this->lookup('Item', ['item_id' => 'id', 'read_alias' => 'physical']);
        $resolve = static fn(array $statements) => $planner->planLookupOldRecovery(
            $statements, $map, ['key'], ['key' => 'requested'], ['key' => 'tenant'], $lookup,
        );
        self::assertSame(['key' => 'read_alias'], $resolve([$mapper->getStatement('first')])->rowColumns);
        self::assertNull($resolve(array_values($mapper->getStatements())));
    }

    public function testBatchCurrentKeyMissingPropertyReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCurrentKey(
            $resultMap, ['user_id'], ['other_param' => 'otherProp'],
        );

        $this->assertNull($plan);
    }

    public function testBatchCurrentKeyNullPropertiesReturnsNull(): void
    {
        $mapper = $this->makeMinimalMapper();
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCurrentKey($resultMap, ['user_id'], null);

        $this->assertNull($plan);
    }

    // -------------------------------------------------------------------------
    // Batch lookup old-key discovery tests
    // -------------------------------------------------------------------------

    public function testLookupCannotComeFromAnUnrelatedMapOrAnotherClient(): void
    {
        $mapper = $this->makeMinimalMapper();
        $map = $this->makeResultMap();
        $mapper->addResultMap($map);
        $write = $this->makeStatement(StatementIr::KIND_UPDATE, 'batch', 'UPDATE items SET name = :name');
        $mapper->addStatement($write);
        $planner = $this->buildPlanner($mapper);
        foreach ([null, $this->lookup('OtherMap'), $this->lookup(client: 'replica')] as $lookup) {
            self::assertNull($planner->planLookupOldRecovery(
                [$write], $map, ['post'], ['post' => 'post_id'], ['post' => 'postId'], $lookup,
            ));
        }
        self::assertSame(['post' => 'post_id'], $planner->planLookupOldRecovery(
            [$write], $map, ['post'], ['post' => 'post_id'], ['post' => 'postId'], $this->lookup(),
        )->rowColumns);
    }

    // -------------------------------------------------------------------------
    // Non-batch relation mutation emission path tests
    // -------------------------------------------------------------------------

    public static function relationMutationSources(): iterable
    {
        yield 'owner' => [['ownerId'], RelationMutationEmissionPath::OWNER_CURRENT];
        yield 'owner precedes target' => [['ownerId', 'targetId', 'id'], RelationMutationEmissionPath::OWNER_CURRENT];
        yield 'target' => [['targetId', 'id'], RelationMutationEmissionPath::TARGET_CURRENT];
        yield 'lookup' => [['id'], RelationMutationEmissionPath::TARGET_LOOKUP];
    }

    /** @dataProvider relationMutationSources */
    public function testRelationMutationPath(array $params, RelationMutationEmissionPath $expected): void
    {
        $mapper = $this->makeMinimalMapper();
        $mapper->addResultMap($owner = $this->makeResultMap('Owner', 'App\Owner'));
        $mapper->addResultMap($target = $this->makeResultMap());
        $statement = $this->makeStatement('delete', 'detach', 'DELETE FROM items WHERE id = :id', $params);
        $mapper->addStatement($statement);
        $binding = [
            'relationId' => 'rel1', 'mutationType' => 'detach', 'paramOrder' => ['ref'],
            'paramColumns' => ['ref' => 'owner_id'], 'ownerProperties' => ['ref' => 'ownerId'],
            'targetProperties' => ['ref' => 'targetId'], 'targetLookup' => $this->lookup(),
        ];
        $plan = $this->buildPlanner($mapper)->planSingleRelation($statement, $binding, $owner, $target);
        self::assertSame($expected, $plan->path);
        self::assertSame($params[0], $plan->arguments->paramSources[0]['sourceParam']);
        self::assertSame($expected === RelationMutationEmissionPath::OWNER_CURRENT ? $owner : $target, $plan->map);
    }

    public function testRelationMutationNoRecoveryFails(): void
    {
        $mapper = $this->makeMinimalMapper();
        $mapper->addResultMap($owner = $this->makeResultMap());
        $statement = $this->makeStatement('insert', 'add', 'INSERT INTO links VALUES (:id)');
        $mapper->addStatement($statement);
        $this->expectException(StatementPlanException::class);
        $this->expectExceptionMessage("relation mutation 'link' key recovery. Statement 'add'.");
        $this->buildPlanner($mapper)->planSingleRelation(
            $statement, $this->makeConfig('rel1') + ['mutationType' => 'link'], $owner, null,
        );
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
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudWhereOldRecovery(
            $stmt, $resultMap,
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
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudWhereOldRecovery(
            $stmt, $resultMap,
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
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap(updateId: 'updateTest');
        $mapper->addResultMap($resultMap);

        $planner = $this->buildPlanner($mapper);
        $plan = $planner->planCrudWhereOldRecovery(
            $stmt, $resultMap,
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
        $resultMap = $this->makeResultMap();

        $mapper = $this->makeMinimalMapper();
        $mapper->addStatement($stmt);
        $mapper->addResultMap($resultMap);
        $planner = new StatementKeyPlanner((new MapperLinker())->link($mapper), $stmt, $resultMap);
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
        $resultMap = $this->makeResultMap();

        $mapper = $this->makeMinimalMapper();
        $mapper->addStatement($stmt);
        $mapper->addResultMap($resultMap);
        $planner = new StatementKeyPlanner((new MapperLinker())->link($mapper), $stmt, $resultMap);
        $plan = $planner->current(['user_id'], ['missing_param' => 'userId']);

        $this->assertNull($plan);
    }

    public function testAnEmbeddedWriteOnlyKeyUsesTheLinkedWritePathForBothValues(): void
    {
        $mapper = (new MapperXmlParser())->parseDraft(<<<'XML'
            <mapper namespace="App\Prices" interface="Archetype\Codegen\Embeddable\ExampleEmbeddable\Repository">
              <embeddableMap id="Price" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Money">
                <result property="amount" column="amount"/>
              </embeddableMap>
              <resultMap id="Item" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <id property="id" column="id"/>
              </resultMap>
              <writeMap id="Changes" type="\Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <embeddable property="price" map="Price" columnPrefix="price_"/>
              </writeMap>
              <update id="updateProduct" writeMap="Changes">
                UPDATE products SET name = #{name} WHERE price_amount = #{price_amount}
              </update>
            </mapper>
            XML)->mapper;
        $linked = (new MapperLinker())->link($mapper);
        $statement = $linked->statements['updateProduct'];
        $planner = new StatementKeyPlanner($linked, $statement->statement, $mapper->getResultMap('Item'));
        $binding = (new ParameterBindingPlanner($mapper))->plan($statement)->inputs['price_amount'];
        $columns = ['filter' => 'price_amount'];
        $current = $planner->current(['filter'], null, $columns);
        $previous = $planner->previous(new WhereOldKeyPlan(['filter' => $binding]));
        self::assertEquals($current, $previous);
        $source = $current->paramSources[0];
        self::assertSame(KeySourceKind::WRITE_MAP_OBJECT_READ, $source['sourceKind']);
        $path = $source['writePath'];
        self::assertSame($mapper->getWriteMap('Changes'), $path->source);
        self::assertSame($mapper->getEmbeddableMap('Price')->findField('amount'), $path->field);
        self::assertSame(['price', 'amount'], [$path->property, $path->leaf->property]);
        self::assertSame(PropertyReadKind::Reflection, $path->kind);
        self::assertSame(PropertyReadKind::Reflection, $path->leaf->kind);
        self::assertNull($planner->current(['filter'], ['filter' => 'price.typo'], $columns));
        self::assertNull($planner->current(['filter'], ['filter' => 'price.amount']));
    }

    public function testCrudTargetCurrentKeyScalarColumnFallback(): void
    {
        // No property, but column is in statement params
        $mapper = $this->makeMinimalMapper();
        $stmt = $this->makeStatement(StatementIr::KIND_INSERT, 'insertTest', 'INSERT INTO test (post_id) VALUES (:post_id)');
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = new StatementKeyPlanner((new MapperLinker())->link($mapper), $stmt, $resultMap);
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
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = new StatementKeyPlanner((new MapperLinker())->link($mapper), $stmt, $resultMap);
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
        $mapper->addStatement($stmt);
        $resultMap = $this->makeResultMap();
        $mapper->addResultMap($resultMap);

        $planner = new StatementKeyPlanner((new MapperLinker())->link($mapper), $stmt, $resultMap);
        $plan = $planner->current(
            ['post_id'], ['post_id' => 'postId'], ['post_id' => 'post_id'],
        );

        $this->assertNotNull($plan);
        // paramName 'post_id' is not in statement params, but 'postId' (property) IS
        $this->assertSame(KeySourceKind::SCALAR_PARAM, $plan->paramSources[0]['sourceKind']);
        $this->assertSame('postId', $plan->paramSources[0]['sourceParam']);
    }
}
