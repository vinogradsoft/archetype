<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\LazyRelationPlan;

final class LazyLoaderRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly RelationCodeRenderer $relations,
        private readonly IdentityMapRenderer $identityMapRenderer,
    ) {}

    /**
     * @param array<string, LazyRelationPlan> $plans
     * @return list<string>
     */
    public function render(array $plans): array
    {
        $methods = [];
        foreach ($plans as $plan) {
            $methods[] = $this->renderLazyLoader($plan);
        }
        return $methods;
    }

    private function renderLazyLoader(LazyRelationPlan $plan): string
    {
        $query = $plan->query;
        $statement = $query->select;
        $loaderMethod = $plan->loaderMethod;
        $lazyClassExpr = '\\' . $plan->proxyClass;
        $methodName = $statement->getId();
        $hydrator = $this->context->hydrateMethodName($plan->target);
        $backref = $query->backref;
        $backrefAssignAccess = $query->backrefAssignAccess;
        $lines = $this->identityMapRenderer->renderReadTransaction($statement);
        $lines[] = '$__scope = ' . $this->identityMapRenderer->readScope('$__readTx') . ';';
        if ($plan->reset !== null) {
            if ($query->cacheId !== null) {
                array_push($lines, ...$this->relations->renderCachedCollectionSelectLoad(
                    $query->cacheId,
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
