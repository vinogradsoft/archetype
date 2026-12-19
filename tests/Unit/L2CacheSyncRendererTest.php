<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\Planner\CrudEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudEmissionPlan;
use Archetype\Codegen\Generator\Planner\CurrentKeyMode;
use Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer;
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
            $guarded ? ['parentId'] : null,
        );
        $snapshot = in_array('old', $keys, true);
        $key = static fn(string $var): array => [[$var . ' = 1;'], ['parentId' => $var]];
        // Both recovery sources are available. Only the one chosen by the planner may run.
        [$setup, $action, $captures, $changed] = (new L2CacheSyncRenderer())->renderCrudEviction(
            $plan, 'App\ParentEntity::items', ['parentId'], 1,
            current: in_array('current', $keys, true) ? $key('$current') : null,
            old: $snapshot ? $key('$old') : null,
            snapshotVar: $snapshot ? '$snapshot' : null,
            where: $key('$where'),
            lookup: $key('$lookup'),
        );

        $variables = array_map(static fn(string $name): string => '$' . $name, $keys);
        $captured = $snapshot ? ['$current', '$old'] : $variables;
        self::assertSame($captured, $captures);
        $prepare = implode("\n", $setup);
        $evict = implode("\n", $action);
        foreach (['$current', '$old', '$where', '$lookup'] as $var) {
            $used = in_array($var, $variables, true);
            self::assertSame($used, str_contains($prepare, $var . ' = 1;'));
            self::assertSame(in_array($var, $captured, true), str_contains($evict, $var));
        }
        if ($snapshot && isset($variables[2])) {
            self::assertStringContainsString('if ($old === null) {', $prepare);
            self::assertStringContainsString('$old = ' . $variables[2] . ';', $prepare);
        }
        if ($guarded && $snapshot) {
            self::assertNotNull($changed);
            self::assertStringContainsString('$old !== $current', $changed);
            self::assertStringContainsString("array_key_exists('parentId', \$fields)", $changed);
        } else {
            self::assertNull($changed);
        }
        self::assertStringNotContainsString('$snapshot', $evict);
        self::assertSame($guarded, str_contains($prepare, "array_key_exists('parentId', \$fields)"));
        self::assertStringNotContainsString('$fields', $evict);
        self::assertStringNotContainsString('throw new', $evict);
    }
}
