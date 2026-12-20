<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Planning\LazyRelationPlan;
use Archetype\Codegen\Planning\MapperReadPlan;

final class LazyLoaderRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MapperReadPlan $reads,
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
        $scope = new MethodScope(['obj', 'params', 'parent']);
        $relations = new RelationCodeRenderer($this->context, $this->reads, $this->identityMapRenderer, $scope);
        $query = $plan->query;
        $statement = $query->select;
        $loaderMethod = $plan->loaderMethod;
        $lazyClassExpr = '\\' . $plan->proxyClass;
        $methodName = $statement->getId();
        $hydrator = $this->context->methods($plan->target)->hydrate;
        $backref = $query->backref;
        $backrefAssignAccess = $query->backrefAssignAccess;
        $tx = $scope->local('__readTx');
        $lines = $this->identityMapRenderer->renderReadTransaction($statement, $tx);
        $lines[] = $scope->local('__scope') . ' = ' . $this->identityMapRenderer->readScope($tx) . ';';
        if ($plan->reset !== null) {
            if ($query->cacheId !== null) {
                array_push($lines, ...$relations->renderCachedCollectionSelectLoad(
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
                array_push($lines, ...$relations->renderAssignment('$item', $backref, '$parent', $backrefAssignAccess, 8, lazyLoad: true));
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
                array_push($lines, ...$relations->renderAssignment('$obj', $backref, '$parent', $backrefAssignAccess, 4, lazyLoad: true));
                $lines[] = "}";
            }
        }

        $lines[] = $this->identityMapRenderer->scopeCheck($scope, $statement->getLockMode() !== null);
        // A proxy can have been assigned long before the transaction that first reads it.
        $lines[] = "if ({$tx} instanceof \\Archetype\\Database\\TransactionHookExecutor) {";
        $lines[] = "    {$tx}->addAfterRollbackCallback(fn() => \$obj->__lazyInit(\$this, \$params, \$parent));";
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
