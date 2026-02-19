<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class WriteGraphRenderer
{
    private const int DEFAULT_BATCH_CHUNK = 1000;
    private int $embeddableCounter = 0;

    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper): array
    {
        $this->embeddableCounter = 0;
        $methods = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            $insertIds = $resultMap->getInsertIds();
            if ($insertIds !== []) {
                $methods[] = $this->renderInsertGraph($mapper, $resultMap, $insertIds);
            }
            $updateIds = $resultMap->getUpdateIds();
            $hasOwnedUpdates = $this->hasOwnedUpdates($mapper, $resultMap);
            if ($this->shouldRenderUpdateGraph($updateIds, $hasOwnedUpdates)) {
                $methods[] = $this->renderUpdateGraph($mapper, $resultMap, $updateIds);
            }
            if ($updateIds !== [] && $hasOwnedUpdates) {
                $methods[] = $this->renderUpdateGraphFields($mapper, $resultMap, $updateIds);
            }
            if ($updateIds !== []) {
                $methods[] = $this->renderUpdateSelf($mapper, $resultMap, $updateIds);
                $methods[] = $this->renderUpdateFields($mapper, $resultMap, $updateIds);
                $methods[] = $this->renderSupportsUpdateFields($mapper, $resultMap, $updateIds);
                $methods[] = $this->renderUpdateFieldsAllowlist($mapper, $resultMap, $updateIds);
            }
            $methods[] = $this->renderPersistMissingId($resultMap);
            $methods[] = $this->renderSnapshot($mapper, $resultMap, $updateIds);
            $deleteIds = $resultMap->getDeleteIds();
            if ($deleteIds !== []) {
                $methods[] = $this->renderDeleteGraph($mapper, $resultMap, $deleteIds);
            }
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval()) {
                    continue;
                }
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $orphanByOwnerId = $relation->getOrphanRemovalByOwnerId();
                if ($orphanByOwnerId !== null) {
                    $statement = $this->requireStatement($mapper, $orphanByOwnerId, StatementIr::KIND_DELETE);
                    $methods[] = $this->renderOrphanRemovalByOwnerMethod($mapper, $resultMap, $relation, $statement);
                }
                $target = $this->resolveRelationTargetMap($mapper, $relation);
                $deleteBatchId = $relation->getDeleteBatchId();
                if ($deleteBatchId === null && ($target === null || $target->getDeleteIds() === [])) {
                    continue;
                }
                $methods[] = $this->renderOrphanRemovalMethod($resultMap, $relation, $target);
            }
        }
        return $methods;
    }

    /**
     * @return string[]
     */
    public function renderInterfaceMethods(MapperIr $mapper): array
    {
        if (!$this->shouldImplementInterface($mapper)) {
            return [];
        }
        $methods = [];
        $methods[] = $this->renderInterfaceInsertGraph($mapper);
        $methods[] = $this->renderInterfaceUpdateGraph($mapper);
        $methods[] = $this->renderInterfaceDeleteGraph($mapper);
        $methods[] = $this->renderInterfaceRemoveOrphans($mapper);
        $methods[] = $this->renderInterfaceRemoveOrphansByOwner($mapper);
        $methods[] = $this->renderInterfaceExtractId($mapper);
        $methods[] = $this->renderInterfaceIdentityType($mapper);
        $methods[] = $this->renderInterfacePersistMissingIdPolicy($mapper);
        $methods[] = $this->renderInterfaceSnapshotEntity($mapper);
        $methods[] = $this->renderInterfaceSupportsFieldUpdate($mapper);
        $methods[] = $this->renderInterfaceUpdateFieldsAllowlistUnified($mapper);
        return $methods;
    }

    public function shouldImplementInterface(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getInsertIds() !== []) {
                return true;
            }
            if ($resultMap->getUpdateIds() !== []) {
                return true;
            }
            if ($resultMap->getDeleteIds() !== []) {
                return true;
            }
        }
        return false;
    }

    private function batchChunkSize(RelationMapIr $relation): int
    {
        return $relation->getBatchChunk() ?? self::DEFAULT_BATCH_CHUNK;
    }

    /**
     * @return string[]
     */
    private function renderBatchChunkCall(
        string $itemsVar,
        string $method,
        int $chunkSize,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat('    ', $indent);
        $chunkVar = '$__chunk' . $counter;
        $countVar = '$__chunkCount' . $counter;
        $itemVar = '$__chunkItem' . $counter;
        $lines = [];
        $lines[] = "{$pad}if (is_iterable({$itemsVar})) {";
        $lines[] = "{$pad}    {$chunkVar} = [];";
        $lines[] = "{$pad}    {$countVar} = 0;";
        $lines[] = "{$pad}    foreach ({$itemsVar} as {$itemVar}) {";
        $lines[] = "{$pad}        {$chunkVar}[] = {$itemVar};";
        $lines[] = "{$pad}        {$countVar}++;";
        $lines[] = "{$pad}        if ({$countVar} === {$chunkSize}) {";
        $lines[] = "{$pad}            \$this->{$method}({$chunkVar});";
        $lines[] = "{$pad}            {$chunkVar} = [];";
        $lines[] = "{$pad}            {$countVar} = 0;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    if ({$chunkVar} !== []) {";
        $lines[] = "{$pad}        \$this->{$method}({$chunkVar});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /**
     * @param string[] $insertIds
     */
    private function renderInsertGraph(MapperIr $mapper, ResultMapIr $resultMap, array $insertIds): string
    {
        $primaryId = $insertIds[0] ?? null;
        if ($primaryId === null) {
            throw new \RuntimeException('Insert statements list must not be empty.');
        }
        $statement = $this->requireStatement($mapper, $primaryId, StatementIr::KIND_INSERT);
        $methodName = $this->context->insertGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->renderIdentityKeyLines($mapper, $resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['insert_before'], true)
        );

        $needsInsertResult = $this->needsInsertResult($resultMap, $statement);
        $call = $this->renderStatementCall($mapper, $statement, $resultMap, $entityVar, $needsInsertResult);
        $lines = array_merge($lines, $call);

        if ($resultMap->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED) {
            $idProperty = $this->resultMapIdProperty($resultMap);
            if ($idProperty !== null) {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $idProperty);
                $propExpr = var_export($idProperty, true);
                $lines[] = "\$__id = {$readExpr};";
                $lines[] = "if (\$__id === null || \$__id === 0 || \$__id === '') {";
                if ($needsInsertResult) {
                    $lines[] = "    \\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$entityVar}, {$propExpr}, \$__insertResult);";
                } else {
                    $lines[] = "    throw new \\RuntimeException('Generated id was not assigned for {$methodName}');";
                }
                $lines[] = "}";
            }
        }

        if (count($insertIds) > 1) {
            foreach (array_slice($insertIds, 1) as $insertId) {
                $extra = $this->requireStatement($mapper, $insertId, StatementIr::KIND_INSERT);
                $lines = array_merge(
                    $lines,
                    $this->renderStatementCall($mapper, $extra, $resultMap, $entityVar, false)
                );
            }
        }
        if ($identityKeyLines !== null) {
            $lines = array_merge($lines, $identityKeyLines);
            $lines[] = "if (\$__key !== null) {";
            $lines[] = "    \$this->identityPut({$identityTypeLiteral}, \$__key, {$entityVar});";
            $lines[] = "}";
        }

        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['insert_after'], true)
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkInsertRelations($mapper, $resultMap, $entityVar)
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateGraph(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_before'])
        );
        if ($updateIds !== []) {
            $updateMethod = $this->context->updateSelfMethodName($resultMap);
            $lines[] = "\$this->{$updateMethod}({$entityVar});";
        }
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_after'])
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkUpdateRelations($mapper, $resultMap, $entityVar)
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateGraphFields(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateGraphFieldsMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $fieldsVar = '$fields';
        $updateMethod = $this->context->updateFieldsMethodName($resultMap);

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_before'])
        );
        $lines[] = "\$this->{$updateMethod}({$entityVar}, {$fieldsVar});";
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_after'])
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkUpdateRelations($mapper, $resultMap, $entityVar)
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderSupportsUpdateFields(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->supportsUpdateFieldsMethodName($resultMap);
        $supported = 'true';
        foreach ($updateIds as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
            if (!$this->statementHasParam($statement, 'fields')) {
                $supported = 'false';
                break;
            }
        }

        return <<<PHP
    public function {$methodName}(): bool
    {
        return {$supported};
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateFieldsAllowlist(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateFieldsAllowlistMethodName($resultMap);
        $items = $this->buildUpdateAllowlistItems($mapper, $resultMap, $updateIds);
        $body = $items === [] ? 'return [];' : 'return [' . implode(', ', $items) . '];';

        return <<<PHP
    public function {$methodName}(): array
    {
        {$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    /**
     * @param string[] $updateIds
     * @return string[]
     */
    private function buildUpdateAllowlistItems(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): array
    {
        $items = [];
        $seen = [];
        foreach ($updateIds as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
            foreach ($this->buildUpdateAllowlistItemsForStatement($mapper, $resultMap, $statement) as $item) {
                if (isset($seen[$item])) {
                    continue;
                }
                $seen[$item] = true;
                $items[] = var_export($item, true) . ' => true';
            }
        }
        return $items;
    }

    /**
     * @return string[]
     */
    private function buildUpdateAllowlistItemsForStatement(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        StatementIr $statement
    ): array {
        $items = [];
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap !== null) {
            foreach ($writeMap->getFields() as $field) {
                $write = $field->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $items[] = $field->getProperty();
            }
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                $write = $embeddable->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                if ($embeddableMap === null) {
                    continue;
                }
                $prefix = $embeddable->getColumnPrefix() ?? '';
                foreach ($embeddableMap->getFields() as $field) {
                    $items[] = $prefix . $field->getColumn();
                }
            }
            return $items;
        }
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                continue;
            }
            $items[] = $field->getProperty();
        }
        return $items;
    }

    /**
     * @param string[] $updateIds
     */
    private function shouldRenderUpdateGraph(array $updateIds, bool $hasOwnedUpdates): bool
    {
        return $updateIds !== [] || $hasOwnedUpdates;
    }

    private function hasOwnedUpdates(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        foreach ($relations as $relation) {
            if ($relation->getOwnership() === RelationMapIr::OWNERSHIP_LINK) {
                return true;
            }
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $relation->getUpdateBatchId() !== null) {
                return true;
            }
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target !== null && $target->getUpdateIds() !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateSelf(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateSelfMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $statements = [];
        foreach ($updateIds as $updateId) {
            $statements[] = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
        }

        $optimisticStatement = null;
        foreach ($statements as $statement) {
            if ($statement->isOptimisticLock()) {
                if ($optimisticStatement !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimisticStatement = $statement;
            }
        }

        $versionProperty = $optimisticStatement?->getVersionProperty();
        $versionReadExpr = null;
        $versionAssignLine = null;
        if ($optimisticStatement !== null && $versionProperty !== null) {
            $versionReadExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $versionProperty);
            $versionAssignLine = $this->renderAssignLine($mapper, $resultMap, $entityVar, $versionProperty, '$__version + 1');
        }

        $lines = [];
        if ($optimisticStatement !== null && $versionReadExpr !== null) {
            $lines[] = "\$__version = {$versionReadExpr};";
        }

        foreach ($statements as $statement) {
            $extraArgs = [];
            if ($this->statementHasParam($statement, 'fields')) {
                $extraArgs['fields'] = $this->renderDefaultUpdateFields($mapper, $statement, $resultMap);
            }
            if ($statement === $optimisticStatement) {
                $lines = array_merge($lines, $this->renderStatementCallWithTarget(
                    $mapper,
                    $statement,
                    $resultMap,
                    $entityVar,
                    '$this->dataAccess',
                    true,
                    $extraArgs
                ));
                $lines = array_merge($lines, $this->renderOptimisticLockCheck($entityVar, $statement));
                if ($versionAssignLine !== null) {
                    $lines[] = $versionAssignLine;
                }
            } else {
                $lines = array_merge($lines, $this->renderStatementCall(
                    $mapper,
                    $statement,
                    $resultMap,
                    $entityVar,
                    false,
                    $extraArgs
                ));
            }
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateFields(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateFieldsMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $statements = [];
        foreach ($updateIds as $updateId) {
            $statements[] = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
        }

        $optimisticStatement = null;
        foreach ($statements as $statement) {
            if ($statement->isOptimisticLock()) {
                if ($optimisticStatement !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimisticStatement = $statement;
            }
        }

        foreach ($statements as $statement) {
            if (!$this->statementHasParam($statement, 'fields')) {
                $statementId = $statement->getId();
                $lines = ["throw new \\RuntimeException(\"Partial update requires 'fields' param for {$statementId}.\");"];
                $body = CodeWriter::fromLines($lines);
                return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): void
    {
{$body}
    }
PHP;
            }
        }

        $versionProperty = $optimisticStatement?->getVersionProperty();
        $versionReadExpr = null;
        $versionAssignLine = null;
        if ($optimisticStatement !== null && $versionProperty !== null) {
            $versionReadExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $versionProperty);
            $versionAssignLine = $this->renderAssignLine($mapper, $resultMap, $entityVar, $versionProperty, '$__version + 1');
        }

        $lines = [
            'if ($fields === []) {',
            '    return;',
            '}',
        ];
        if ($optimisticStatement !== null && $versionProperty !== null) {
            $propExpr = var_export($versionProperty, true);
            $lines[] = "if (!array_key_exists({$propExpr}, \$fields)) {";
            $lines[] = "    \$fields[{$propExpr}] = true;";
            $lines[] = "}";
        }
        if ($optimisticStatement !== null && $versionReadExpr !== null) {
            $lines[] = "\$__version = {$versionReadExpr};";
        }

        foreach ($statements as $idx => $statement) {
            $allowed = $this->buildUpdateAllowlistItemsForStatement($mapper, $resultMap, $statement);
            if ($allowed !== []) {
                $lines[] = "\$__fields{$idx} = array_intersect_key(\$fields, [" . implode(', ', array_map(static fn(string $name): string => var_export($name, true) . ' => true', $allowed)) . "]);";
                $lines[] = "if (\$__fields{$idx} !== []) {";
                $fieldsVar = "\$__fields{$idx}";
            } else {
                $fieldsVar = '$fields';
            }

            $extraArgs = ['fields' => $fieldsVar];
            if ($statement === $optimisticStatement) {
                $lines = array_merge(
                    $lines,
                    $this->renderStatementCallWithTarget(
                        $mapper,
                        $statement,
                        $resultMap,
                        $entityVar,
                        '$this->dataAccess',
                        true,
                        $extraArgs
                    ),
                    $this->renderOptimisticLockCheck($entityVar, $statement)
                );
                if ($versionAssignLine !== null) {
                    $lines[] = $versionAssignLine;
                }
            } else {
                $lines = array_merge(
                    $lines,
                    $this->renderStatementCall($mapper, $statement, $resultMap, $entityVar, false, $extraArgs)
                );
            }
            if ($allowed !== []) {
                $lines[] = "}";
            }
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): void
    {
{$body}
    }
PHP;
    }

    private function renderPersistMissingId(ResultMapIr $resultMap): string
    {
        $methodName = $this->context->persistMissingIdMethodName($resultMap);
        $mode = $resultMap->getPersistMissingId();
        $modeExpr = var_export($mode, true);

        return <<<PHP
    public function {$methodName}(): string
    {
        return {$modeExpr};
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderSnapshot(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->snapshotMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $properties = [];
        if ($updateIds !== []) {
            $seen = [];
            foreach ($updateIds as $updateId) {
                $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
                $writeMap = $this->resolveWriteMap($mapper, $statement);
                if ($writeMap !== null) {
                    foreach ($writeMap->getFields() as $field) {
                        $write = $field->getWrite();
                        if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                            continue;
                        }
                        $key = $field->getProperty();
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $properties[$key] = $key;
                    }
                    foreach ($writeMap->getEmbeddables() as $embeddable) {
                        $write = $embeddable->getWrite();
                        if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                            continue;
                        }
                        $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                        if ($embeddableMap === null) {
                            continue;
                        }
                        $prefix = $embeddable->getColumnPrefix() ?? '';
                        foreach ($embeddableMap->getFields() as $field) {
                            $column = $prefix . $field->getColumn();
                            if (isset($seen[$column])) {
                                continue;
                            }
                            $seen[$column] = true;
                            $properties[$column] = $embeddable->getProperty() . '.' . $field->getProperty();
                        }
                    }
                } else {
                    foreach ($resultMap->getFields() as $field) {
                        if ($field->getKind() === FieldMapIr::KIND_ID) {
                            continue;
                        }
                        $key = $field->getProperty();
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $properties[$key] = $key;
                    }
                }
            }
        } else {
            foreach ($resultMap->getFields() as $field) {
                $properties[$field->getProperty()] = $field->getProperty();
            }
        }

        $lines = [];
        if ($properties === []) {
            $lines[] = 'return [];';
        } else {
            $lines[] = 'return [';
            foreach ($properties as $key => $property) {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = '    ' . var_export($key, true) . ' => ' . $readExpr . ',';
            }
            $lines[] = '];';
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): array
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $deleteIds
     */
    private function renderDeleteGraph(MapperIr $mapper, ResultMapIr $resultMap, array $deleteIds): string
    {
        $methodName = $this->context->deleteGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->renderIdentityKeyLines($mapper, $resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['delete_before'], false)
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkDeleteRelations($mapper, $resultMap, $entityVar)
        );
        $lines = array_merge(
            $lines,
            $this->renderDetachRelations($mapper, $resultMap, $entityVar, $ownedPlan['detach'])
        );
        foreach ($deleteIds as $deleteId) {
            $statement = $this->requireStatement($mapper, $deleteId, StatementIr::KIND_DELETE);
            $lines = array_merge($lines, $this->renderStatementCall($mapper, $statement, $resultMap, $entityVar, false));
        }
        if ($identityKeyLines !== null) {
            $lines = array_merge($lines, $identityKeyLines);
            $lines[] = "if (\$__key !== null) {";
            $lines[] = "    \$this->identityRemove({$identityTypeLiteral}, \$__key);";
            $lines[] = "}";
        }
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['delete_after'], false)
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderOrphanRemovalMethod(
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        ?ResultMapIr $targetMap
    ): string {
        $methodName = $this->context->orphanRemovalMethodName($ownerMap, $relation->getProperty());
        $deleteBatchId = $relation->getDeleteBatchId();

        $lines = [];
        if ($deleteBatchId !== null) {
            $lines = array_merge(
                $lines,
                $this->renderBatchChunkCall('$items', $deleteBatchId, $this->batchChunkSize($relation), 1)
            );
        } else {
            if ($targetMap === null) {
                throw new \RuntimeException(
                    "Orphan removal for '{$relation->getProperty()}' requires delete or deleteBatch"
                );
            }
            $childMethod = $this->context->deleteGraphMethodName($targetMap);
            $lines[] = "foreach (\$items as \$item) {";
            $lines[] = "    if (\$item === null) {";
            $lines[] = "        continue;";
            $lines[] = "    }";
            $lines[] = "    \$this->{$childMethod}(\$item);";
            $lines[] = "}";
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}(iterable \$items): void
    {
{$body}
    }
PHP;
    }

    private function renderOrphanRemovalByOwnerMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        StatementIr $statement
    ): string {
        $methodName = $this->context->orphanRemovalByOwnerMethodName($ownerMap, $relation->getProperty());
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = $this->renderRelationStatementCall($mapper, $statement, $ownerMap, $ownerVar, null, null);
        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$ownerType} \$owner): void
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderOwnedRelations(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations,
        bool $isInsert
    ): array {
        $lines = [];
        $counter = 0;
        foreach ($relations as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target === null) {
                continue;
            }
            $childMethod = $isInsert
                ? $this->context->insertGraphMethodName($target)
                : $this->context->deleteGraphMethodName($target);
            $counter++;
            $relVar = '$__rel' . $counter;
            $itemVar = '$__item' . $counter;
            $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
            $lines[] = "{$relVar} = {$readExpr};";
            if ($isInsert && $relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $insertBatchId = $relation->getInsertBatchId();
                if ($insertBatchId !== null) {
                    $lines = array_merge(
                        $lines,
                        $this->renderBatchChunkCall($relVar, $insertBatchId, $this->batchChunkSize($relation), $counter)
                    );
                    continue;
                }
            }
            if (!$isInsert && $relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $deleteBatchId = $relation->getDeleteBatchId();
                if ($deleteBatchId !== null) {
                    $lines = array_merge(
                        $lines,
                        $this->renderBatchChunkCall($relVar, $deleteBatchId, $this->batchChunkSize($relation), $counter)
                    );
                    continue;
                }
            }
            $hasTargetOp = $isInsert
                ? $target->getInsertIds() !== []
                : $target->getDeleteIds() !== [];
            if (!$hasTargetOp) {
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                    $lines[] = "    \$this->{$childMethod}({$relVar});";
                $lines[] = "}";
                continue;
            }
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = "            continue;";
            $lines[] = "        }";
            $lines[] = "        \$this->{$childMethod}({$itemVar});";
            $lines[] = "    }";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderOwnedUpdates(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations
    ): array {
        $lines = [];
        $counter = 0;
        foreach ($relations as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target === null) {
                continue;
            }
            $counter++;
            $relVar = '$__rel' . $counter;
            $itemVar = '$__item' . $counter;
            $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
            $lines[] = "{$relVar} = {$readExpr};";
            $updateBatchId = $relation->getKind() === RelationMapIr::KIND_COLLECTION
                ? $relation->getUpdateBatchId()
                : null;
            if ($updateBatchId !== null) {
                $lines = array_merge(
                    $lines,
                    $this->renderBatchChunkCall($relVar, $updateBatchId, $this->batchChunkSize($relation), $counter)
                );
                continue;
            }
            if ($target->getUpdateIds() === []) {
                continue;
            }
            $childMethod = $this->context->updateGraphMethodName($target);
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                $lines[] = "    \$this->{$childMethod}({$relVar});";
                $lines[] = "}";
                continue;
            }
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = "            continue;";
            $lines[] = "        }";
            $lines[] = "        \$this->{$childMethod}({$itemVar});";
            $lines[] = "    }";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderDetachRelations(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations
    ): array
    {
        $lines = [];
        $counter = 0;
        foreach ($relations as $relation) {
            $detachId = $relation->getDetachId();
            $detachBatchId = $relation->getDetachBatchId();
            if ($detachId === null && $detachBatchId === null) {
                continue;
            }
            if ($detachBatchId !== null && $relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $counter++;
                $relVar = '$__rel' . $counter;
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
                $lines[] = "{$relVar} = {$readExpr};";
                $lines = array_merge(
                    $lines,
                    $this->renderBatchChunkCall($relVar, $detachBatchId, $this->batchChunkSize($relation), $counter)
                );
                continue;
            }
            if ($detachId === null) {
                continue;
            }
            $statement = $this->requireDetachStatement($mapper, $detachId);
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
            if (!$needsChild) {
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
                continue;
            }
            if ($target === null) {
                throw new \RuntimeException(
                    "Detach statement '{$detachId}' requires relation '{$relation->getProperty()}' to define resultMap"
                );
            }
            $counter++;
            $relVar = '$__rel' . $counter;
            $itemVar = '$__item' . $counter;
            $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
            $childVar = $relation->getKind() === RelationMapIr::KIND_ASSOCIATION ? $relVar : $itemVar;
            [$specs, ] = $this->relationStatementArgSpecs(
                $mapper,
                $statement,
                $resultMap,
                $entityVar,
                $target,
                $childVar
            );
            [$ownerSetup, $args] = $this->splitRelationArgSpecs($specs, $counter);
            foreach ($ownerSetup as $line) {
                $lines[] = $line;
            }
            $argsList = $this->context->renderArgsListFromStrings($args);
            $method = $statement->getId();
            $lines[] = "{$relVar} = {$readExpr};";
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                $lines[] = "    \$this->{$method}({$argsList});";
                $lines[] = "}";
                continue;
            }
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = "            continue;";
            $lines[] = "        }";
            $lines[] = "        \$this->{$method}({$argsList});";
            $lines[] = "    }";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @return RelationMapIr[]
     */
    private function collectLinkRelations(ResultMapIr $resultMap): array
    {
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        $links = [];
        foreach ($relations as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                continue;
            }
            $links[] = $relation;
        }
        return $links;
    }

    /**
     * @return string[]
     */
    private function renderLinkInsertRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $linkId = $relation->getLinkId();
            if ($linkId === null) {
                continue;
            }
            $statement = $this->requireStatement($mapper, $linkId, StatementIr::KIND_INSERT);
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'link'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderLinkUpdateRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
            if ($unlinkByOwnerId !== null) {
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new \RuntimeException("Missing statement '{$unlinkByOwnerId}'");
                }
                $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
                if ($needsChild) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
            }
            $linkId = $relation->getLinkId();
            if ($linkId === null) {
                continue;
            }
            $statement = $this->requireStatement($mapper, $linkId, StatementIr::KIND_INSERT);
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'link'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderLinkDeleteRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
            if ($unlinkByOwnerId !== null) {
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new \RuntimeException("Missing statement '{$unlinkByOwnerId}'");
                }
                $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
                if ($needsChild) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
                continue;
            }
            $unlinkId = $relation->getUnlinkId();
            if ($unlinkId === null) {
                continue;
            }
            $statement = $mapper->getStatement($unlinkId);
            if ($statement === null) {
                throw new \RuntimeException("Missing statement '{$unlinkId}'");
            }
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'unlink'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementLoop(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        StatementIr $statement,
        string $ownerVar,
        ?ResultMapIr $target,
        int $counter,
        string $label
    ): array {
        $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $ownerMap, $target);
        if (!$needsChild) {
            return $this->renderRelationStatementCall($mapper, $statement, $ownerMap, $ownerVar, null, null);
        }
        if ($target === null) {
            throw new \RuntimeException(
                "{$label} statement '{$statement->getId()}' requires relation '{$relation->getProperty()}' to define resultMap"
            );
        }
        $lines = [];
        $relVar = '$__rel' . $counter;
        $itemVar = '$__item' . $counter;
        $readExpr = $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $relation->getProperty());
        $childVar = $relation->getKind() === RelationMapIr::KIND_ASSOCIATION ? $relVar : $itemVar;
        [$specs, ] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            $ownerVar,
            $target,
            $childVar
        );
        [$ownerSetup, $args] = $this->splitRelationArgSpecs($specs, $counter);
        foreach ($ownerSetup as $line) {
            $lines[] = $line;
        }
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $statement->getId();
        $lines[] = "{$relVar} = {$readExpr};";
        if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
            $lines[] = "if ({$relVar} !== null) {";
            $lines[] = "    \$this->{$method}({$argsList});";
            $lines[] = "}";
            return $lines;
        }
        $lines[] = "if (is_iterable({$relVar})) {";
        $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
        $lines[] = "        if ({$itemVar} === null) {";
        $lines[] = "            continue;";
        $lines[] = "        }";
        $lines[] = "        \$this->{$method}({$argsList});";
        $lines[] = "    }";
        $lines[] = "}";
        return $lines;
    }

    private function relationStatementNeedsChild(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        ?ResultMapIr $childMap
    ): bool {
        [, $needsChild] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            '$__owner',
            $childMap,
            '$__child'
        );
        return $needsChild;
    }

    /**
     * @return array{
     *   insert_before: RelationMapIr[],
     *   insert_after: RelationMapIr[],
     *   delete_before: RelationMapIr[],
     *   delete_after: RelationMapIr[],
     *   detach: RelationMapIr[]
     * }
     */
    private function splitOwnedRelations(ResultMapIr $resultMap): array
    {
        $insertBefore = [];
        $insertAfter = [];
        $deleteBefore = [];
        $deleteAfter = [];
        $detach = [];

        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        foreach ($relations as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            $insertBeforeFlag = $relation->getInsertOrder() === RelationMapIr::INSERT_ORDER_BEFORE;
            if ($insertBeforeFlag) {
                $insertBefore[] = $relation;
            } else {
                $insertAfter[] = $relation;
            }
            if ($relation->getDeleteMode() === RelationMapIr::DELETE_MODE_DETACH) {
                $detach[] = $relation;
                continue;
            }
            if ($insertBeforeFlag) {
                $deleteAfter[] = $relation;
            } else {
                $deleteBefore[] = $relation;
            }
        }

        return [
            'insert_before' => $insertBefore,
            'insert_after' => $insertAfter,
            'delete_before' => $deleteBefore,
            'delete_after' => $deleteAfter,
            'detach' => $detach,
        ];
    }

    /**
     * @return string[]
     */
    private function renderStatementCall(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        bool $captureResult,
        array $extraArgs = []
    ): array {
        return $this->renderStatementCallWithTarget(
            $mapper,
            $statement,
            $resultMap,
            $entityVar,
            '$this',
            $captureResult,
            $extraArgs,
            '$__insertResult'
        );
    }

    /**
     * @return string[]
     */
    private function renderStatementCallWithTarget(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        string $targetExpr,
        bool $captureResult,
        array $extraArgs = [],
        string $resultVar = '$__result'
    ): array {
        $args = $this->renderStatementArgs($mapper, $statement, $resultMap, $entityVar, $extraArgs);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $statement->getId();
        if ($captureResult) {
            return ["{$resultVar} = {$targetExpr}->{$method}({$argsList});"];
        }
        return ["{$targetExpr}->{$method}({$argsList});"];
    }

    /**
     * @return string[]
     */
    private function renderOptimisticLockCheck(string $entityVar, StatementIr $statement): array
    {
        $idLiteral = var_export($statement->getId(), true);
        return [
            '$__count = (int)($__result[\'rowCount\'] ?? 0);',
            'if ($__count === 0) {',
            "    throw new \\Archetype\\Mapper\\OptimisticLockException('Optimistic lock failed for ' . {$entityVar}::class . ' in {$idLiteral}');",
            '}',
        ];
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementCall(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        [$args, ] = $this->relationStatementArgs($mapper, $statement, $ownerMap, $ownerVar, $childMap, $childVar);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $statement->getId();
        return ["\$this->{$method}({$argsList});"];
    }

    /**
     * @return array{0:string[],1:bool}
     */
    private function relationStatementArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        [$specs, $needsChild] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            $ownerVar,
            $childMap,
            $childVar
        );
        $args = [];
        foreach ($specs as $spec) {
            $args[] = $spec['expr'];
        }
        return [$args, $needsChild];
    }

    /**
     * @return array{0:array<int,array{expr:string,needsChild:bool}>,1:bool}
     */
    private function relationStatementArgSpecs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            throw new \RuntimeException(
                "CRUD graph requires interface method for statement '{$statement->getId()}'"
            );
        }
        $paramOrder = $this->context->orderedParams($statement);
        $ownerClass = $this->normalizeClassName($ownerMap->getType());
        $childClass = $childMap !== null ? $this->normalizeClassName($childMap->getType()) : null;
        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramTypes[$param->getName()] = $param->getType();
        }

        $ownerParam = null;
        $childParam = null;
        foreach ($paramOrder as $name) {
            $type = $paramTypes[$name] ?? null;
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $this->normalizeClassName($type->getName());
                if ($typeName === $ownerClass) {
                    if ($ownerParam !== null) {
                        throw new \RuntimeException(
                            "Multiple owner params in statement '{$statement->getId()}'"
                        );
                    }
                    $ownerParam = $name;
                    continue;
                }
                if ($childClass !== null && $typeName === $childClass) {
                    if ($childParam !== null) {
                        throw new \RuntimeException(
                            "Multiple child params in statement '{$statement->getId()}'"
                        );
                    }
                    $childParam = $name;
                    continue;
                }
                throw new \RuntimeException(
                    "Unsupported param type '{$type->getName()}' in statement '{$statement->getId()}'"
                );
            }
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnMap($mapper, $writeMap);
        $writeMapTarget = null;
        $writeMapAmbiguous = false;
        if ($writeMap !== null) {
            $writeMapType = $this->normalizeClassName($writeMap->getType());
            $ownerMatch = $writeMapType === $ownerClass;
            $childMatch = $childClass !== null && $writeMapType === $childClass;
            if ($ownerMatch && $childMatch) {
                $writeParam = $statement->getWriteParam();
                if ($writeParam === $ownerParam) {
                    $writeMapTarget = 'owner';
                } elseif ($writeParam === $childParam) {
                    $writeMapTarget = 'child';
                }
                if ($writeMapTarget === null) {
                    $writeMapAmbiguous = true;
                }
            } elseif ($ownerMatch) {
                $writeMapTarget = 'owner';
            } elseif ($childMatch) {
                $writeMapTarget = 'child';
            }
        }

        $ownerFields = $this->resultMapFieldProperties($ownerMap);
        $childFields = $childMap !== null ? $this->resultMapFieldProperties($childMap) : [];
        $args = [];
        $needsChild = false;
        foreach ($paramOrder as $name) {
            if ($name === $ownerParam) {
                $args[] = ['expr' => $ownerVar, 'needsChild' => false];
                continue;
            }
            if ($name === $childParam) {
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = ['expr' => $childVar, 'needsChild' => true];
                $needsChild = true;
                continue;
            }
            $inOwner = isset($ownerFields[$name]);
            $inChild = $childMap !== null && isset($childFields[$name]);
            if ($inOwner && $inChild) {
                if ($writeMapTarget !== null && isset($writeMapColumns[$name])) {
                    $prop = $writeMapColumns[$name];
                    if ($writeMapTarget === 'owner') {
                        $args[] = [
                            'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $prop),
                            'needsChild' => false,
                        ];
                        continue;
                    }
                    if ($childVar === null) {
                        throw new \RuntimeException(
                            "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                        );
                    }
                    $args[] = [
                        'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $prop),
                        'needsChild' => true,
                    ];
                    $needsChild = true;
                    continue;
                }
                if ($writeMapAmbiguous && isset($writeMapColumns[$name])) {
                    throw new \RuntimeException(
                        "writeMap '{$writeMap->getId()}' is ambiguous for statement '{$statement->getId()}'"
                    );
                }
                throw new \RuntimeException(
                    "Ambiguous param '{$name}' for statement '{$statement->getId()}'"
                );
            }
            if ($inOwner) {
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $name),
                    'needsChild' => false,
                ];
                continue;
            }
            if ($inChild) {
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $name),
                    'needsChild' => true,
                ];
                $needsChild = true;
                continue;
            }
            if ($writeMapTarget !== null && isset($writeMapColumns[$name])) {
                $prop = $writeMapColumns[$name];
                if ($writeMapTarget === 'owner') {
                    $args[] = [
                        'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $prop),
                        'needsChild' => false,
                    ];
                    continue;
                }
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $prop),
                    'needsChild' => true,
                ];
                $needsChild = true;
                continue;
            }
            if ($writeMapAmbiguous && isset($writeMapColumns[$name])) {
                throw new \RuntimeException(
                    "writeMap '{$writeMap->getId()}' is ambiguous for statement '{$statement->getId()}'"
                );
            }
            throw new \RuntimeException(
                "Cannot map param '{$name}' for statement '{$statement->getId()}'"
            );
        }
        return [$args, $needsChild];
    }

    /**
     * @param array<int,array{expr:string,needsChild:bool}> $specs
     * @return array{0:string[],1:string[]}
     */
    private function splitRelationArgSpecs(array $specs, int $counter): array
    {
        $setup = [];
        $args = [];
        $index = 0;
        foreach ($specs as $spec) {
            if ($spec['needsChild']) {
                $args[] = $spec['expr'];
                continue;
            }
            $var = '$__arg' . $counter . '_' . $index;
            $index++;
            $setup[] = "{$var} = {$spec['expr']};";
            $args[] = $var;
        }
        return [$setup, $args];
    }

    /**
     * @return string[]
     */
    private function renderStatementArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        array $extraArgs = []
    ): array {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            throw new \RuntimeException(
                "CRUD graph requires interface method for statement '{$statement->getId()}'"
            );
        }
        $paramOrder = $this->context->orderedParams($statement);
        $entityClass = $this->normalizeClassName($resultMap->getType());
        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramTypes[$param->getName()] = $param->getType();
        }

        $entityParam = null;
        foreach ($paramOrder as $name) {
            $type = $paramTypes[$name] ?? null;
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $this->normalizeClassName($type->getName());
                if ($typeName === $entityClass) {
                    if ($entityParam !== null) {
                        throw new \RuntimeException(
                            "Multiple entity params in statement '{$statement->getId()}'"
                        );
                    }
                    $entityParam = $name;
                } else {
                    throw new \RuntimeException(
                        "Unsupported param type '{$type->getName()}' in statement '{$statement->getId()}'"
                    );
                }
            }
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnMap($mapper, $writeMap);
        $writeMapMatches = false;
        if ($writeMap !== null) {
            $writeMapMatches = $this->normalizeClassName($writeMap->getType()) === $entityClass;
        }

        $fieldProps = $this->resultMapFieldProperties($resultMap);
        $args = [];
        foreach ($paramOrder as $name) {
            if (array_key_exists($name, $extraArgs)) {
                $args[] = $extraArgs[$name];
                continue;
            }
            if ($name === $entityParam) {
                $args[] = $entityVar;
                continue;
            }
            if (isset($fieldProps[$name])) {
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $name);
                continue;
            }
            if ($writeMapMatches && isset($writeMapColumns[$name])) {
                $prop = $writeMapColumns[$name];
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $prop);
                continue;
            }
            throw new \RuntimeException(
                "Cannot map param '{$name}' for statement '{$statement->getId()}'"
            );
        }
        return $args;
    }

    private function statementHasParam(StatementIr $statement, string $name): bool
    {
        return in_array($name, $this->context->orderedParams($statement), true);
    }

    private function renderDefaultUpdateFields(MapperIr $mapper, StatementIr $statement, ResultMapIr $resultMap): string
    {
        $properties = [];
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap !== null) {
            foreach ($writeMap->getFields() as $field) {
                $write = $field->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $properties[$field->getProperty()] = true;
            }
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                $write = $embeddable->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                if ($embeddableMap === null) {
                    continue;
                }
                $prefix = $embeddable->getColumnPrefix() ?? '';
                foreach ($embeddableMap->getFields() as $field) {
                    $column = $prefix . $field->getColumn();
                    $properties[$column] = true;
                }
            }
        } else {
            foreach ($resultMap->getFields() as $field) {
                if ($field->getKind() === FieldMapIr::KIND_ID) {
                    continue;
                }
                $properties[$field->getProperty()] = true;
            }
        }
        $versionProperty = $statement->getVersionProperty();
        if ($statement->isOptimisticLock() && $versionProperty !== null) {
            $properties[$versionProperty] = true;
        }
        if ($properties === []) {
            return '[]';
        }
        $items = [];
        foreach (array_keys($properties) as $property) {
            $items[] = var_export($property, true) . ' => true';
        }
        return '[' . implode(', ', $items) . ']';
    }

    private function renderReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $embeddable = $resultMap->findEmbeddable($root);
            if ($embeddable === null) {
                throw new \RuntimeException("Unknown embeddable '{$root}' in resultMap '{$resultMap->getId()}'");
            }
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                throw new \RuntimeException("Unknown embeddableMap '{$embeddable->getMapId()}'");
            }
            $rootExpr = $this->renderReadExprSingle($mapper, $resultMap, $entityVar, $root);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderEmbeddableReadExpr($mapper, $embeddableMap, $tempVar, $child);
            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }
        return $this->renderReadExprSingle($mapper, $resultMap, $entityVar, $property);
    }

    private function renderReadExprSingle(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        $field = $this->findField($resultMap, $property);
        $access = $field?->getReadAccess()
            ?? $resultMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$entityVar}->{$method}()";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$propExpr})";
    }

    private function renderEmbeddableReadExpr(
        MapperIr $mapper,
        EmbeddableMapIr $embeddableMap,
        string $entityVar,
        string $property
    ): string {
        $field = $this->findEmbeddableField($embeddableMap, $property);
        $access = $field?->getReadAccess()
            ?? $embeddableMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$entityVar}->{$method}()";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$propExpr})";
    }

    private function renderAssignLine(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property,
        string $valueExpr
    ): string {
        $field = $this->findField($resultMap, $property);
        $access = $field?->getWriteAccess()
            ?? $resultMap->getWriteAccess()
            ?? $mapper->getWriteAccess();
        if ($access === 'setter') {
            $method = $this->context->setterName($property, $field?->getSetter());
            return "{$entityVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$entityVar}, {$propExpr}, {$valueExpr});";
    }

    /**
     * @return string[]|null
     */
    private function renderIdentityKeyLines(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar
    ): ?array {
        $idColumns = $this->context->resultMapIdColumns($resultMap);
        if ($idColumns === []) {
            return null;
        }
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        $lines = [];
        $checks = [];
        $parts = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            $valueVar = '$__keyPart' . $idx;
            if ($property === null) {
                $lines[] = "{$valueVar} = null;";
            } else {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = "{$valueVar} = {$readExpr};";
            }
            $checks[] = "{$valueVar} !== null && {$valueVar} !== '' && {$valueVar} !== 0";
            $parts[] = "(string){$valueVar}";
        }
        $checkExpr = implode(' && ', $checks);
        $concatExpr = implode(" . '|' . ", $parts);
        $lines[] = "\$__key = ({$checkExpr}) ? ({$concatExpr}) : null;";
        return $lines;
    }

    private function needsInsertResult(ResultMapIr $resultMap, StatementIr $statement): bool
    {
        if ($resultMap->getIdStrategy() !== ResultMapIr::ID_STRATEGY_GENERATED) {
            return false;
        }
        $type = $statement->getReturnType();
        return in_array($type, ['int', 'float', 'string'], true);
    }

    private function resultMapIdProperty(ResultMapIr $resultMap): ?string
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                return $field->getProperty();
            }
        }
        return null;
    }

    /**
     * @return array<string, bool>
     */
    private function resultMapFieldProperties(ResultMapIr $resultMap): array
    {
        $props = [];
        foreach ($resultMap->getFields() as $field) {
            $props[$field->getProperty()] = true;
        }
        return $props;
    }

    /**
     * @return array<string, string>
     */
    private function writeMapColumnMap(MapperIr $mapper, ?WriteMapIr $writeMap): array
    {
        if ($writeMap === null) {
            return [];
        }
        $map = [];
        foreach ($writeMap->getFields() as $field) {
            $map[$field->getColumn()] = $field->getProperty();
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $column = $prefix . $field->getColumn();
                $map[$column] = $embeddable->getProperty() . '.' . $field->getProperty();
            }
        }
        return $map;
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }
        return $mapper->getWriteMap($writeMapId);
    }

    private function resolveRelationTargetMap(MapperIr $mapper, RelationMapIr $relation): ?ResultMapIr
    {
        $id = $relation->getResultMapId();
        if ($id !== null) {
            return $mapper->getResultMap($id);
        }
        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            return null;
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return null;
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return null;
        }
        return $mapper->getResultMap($resultMapId);
    }

    private function requireStatement(MapperIr $mapper, string $id, string $kind): StatementIr
    {
        $statement = $mapper->getStatement($id);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$id}'");
        }
        if ($statement->getKind() !== $kind) {
            throw new \RuntimeException("Statement '{$id}' must be <{$kind}>");
        }
        return $statement;
    }

    private function requireDetachStatement(MapperIr $mapper, string $id): StatementIr
    {
        $statement = $mapper->getStatement($id);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$id}'");
        }
        $kind = $statement->getKind();
        if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
            throw new \RuntimeException("Detach statement '{$id}' must be <update> or <delete>");
        }
        return $statement;
    }

    private function findField(ResultMapIr $resultMap, string $property): ?FieldMapIr
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }
        return null;
    }

    private function findEmbeddableField(EmbeddableMapIr $map, string $property): ?FieldMapIr
    {
        foreach ($map->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }
        return null;
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }

    private function renderInterfaceInsertGraph(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getInsertIds() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->insertGraphMethodName($resultMap);
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for insertGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function insertGraph(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateGraph(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'if ($fields !== null) {';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            if ($this->hasOwnedUpdates($mapper, $resultMap)) {
                $method = $this->context->updateGraphFieldsMethodName($resultMap);
            } else {
                $method = $this->context->updateFieldsMethodName($resultMap);
            }
            $lines[] = "    if (\$entity instanceof {$entityType}) {";
            $lines[] = "        \$this->{$method}(\$entity, \$fields);";
            $lines[] = "        return;";
            $lines[] = "    }";
        }
        $lines[] = '}';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $hasUpdate = $resultMap->getUpdateIds() !== [];
            $hasOwnedUpdates = $this->hasOwnedUpdates($mapper, $resultMap);
            if (!$hasUpdate && !$hasOwnedUpdates) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            if ($hasUpdate && $hasOwnedUpdates) {
                $method = $this->context->updateGraphMethodName($resultMap);
            } elseif ($hasUpdate) {
                $method = $this->context->updateSelfMethodName($resultMap);
            } else {
                $method = $this->context->updateGraphMethodName($resultMap);
            }
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for updateGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function updateGraph(object \$entity, ?array \$fields = null): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceDeleteGraph(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getDeleteIds() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->deleteGraphMethodName($resultMap);
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for deleteGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function deleteGraph(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceRemoveOrphans(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval()) {
                    continue;
                }
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $target = $this->resolveRelationTargetMap($mapper, $relation);
                if ($target === null || $target->getDeleteIds() === []) {
                    continue;
                }
                $property = $relation->getProperty();
                $method = $this->context->orphanRemovalMethodName($resultMap, $property);
                $propExpr = var_export($property, true);
                $lines[] = "if (\$relation === {$propExpr}) {";
                $lines[] = "    \$this->{$method}(\$items);";
                $lines[] = "    return;";
                $lines[] = "}";
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$relation);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function removeOrphans(string \$relation, iterable \$items): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceRemoveOrphansByOwner(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval()) {
                    continue;
                }
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                if ($relation->getOrphanRemovalByOwnerId() === null) {
                    continue;
                }
                $property = $relation->getProperty();
                $method = $this->context->orphanRemovalByOwnerMethodName($resultMap, $property);
                $propExpr = var_export($property, true);
                $lines[] = "if (\$relation === {$propExpr}) {";
                $lines[] = "    \$this->{$method}(\$owner);";
                $lines[] = "    return;";
                $lines[] = "}";
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$relation);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function removeOrphansByOwner(string \$relation, object \$owner): void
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
            $idProperties = $this->context->resultMapIdProperties($resultMap);
            if ($idProperties === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $lines[] = '    ' . var_export($entityClass, true) . ' => static function(object $entity): mixed {';
            if (count($idProperties) === 1) {
                $idProperty = $idProperties[0];
                $readExpr = $this->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
                $lines[] = "        return {$readExpr};";
            } else {
                $parts = [];
                foreach ($idProperties as $index => $idProperty) {
                    $var = '$id' . $index;
                    $readExpr = $this->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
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

        $body = CodeWriter::fromLines($lines);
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
            $method = $this->context->persistMissingIdMethodName($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    return 'error';";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}();';

        $body = CodeWriter::fromLines($lines);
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

        $body = CodeWriter::fromLines($lines);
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
            $method = $this->context->snapshotMethodName($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for snapshot: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}($entity);';

        $body = CodeWriter::fromLines($lines);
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
            $supported = 'true';
            foreach ($updateIds as $updateId) {
                $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
                if (!$this->statementHasParam($statement, 'fields')) {
                    $supported = 'false';
                    break;
                }
            }
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $supported . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? false;';

        $body = CodeWriter::fromLines($lines);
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
            $items = $this->buildUpdateAllowlistItems($mapper, $resultMap, $updateIds);
            $literal = $items === [] ? '[]' : '[' . implode(', ', $items) . ']';
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $literal . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? null;';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function updateFieldsAllowlist(object \$entity): ?array
    {
{$body}
    }
PHP;
    }
}
