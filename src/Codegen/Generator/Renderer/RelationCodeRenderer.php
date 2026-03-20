<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class RelationCodeRenderer
{
    private RelationTreeBuilder $relationTreeBuilder;
    private L2CollectionCachePlanner $collectionCachePlanner;

    public function __construct(
        private readonly GeneratorContext $context
    ) {
        $this->relationTreeBuilder = new RelationTreeBuilder($this->context);
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
    }

    public function resultMapHasRelations(ResultMapIr $resultMap): bool
    {
        return $resultMap->getAssociations() !== [] || $resultMap->getCollections() !== [];
    }

    public function renderSelectWithRelations(
        StatementIr $statement,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $signature,
        string $args,
        string $returnDecl
    ): string {
        $methodName = $statement->getId();
        $builder = $this->context->buildMethodName($resultMap);
        $returnType = $statement->getReturnType();
        $returnAllowsNull = $statement->returnAllowsNull();
        $isCollection = $returnType === 'array' || $returnType === 'iterable';

        $relationRoot = $this->relationTreeBuilder->buildRelationTree($mapper, $resultMap);
        $rootKeyExpr = $this->context->renderInlineKeyExpr('$row', $relationRoot->idColumns, '');
        $rootTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $rootSnapshotMethod = $resultMap->hasDiscriminator()
            ? 'snapshotEntity'
            : $this->context->snapshotMethodName($resultMap);
        $relationNodes = $this->relationTreeBuilder->collectRelationNodes($relationRoot);
        $selectRelations = $this->relationTreeBuilder->collectSelectRelations($relationRoot);
        $lines = [];
        $lines[] = "\$data = \$this->dataAccess->{$methodName}({$args});";
        $lines[] = "\$items = [];";
        $lines[] = "\$index = [];";
        foreach ($relationNodes as $node) {
            if ($node->indexVar === null || $node->bucketVar === null) {
                throw new \RuntimeException('Relation node missing index/bucket vars');
            }
            $lines[] = "{$node->indexVar} = [];";
            $lines[] = "{$node->bucketVar} = [];";
        }
        $lines = array_merge($lines, $this->renderSelectRelationStateInit($selectRelations, 0));
        $lines[] = "foreach (\$data as \$row) {";
        $lines[] = "    \$rootKey = {$rootKeyExpr};";
        $lines[] = "    if (\$rootKey === null) {";
        $lines[] = "        continue;";
        $lines[] = "    }";
        $lines[] = "    if (!isset(\$index[\$rootKey])) {";
        $lines[] = "        \$root = \$this->identityGet({$rootTypeLiteral}, \$rootKey);";
        $lines[] = "        if (\$root === null) {";
        $lines[] = "            \$root = \$this->objectConstructor->{$builder}(\$row, '');";
        $lines[] = "            \$this->identityPut({$rootTypeLiteral}, \$rootKey, \$root);";
        $lines[] = "            \$this->snapshotPut({$rootTypeLiteral}, \$rootKey, \$this->{$rootSnapshotMethod}(\$root));";
        $lines[] = "        }";
        $lines[] = "        \$index[\$rootKey] = \$root;";
        $lines[] = "        \$items[] = \$root;";
        $lines = array_merge($lines, $this->renderSelectRelations($mapper, $relationRoot, '$root', '$row', 8));
        $lines[] = "    } else {";
        $lines[] = "        \$root = \$index[\$rootKey];";
        $lines[] = "    }";
        $lines = array_merge($lines, $this->renderRelationRowProcessing($mapper, $relationRoot, '$row', '$rootKey', 4));
        $lines[] = "}";
        $lines = array_merge($lines, $this->renderRelationAssignmentLoops($relationRoot, true, 0));
        $lines = array_merge($lines, $this->renderSelectBatchRelations($mapper, $selectRelations, 0));

        if ($isCollection) {
            $lines[] = "return \$items;";
        } else {
            $nullBlock = $returnAllowsNull
                ? "if (\$item === null) {\n            return null;\n        }"
                : "if (\$item === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";
            $lines[] = "\$item = \$items[0] ?? null;";
            $lines[] = $nullBlock;
            $lines[] = "return \$item;";
        }

        $bodyWriter = new \Archetype\Codegen\Generator\CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();
        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function renderRelationRowProcessing(
        MapperIr $mapper,
        RelationNode $node,
        string $rowVar,
        string $parentKeyVar,
        int $indent
    ): array {
        $lines = [];
        foreach ($node->children as $child) {
            $lines = array_merge(
                $lines,
                $this->renderRelationRowNode($mapper, $child, $rowVar, $parentKeyVar, $indent)
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationRowNode(
        MapperIr $mapper,
        RelationNode $node,
        string $rowVar,
        string $parentKeyVar,
        int $indent
    ): array {
        $lines = [];
        $pad = str_repeat(' ', $indent);
        $columns = $this->context->renderStringArray($node->columns);
        $prefix = var_export($node->prefix, true);
        $indexVar = $node->indexVar;
        $bucketVar = $node->bucketVar;
        if ($indexVar === null || $bucketVar === null) {
            throw new \RuntimeException('Relation node missing index/bucket vars');
        }
        $builder = $node->builder;
        $childKeyVar = '$childKey' . $node->id;
        $childScopeVar = '$childScope' . $node->id;
        $childObjVar = '$child' . $node->id;

        $lines[] = "{$pad}if (\\Archetype\\Codegen\\Runtime\\MapperHelper::rowHasAnyValue({$rowVar}, {$columns}, {$prefix})) {";
        $innerIndent = $indent + 4;
        $padInner = str_repeat(' ', $innerIndent);

        if ($node->idColumns === []) {
            $lines[] = "{$padInner}{$childScopeVar} = {$parentKeyVar};";
            $lines[] = "{$padInner}if (!isset({$indexVar}[{$childScopeVar}])) {";
            $lines[] = "{$padInner}    {$childObjVar} = \$this->objectConstructor->{$builder}({$rowVar}, {$prefix});";
            $lines[] = "{$padInner}    {$indexVar}[{$childScopeVar}] = {$childObjVar};";
            $lines = array_merge(
                $lines,
                $this->renderSelectRelations($mapper, $node, $childObjVar, $rowVar, $innerIndent + 4)
            );
            if ($node->kind === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "{$padInner}    {$bucketVar}[{$parentKeyVar}] = {$childObjVar};";
            } else {
                $lines[] = "{$padInner}    {$bucketVar}[{$parentKeyVar}][] = {$childObjVar};";
            }
            $lines[] = "{$padInner}} else {";
            $lines[] = "{$padInner}    {$childObjVar} = {$indexVar}[{$childScopeVar}];";
            $lines[] = "{$padInner}}";

            if ($node->children !== []) {
                $lines = array_merge(
                    $lines,
                    $this->renderRelationRowProcessing($mapper, $node, $rowVar, $childScopeVar, $innerIndent)
                );
            }
        } else {
            $childKeyExpr = $this->context->renderInlineKeyExpr($rowVar, $node->idColumns, $node->prefix);
            $lines[] = "{$padInner}{$childKeyVar} = {$childKeyExpr};";
            $lines[] = "{$padInner}if ({$childKeyVar} !== null) {";
            $innerIndent2 = $innerIndent + 4;
            $padInner2 = str_repeat(' ', $innerIndent2);
            $lines[] = "{$padInner2}{$childScopeVar} = {$parentKeyVar} . '|' . {$childKeyVar};";
            $lines[] = "{$padInner2}if (!isset({$indexVar}[{$childScopeVar}])) {";
            $lines[] = "{$padInner2}    {$childObjVar} = \$this->objectConstructor->{$builder}({$rowVar}, {$prefix});";
            $lines[] = "{$padInner2}    {$indexVar}[{$childScopeVar}] = {$childObjVar};";
            $childTypeLiteral = $this->context->identityTypeLiteral($node->resultMap);
            $childSnapshotMethod = $node->resultMap->hasDiscriminator()
                ? 'snapshotEntity'
                : $this->context->snapshotMethodName($node->resultMap);
            $lines[] = "{$padInner2}    \$this->snapshotPut({$childTypeLiteral}, {$childKeyVar}, \$this->{$childSnapshotMethod}({$childObjVar}));";
            $lines = array_merge(
                $lines,
                $this->renderSelectRelations($mapper, $node, $childObjVar, $rowVar, $innerIndent2 + 4)
            );
            if ($node->kind === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "{$padInner2}    {$bucketVar}[{$parentKeyVar}] = {$childObjVar};";
            } else {
                $lines[] = "{$padInner2}    {$bucketVar}[{$parentKeyVar}][] = {$childObjVar};";
            }
            $lines[] = "{$padInner2}} else {";
            $lines[] = "{$padInner2}    {$childObjVar} = {$indexVar}[{$childScopeVar}];";
            $lines[] = "{$padInner2}}";

            if ($node->children !== []) {
                $lines = array_merge(
                    $lines,
                    $this->renderRelationRowProcessing($mapper, $node, $rowVar, $childScopeVar, $innerIndent2)
                );
            }

            $lines[] = "{$padInner}}";
        }

        $lines[] = "{$pad}}";
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderSelectRelations(
        MapperIr $mapper,
        RelationNode $node,
        string $objVar,
        string $rowVar,
        int $indent
    ): array
    {
        $lines = [];
        if ($node->selectRelations === []) {
            return $lines;
        }
        $pad = str_repeat(' ', $indent);
        foreach ($node->selectRelations as $relation) {
            $relId = $relation->id;
            $keyVar = '$__relKey' . $relId;
            $valVar = '$__relVal' . $relId;
            $resVar = '$__relRes' . $relId;
            $cacheVar = '$__relCache' . $relId;
            $objectsVar = '$__relObjects' . $relId;
            $keysVar = '$__relKeys' . $relId;
            $propName = $relation->property;
            $prop = var_export($propName, true);
            $prefix = var_export($relation->prefix, true);
            $method = $relation->selectId;
            $collectionClass = $relation->collectionClass;
            $collectionClassExpr = $collectionClass !== null ? var_export($collectionClass, true) : null;
            $backrefName = $relation->backref;
            $backrefExpr = $backrefName !== null ? var_export($backrefName, true) : null;
            $parentAssignAccess = $relation->parentAssignAccess;
            $backrefAssignAccess = $relation->backrefAssignAccess;
            $lazy = $relation->lazy;
            $lazyClass = $relation->lazyClass;
            $lazyClassExpr = $lazyClass !== null ? '\\' . ltrim($lazyClass, '\\') : null;
            $collectionCacheSupport = $this->resolveCollectionSelectCacheSupport($mapper, $relation);
            $paramMap = $relation->paramMap;
            if ($paramMap !== null) {
                $paramOrder = $relation->paramOrder ?? [];
                if ($paramOrder === []) {
                    $paramOrder = array_keys($paramMap);
                }
                $hasNullVar = '$__relHasNull' . $relId;
                $cacheKeyVar = '$__relCacheKey' . $relId;
                $valVars = [];
                $lines[] = "{$pad}{$hasNullVar} = false;";
                foreach ($paramOrder as $idx => $paramName) {
                    $column = var_export($paramMap[$paramName], true);
                    $paramKeyVar = "{$keyVar}_{$idx}";
                    $paramValVar = "{$valVar}_{$idx}";
                    $lines[] = "{$pad}{$paramKeyVar} = {$prefix} . {$column};";
                    $lines[] = "{$pad}if (!array_key_exists({$paramKeyVar}, {$rowVar})) {";
                    $lines[] = "{$pad}    throw new \\RuntimeException('Missing column: ' . {$paramKeyVar});";
                    $lines[] = "{$pad}}";
                    $lines[] = "{$pad}{$paramValVar} = {$rowVar}[{$paramKeyVar}];";
                    $lines[] = "{$pad}if ({$paramValVar} === null) {";
                    $lines[] = "{$pad}    {$hasNullVar} = true;";
                    $lines[] = "{$pad}}";
                    $valVars[] = $paramValVar;
                }
                if ($lazy) {
                    $lazyVar = '$__relLazy' . $relId;
                    $argsVar = '$__relArgs' . $relId;
                    $pairs = [];
                    foreach ($paramOrder as $idx => $paramName) {
                        $pairs[] = var_export($paramName, true) . ' => ' . $valVars[$idx];
                    }
                    if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                        if ($collectionClassExpr !== null) {
                            $emptyVar = '$__relEmpty' . $relId;
                            $lines[] = "{$pad}if ({$hasNullVar}) {";
                            $lines[] = "{$pad}    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, []);";
                            $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $emptyVar, $parentAssignAccess);
                            $lines[] = "{$pad}} else {";
                            $lines[] = "{$pad}    {$argsVar} = [" . implode(', ', $pairs) . "];";
                            $lines[] = "{$pad}    {$lazyVar} = {$lazyClassExpr}::__lazyCreate();";
                            $lines[] = "{$pad}    {$lazyVar}->__lazyInit(\$this, {$argsVar}, {$objVar});";
                            $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $lazyVar, $parentAssignAccess);
                            $lines[] = "{$pad}}";
                        } else {
                            $lines[] = "{$pad}if ({$hasNullVar}) {";
                            $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, '[]', $parentAssignAccess);
                            $lines[] = "{$pad}} else {";
                            $lines[] = "{$pad}    {$argsVar} = [" . implode(', ', $pairs) . "];";
                            $lines[] = "{$pad}    {$lazyVar} = {$lazyClassExpr}::__lazyCreate();";
                            $lines[] = "{$pad}    {$lazyVar}->__lazyInit(\$this, {$argsVar}, {$objVar});";
                            $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $lazyVar, $parentAssignAccess);
                            $lines[] = "{$pad}}";
                        }
                    } else {
                        $lines[] = "{$pad}if ({$hasNullVar}) {";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, 'null', $parentAssignAccess);
                        $lines[] = "{$pad}} else {";
                        $lines[] = "{$pad}    {$argsVar} = [" . implode(', ', $pairs) . "];";
                        $lines[] = "{$pad}    {$lazyVar} = {$lazyClassExpr}::__lazyCreate();";
                        $lines[] = "{$pad}    {$lazyVar}->__lazyInit(\$this, {$argsVar}, {$objVar});";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $lazyVar, $parentAssignAccess);
                        $lines[] = "{$pad}}";
                    }
                    continue;
                }
                $keyParts = [];
                foreach ($paramOrder as $idx => $paramName) {
                    $keyParts[] = var_export($paramName, true) . ' => ' . $valVars[$idx];
                }

                if ($relation->batch) {
                    $keyDataVar = '$__relKeyData' . $relId;
                    if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                        $lines[] = "{$pad}if ({$hasNullVar}) {";
                        if ($collectionClassExpr !== null) {
                            $emptyVar = '$__relEmpty' . $relId;
                            $lines[] = "{$pad}    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, []);";
                            $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $emptyVar, $parentAssignAccess);
                        } else {
                            $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, '[]', $parentAssignAccess);
                        }
                        $lines[] = "{$pad}} else {";
                        $lines[] = "{$pad}    {$cacheKeyVar} = serialize([" . implode(', ', $valVars) . "]);";
                        $lines[] = "{$pad}    {$keyDataVar} = [" . implode(', ', $keyParts) . "];";
                        $lines[] = "{$pad}    {$keysVar}[{$cacheKeyVar}] = {$keyDataVar};";
                        $lines[] = "{$pad}    {$objectsVar}[{$cacheKeyVar}][] = {$objVar};";
                        $lines[] = "{$pad}}";
                    } else {
                        $lines[] = "{$pad}if ({$hasNullVar}) {";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, 'null', $parentAssignAccess);
                        $lines[] = "{$pad}} else {";
                        $lines[] = "{$pad}    {$cacheKeyVar} = serialize([" . implode(', ', $valVars) . "]);";
                        $lines[] = "{$pad}    {$keyDataVar} = [" . implode(', ', $keyParts) . "];";
                        $lines[] = "{$pad}    {$keysVar}[{$cacheKeyVar}] = {$keyDataVar};";
                        $lines[] = "{$pad}    {$objectsVar}[{$cacheKeyVar}][] = {$objVar};";
                        $lines[] = "{$pad}}";
                    }
                } elseif ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                    $lines[] = "{$pad}if ({$hasNullVar}) {";
                    if ($collectionClassExpr !== null) {
                        $emptyVar = '$__relEmpty' . $relId;
                        $lines[] = "{$pad}    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, []);";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $emptyVar, $parentAssignAccess);
                    } else {
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, '[]', $parentAssignAccess);
                    }
                    $lines[] = "{$pad}} else {";
                    $lines[] = "{$pad}    {$cacheKeyVar} = serialize([" . implode(', ', $valVars) . "]);";
                    $lines[] = "{$pad}    if (array_key_exists({$cacheKeyVar}, {$cacheVar})) {";
                    $lines[] = "{$pad}        {$resVar} = {$cacheVar}[{$cacheKeyVar}];";
                    $lines[] = "{$pad}    } else {";
                    if ($collectionCacheSupport !== null) {
                        $rowsVar = '$__relRows' . $relId;
                        $paramsExpr = '[' . implode(', ', $keyParts) . ']';
                        $dbCallExpr = "\$this->dataAccess->{$method}(" . implode(', ', $valVars) . ')';
                        $lines = array_merge(
                            $lines,
                            $this->renderCachedCollectionSelectLoad(
                                $mapper,
                                $collectionCacheSupport,
                                $dbCallExpr,
                                $paramsExpr,
                                $rowsVar,
                                $resVar,
                                $relId,
                                $indent + 8
                            )
                        );
                    } else {
                        $lines[] = "{$pad}        {$resVar} = \$this->{$method}(" . implode(', ', $valVars) . ");";
                    }
                    $lines[] = "{$pad}        {$cacheVar}[{$cacheKeyVar}] = {$resVar};";
                    $lines[] = "{$pad}    }";
                    if ($backrefExpr !== null) {
                        $itemVar = '$__relItem' . $relId;
                        $lines[] = "{$pad}    foreach ({$resVar} as {$itemVar}) {";
                        $lines[] = "{$pad}        " . $this->renderAssignLine($itemVar, $backrefName, $objVar, $backrefAssignAccess);
                        $lines[] = "{$pad}    }";
                    }
                    if ($collectionClassExpr !== null) {
                        $valueVar = '$__relValue' . $relId;
                        $lines[] = "{$pad}    {$valueVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, {$resVar});";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $valueVar, $parentAssignAccess);
                    } else {
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $resVar, $parentAssignAccess);
                    }
                    $lines[] = "{$pad}}";
                } else {
                    $lines[] = "{$pad}if ({$hasNullVar}) {";
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, 'null', $parentAssignAccess);
                    $lines[] = "{$pad}} else {";
                    $lines[] = "{$pad}    {$cacheKeyVar} = serialize([" . implode(', ', $valVars) . "]);";
                    $lines[] = "{$pad}    if (array_key_exists({$cacheKeyVar}, {$cacheVar})) {";
                    $lines[] = "{$pad}        {$resVar} = {$cacheVar}[{$cacheKeyVar}];";
                    $lines[] = "{$pad}    } else {";
                    $lines[] = "{$pad}        {$resVar} = \$this->{$method}(" . implode(', ', $valVars) . ");";
                    $lines[] = "{$pad}        {$cacheVar}[{$cacheKeyVar}] = {$resVar};";
                    $lines[] = "{$pad}    }";
                    if ($backrefExpr !== null) {
                        $lines[] = "{$pad}    if ({$resVar} !== null) {";
                        $lines[] = "{$pad}        " . $this->renderAssignLine($resVar, $backrefName, $objVar, $backrefAssignAccess);
                        $lines[] = "{$pad}    }";
                    }
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $resVar, $parentAssignAccess);
                    $lines[] = "{$pad}}";
                }
                continue;
            }
            $column = var_export($relation->column, true);
            $lines[] = "{$pad}{$keyVar} = {$prefix} . {$column};";
            $lines[] = "{$pad}if (!array_key_exists({$keyVar}, {$rowVar})) {";
            $lines[] = "{$pad}    throw new \\RuntimeException('Missing column: ' . {$keyVar});";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$valVar} = {$rowVar}[{$keyVar}];";
            if ($lazy) {
                $lazyVar = '$__relLazy' . $relId;
                if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                    if ($collectionClassExpr !== null) {
                        $emptyVar = '$__relEmpty' . $relId;
                        $lines[] = "{$pad}if ({$valVar} === null) {";
                        $lines[] = "{$pad}    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, []);";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $emptyVar, $parentAssignAccess);
                        $lines[] = "{$pad}} else {";
                        $lines[] = "{$pad}    {$lazyVar} = {$lazyClassExpr}::__lazyCreate();";
                        $lines[] = "{$pad}    {$lazyVar}->__lazyInit(\$this, {$valVar}, {$objVar});";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $lazyVar, $parentAssignAccess);
                        $lines[] = "{$pad}}";
                    } else {
                        $lines[] = "{$pad}if ({$valVar} === null) {";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, '[]', $parentAssignAccess);
                        $lines[] = "{$pad}} else {";
                        $lines[] = "{$pad}    {$lazyVar} = {$lazyClassExpr}::__lazyCreate();";
                        $lines[] = "{$pad}    {$lazyVar}->__lazyInit(\$this, {$valVar}, {$objVar});";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $lazyVar, $parentAssignAccess);
                        $lines[] = "{$pad}}";
                    }
                } else {
                    $lines[] = "{$pad}if ({$valVar} === null) {";
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, 'null', $parentAssignAccess);
                    $lines[] = "{$pad}} else {";
                    $lines[] = "{$pad}    {$lazyVar} = {$lazyClassExpr}::__lazyCreate();";
                    $lines[] = "{$pad}    {$lazyVar}->__lazyInit(\$this, {$valVar}, {$objVar});";
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $lazyVar, $parentAssignAccess);
                    $lines[] = "{$pad}}";
                }
                continue;
            }
            if ($relation->batch) {
                if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                    $lines[] = "{$pad}if ({$valVar} === null) {";
                    if ($collectionClassExpr !== null) {
                        $emptyVar = '$__relEmpty' . $relId;
                        $lines[] = "{$pad}    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, []);";
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $emptyVar, $parentAssignAccess);
                    } else {
                        $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, '[]', $parentAssignAccess);
                    }
                    $lines[] = "{$pad}} else {";
                    $lines[] = "{$pad}    {$objectsVar}[{$valVar}][] = {$objVar};";
                    $lines[] = "{$pad}}";
                } else {
                    $lines[] = "{$pad}if ({$valVar} === null) {";
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, 'null', $parentAssignAccess);
                    $lines[] = "{$pad}} else {";
                    $lines[] = "{$pad}    {$objectsVar}[{$valVar}][] = {$objVar};";
                    $lines[] = "{$pad}}";
                }
                continue;
            }
            if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                $lines[] = "{$pad}if ({$valVar} === null) {";
                if ($collectionClassExpr !== null) {
                    $emptyVar = '$__relEmpty' . $relId;
                    $lines[] = "{$pad}    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, []);";
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $emptyVar, $parentAssignAccess);
                } else {
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, '[]', $parentAssignAccess);
                }
                $lines[] = "{$pad}} else {";
                $lines[] = "{$pad}    if (array_key_exists({$valVar}, {$cacheVar})) {";
                $lines[] = "{$pad}        {$resVar} = {$cacheVar}[{$valVar}];";
                $lines[] = "{$pad}    } else {";
                if ($collectionCacheSupport !== null) {
                    $rowsVar = '$__relRows' . $relId;
                    $cacheParamName = $collectionCacheSupport['paramOrder'][0] ?? (string)($relation->column ?? '');
                    $paramsExpr = '[' . var_export($cacheParamName, true) . " => {$valVar}]";
                    $dbCallExpr = "\$this->dataAccess->{$method}({$valVar})";
                    $lines = array_merge(
                        $lines,
                        $this->renderCachedCollectionSelectLoad(
                            $mapper,
                            $collectionCacheSupport,
                            $dbCallExpr,
                            $paramsExpr,
                            $rowsVar,
                            $resVar,
                            $relId,
                            $indent + 8
                        )
                    );
                } else {
                    $lines[] = "{$pad}        {$resVar} = \$this->{$method}({$valVar});";
                }
                $lines[] = "{$pad}        {$cacheVar}[{$valVar}] = {$resVar};";
                $lines[] = "{$pad}    }";
                if ($backrefExpr !== null) {
                    $itemVar = '$__relItem' . $relId;
                    $lines[] = "{$pad}    foreach ({$resVar} as {$itemVar}) {";
                    $lines[] = "{$pad}        " . $this->renderAssignLine($itemVar, $backrefName, $objVar, $backrefAssignAccess);
                    $lines[] = "{$pad}    }";
                }
                if ($collectionClassExpr !== null) {
                    $valueVar = '$__relValue' . $relId;
                    $lines[] = "{$pad}    {$valueVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, {$resVar});";
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $valueVar, $parentAssignAccess);
                } else {
                    $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $resVar, $parentAssignAccess);
                }
                $lines[] = "{$pad}}";
            } else {
                $lines[] = "{$pad}if ({$valVar} === null) {";
                $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, 'null', $parentAssignAccess);
                $lines[] = "{$pad}} else {";
                $lines[] = "{$pad}    if (array_key_exists({$valVar}, {$cacheVar})) {";
                $lines[] = "{$pad}        {$resVar} = {$cacheVar}[{$valVar}];";
                $lines[] = "{$pad}    } else {";
                $lines[] = "{$pad}        {$resVar} = \$this->{$method}({$valVar});";
                $lines[] = "{$pad}        {$cacheVar}[{$valVar}] = {$resVar};";
                $lines[] = "{$pad}    }";
                if ($backrefExpr !== null) {
                    $lines[] = "{$pad}    if ({$resVar} !== null) {";
                    $lines[] = "{$pad}        " . $this->renderAssignLine($resVar, $backrefName, $objVar, $backrefAssignAccess);
                    $lines[] = "{$pad}    }";
                }
                $lines[] = "{$pad}    " . $this->renderAssignLine($objVar, $propName, $resVar, $parentAssignAccess);
                $lines[] = "{$pad}}";
            }
        }
        return $lines;
    }

    /**
     * @param RelationSelect[] $relations
     * @return string[]
     */
    private function renderSelectBatchRelations(MapperIr $mapper, array $relations, int $indent): array
    {
        $lines = [];
        $pad = str_repeat(' ', $indent);
        foreach ($relations as $relation) {
            if (!$relation->batch) {
                continue;
            }
            $relId = $relation->id;
            $objectsVar = '$__relObjects' . $relId;
            $keysVar = '$__relKeys' . $relId;
            $rowsVar = '$__relRows' . $relId;
            $groupVar = '$__relGroup' . $relId;
            $itemVar = '$__relItem' . $relId;
            $itemKeyVar = '$__relItemKey' . $relId;
            $keyVar = '$__relKey' . $relId;
            $listVar = '$__relList' . $relId;
            $objVar = '$__relObj' . $relId;
            $valueVar = '$__relValue' . $relId;
            $propName = $relation->property;
            $prop = var_export($propName, true);
            $method = $relation->batchSelectId ?? $relation->selectId;
            $keyProperties = $relation->keyProperties;
            $collectionClass = $relation->collectionClass;
            $collectionClassExpr = $collectionClass !== null ? var_export($collectionClass, true) : null;
            $backrefName = $relation->backref;
            $backrefExpr = $backrefName !== null ? var_export($backrefName, true) : null;
            $parentAssignAccess = $relation->parentAssignAccess;
            $backrefAssignAccess = $relation->backrefAssignAccess;
            $batchChunk = $relation->batchChunk;
            $collectionCacheSupport = $this->resolveCollectionSelectCacheSupport($mapper, $relation);

            if ($relation->kind === RelationMapIr::KIND_COLLECTION && $collectionCacheSupport !== null) {
                $lines = array_merge(
                    $lines,
                    $this->renderCachedBatchCollectionRelation(
                        $mapper,
                        $relation,
                        $collectionCacheSupport,
                        $indent
                    )
                );
                continue;
            }

            $lines[] = "{$pad}if ({$objectsVar} !== []) {";
            if ($keyProperties !== null) {
                $paramOrder = $relation->paramOrder ?? [];
                if ($paramOrder === []) {
                    $paramOrder = array_keys($keyProperties);
                }
                $keyProps = [];
                foreach ($paramOrder as $paramName) {
                    if (isset($keyProperties[$paramName])) {
                        $keyProps[] = $keyProperties[$paramName];
                    }
                }
                if ($keyProps === []) {
                    $keyProps = array_values($keyProperties);
                }
                $batchKeysVar = '$__relBatchKeys' . $relId;
                $lines[] = "{$pad}    {$batchKeysVar} = array_values({$keysVar});";
                if ($batchChunk !== null) {
                    $chunkVar = '$__relChunk' . $relId;
                    $chunkCountVar = '$__relChunkCount' . $relId;
                    $chunkItemVar = '$__relChunkItem' . $relId;
                    $chunkRowsVar = '$__relChunkRows' . $relId;
                    $chunkRowVar = '$__relChunkRow' . $relId;
                    $lines[] = "{$pad}    {$rowsVar} = [];";
                    $lines[] = "{$pad}    {$chunkVar} = [];";
                    $lines[] = "{$pad}    {$chunkCountVar} = 0;";
                    $lines[] = "{$pad}    foreach ({$batchKeysVar} as {$chunkItemVar}) {";
                    $lines[] = "{$pad}        {$chunkVar}[] = {$chunkItemVar};";
                    $lines[] = "{$pad}        {$chunkCountVar}++;";
                    $lines[] = "{$pad}        if ({$chunkCountVar} === {$batchChunk}) {";
                    $lines[] = "{$pad}            {$chunkRowsVar} = \$this->{$method}({$chunkVar});";
                    $lines[] = "{$pad}            foreach ({$chunkRowsVar} as {$chunkRowVar}) {";
                    $lines[] = "{$pad}                {$rowsVar}[] = {$chunkRowVar};";
                    $lines[] = "{$pad}            }";
                    $lines[] = "{$pad}            {$chunkVar} = [];";
                    $lines[] = "{$pad}            {$chunkCountVar} = 0;";
                    $lines[] = "{$pad}        }";
                    $lines[] = "{$pad}    }";
                    $lines[] = "{$pad}    if ({$chunkVar} !== []) {";
                    $lines[] = "{$pad}        {$chunkRowsVar} = \$this->{$method}({$chunkVar});";
                    $lines[] = "{$pad}        foreach ({$chunkRowsVar} as {$chunkRowVar}) {";
                    $lines[] = "{$pad}            {$rowsVar}[] = {$chunkRowVar};";
                    $lines[] = "{$pad}        }";
                    $lines[] = "{$pad}    }";
                } else {
                    $lines[] = "{$pad}    {$rowsVar} = \$this->{$method}({$batchKeysVar});";
                }
                $lines[] = "{$pad}    {$groupVar} = [];";
                $lines[] = "{$pad}    foreach ({$rowsVar} as {$itemVar}) {";
                $lines[] = "{$pad}        {$itemKeyVar} = [];";
                foreach ($keyProps as $idx => $property) {
                    $propLiteral = var_export($property, true);
                    $partVar = '$__relKeyPart' . $relId . '_' . $idx;
                    $errorMessage = var_export(
                        'Missing key property ' . $property . ' for relation ' . $relation->property,
                        true
                    );
                    $lines[] = "{$pad}        {$partVar} = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$itemVar}, {$propLiteral});";
                    $lines[] = "{$pad}        if ({$partVar} === null) {";
                    $lines[] = "{$pad}            throw new \\RuntimeException({$errorMessage});";
                    $lines[] = "{$pad}        }";
                    $lines[] = "{$pad}        {$itemKeyVar}[] = {$partVar};";
                }
                $lines[] = "{$pad}        {$itemKeyVar} = serialize({$itemKeyVar});";
                $lines[] = "{$pad}        {$groupVar}[{$itemKeyVar}][] = {$itemVar};";
                $lines[] = "{$pad}    }";
            } else {
                $keyProperty = $relation->keyProperty;
                if ($keyProperty === null) {
                    throw new \RuntimeException(
                        "Missing keyProperty for relation '" . $relation->property . "'"
                    );
                }
                $keyPropLiteral = var_export($keyProperty, true);
                $errorMessage = var_export(
                    'Missing key property ' . $keyProperty . ' for relation ' . $relation->property,
                    true
                );
                $lines[] = "{$pad}    {$keysVar} = array_keys({$objectsVar});";
                if ($batchChunk !== null) {
                    $chunkVar = '$__relChunk' . $relId;
                    $chunkCountVar = '$__relChunkCount' . $relId;
                    $chunkItemVar = '$__relChunkItem' . $relId;
                    $chunkRowsVar = '$__relChunkRows' . $relId;
                    $chunkRowVar = '$__relChunkRow' . $relId;
                    $lines[] = "{$pad}    {$rowsVar} = [];";
                    $lines[] = "{$pad}    {$chunkVar} = [];";
                    $lines[] = "{$pad}    {$chunkCountVar} = 0;";
                    $lines[] = "{$pad}    foreach ({$keysVar} as {$chunkItemVar}) {";
                    $lines[] = "{$pad}        {$chunkVar}[] = {$chunkItemVar};";
                    $lines[] = "{$pad}        {$chunkCountVar}++;";
                    $lines[] = "{$pad}        if ({$chunkCountVar} === {$batchChunk}) {";
                    $lines[] = "{$pad}            {$chunkRowsVar} = \$this->{$method}({$chunkVar});";
                    $lines[] = "{$pad}            foreach ({$chunkRowsVar} as {$chunkRowVar}) {";
                    $lines[] = "{$pad}                {$rowsVar}[] = {$chunkRowVar};";
                    $lines[] = "{$pad}            }";
                    $lines[] = "{$pad}            {$chunkVar} = [];";
                    $lines[] = "{$pad}            {$chunkCountVar} = 0;";
                    $lines[] = "{$pad}        }";
                    $lines[] = "{$pad}    }";
                    $lines[] = "{$pad}    if ({$chunkVar} !== []) {";
                    $lines[] = "{$pad}        {$chunkRowsVar} = \$this->{$method}({$chunkVar});";
                    $lines[] = "{$pad}        foreach ({$chunkRowsVar} as {$chunkRowVar}) {";
                    $lines[] = "{$pad}            {$rowsVar}[] = {$chunkRowVar};";
                    $lines[] = "{$pad}        }";
                    $lines[] = "{$pad}    }";
                } else {
                    $lines[] = "{$pad}    {$rowsVar} = \$this->{$method}({$keysVar});";
                }
                $lines[] = "{$pad}    {$groupVar} = [];";
                $lines[] = "{$pad}    foreach ({$rowsVar} as {$itemVar}) {";
                $lines[] = "{$pad}        {$itemKeyVar} = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$itemVar}, {$keyPropLiteral});";
                $lines[] = "{$pad}        if ({$itemKeyVar} === null) {";
                $lines[] = "{$pad}            throw new \\RuntimeException({$errorMessage});";
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}        {$groupVar}[{$itemKeyVar}][] = {$itemVar};";
                $lines[] = "{$pad}    }";
            }
            $lines[] = "{$pad}    foreach ({$objectsVar} as {$keyVar} => {$listVar}) {";
            if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                $lines[] = "{$pad}        {$valueVar} = {$groupVar}[{$keyVar}] ?? [];";
                $lines[] = "{$pad}        foreach ({$listVar} as {$objVar}) {";
                if ($backrefExpr !== null) {
                    $itemVar = '$__relItemRef' . $relId;
                    $lines[] = "{$pad}            foreach ({$valueVar} as {$itemVar}) {";
                    $lines[] = "{$pad}                " . $this->renderAssignLine($itemVar, $backrefName, $objVar, $backrefAssignAccess);
                    $lines[] = "{$pad}            }";
                }
                if ($collectionClassExpr !== null) {
                    $wrappedVar = '$__relWrapped' . $relId;
                    $lines[] = "{$pad}            {$wrappedVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, {$valueVar});";
                    $lines[] = "{$pad}            " . $this->renderAssignLine($objVar, $propName, $wrappedVar, $parentAssignAccess);
                } else {
                    $lines[] = "{$pad}            " . $this->renderAssignLine($objVar, $propName, $valueVar, $parentAssignAccess);
                }
                $lines[] = "{$pad}        }";
            } else {
                $lines[] = "{$pad}        {$valueVar} = {$groupVar}[{$keyVar}][0] ?? null;";
                $lines[] = "{$pad}        foreach ({$listVar} as {$objVar}) {";
                if ($backrefExpr !== null) {
                    $lines[] = "{$pad}            if ({$valueVar} !== null) {";
                    $lines[] = "{$pad}                " . $this->renderAssignLine($valueVar, $backrefName, $objVar, $backrefAssignAccess);
                    $lines[] = "{$pad}            }";
                }
                $lines[] = "{$pad}            " . $this->renderAssignLine($objVar, $propName, $valueVar, $parentAssignAccess);
                $lines[] = "{$pad}        }";
            }
            $lines[] = "{$pad}    }";
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationAssignmentLoops(RelationNode $node, bool $isRoot, int $indent): array
    {
        $lines = [];
        if ($node->children !== []) {
            if ($isRoot) {
                $indexVar = '$index';
                $keyVar = '$rootKey';
                $objVar = '$root';
            } else {
                if ($node->indexVar === null) {
                    throw new \RuntimeException('Relation node missing index var');
                }
                $indexVar = $node->indexVar;
                $keyVar = '$relKey' . $node->id;
                $objVar = '$rel' . $node->id;
            }

            $pad = str_repeat(' ', $indent);
            $lines[] = "{$pad}foreach ({$indexVar} as {$keyVar} => {$objVar}) {";
            $innerIndent = $indent + 4;
            $padInner = str_repeat(' ', $innerIndent);

            foreach ($node->children as $child) {
                $propName = $child->property;
                $prop = var_export($propName, true);
                $parentAssignAccess = $node->assignAccess;
                $childAssignAccess = $child->assignAccess;
                $bucketVar = $child->bucketVar;
                $collectionClass = $child->collectionClass;
                $collectionClassExpr = $collectionClass !== null ? var_export($collectionClass, true) : null;
                $backrefName = $child->backref;
                $backrefExpr = $backrefName !== null ? var_export($backrefName, true) : null;
                if ($bucketVar === null) {
                    throw new \RuntimeException('Relation node missing bucket var');
                }
                if ($child->kind === RelationMapIr::KIND_ASSOCIATION) {
                    $childVar = '$relChild' . $child->id;
                    $lines[] = "{$padInner}if (isset({$bucketVar}[{$keyVar}])) {";
                    $lines[] = "{$padInner}    {$childVar} = {$bucketVar}[{$keyVar}];";
                    if ($backrefExpr !== null) {
                        $lines[] = "{$padInner}    " . $this->renderAssignLine($childVar, $backrefName, $objVar, $childAssignAccess);
                    }
                    $lines[] = "{$padInner}    " . $this->renderAssignLine($objVar, $propName, $childVar, $parentAssignAccess);
                    $lines[] = "{$padInner}}";
                } else {
                    $listVar = '$list' . $child->id;
                    $lines[] = "{$padInner}{$listVar} = {$bucketVar}[{$keyVar}] ?? [];";
                    if ($backrefExpr !== null) {
                        $itemVar = '$relItem' . $child->id;
                        $lines[] = "{$padInner}foreach ({$listVar} as {$itemVar}) {";
                        $lines[] = "{$padInner}    " . $this->renderAssignLine($itemVar, $backrefName, $objVar, $childAssignAccess);
                        $lines[] = "{$padInner}}";
                    }
                    if ($collectionClassExpr !== null) {
                        $valueVar = '$relValue' . $child->id;
                        $lines[] = "{$padInner}{$valueVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, {$listVar});";
                        $lines[] = "{$padInner}" . $this->renderAssignLine($objVar, $propName, $valueVar, $parentAssignAccess);
                    } else {
                        $lines[] = "{$padInner}" . $this->renderAssignLine($objVar, $propName, $listVar, $parentAssignAccess);
                    }
                }
            }

            $lines[] = "{$pad}}";
        }

        foreach ($node->children as $child) {
            if ($child->children !== []) {
                $lines = array_merge($lines, $this->renderRelationAssignmentLoops($child, false, $indent));
            }
        }

        return $lines;
    }

    /**
     * @return array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * }|null
     */
    private function resolveCollectionSelectCacheSupport(MapperIr $mapper, RelationSelect $relation): ?array
    {
        if ($relation->kind !== RelationMapIr::KIND_COLLECTION) {
            return null;
        }
        $support = $this->collectionCachePlanner->supportedRelation($mapper, $relation->parentType, $relation->property);
        if ($support === null || $relation->selectId === '') {
            return null;
        }

        $statementId = $relation->batch ? ($relation->batchSelectId ?? $relation->selectId) : $relation->selectId;
        $statement = $mapper->getStatement($statementId);
        if ($statement === null || $statement->getKind() !== StatementIr::KIND_SELECT || $statement->isStream()) {
            return null;
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return null;
        }
        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            return null;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $identityEnabled = $idColumns !== [] && !$statement->isReadOnly() && !$statement->isNoIdentity();
        $paramOrder = is_array($support['paramOrder'] ?? null) ? $support['paramOrder'] : [];
        if ($paramOrder === []) {
            $paramOrder = $this->context->orderedParams($statement);
        }

        return [
            'relationId' => $support['relationId'],
            'builder' => $this->context->buildMethodName($resultMap),
            'idColumns' => $idColumns,
            'paramOrder' => $paramOrder,
            'targetRoot' => $this->relationTreeBuilder->buildRelationTree($mapper, $resultMap),
            'identityTypeLiteral' => $this->context->identityTypeLiteral($resultMap),
            'snapshotMethod' => $resultMap->hasDiscriminator()
                ? 'snapshotEntity'
                : $this->context->snapshotMethodName($resultMap),
            'identityEnabled' => $identityEnabled,
        ];
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCachedCollectionSelectLoad(
        MapperIr $mapper,
        array $support,
        string $dbCallExpr,
        string $paramsExpr,
        string $rowsVar,
        string $resultVar,
        int $relId,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $relationIdLiteral = var_export($support['relationId'], true);
        $keyVar = '$__relL2Key' . $relId;
        $lines = [];
        $lines[] = "{$pad}{$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsExpr});";
        $lines[] = "{$pad}{$rowsVar} = \$this->l2CollectionCacheLoadRows({$relationIdLiteral}, {$keyVar});";
        $lines[] = "{$pad}if (is_array({$rowsVar})) {";
        $lines = array_merge(
            $lines,
            $this->renderCollectionObjectsFromRows($mapper, $support, $rowsVar, $resultVar, $relId, $indent + 4)
        );
        $lines[] = "{$pad}} else {";
        $lines[] = "{$pad}    {$rowsVar} = {$dbCallExpr};";
        $lines[] = "{$pad}    \$this->l2CollectionCacheStoreRows({$relationIdLiteral}, {$keyVar}, {$rowsVar});";
        $lines = array_merge(
            $lines,
            $this->renderCollectionObjectsFromRows($mapper, $support, $rowsVar, $resultVar, $relId, $indent + 4)
        );
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCachedBatchCollectionRelation(
        MapperIr $mapper,
        RelationSelect $relation,
        array $support,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $relId = $relation->id;
        $objectsVar = '$__relObjects' . $relId;
        $keysVar = '$__relKeys' . $relId;
        $groupVar = '$__relGroup' . $relId;
        $keyVar = '$__relKey' . $relId;
        $listVar = '$__relList' . $relId;
        $objVar = '$__relObj' . $relId;
        $valueVar = '$__relValue' . $relId;
        $propName = $relation->property;
        $collectionClassExpr = $relation->collectionClass !== null ? var_export($relation->collectionClass, true) : null;
        $backrefName = $relation->backref;
        $backrefExpr = $backrefName !== null ? var_export($backrefName, true) : null;
        $parentAssignAccess = $relation->parentAssignAccess;
        $backrefAssignAccess = $relation->backrefAssignAccess;
        $method = $relation->batchSelectId ?? $relation->selectId;
        $batchChunk = $relation->batchChunk;
        $lines = [];

        $lines[] = "{$pad}if ({$objectsVar} !== []) {";
        $lines[] = "{$pad}    {$groupVar} = [];";

        if ($relation->keyProperties !== null) {
            $ownerKeyVar = '$__relOwnerKey' . $relId;
            $keyDataVar = '$__relKeyData' . $relId;
            $cacheKeyVar = '$__relCacheKey' . $relId;
            $cacheRowsVar = '$__relCacheRows' . $relId;
            $cacheResultVar = '$__relCacheResult' . $relId;
            $missMapVar = '$__relMissMap' . $relId;

            $lines[] = "{$pad}    {$missMapVar} = [];";
            $lines[] = "{$pad}    foreach ({$keysVar} as {$ownerKeyVar} => {$keyDataVar}) {";
            $relationIdLiteral = var_export($support['relationId'], true);
            $lines[] = "{$pad}        {$cacheKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$keyDataVar});";
            $lines[] = "{$pad}        {$cacheRowsVar} = \$this->l2CollectionCacheLoadRows({$relationIdLiteral}, {$cacheKeyVar});";
            $lines[] = "{$pad}        if (is_array({$cacheRowsVar})) {";
                $lines = array_merge(
                    $lines,
                    $this->renderCollectionObjectsFromRows(
                        $mapper,
                        $support,
                        $cacheRowsVar,
                        $cacheResultVar,
                        $relId,
                        $indent + 12
                )
            );
            $lines[] = "{$pad}            {$groupVar}[{$ownerKeyVar}] = {$cacheResultVar};";
            $lines[] = "{$pad}        } else {";
            $lines[] = "{$pad}            {$missMapVar}[{$ownerKeyVar}] = {$keyDataVar};";
            $lines[] = "{$pad}        }";
            $lines[] = "{$pad}    }";
            $lines[] = "{$pad}    if ({$missMapVar} !== []) {";
                $lines = array_merge(
                    $lines,
                    $this->renderCachedBatchCollectionCompositeMisses(
                        $mapper,
                        $relation,
                        $support,
                        $method,
                        $batchChunk,
                        $groupVar,
                    $missMapVar,
                    $indent + 8
                )
            );
            $lines[] = "{$pad}    }";
        } else {
            $keyProperty = $relation->keyProperty;
            if ($keyProperty === null) {
                throw new \RuntimeException("Missing keyProperty for relation '" . $relation->property . "'");
            }

            $paramName = $support['paramOrder'][0] ?? null;
            if (!is_string($paramName) || $paramName === '') {
                throw new \RuntimeException(
                    "Missing cache param order for batch collection relation '" . $relation->property . "'"
                );
            }

            $ownerKeyVar = '$__relOwnerKey' . $relId;
            $cacheParamsVar = '$__relCacheParams' . $relId;
            $cacheKeyVar = '$__relCacheKey' . $relId;
            $cacheRowsVar = '$__relCacheRows' . $relId;
            $cacheResultVar = '$__relCacheResult' . $relId;
            $missKeysVar = '$__relMissKeys' . $relId;
            $paramNameLiteral = var_export($paramName, true);

            $lines[] = "{$pad}    {$missKeysVar} = [];";
            $lines[] = "{$pad}    foreach (array_keys({$objectsVar}) as {$ownerKeyVar}) {";
            $lines[] = "{$pad}        {$cacheParamsVar} = [{$paramNameLiteral} => {$ownerKeyVar}];";
            $relationIdLiteral = var_export($support['relationId'], true);
            $lines[] = "{$pad}        {$cacheKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$cacheParamsVar});";
            $lines[] = "{$pad}        {$cacheRowsVar} = \$this->l2CollectionCacheLoadRows({$relationIdLiteral}, {$cacheKeyVar});";
            $lines[] = "{$pad}        if (is_array({$cacheRowsVar})) {";
                $lines = array_merge(
                    $lines,
                    $this->renderCollectionObjectsFromRows(
                        $mapper,
                        $support,
                        $cacheRowsVar,
                        $cacheResultVar,
                        $relId,
                        $indent + 12
                )
            );
            $lines[] = "{$pad}            {$groupVar}[{$ownerKeyVar}] = {$cacheResultVar};";
            $lines[] = "{$pad}        } else {";
            $lines[] = "{$pad}            {$missKeysVar}[] = {$ownerKeyVar};";
            $lines[] = "{$pad}        }";
            $lines[] = "{$pad}    }";
            $lines[] = "{$pad}    if ({$missKeysVar} !== []) {";
                $lines = array_merge(
                    $lines,
                    $this->renderCachedBatchCollectionScalarMisses(
                        $mapper,
                        $relation,
                        $support,
                        $method,
                        $batchChunk,
                        $groupVar,
                    $missKeysVar,
                    $paramName,
                    $keyProperty,
                    $indent + 8
                )
            );
            $lines[] = "{$pad}    }";
        }

        $lines[] = "{$pad}    foreach ({$objectsVar} as {$keyVar} => {$listVar}) {";
        $lines[] = "{$pad}        {$valueVar} = {$groupVar}[{$keyVar}] ?? [];";
        $lines[] = "{$pad}        foreach ({$listVar} as {$objVar}) {";
        if ($backrefExpr !== null) {
            $itemVar = '$__relItemRef' . $relId;
            $lines[] = "{$pad}            foreach ({$valueVar} as {$itemVar}) {";
            $lines[] = "{$pad}                " . $this->renderAssignLine($itemVar, $backrefName, $objVar, $backrefAssignAccess);
            $lines[] = "{$pad}            }";
        }
        if ($collectionClassExpr !== null) {
            $wrappedVar = '$__relWrapped' . $relId;
            $lines[] = "{$pad}            {$wrappedVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, {$valueVar});";
            $lines[] = "{$pad}            " . $this->renderAssignLine($objVar, $propName, $wrappedVar, $parentAssignAccess);
        } else {
            $lines[] = "{$pad}            " . $this->renderAssignLine($objVar, $propName, $valueVar, $parentAssignAccess);
        }
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCachedBatchCollectionCompositeMisses(
        MapperIr $mapper,
        RelationSelect $relation,
        array $support,
        string $method,
        ?int $batchChunk,
        string $groupVar,
        string $missMapVar,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $relId = $relation->id;
        $batchKeysVar = '$__relBatchKeys' . $relId;
        $rowsVar = '$__relRows' . $relId;
        $rowVar = '$__relRow' . $relId;
        $entityVar = '$__relEntity' . $relId;
        $entityKeyVar = '$__relEntityKey' . $relId;
        $rowKeyVar = '$__relRowOwnerKey' . $relId;
        $groupRowsVar = '$__relGroupedRows' . $relId;
        $groupResultVar = '$__relGroupedResult' . $relId;
        $ownerKeyVar = '$__relOwnerKey' . $relId;
        $keyDataVar = '$__relKeyData' . $relId;
        $cacheKeyVar = '$__relCacheKey' . $relId;
        $storeRowsVar = '$__relStoreRows' . $relId;
        $relationIdLiteral = var_export($support['relationId'], true);
        $lines = [];

        $lines[] = "{$pad}{$batchKeysVar} = array_values({$missMapVar});";
        $lines = array_merge(
            $lines,
            $this->renderBatchCollectionRowsLoad($method, $batchKeysVar, $rowsVar, $batchChunk, $indent)
        );
        $lines[] = "{$pad}{$groupRowsVar} = [];";
        $lines[] = "{$pad}foreach ({$rowsVar} as {$rowVar}) {";
        $lines = array_merge(
            $lines,
            $this->renderCollectionEntityFromRow(
                $support,
                $rowVar,
                $entityVar,
                $entityKeyVar,
                $indent + 4
            )
        );
        $lines = array_merge(
            $lines,
            $this->renderCompositeBatchOwnerKeyFromEntity(
                $relation,
                $support,
                $entityVar,
                $rowKeyVar,
                $indent + 4
            )
        );
        $lines[] = "{$pad}    {$groupRowsVar}[{$rowKeyVar}][] = {$rowVar};";
        $lines[] = "{$pad}}";
        $lines[] = "{$pad}foreach ({$missMapVar} as {$ownerKeyVar} => {$keyDataVar}) {";
        $lines[] = "{$pad}    {$cacheKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$keyDataVar});";
        $lines[] = "{$pad}    {$storeRowsVar} = {$groupRowsVar}[{$ownerKeyVar}] ?? [];";
        $lines[] = "{$pad}    \$this->l2CollectionCacheStoreRows({$relationIdLiteral}, {$cacheKeyVar}, {$storeRowsVar});";
        $lines = array_merge(
            $lines,
            $this->renderCollectionObjectsFromRows(
                $mapper,
                $support,
                $storeRowsVar,
                $groupResultVar,
                $relId,
                $indent + 4
            )
        );
        $lines[] = "{$pad}    {$groupVar}[{$ownerKeyVar}] = {$groupResultVar};";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCachedBatchCollectionScalarMisses(
        MapperIr $mapper,
        RelationSelect $relation,
        array $support,
        string $method,
        ?int $batchChunk,
        string $groupVar,
        string $missKeysVar,
        string $paramName,
        string $keyProperty,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $relId = $relation->id;
        $rowsVar = '$__relRows' . $relId;
        $rowVar = '$__relRow' . $relId;
        $entityVar = '$__relEntity' . $relId;
        $entityKeyVar = '$__relEntityKey' . $relId;
        $rowKeyVar = '$__relRowOwnerKey' . $relId;
        $groupRowsVar = '$__relGroupedRows' . $relId;
        $groupResultVar = '$__relGroupedResult' . $relId;
        $ownerKeyVar = '$__relOwnerKey' . $relId;
        $cacheParamsVar = '$__relCacheParams' . $relId;
        $cacheKeyVar = '$__relCacheKey' . $relId;
        $storeRowsVar = '$__relStoreRows' . $relId;
        $keyPropLiteral = var_export($keyProperty, true);
        $paramNameLiteral = var_export($paramName, true);
        $errorMessage = var_export(
            'Missing key property ' . $keyProperty . ' for relation ' . $relation->property,
            true
        );
        $relationIdLiteral = var_export($support['relationId'], true);
        $lines = [];

        $lines = array_merge(
            $lines,
            $this->renderBatchCollectionRowsLoad($method, $missKeysVar, $rowsVar, $batchChunk, $indent)
        );
        $lines[] = "{$pad}{$groupRowsVar} = [];";
        $lines[] = "{$pad}foreach ({$rowsVar} as {$rowVar}) {";
        $lines = array_merge(
            $lines,
            $this->renderCollectionEntityFromRow(
                $support,
                $rowVar,
                $entityVar,
                $entityKeyVar,
                $indent + 4
            )
        );
        $lines[] = "{$pad}    {$rowKeyVar} = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$keyPropLiteral});";
        $lines[] = "{$pad}    if ({$rowKeyVar} === null) {";
        $lines[] = "{$pad}        throw new \\RuntimeException({$errorMessage});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    {$groupRowsVar}[{$rowKeyVar}][] = {$rowVar};";
        $lines[] = "{$pad}}";
        $lines[] = "{$pad}foreach ({$missKeysVar} as {$ownerKeyVar}) {";
        $lines[] = "{$pad}    {$cacheParamsVar} = [{$paramNameLiteral} => {$ownerKeyVar}];";
        $lines[] = "{$pad}    {$cacheKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$cacheParamsVar});";
        $lines[] = "{$pad}    {$storeRowsVar} = {$groupRowsVar}[{$ownerKeyVar}] ?? [];";
        $lines[] = "{$pad}    \$this->l2CollectionCacheStoreRows({$relationIdLiteral}, {$cacheKeyVar}, {$storeRowsVar});";
        $lines = array_merge(
            $lines,
            $this->renderCollectionObjectsFromRows(
                $mapper,
                $support,
                $storeRowsVar,
                $groupResultVar,
                $relId,
                $indent + 4
            )
        );
        $lines[] = "{$pad}    {$groupVar}[{$ownerKeyVar}] = {$groupResultVar};";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderBatchCollectionRowsLoad(
        string $method,
        string $batchKeysVar,
        string $rowsVar,
        ?int $batchChunk,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        if ($batchChunk !== null) {
            $chunkVar = '$__relChunkLoad' . md5($rowsVar . $batchKeysVar . $method);
            $chunkCountVar = '$__relChunkCountLoad' . md5($rowsVar . $batchKeysVar . $method);
            $chunkItemVar = '$__relChunkItemLoad' . md5($rowsVar . $batchKeysVar . $method);
            $chunkRowsVar = '$__relChunkRowsLoad' . md5($rowsVar . $batchKeysVar . $method);
            $chunkRowVar = '$__relChunkRowLoad' . md5($rowsVar . $batchKeysVar . $method);
            $lines[] = "{$pad}{$rowsVar} = [];";
            $lines[] = "{$pad}{$chunkVar} = [];";
            $lines[] = "{$pad}{$chunkCountVar} = 0;";
            $lines[] = "{$pad}foreach ({$batchKeysVar} as {$chunkItemVar}) {";
            $lines[] = "{$pad}    {$chunkVar}[] = {$chunkItemVar};";
            $lines[] = "{$pad}    {$chunkCountVar}++;";
            $lines[] = "{$pad}    if ({$chunkCountVar} === {$batchChunk}) {";
            $lines[] = "{$pad}        {$chunkRowsVar} = \$this->dataAccess->{$method}({$chunkVar});";
            $lines[] = "{$pad}        foreach ({$chunkRowsVar} as {$chunkRowVar}) {";
            $lines[] = "{$pad}            {$rowsVar}[] = {$chunkRowVar};";
            $lines[] = "{$pad}        }";
            $lines[] = "{$pad}        {$chunkVar} = [];";
            $lines[] = "{$pad}        {$chunkCountVar} = 0;";
            $lines[] = "{$pad}    }";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}if ({$chunkVar} !== []) {";
            $lines[] = "{$pad}    {$chunkRowsVar} = \$this->dataAccess->{$method}({$chunkVar});";
            $lines[] = "{$pad}    foreach ({$chunkRowsVar} as {$chunkRowVar}) {";
            $lines[] = "{$pad}        {$rowsVar}[] = {$chunkRowVar};";
            $lines[] = "{$pad}    }";
            $lines[] = "{$pad}}";

            return $lines;
        }

        $lines[] = "{$pad}{$rowsVar} = \$this->dataAccess->{$method}({$batchKeysVar});";
        return $lines;
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCompositeBatchOwnerKeyFromEntity(
        RelationSelect $relation,
        array $support,
        string $entityVar,
        string $keyVar,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $keyProperties = $relation->keyProperties ?? [];
        $paramOrder = $support['paramOrder'];
        if ($paramOrder === []) {
            $paramOrder = array_keys($keyProperties);
        }
        $lines = [];
        $partsVar = '$__relOwnerKeyParts' . $relation->id;
        $lines[] = "{$pad}{$partsVar} = [];";
        foreach ($paramOrder as $idx => $paramName) {
            $property = $keyProperties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                throw new \RuntimeException(
                    "Missing key property mapping for batch collection relation '{$relation->property}'."
                );
            }
            $propLiteral = var_export($property, true);
            $partVar = '$__relOwnerKeyPart' . $relation->id . '_' . $idx;
            $errorMessage = var_export(
                'Missing key property ' . $property . ' for relation ' . $relation->property,
                true
            );
            $lines[] = "{$pad}{$partVar} = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$propLiteral});";
            $lines[] = "{$pad}if ({$partVar} === null) {";
            $lines[] = "{$pad}    throw new \\RuntimeException({$errorMessage});";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$partsVar}[] = {$partVar};";
        }
        $lines[] = "{$pad}{$keyVar} = serialize({$partsVar});";

        return $lines;
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCollectionEntityFromRow(
        array $support,
        string $rowVar,
        string $entityVar,
        string $entityKeyVar,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $builder = $support['builder'];
        $lines = [];
        $lines[] = "{$pad}{$entityVar} = null;";
        if ($support['identityEnabled']) {
            $keyExpr = $this->context->renderInlineKeyExpr($rowVar, $support['idColumns'], '');
            $lines[] = "{$pad}{$entityKeyVar} = {$keyExpr};";
            $lines[] = "{$pad}if ({$entityKeyVar} !== null) {";
            $lines[] = "{$pad}    {$entityVar} = \$this->identityGet({$support['identityTypeLiteral']}, {$entityKeyVar});";
            $lines[] = "{$pad}}";
        }
        $lines[] = "{$pad}if ({$entityVar} === null) {";
        $lines[] = "{$pad}    {$entityVar} = \$this->objectConstructor->{$builder}({$rowVar});";
        if ($support['identityEnabled']) {
            $lines[] = "{$pad}    \$this->identityPut({$support['identityTypeLiteral']}, {$entityKeyVar}, {$entityVar});";
            $lines[] = "{$pad}    \$this->snapshotPut({$support['identityTypeLiteral']}, {$entityKeyVar}, \$this->{$support['snapshotMethod']}({$entityVar}));";
        }
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @param array{
     *   relationId:string,
     *   builder:string,
     *   idColumns:string[],
     *   paramOrder:string[],
     *   targetRoot:RelationNode,
     *   identityTypeLiteral:string,
     *   snapshotMethod:string,
     *   identityEnabled:bool
     * } $support
     * @return string[]
     */
    private function renderCollectionObjectsFromRows(
        MapperIr $mapper,
        array $support,
        string $rowsVar,
        string $resultVar,
        int $relId,
        int $indent
    ): array {
        $pad = str_repeat(' ', $indent);
        $rowVar = '$__relCacheRow' . $relId;
        $entityVar = '$__relCacheEntity' . $relId;
        $entityKeyVar = '$__relCacheEntityKey' . $relId;
        $targetRoot = $support['targetRoot'];
        if (!$targetRoot instanceof RelationNode) {
            throw new \RuntimeException('Collection cache support missing target relation root.');
        }
        if ($targetRoot->children !== []) {
            throw new \RuntimeException(
                "Collection cache target '{$targetRoot->resultMap->getId()}' does not support row-joined nested relations."
            );
        }

        if ($targetRoot->selectRelations === []) {
            $lines = [];
            $lines[] = "{$pad}{$resultVar} = [];";
            $lines[] = "{$pad}foreach ({$rowsVar} as {$rowVar}) {";
            $lines = array_merge(
                $lines,
                $this->renderCollectionEntityFromRow($support, $rowVar, $entityVar, $entityKeyVar, $indent + 4)
            );
            $lines[] = "{$pad}    {$resultVar}[] = {$entityVar};";
            $lines[] = "{$pad}}";

            return $lines;
        }

        $sourceRowsVar = '$__relCacheSourceRows' . $relId;
        $itemsVar = '$__relCacheItems' . $relId;
        $lines = [];
        $lines[] = "{$pad}{$resultVar} = (function(array {$sourceRowsVar}): array {";
        $lines = array_merge(
            $lines,
            $this->renderSelectRelationStateInit($targetRoot->selectRelations, $indent + 4)
        );
        $lines[] = "{$pad}    {$itemsVar} = [];";
        $lines[] = "{$pad}    foreach ({$sourceRowsVar} as {$rowVar}) {";
        $lines = array_merge(
            $lines,
            $this->renderCollectionEntityFromRow($support, $rowVar, $entityVar, $entityKeyVar, $indent + 4)
        );
        $lines = array_merge(
            $lines,
            $this->renderSelectRelations($mapper, $targetRoot, $entityVar, $rowVar, $indent + 8)
        );
        $lines[] = "{$pad}        {$itemsVar}[] = {$entityVar};";
        $lines[] = "{$pad}    }";
        $lines = array_merge(
            $lines,
            $this->renderSelectBatchRelations($mapper, $targetRoot->selectRelations, $indent + 4)
        );
        $lines[] = "{$pad}    return {$itemsVar};";
        $lines[] = "{$pad}})({$rowsVar});";

        return $lines;
    }

    /**
     * @param RelationSelect[] $selectRelations
     * @return string[]
     */
    private function renderSelectRelationStateInit(array $selectRelations, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($selectRelations as $relation) {
            if ($relation->batch) {
                $objectsVar = '$__relObjects' . $relation->id;
                $keysVar = '$__relKeys' . $relation->id;
                $lines[] = "{$pad}{$objectsVar} = [];";
                $lines[] = "{$pad}{$keysVar} = [];";
                continue;
            }

            $cacheVar = '$__relCache' . $relation->id;
            $lines[] = "{$pad}{$cacheVar} = [];";
        }

        return $lines;
    }

    private function renderAssignLine(
        string $objVar,
        string $property,
        string $valueExpr,
        ?string $assignAccess
    ): string {
        if ($assignAccess === 'setter') {
            $method = $this->context->setterName($property);
            return "{$objVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$objVar}, {$propExpr}, {$valueExpr});";
    }
}
