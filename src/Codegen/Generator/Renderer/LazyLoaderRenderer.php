<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class LazyLoaderRenderer
{
    private L2CollectionCachePlanner $collectionCachePlanner;

    public function __construct(
        private readonly GeneratorContext $context
    ) {
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
    }

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper, string $mapperClass): array
    {
        $methods = [];
        $seen = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                if (!$relation->isLazy()) {
                    continue;
                }
                $method = $this->renderLazyLoader($mapper, $mapperClass, $resultMap, $relation);
                $methodName = $relation->getProperty();
                $loaderMethod = $this->context->lazyLoaderMethod($methodName);
                if (isset($seen[$loaderMethod])) {
                    throw new \RuntimeException("Duplicate lazy loader method: {$loaderMethod}");
                }
                $seen[$loaderMethod] = true;
                $methods[] = $method;
            }
        }

        return $methods;
    }

    private function renderLazyLoader(
        MapperIr $mapper,
        string $mapperClass,
        ResultMapIr $parentMap,
        RelationMapIr $relation
    ): string {
        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            throw new \RuntimeException('lazy relation requires select');
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown select statement: {$selectId}");
        }
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            throw new \RuntimeException("Lazy relation '{$relation->getProperty()}' requires select statement");
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new \RuntimeException("Lazy relation '{$relation->getProperty()}' requires select with resultMap");
        }
        $targetMap = $mapper->getResultMap($resultMapId);
        if ($targetMap === null) {
            throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
        }

        $loaderMethod = $this->context->lazyLoaderMethod($relation->getProperty());
        $lazyClass = $this->context->lazyClassName($parentMap->getType(), $relation->getProperty());
        $lazyClassExpr = '\\' . ltrim($lazyClass, '\\');
        $paramOrder = $this->resolveParamOrder($statement, $relation);
        $argsLines = $this->renderLazyArgs($paramOrder);
        $argsExpr = '$__lazyArgs';
        $dataVar = '$__lazyData';
        $methodName = $statement->getId();
        $builder = $this->context->buildMethodName($targetMap);
        $hydrator = $this->context->hydrateMethodName($targetMap);
        $backref = $relation->getBackref();
        $backrefExpr = $backref !== null ? var_export($backref, true) : null;
        $backrefAssignAccess = $backref !== null
            ? $this->resolveSelectTargetAssignAccess($mapper, $selectId)
            : null;
        $collectionCacheSupport = $relation->getKind() === RelationMapIr::KIND_COLLECTION
            ? $this->collectionCachePlanner->supportedRelation($mapper, $parentMap->getType(), $relation->getProperty())
            : null;

        $lines = [];
        $lines = array_merge($lines, $argsLines);
        if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $collectionCacheSupport !== null) {
            $cacheKeyVar = '$__lazyCacheKey';
            $cacheParamsExpr = $this->renderLazyCacheParamsExpr($paramOrder, $argsExpr);
            $relationIdLiteral = var_export($collectionCacheSupport['relationId'], true);
            $lines[] = "{$cacheKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$cacheParamsExpr});";
            $lines[] = "{$dataVar} = \$this->l2CollectionCacheLoadRows({$relationIdLiteral}, {$cacheKeyVar});";
            $lines[] = "if ({$dataVar} === null) {";
            $lines[] = "    {$dataVar} = \$this->dataAccess->{$methodName}(...{$argsExpr});";
            $lines[] = "    \$this->l2CollectionCacheStoreRows({$relationIdLiteral}, {$cacheKeyVar}, {$dataVar});";
            $lines[] = "}";
        } else {
            $lines[] = "{$dataVar} = \$this->dataAccess->{$methodName}(...{$argsExpr});";
        }
        if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
            $itemVar = '$__lazyItem';
            $itemsVar = '$__lazyItems';
            $lines[] = "{$itemsVar} = [];";
            $lines[] = "foreach ({$dataVar} as {$itemVar}) {";
            $lines[] = "    \$__lazyObj = \$this->objectConstructor->{$builder}({$itemVar});";
            if ($backrefExpr !== null) {
                $lines[] = "    if (\$parent !== null) {";
                $lines[] = "        " . $this->renderAssignLine('$__lazyObj', $backref, '$parent', $backrefAssignAccess);
                $lines[] = "    }";
            }
            $lines[] = "    {$itemsVar}[] = \$__lazyObj;";
            $lines[] = "}";
            $lines[] = "\\Archetype\\Codegen\\Runtime\\CollectionHelper::fill(\$obj, {$itemsVar});";
        } else {
            $rowVar = '$__lazyRow';
            $lines[] = "{$rowVar} = {$dataVar}[0] ?? null;";
            $lines[] = "if ({$rowVar} === null) {";
            $lines[] = "    throw new \\RuntimeException('No rows returned for {$methodName}');";
            $lines[] = "}";
            $lines[] = "\$this->objectConstructor->{$hydrator}(\$obj, {$rowVar});";
            if ($backrefExpr !== null) {
                $lines[] = "if (\$parent !== null) {";
                $lines[] = "    " . $this->renderAssignLine('$obj', $backref, '$parent', $backrefAssignAccess);
                $lines[] = "}";
            }
        }

        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    public function {$loaderMethod}({$lazyClassExpr} \$obj, mixed \$predicate, ?object \$parent = null): void
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function resolveParamOrder(StatementIr $statement, RelationMapIr $relation): array
    {
        $paramMap = $relation->getSelectParamMap();
        if ($paramMap === null) {
            $order = $this->context->orderedParams($statement);
            if (count($order) !== 1) {
                throw new \RuntimeException(
                    "Lazy relation '{$relation->getProperty()}' requires select with single parameter"
                );
            }
            return $order;
        }

        $order = $this->context->orderedParams($statement);
        $ordered = [];
        foreach ($order as $name) {
            if (array_key_exists($name, $paramMap)) {
                $ordered[] = $name;
            }
        }
        if (count($ordered) !== count($paramMap)) {
            throw new \RuntimeException(
                "Lazy relation '{$relation->getProperty()}' parameter mapping is incomplete"
            );
        }
        return $ordered;
    }

    /**
     * @param string[] $paramOrder
     * @return string[]
     */
    private function renderLazyArgs(array $paramOrder): array
    {
        $argsExpr = '$__lazyArgs';
        $lines = [];
        $lines[] = "{$argsExpr} = [];";
        if (count($paramOrder) === 1) {
            $paramName = var_export($paramOrder[0], true);
            $lines[] = "if (is_array(\$predicate)) {";
            $lines[] = "    if (!array_key_exists({$paramName}, \$predicate)) {";
            $lines[] = "        throw new \\RuntimeException('Missing lazy parameter ' . {$paramName});";
            $lines[] = "    }";
            $lines[] = "    {$argsExpr}[] = \$predicate[{$paramName}];";
            $lines[] = "} else {";
            $lines[] = "    {$argsExpr}[] = \$predicate;";
            $lines[] = "}";
            return $lines;
        }

        $lines[] = "if (!is_array(\$predicate)) {";
        $lines[] = "    throw new \\RuntimeException('Lazy parameters must be array');";
        $lines[] = "}";
        foreach ($paramOrder as $name) {
            $nameExpr = var_export($name, true);
            $lines[] = "if (!array_key_exists({$nameExpr}, \$predicate)) {";
            $lines[] = "    throw new \\RuntimeException('Missing lazy parameter ' . {$nameExpr});";
            $lines[] = "}";
            $lines[] = "{$argsExpr}[] = \$predicate[{$nameExpr}];";
        }
        return $lines;
    }

    /**
     * @param string[] $paramOrder
     */
    private function renderLazyCacheParamsExpr(array $paramOrder, string $argsExpr): string
    {
        $pairs = [];
        foreach ($paramOrder as $idx => $name) {
            $pairs[] = var_export($name, true) . ' => ' . $argsExpr . '[' . $idx . ']';
        }

        return '[' . implode(', ', $pairs) . ']';
    }

    private function resolveAssignAccess(MapperIr $mapper, ResultMapIr $resultMap): ?string
    {
        $assign = $resultMap->getAssignAccess() ?? $mapper->getAssignAccess();
        if ($assign === 'mixed') {
            return null;
        }
        return $assign;
    }

    private function resolveSelectTargetAssignAccess(MapperIr $mapper, string $selectId): ?string
    {
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return $mapper->getAssignAccess();
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return $mapper->getAssignAccess();
        }
        $target = $mapper->getResultMap($resultMapId);
        if ($target === null) {
            return $mapper->getAssignAccess();
        }
        return $this->resolveAssignAccess($mapper, $target);
    }

    private function renderAssignLine(
        string $objVar,
        ?string $property,
        string $valueExpr,
        ?string $assignAccess
    ): string {
        if ($property === null) {
            throw new \RuntimeException('Missing backref property for lazy assignment');
        }
        if ($assignAccess === 'setter') {
            $method = $this->context->setterName($property);
            return "{$objVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$objVar}, {$propExpr}, {$valueExpr});";
    }
}
