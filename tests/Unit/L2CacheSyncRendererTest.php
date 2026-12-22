<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\CrudEmissionPath;
use Archetype\Codegen\Planning\CrudEvictionPlan;
use Archetype\Codegen\Planning\CrudSide;
use Archetype\Codegen\Planning\LookupOldKeyPlan;
use Archetype\Codegen\Planning\StatementKeyPlan;
use PHPUnit\Framework\TestCase;

final class L2CacheSyncRendererTest extends TestCase
{
    public static function evictions(): iterable
    {
        yield [CrudEmissionPath::INSERT_CURRENT, ['current']];
        yield [CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE, ['current', 'old', 'where']];
        yield [CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, ['current', 'old', 'lookup']];
        yield [CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED, ['current', 'old'], true];
        yield [CrudEmissionPath::UPDATE_WHERE_DUAL, ['current', 'where']];
        yield [CrudEmissionPath::UPDATE_LOOKUP_DUAL, ['current', 'lookup']];
        yield [CrudEmissionPath::UPDATE_GUARDED_CURRENT, ['current'], true];
        yield [CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE, ['current', 'old', 'where']];
        yield [CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, ['current', 'old', 'lookup']];
        yield [CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT, ['current', 'old']];
        yield [CrudEmissionPath::DELETE_WHERE_DUAL, ['current', 'where']];
        yield [CrudEmissionPath::DELETE_LOOKUP_DUAL, ['current', 'lookup']];
        yield [CrudEmissionPath::DELETE_CURRENT_ONLY, ['current']];
        yield [CrudEmissionPath::DELETE_WHERE_ONLY, ['where']];
        yield [CrudEmissionPath::DELETE_LOOKUP_ONLY, ['lookup']];
        yield [CrudEmissionPath::DELETE_SNAPSHOT_FALLBACK_LOOKUP, ['old', 'lookup']];
    }

    /**
     * @dataProvider evictions
     * @param list<string> $keys
     */
    public function testEvictionUsesOnlyThePlannedArguments(CrudEmissionPath $path, array $keys, bool $guarded = false): void
    {
        $kind = explode('_', $path->value)[0];
        $snapshot = in_array('old', $keys, true);
        $key = static fn(string $var): array => [[$var . ' = 1;'], ['parentId' => $var]];
        $reads = [];
        $lookup = new LookupOldKeyPlan(new PrimaryKeyLookup(
            'find', 'Item', 'default', null, false, ['id' => 'id'],
            [['paramName' => 'id', 'property' => 'id', 'column' => 'id', 'type' => 'int']],
            'items', null, ['id', 'parent_id'],
        ), ['parentId' => 'parent_id']);
        $plan = CrudEvictionPlan::resolve(
            $kind, new ResultMapIr('Item', 'App\Item'), CrudSide::TARGET,
            ['relationId' => 'App\ParentEntity::items', 'paramOrder' => ['parentId'], 'paramColumns' => ['parentId' => 'parent_id']],
            current: in_array('current', $keys, true) ? StatementKeyPlan::forEntity(['parentId' => 'current']) : null,
            snapshotFields: $snapshot ? ['parentId' => ['parentId']] : null,
            where: in_array('where', $keys, true) ? StatementKeyPlan::forEntity(['parentId' => 'where']) : null,
            lookup: in_array('lookup', $keys, true) ? StatementKeyPlan::forEntity(['id' => 'lookup'], $lookup) : null,
            writes: $guarded ? ['parentId' => ['parentId']] : [],
        );
        self::assertNotNull($plan);
        self::assertSame($path, $plan->path);
        self::assertSame($snapshot, $plan->snapshotFields !== null);
        self::assertSame(in_array('lookup', $keys, true) ? $lookup : null, $plan->lookup);
        self::assertSame($guarded ? ['parentId'] : [], $plan->guardFields);
        [$setup, $action, $captures] = (new L2CacheSyncRenderer())->renderKeyEviction(
            new MethodScope(), $plan, 1,
            current: $plan->current !== null ? $key('$current') : null,
            reads: $reads,
            previous: $snapshot ? $key('$old') + ['known' => 'is_array($snapshot)'] : null,
            recovery: $plan->recovery !== null ? $key('$' . $plan->recovery->paramSources[0]['property']) : null,
            fieldsVar: '$fields',
        );

        $variables = array_map(static fn(string $name): string => '$' . $name, $keys);
        $expected = ['$__colCacheKey1'];
        if (in_array('current', $keys, true) && count($keys) > 1) {
            $expected[] = '$__colCacheOldKey1';
        }
        self::assertSame($expected, $captures);
        self::assertStringNotContainsString('$current = ', implode("\n", $reads));
        self::assertStringNotContainsString('$lookup = ', implode("\n", $setup));
        $prepare = implode("\n", [...$reads, ...$setup]);
        $evict = implode("\n", $action);
        foreach (['$current', '$old', '$where', '$lookup'] as $var) {
            $used = in_array($var, $variables, true);
            self::assertSame($used, str_contains($prepare, $var . ' = 1;'));
            self::assertStringNotContainsString($var, $evict);
        }
        foreach ($captures as $keyVar) {
            self::assertStringContainsString($keyVar . ' = ', $prepare);
            self::assertStringContainsString($keyVar, $evict);
        }
        if ($snapshot && $plan->recovery !== null) {
            self::assertStringContainsString('if (!(is_array($snapshot))) {', $prepare);
            self::assertStringContainsString('$old = ' . end($variables) . ';', $prepare);
        }
        self::assertSame($guarded && $snapshot, $plan->removesChangedSnapshot());
        self::assertStringNotContainsString('$snapshot', $evict);
        self::assertSame($guarded, str_contains($prepare, "array_key_exists('parentId', \$fields)"));
        self::assertStringNotContainsString('$fields', $evict);
        self::assertStringNotContainsString('throw new', $evict);
    }
}
