<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Planning\CollectionCacheReadPlan;

class CollectionCacheRenderer
{
    public function render(CollectionCacheReadPlan $plan): string
    {
        $parts = [
            $this->configuration(PhpLiteral::renderArrayLiteral($plan->config, 4)),
            CacheRegionRenderer::Collection->persister(),
            CacheRegionRenderer::Collection->eviction(),
            $this->entries(),
        ];
        if ($plan->lookups !== []) {
            $parts[] = $this->lookup($plan);
        }
        if ($plan->canHydrate()) {
            $parts[] = $this->hydrate($plan);
        }
        $parts[] = $this->read($plan->canHydrate());
        $parts[] = $this->store($plan);
        return implode("\n\n", $parts);
    }

    private function configuration(string $configLiteral): string
    {
        return <<<PHP
    /** @var array<string, array{
     *   usage:string, region:string, client:string, idColumns:string[], paramOrder:string[], paramTypes:array<string,string>,
     *   targetType?:string, targetSource?:string
     * }>
     */
    private const L2_COLLECTION_CACHE_CONFIG = {$configLiteral};
PHP;
    }

    private function entries(): string
    {
        return <<<'PHP'
    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function l2CollectionCacheReadEntryIds(string $relationId, string $key, mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }

        $ids = $entry['ids'] ?? null;
        $meta = $entry['meta'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || !is_array($meta)
            || ($meta['relation'] ?? null) !== $relationId || ($meta['key'] ?? null) !== $key) {
            return null;
        }

        $idColumns = self::L2_COLLECTION_CACHE_CONFIG[$relationId]['idColumns'];
        foreach ($ids as $id) {
            if (!is_array($id) || count($id) !== count($idColumns)) {
                return null;
            }
            foreach ($idColumns as $column) {
                if (\Archetype\Mapper\IdentityKey::column($id[$column] ?? null, strict: false) === null) {
                    return null;
                }
            }
        }
        return $ids;
    }
PHP;
    }

    private function lookup(CollectionCacheReadPlan $plan): string
    {
        $multiple = count($plan->config) > 1;
        $code = new CodeWriter(baseIndent: $multiple ? 16 : 12);
        foreach ($plan->lookups as $relationId => $lookup) {
            if ($multiple) {
                $code->raw('            if ($relationId === ' . var_export($relationId, true) . ') {');
            }
            $args = [];
            foreach ($lookup->arguments as $argument) {
                $value = '$id[' . var_export($argument['column'], true) . ']';
                $arg = '$arg' . count($args);
                $code->line("{$arg} = {$value};");
                $code->addLines(LookupRowRenderer::argument($argument['type'], $arg, 'return null;'));
                $args[] = $arg;
            }
            $code->line('$rows = $this->dataAccess->' . $lookup->statementId . '(' . implode(', ', $args) . ');');
            $code->line('$row = $rows[0] ?? null;');
            $check = LookupRowRenderer::canHydrate($lookup, '$rows', '$row', $args);
            $code->line("return {$check} ? \$row : null;");
            if ($multiple) {
                $code->raw('            }');
            }
        }
        if ($multiple) {
            $code->raw('            return null;');
        }

        return <<<PHP
    /** @param array<string, mixed> \$id */
    private function l2CollectionCacheLoadTargetRow(string \$relationId, array \$id): ?array
    {
        try {
{$code->toString()}
        } catch (\\Throwable) {
            return null;
        }
    }
PHP;
    }

    private function hydrate(CollectionCacheReadPlan $plan): string
    {
        $code = new CodeWriter(baseIndent: 12);
        $code->raw(<<<'PHP'
    /**
     * @param array<int, array<string, mixed>> $ids
     * @return array<array<string, mixed>>|null
     */
    private function l2CollectionCacheHydrateRows(string $relationId, array $ids): ?array
    {
        $config = self::L2_COLLECTION_CACHE_CONFIG[$relationId];
        $idColumns = $config['idColumns'];
        $rows = [];
        foreach ($ids as $id) {
            $targetKey = \Archetype\Codegen\Runtime\MapperHelper::buildKey($id, $idColumns, '');
            if ($targetKey === null) {
                return null;
            }
PHP);
        if ($plan->hasCachedTargets) {
            $load = '$this->l2EntityCacheLoadRow($config[\'targetType\'], $targetKey, $config[\'targetSource\'])';
            $code->line($plan->allTargetsCached
                ? '$row = ' . $load . ';'
                : '$row = isset($config[\'targetType\']) ? ' . $load . ' : null;');
            if ($plan->lookups === []) {
                $code->line('if (!is_array($row)) {');
                $code->line('    return null;');
                $code->line('}');
            } else {
                $code->line('if ($row === false) {');
                $code->line('    return null;');
                $code->line('}');
                $code->line('if ($row !== null) {');
                $code->line('    $rows[] = $row;');
                $code->line('    continue;');
                $code->line('}');
            }
        }
        if ($plan->lookups !== []) {
            $code->raw(<<<'PHP'
            $row = $this->l2CollectionCacheLoadTargetRow($relationId, $id);
            if ($row === null) {
                return null;
            }
PHP);
            $this->storeTarget($code, $plan);
        }
        $code->raw(<<<'PHP'
            $rows[] = $row;
        }
        return $rows;
    }
PHP);
        return $code->toString();
    }

    private function storeTarget(CodeWriter $code, CollectionCacheReadPlan $plan): void
    {
        if (!$plan->hasCachedTargets) {
            return;
        }

        $call = '$this->l2EntityCacheStoreRow($config[\'targetType\'], $targetKey, $config[\'targetSource\'], $row);';
        if ($plan->allTargetsCached) {
            $code->line($call);
            return;
        }
        $code->line('if (isset($config[\'targetType\'])) {');
        $code->line('    ' . $call);
        $code->line('}');
    }

    private function read(bool $canHydrate): string
    {
        $result = $canHydrate ? <<<'PHP'
        if ($ids !== null) {
            $rows = $this->l2CollectionCacheHydrateRows($relationId, $ids);
            if ($rows !== null) {
                return $rows;
            }
        }
PHP
        : <<<'PHP'
        if ($ids === []) {
            return [];
        }
PHP;
        $code = new CodeWriter();
        $code->raw(<<<'PHP'
    /**
     * @param array<string, mixed> $params
     */
    private function l2CollectionCacheKey(string $relationId, array $params): ?string
    {
        return \Archetype\Cache\CollectionCacheKey::encode($relationId, $params, self::L2_COLLECTION_CACHE_CONFIG[$relationId]['paramTypes']);
    }

    private function l2CollectionCacheReadPersister(string $relationId): ?\Archetype\Cache\RegionPersister
    {
        $config = self::L2_COLLECTION_CACHE_CONFIG[$relationId] ?? null;
        if ($this->l2CacheFactory === null || $config === null
            || $this->dataAccess->transactionExecutor($config['client'])->getLevel() > 0) {
            return null;
        }
        return $this->l2CollectionCachePersister($relationId);
    }

    /**
     * Only a miss can be filled. A transaction can end during hydration or assignment.
     * @return array<array<string, mixed>>|null|false Rows, a cache miss, or a bypass.
     */
    private function l2CollectionCacheLoadRows(string $relationId, string $key): array|null|false
    {
        $persister = $this->l2CollectionCacheReadPersister($relationId);
        if ($persister === null) {
            return false;
        }

PHP);
        $code->raw(CacheRegionRenderer::load());
        $code->raw('        $ids = $this->l2CollectionCacheReadEntryIds($relationId, $key, $entry);');
        $code->raw($result);
        $code->raw(CacheRegionRenderer::discardInvalidEntry());
        $code->line('        return null;');
        $code->line('    }');
        return $code->toString();
    }

    private function store(CollectionCacheReadPlan $plan): string
    {
        $code = new CodeWriter(baseIndent: 12);
        $code->raw(<<<'PHP'
    /**
     * @param array<array<string, mixed>> $rows
     */
    private function l2CollectionCacheStoreRows(string $relationId, string $key, array $rows): void
    {
        $persister = $this->l2CollectionCacheReadPersister($relationId);
        if ($persister === null) {
            return;
        }

        $config = self::L2_COLLECTION_CACHE_CONFIG[$relationId];
        $ids = [];
        foreach ($rows as $row) {
            $id = [];
            foreach ($config['idColumns'] as $column) {
                if (\Archetype\Mapper\IdentityKey::column($row[$column] ?? null, strict: false) === null) {
                    return;
                }
                $id[$column] = $row[$column];
            }
            $targetKey = \Archetype\Mapper\IdentityKey::encode($id);
            if ($targetKey === null) {
                return;
            }
PHP);
        $this->storeTarget($code, $plan);
        $code->raw(<<<'PHP'
            $ids[] = $id;
        }
        $entry = ['ids' => $ids, 'meta' => ['relation' => $relationId, 'key' => $key]];
PHP);
        $code->blank();
        $code->raw(CacheRegionRenderer::store('$entry'));
        $code->raw('    }');
        return $code->toString();
    }
}
