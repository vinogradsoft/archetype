<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer;
use Archetype\Codegen\Planning\CrudEmissionPath;
use Archetype\Codegen\Planning\CrudEmissionPlan;
use Archetype\Codegen\Planning\CurrentKeyMode;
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
    }

    /**
     * @dataProvider evictions
     * @param list<string> $keys
     */
    public function testEvictionUsesOnlyThePlannedArguments(CrudEmissionPath $path, array $keys, bool $guarded = false): void
    {
        $plan = new CrudEmissionPlan(
            $path,
            $guarded ? CurrentKeyMode::GUARDED : CurrentKeyMode::STABLE,
            $guarded ? ['parentId' => ['parentId']] : [],
        );
        $snapshot = in_array('old', $keys, true);
        $key = static fn(string $var): array => [[$var . ' = 1;'], ['parentId' => $var]];
        // Both recovery sources are available. Only the one chosen by the planner may run.
        [$setup, $action, $captures, $changed] = (new L2CacheSyncRenderer())->renderCrudEviction(
            new MethodScope(), $plan, 'App\ParentEntity::items', ['parentId'], 1,
            current: in_array('current', $keys, true) ? $key('$current') : null,
            old: $snapshot ? $key('$old') + ['known' => 'is_array($snapshot)'] : null,
            where: $key('$where'),
            lookup: $key('$lookup'),
        );

        $variables = array_map(static fn(string $name): string => '$' . $name, $keys);
        $expected = count($keys) === 1 ? ['$__colCacheKey1'] : ['$__colCacheKey1', '$__colCacheOldKey1'];
        self::assertSame($expected, $captures);
        $prepare = implode("\n", $setup);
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
        if ($snapshot && isset($variables[2])) {
            self::assertStringContainsString('if ($old === null) {', $prepare);
            self::assertStringContainsString('$old = ' . $variables[2] . ';', $prepare);
        }
        if ($guarded && $snapshot) {
            self::assertNotNull($changed);
            self::assertStringContainsString('$__colCacheOldKey1 !== $__colCacheKey1', $changed);
            self::assertStringNotContainsString('$fields', $changed);
        } else {
            self::assertNull($changed);
        }
        self::assertStringNotContainsString('$snapshot', $evict);
        self::assertSame($guarded, str_contains($prepare, "array_key_exists('parentId', \$fields)"));
        self::assertStringNotContainsString('$fields', $evict);
        self::assertStringNotContainsString('throw new', $evict);
    }
}
