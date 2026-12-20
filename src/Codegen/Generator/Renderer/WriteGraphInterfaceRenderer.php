<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\WriteGraphPlan;

/** @internal Route the untyped WriteGraphMapper contract to concrete entity methods. */
final readonly class WriteGraphInterfaceRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private MapperWritePlan $plan,
    ) {}

    /** @return list<string> */
    public function render(MapperIr $mapper): array
    {
        $graph = $this->plan->graph;
        return [
            $this->renderMutation($mapper, insert: true),
            $this->renderInterfaceUpdateGraph($mapper, $graph),
            $this->renderMutation($mapper, insert: false),
            $this->renderOrphanDispatch($mapper, $graph->orphanItems, byOwner: false),
            $this->renderOrphanDispatch($mapper, $graph->orphanOwners, byOwner: true),
            $this->renderInterfaceExtractId($mapper),
            $this->renderInterfaceIdentityType($mapper),
            $this->renderInterfacePersistMissingIdPolicy($mapper),
            $this->renderInterfaceSnapshotEntity($mapper),
            $this->renderInterfaceSupportsFieldUpdate($mapper),
            $this->renderInterfaceUpdateFieldsAllowlistUnified($mapper),
        ];
    }

    private function renderMutation(MapperIr $mapper, bool $insert): string
    {
        $name = $insert ? 'insertGraph' : 'deleteGraph';
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (($insert ? $resultMap->getInsertIds() : $resultMap->getDeleteIds()) === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $names = $this->context->methods($resultMap);
            $method = $insert ? $names->insertGraph : $names->deleteGraph;
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for {$name}: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$name}(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateGraph(MapperIr $mapper, WriteGraphPlan $graph): string
    {
        $lines = [];
        $lines[] = 'if ($fields !== null) {';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            if ($resultMap->getUpdateIds() === []) {
                if (isset($graph->relationUpdates[$resultMap->getId()])) {
                    $lines[] = "    if (\$entity::class === {$entityType}::class) {";
                    $lines[] = "        throw new \\RuntimeException('Partial update requires an update statement for ' . \$entity::class);";
                    $lines[] = "    }";
                }
                continue;
            }
            if (isset($graph->partialRelationUpdates[$resultMap->getId()])) {
                $method = $this->context->methods($resultMap)->updateGraphFields;
            } else {
                $method = $this->context->methods($resultMap)->updateFields;
            }
            $lines[] = "    if (\$entity::class === {$entityType}::class) {";
            $lines[] = "        return \$this->{$method}(\$entity, \$fields);";
            $lines[] = "    }";
        }
        $lines[] = '}';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $hasUpdate = $resultMap->getUpdateIds() !== [];
            $hasOwnedUpdates = isset($graph->relationUpdates[$resultMap->getId()]);
            if (!$hasUpdate && !$hasOwnedUpdates) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $hasOwnedUpdates
                ? $this->context->methods($resultMap)->updateGraph
                : $this->context->methods($resultMap)->updateSelf;
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return null;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for updateGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function updateGraph(object \$entity, ?array \$fields = null): ?array
    {
{$body}
    }
PHP;
    }

    /** @param array<string, list<RelationMapIr>> $relations */
    private function renderOrphanDispatch(MapperIr $mapper, array $relations, bool $byOwner): string
    {
        $name = $byOwner ? 'removeOrphansByOwner' : 'removeOrphans';
        $items = $byOwner ? '' : ', iterable $items';
        $argument = $byOwner ? '$owner' : '$items';
        $lines = [];
        foreach ($relations as $id => $collection) {
            $map = $mapper->getResultMap($id) ?? throw new \LogicException("Missing resultMap '{$id}'");
            $owner = '\\' . ltrim($map->getType(), '\\');
            foreach ($collection as $relation) {
                $property = $relation->getProperty();
                $method = $byOwner
                    ? GeneratedNames::orphanRemoval($map->getType(), $property, byOwner: true)
                    : GeneratedNames::orphanRemoval($map->getType(), $property);
                $prop = var_export($property, true);
                $lines[] = "if (\$owner::class === {$owner}::class && \$relation === {$prop}) {";
                $lines[] = "    \$this->{$method}({$argument});";
                $lines[] = '    return;';
                $lines[] = '}';
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$owner::class . '::' . \$relation);";
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$name}(object \$owner, string \$relation{$items}): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceExtractId(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $idProperties = $resultMap->getIdProperties();
            if ($idProperties === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $lines[] = '    ' . var_export($entityClass, true) . ' => static function(object $entity): mixed {';
            $scope = new MethodScope(['entity']);
            $paths = new MappedPathRenderer($this->context, $this->access, $scope);
            if (count($idProperties) === 1) {
                $idProperty = $idProperties[0];
                $readExpr = $paths->render($mapper, $resultMap, '$entity', $idProperty);
                $lines[] = "        return {$readExpr};";
            } else {
                $parts = [];
                foreach ($idProperties as $index => $idProperty) {
                    $var = $scope->fresh('id' . $index);
                    $readExpr = $paths->render($mapper, $resultMap, '$entity', $idProperty);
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

    private function renderInterfacePersistMissingIdPolicy(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $method = $this->context->methods($resultMap)->persistMissingId;
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    return 'error';";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}();';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function persistMissingIdPolicy(object \$entity): string
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceIdentityType(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $identityType = $this->context->identityTypeLiteral($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $identityType . ',';
        }
        $lines[] = '];';
        $lines[] = '$__type = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__type === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for identityType: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $__type;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function identityType(object \$entity): string
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceSnapshotEntity(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $method = $this->context->methods($resultMap)->snapshot;
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for snapshot: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}($entity);';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function snapshotEntity(object \$entity): array
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceSupportsFieldUpdate(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $supported = $this->plan->operations[$resultMap->getId()]->fields->fullOnlyStatement === null ? 'true' : 'false';
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $supported . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? false;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function supportsFieldUpdate(object \$entity): bool
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateFieldsAllowlistUnified(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $literal = WriteStateRenderer::renderFieldMask($this->plan->operations[$resultMap->getId()]->fields->allowlist);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $literal . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? null;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function updateFieldsAllowlist(object \$entity): ?array
    {
{$body}
    }
PHP;
    }
}
