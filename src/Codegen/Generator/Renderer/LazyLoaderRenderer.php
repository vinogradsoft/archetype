<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Planning\LazyRelationPlan;

final class LazyLoaderRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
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
        $assignments = new RelationAssignmentRenderer($scope);
        $statement = $this->context->mapping->select($plan->selectId);
        $loaderMethod = $plan->loaderMethod;
        $lazyClassExpr = '\\' . $plan->proxyClass;
        $methodName = $statement->id;
        $hydrator = $this->context->methods($plan->target)->hydrate;
        $backref = $plan->backref;
        $tx = $scope->local('__readTx');
        $lines = $this->identityMapRenderer->renderReadTransaction($statement, $tx);
        $lines[] = $scope->local('__scope') . ' = ' . $this->identityMapRenderer->readScope($tx) . ';';
        if ($plan->collection !== null) {
            $args = '$params';
            $convert = [];
            foreach ($plan->argumentTypes as $name => $type) {
                if ($type !== 'string') {
                    continue;
                }
                $args = $scope->local('__arguments');
                $index = var_export($name, true);
                $convert[] = "{$args}[{$index}] = (string)\$params[{$index}];";
            }
            if ($convert !== []) {
                $lines[] = "{$args} = \$params;";
                array_push($lines, ...$convert);
            }
            if ($plan->cacheId !== null) {
                $relations = new RelationSelectRenderer($this->context, $this->identityMapRenderer, $scope);
                $key = $scope->local('__relCacheKey');
                $literal = var_export($plan->cacheId, true);
                $lines[] = "{$key} = \\Archetype\\Cache\\CollectionCacheKey::encode({$literal}, \$params);";
                array_push($lines, ...$relations->renderCachedCollectionSelectLoad(
                    $plan->cacheId,
                    $statement, '...' . $args, $key, '$items', 0,
                ));
            } else {
                $lines[] = "\$items = \$this->{$methodName}(...{$args});";
                if ($statement->options->stream) {
                    $lines[] = '$items = iterator_to_array($items, false);';
                }
            }
            if ($backref !== null) {
                $lines[] = 'if ($parent !== null) {';
                $lines[] = '    foreach ($items as $item) {';
                array_push($lines, ...$assignments->renderAssignment('$item', $backref, '$parent', 8, lazyLoad: true, exclusive: true));
                $lines[] = '    }';
                $lines[] = '}';
            }
            array_push($lines, ...$assignments->renderCollectionFill($plan->collection, '$obj', '$items'));
        } else {
            $rowVar = '$__lazyRow';
            $lines[] = "{$rowVar} = \$this->dataAccess->{$methodName}(...\$params)[0] ?? null;";
            $lines[] = "if ({$rowVar} === null) {";
            $lines[] = "    throw new \\RuntimeException('No rows returned for {$methodName}');";
            $lines[] = "}";
            $lines[] = "\$this->objectConstructor->{$hydrator}(\$obj, {$rowVar});";
            if ($backref !== null) {
                $lines[] = "if (\$parent !== null) {";
                array_push($lines, ...$assignments->renderAssignment('$obj', $backref, '$parent', 4, lazyLoad: true));
                $lines[] = "}";
            }
        }

        $lines[] = $this->identityMapRenderer->scopeCheck($scope, $statement->sql->lock !== null);
        if (isset($relations, $key) && $plan->cacheId !== null) {
            array_push($lines, ...$relations->publish($plan->cacheId, $key, 0));
        }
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
