<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\MapWritePlan;

/** @internal Route the untyped WriteGraphMapper contract to concrete entity methods. */
final readonly class WriteGraphInterfaceRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private MapperWritePlan $plan,
        private WritePolicyRenderer $policy,
    ) {}

    /** @return list<string> */
    public function render(): array
    {
        $owned = $this->plan->ownedUpdates;
        $changes = $this->plan->changeMasks;
        return [
            ...($owned === [] ? [] : ['    public const array OWNED_UPDATES = ' . PhpLiteral::renderArrayLiteral($owned, 4) . ';']),
            ...($changes === [] ? [] : ['    public const array CHANGE_MASKS = ' . PhpLiteral::renderArrayLiteral($changes, 4) . ';']),
            $this->renderMutation(insert: true),
            $this->renderInterfaceUpdateGraph(),
            $this->renderMutation(insert: false),
            $this->renderOrphanDispatch(byOwner: false),
            $this->renderOrphanDispatch(byOwner: true),
            $this->renderInterfaceExtractId(),
            $this->renderClassMap(
                'identityType', 'string',
                fn(MapWritePlan $write): string => $this->context->identityTypeLiteral($write->map),
                [
                    '$__type = $__map[$entity::class] ?? null;',
                    'if ($__type === null) {',
                    "    throw new \\RuntimeException('Unsupported entity for identityType: ' . \$entity::class);",
                    '}',
                    'return $__type;',
                ],
            ),
            $this->renderClassMap(
                'persistMissingIdPolicy', 'string',
                fn(MapWritePlan $write): string => var_export($this->context->methods($write->map)->persistMissingId, true),
                [
                    '$__method = $__map[$entity::class] ?? null;',
                    'if ($__method === null) {',
                    "    return 'error';",
                    '}',
                    'return $this->{$__method}();',
                ],
            ),
            $this->renderClassMap(
                'snapshotEntity', 'array',
                fn(MapWritePlan $write): string => var_export($this->context->methods($write->map)->snapshot, true),
                [
                    '$__method = $__map[$entity::class] ?? null;',
                    'if ($__method === null) {',
                    "    throw new \\RuntimeException('Unsupported entity for snapshot: ' . \$entity::class);",
                    '}',
                    'return $this->{$__method}($entity);',
                ],
            ),
            $this->renderClassMap(
                'supportsFieldUpdate', 'bool',
                static fn(MapWritePlan $write): ?string => $write->update === null
                    ? null : var_export($write->update->partialSnapshot !== null, true),
                ['return $__map[$entity::class] ?? false;'],
            ),
            $this->renderClassMap(
                'updateFieldsAllowlist', '?array',
                static fn(MapWritePlan $write): ?string => $write->update === null
                    ? null : WriteStateRenderer::renderFieldMask($write->fields->allowlist),
                ['return $__map[$entity::class] ?? null;'],
            ),
        ];
    }

    private function renderMutation(bool $insert): string
    {
        $name = $insert ? 'insertGraph' : 'deleteGraph';
        $lines = [];
        foreach ($this->plan->operations as $write) {
            $resultMap = $write->map;
            if (($insert ? $write->insert : $write->delete) === null) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $names = $this->context->methods($resultMap);
            $method = $insert ? $names->insertGraph : $names->deleteGraph;
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity{$this->policy->argument});";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for {$name}: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$name}(object \$entity{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateGraph(): string
    {
        $partial = ['if ($fields !== null) {'];
        $full = [];
        foreach ($this->plan->operations as $write) {
            if ($write->fullUpdateMethod === null) {
                continue;
            }
            $type = '\\' . ltrim($write->map->getType(), '\\');
            $test = "if (\$entity::class === {$type}::class) {";
            $partial[] = "    {$test}";
            $partial[] = $write->partialUpdateMethod === null
                ? "        throw new \\RuntimeException('Partial update requires an update statement for ' . \$entity::class);"
                : "        return \$this->{$write->partialUpdateMethod}(\$entity, \$fields{$this->policy->argument});";
            $partial[] = '    }';
            $full[] = $test;
            $full[] = "    \$this->{$write->fullUpdateMethod}(\$entity{$this->policy->argument});";
            $full[] = '    return null;';
            $full[] = '}';
        }
        $lines = [...$partial, '}', ...$full];
        $lines[] = "throw new \\RuntimeException('Unsupported entity for updateGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function updateGraph(object \$entity, ?array \$fields = null{$this->policy->parameter}): ?array
    {
{$body}
    }
PHP;
    }

    private function renderOrphanDispatch(bool $byOwner): string
    {
        $name = $byOwner ? 'removeOrphansByOwner' : 'removeOrphans';
        $items = $byOwner ? '' : ', iterable $items';
        $argument = $byOwner ? '$owner' : '$items';
        $lines = [];
        foreach ($this->plan->operations as $write) {
            $map = $write->map;
            $relations = $write->relations;
            $steps = $byOwner ? $relations->orphanOwners : $relations->orphanItems;
            $owner = '\\' . ltrim($map->getType(), '\\');
            foreach ($steps as $method => $step) {
                $prop = var_export($step->relation->getProperty(), true);
                $lines[] = "if (\$owner::class === {$owner}::class && \$relation === {$prop}) {";
                $lines[] = "    \$this->{$method}({$argument}{$this->policy->argument});";
                $lines[] = '    return;';
                $lines[] = '}';
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$owner::class . '::' . \$relation);";
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$name}(object \$owner, string \$relation{$items}{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceExtractId(): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($this->plan->operations as $write) {
            $resultMap = $write->map;
            $idProperties = $resultMap->getIdProperties();
            if ($idProperties === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $lines[] = '    ' . var_export($entityClass, true) . ' => static function(object $entity): mixed {';
            $scope = new MethodScope(['entity']);
            if (count($idProperties) === 1) {
                $idProperty = $idProperties[0];
                $readExpr = $this->access->renderIdentityRead($resultMap, '$entity', $idProperty);
                $lines[] = "        return {$readExpr};";
            } else {
                $parts = [];
                foreach ($idProperties as $index => $idProperty) {
                    $var = $scope->fresh('id' . $index);
                    $readExpr = $this->access->renderIdentityRead($resultMap, '$entity', $idProperty);
                    $lines[] = "        {$var} = {$readExpr};";
                    $lines[] = "        if ({$var} === null || {$var} === '' || {$var} === 0) {";
                    $lines[] = "            return null;";
                    $lines[] = "        }";
                    $parts[] = $var;
                }
                $joined = implode(', ', $parts);
                $lines[] = "        return [{$joined}];";
            }
            $lines[] = '    },';
        }
        $lines[] = '];';
        $lines[] = '$__fn = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__fn === null) {';
        $lines[] = '    return null;';
        $lines[] = '}';
        $lines[] = 'return $__fn($entity);';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function extractId(object \$entity): mixed
    {
{$body}
    }
PHP;
    }

    /**
     * Null omits a class from the table. Each method owns its missing-class contract.
     * @param \Closure(MapWritePlan):?string $entry
     * @param list<string> $result
     */
    private function renderClassMap(string $name, string $returnType, \Closure $entry, array $result): string
    {
        $lines = ['static $__map = ['];
        foreach ($this->plan->operations as $write) {
            $value = $entry($write);
            if ($value !== null) {
                $class = var_export(ltrim($write->map->getType(), '\\'), true);
                $lines[] = "    {$class} => {$value},";
            }
        }
        $lines[] = '];';
        $body = CodeWriter::fromLines([...$lines, ...$result], baseIndent: 8);
        return <<<PHP
    public function {$name}(object \$entity): {$returnType}
    {
{$body}
    }
PHP;
    }
}
