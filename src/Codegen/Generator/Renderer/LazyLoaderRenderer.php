<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class LazyLoaderRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly RelationCodeRenderer $relations,
        private readonly IdentityMapRenderer $identityMapRenderer,
    ) {}

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper): array
    {
        $methods = [];
        $seen = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                if (!$relation->isLazy()) {
                    continue;
                }
                $method = $this->renderLazyLoader($mapper, $resultMap, $relation);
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
        $methodName = $statement->getId();
        $hydrator = $this->context->hydrateMethodName($targetMap);
        $backref = $relation->getBackref();
        $backrefAssignAccess = $targetMap->getAssignAccess() ?? $mapper->getAssignAccess();
        $lines = $this->identityMapRenderer->renderReadTransaction($statement);
        $lines[] = '$__scope = ' . $this->identityMapRenderer->readScope('$__readTx') . ';';
        if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
            if ($relation->hasCache()) {
                array_push($lines, ...$this->relations->renderCachedCollectionSelectLoad(
                    $relation->relationId($parentMap->getType()),
                    $statement, '...$params', '$params', '$items', 0,
                ));
            } else {
                $lines[] = "\$items = \$this->{$methodName}(...\$params);";
                if ($statement->isStream()) {
                    $lines[] = '$items = iterator_to_array($items, false);';
                }
            }
            if ($backref !== null) {
                $lines[] = 'if ($parent !== null) {';
                $lines[] = '    foreach ($items as $item) {';
                array_push($lines, ...$this->relations->renderAssignment('$item', $backref, '$parent', $backrefAssignAccess, 8, lazyLoad: true));
                $lines[] = '    }';
                $lines[] = '}';
            }
            $lines[] = '\\Archetype\\Codegen\\Runtime\\CollectionHelper::fill($obj, $items);';
        } else {
            $rowVar = '$__lazyRow';
            $lines[] = "{$rowVar} = \$this->dataAccess->{$methodName}(...\$params)[0] ?? null;";
            $lines[] = "if ({$rowVar} === null) {";
            $lines[] = "    throw new \\RuntimeException('No rows returned for {$methodName}');";
            $lines[] = "}";
            $lines[] = "\$this->objectConstructor->{$hydrator}(\$obj, {$rowVar});";
            if ($backref !== null) {
                $lines[] = "if (\$parent !== null) {";
                array_push($lines, ...$this->relations->renderAssignment('$obj', $backref, '$parent', $backrefAssignAccess, 4, lazyLoad: true));
                $lines[] = "}";
            }
        }

        $lines[] = $this->identityMapRenderer->scopeCheck($statement->getLockMode() !== null);
        // A proxy can have been assigned long before the transaction that first reads it.
        $lines[] = 'if ($__readTx instanceof \Archetype\Database\TransactionHookExecutor) {';
        $lines[] = '    $__readTx->addAfterRollbackCallback(fn() => $obj->__lazyInit($this, $params, $parent));';
        $lines[] = '}';
        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    public function {$loaderMethod}({$lazyClassExpr} \$obj, array \$params, ?object \$parent = null): void
    {
{$body}
    }
PHP;
    }
}
