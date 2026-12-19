<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\PhpMethodSignature;
use Archetype\Codegen\Planning\LazyCollectionReset;
use Archetype\Codegen\Planning\LazyRelationPlan;

final class LazyClassGenerator
{
    public function __construct(
        private readonly PhpClassWriter $classes
    ) {}

    /**
     * @param array<string, LazyRelationPlan> $plans
     * @return array<string, string> path => contents
     */
    public function render(array $plans, string $mapperClass): array
    {
        $files = [];
        foreach ($plans as $plan) {
            $files[GeneratedNames::psr0Path($plan->proxyClass)] = $this->renderLazyClass($plan, $mapperClass);
        }
        return $files;
    }

    private function renderLazyClass(LazyRelationPlan $plan, string $mapperClass): string
    {
        $reset = match ($plan->reset) {
            LazyCollectionReset::ExchangeArray => 'parent::exchangeArray([]);',
            LazyCollectionReset::Clear => 'parent::clear();',
            null => null,
        };
        $writer = new CodeWriter();
        $writer->addBlock($this->renderLazyCoreMethods('\\' . ltrim($mapperClass, '\\'), $plan->loaderMethod, $reset));
        foreach ($plan->methods as $method) {
            $writer->addBlock($this->renderLazyMethod($method), 2);
        }

        $namespace = GeneratedNames::namespaceOf($plan->proxyClass);
        $class = GeneratedNames::shortClass($plan->proxyClass);
        $body = $writer->toString();
        return $this->classes->render($namespace, $class, $body, parent: '\\' . ltrim($plan->baseClass, '\\'));
    }

    private function renderLazyMethod(PhpMethodSignature $method): string
    {
        $name = $method->name;
        $signature = $method->parameters;
        $args = $method->arguments;
        $returnDecl = $method->returnDeclaration;
        $byRef = $method->byReference ? '&' : '';
        $return = $method->returnsValue ? 'return ' : '';

        return <<<PHP
    public function {$byRef}{$name}({$signature}){$returnDecl}
    {
        \$this->__lazyLoad();
        {$return}parent::{$name}({$args});
    }
PHP;
    }

    private function renderLazyCoreMethods(
        string $mapperFqcn,
        string $loaderMethod,
        ?string $reset,
    ): string {
        $collection = $reset !== null;
        // A graph may read a single target's properties without invoking an intercepted method.
        $loadAccess = $collection ? 'private' : '/** @internal */ public';
        $beforeLoad = $collection ? <<<PHP

            if (\$this->__lazyStarted) {
                {$reset}
            }
            \$this->__lazyStarted = true;
PHP : '';
        $state = $collection
            ? "\n    private bool \$__lazyStarted = false;"
            : "\n    private static ?\\ReflectionClass \$__lazyRef = null;";
        $create = $collection ? 'return new self();' : <<<'PHP'
$ref = self::$__lazyRef ??= new \ReflectionClass(self::class);
        return $ref->newInstanceWithoutConstructor();
PHP;
        return <<<PHP
    private ?{$mapperFqcn} \$__lazyLoader = null;
    private array \$__lazyParams = [];
    private ?object \$__lazyParent = null;{$state}

    public static function __lazyCreate(): self
    {
        {$create}
    }

    public function __lazyInit({$mapperFqcn} \$loader, array \$params, ?object \$parent = null): void
    {
        \$this->__lazyLoader = \$loader;
        \$this->__lazyParams = \$params;
        \$this->__lazyParent = \$parent;
    }

    {$loadAccess} function __lazyLoad(): void
    {
        if (\$this->__lazyLoader === null) {
            return;
        }
        \$loader = \$this->__lazyLoader;
        \$this->__lazyLoader = null;
        try {{$beforeLoad}
            \$loader->{$loaderMethod}(\$this, \$this->__lazyParams, \$this->__lazyParent);
        } catch (\\Throwable \$error) {
            \$this->__lazyLoader = \$loader;
            throw \$error;
        }
        \$this->__lazyParams = [];
        \$this->__lazyParent = null;
    }
PHP;
    }
}
