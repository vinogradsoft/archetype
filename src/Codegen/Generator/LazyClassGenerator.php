<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class LazyClassGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    ) {}

    /**
     * @return array<string, string> path => contents
     */
    public function render(MapperIr $mapper, string $mapperClass): array
    {
        $lazyRelations = $this->collectLazyRelations($mapper);
        if ($lazyRelations === []) {
            return [];
        }

        $mapperFqcn = '\\' . ltrim($mapperClass, '\\');
        $files = [];
        foreach ($lazyRelations as $lazyClass => $relation) {
            $namespace = $this->context->namespaceOf($lazyClass);
            $class = $this->context->classNameOf($lazyClass);
            if ($relation['kind'] === RelationMapIr::KIND_COLLECTION) {
                $baseClass = $relation['base'];
                $code = $this->renderLazyCollectionClass(
                    $namespace,
                    $class,
                    $baseClass,
                    $mapperFqcn,
                    $relation['loader']
                );
            } else {
                $baseClass = $relation['base'];
                $code = $this->renderLazyAssociationClass(
                    $namespace,
                    $class,
                    $baseClass,
                    $mapperFqcn,
                    $relation['loader']
                );
            }
            $files[$this->context->psr0Path($lazyClass)] = $code;
        }

        return $files;
    }

    /**
     * @return array<string, array{kind:string, base:string, loader:string}>
     */
    private function collectLazyRelations(MapperIr $mapper): array
    {
        $out = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                if (!$relation->isLazy()) {
                    continue;
                }
                $lazyClass = $this->context->lazyClassName($resultMap->getType(), $relation->getProperty());
                if (isset($out[$lazyClass])) {
                    continue;
                }
                $base = $this->resolveLazyBaseType($mapper, $relation);
                $out[$lazyClass] = [
                    'kind' => $relation->getKind(),
                    'base' => $base,
                    'loader' => $this->context->lazyLoaderMethod($relation->getProperty()),
                ];
            }
        }
        return $out;
    }

    private function resolveLazyBaseType(MapperIr $mapper, RelationMapIr $relation): string
    {
        if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
            $collectionClass = $relation->getCollectionClass();
            if ($collectionClass === null) {
                throw new \RuntimeException("lazy collection '{$relation->getProperty()}' missing collectionClass");
            }
            return $collectionClass;
        }

        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            throw new \RuntimeException("lazy relation '{$relation->getProperty()}' requires select");
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown select statement: {$selectId}");
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new \RuntimeException("Lazy relation '{$relation->getProperty()}' requires select with resultMap");
        }
        $target = $mapper->getResultMap($resultMapId);
        if ($target === null) {
            throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
        }
        return $target->getType();
    }

    private function renderLazyAssociationClass(
        string $namespace,
        string $class,
        string $baseClass,
        string $mapperFqcn,
        string $loaderMethod
    ): string {
        if (!class_exists($baseClass)) {
            throw new \RuntimeException("Lazy association target class not found: {$baseClass}");
        }
        $baseClassExpr = '\\' . ltrim($baseClass, '\\');

        $methods = [];
        $methods[] = $this->renderLazyCoreMethods($mapperFqcn, $loaderMethod);
        foreach ($this->renderLazyAssociationOverrides($baseClass) as $method) {
            $methods[] = $method;
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }

        return $this->templates->render('lazy_association.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'baseClass' => $baseClassExpr,
            'body' => $bodyWriter->toString(),
        ]);
    }

    private function renderLazyCollectionClass(
        string $namespace,
        string $class,
        string $baseClass,
        string $mapperFqcn,
        string $loaderMethod
    ): string {
        $baseClassExpr = '\\' . ltrim($baseClass, '\\');
        $methods = [];
        $methods[] = $this->renderLazyCoreMethods($mapperFqcn, $loaderMethod);
        foreach ($this->renderLazyCollectionOverrides() as $method) {
            $methods[] = $method;
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }

        return $this->templates->render('lazy_collection.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'baseClass' => $baseClassExpr,
            'body' => $bodyWriter->toString(),
        ]);
    }

    /**
     * @return string[]
     */
    private function renderLazyAssociationOverrides(string $baseClass): array
    {
        $ref = new \ReflectionClass($baseClass);
        $methods = [];
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->isStatic() || $method->isFinal()) {
                continue;
            }
            $name = $method->getName();
            if (str_starts_with($name, '__')) {
                continue;
            }
            $methods[] = $this->renderLazyAssociationMethod($method);
        }
        return $methods;
    }

    private function renderLazyAssociationMethod(\ReflectionMethod $method): string
    {
        $methodName = $method->getName();
        $signature = $this->context->renderReflectionSignature($method);
        $returnDecl = $this->context->renderReflectionReturnDecl($method);
        $args = $this->context->renderArgsListFromReflection($method);
        $byRef = $method->returnsReference() ? '&' : '';

        if ($this->context->isVoidReturn($method)) {
            return <<<PHP
    public function {$byRef}{$methodName}({$signature}){$returnDecl}
    {
        \$this->__lazyLoad();
        parent::{$methodName}({$args});
        return;
    }
PHP;
        }

        return <<<PHP
    public function {$byRef}{$methodName}({$signature}){$returnDecl}
    {
        \$this->__lazyLoad();
        return parent::{$methodName}({$args});
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function renderLazyCollectionOverrides(): array
    {
        return [
            $this->renderLazyCollectionMethod('contains', 'object $value', 'bool', 'parent::contains($value)'),
            $this->renderLazyCollectionMethod('getKeyOf', 'object $value', 'int|string|bool', 'parent::getKeyOf($value)'),
            $this->renderLazyCollectionMethod('keys', '', 'array', 'parent::keys()'),
            $this->renderLazyCollectionMethod('get', 'int|string $key', '?object', 'parent::get($key)'),
            $this->renderLazyCollectionMethod('set', 'int|string $key, object $value', 'void', 'parent::set($key, $value)', true),
            $this->renderLazyCollectionMethod('each', '\\Closure $callable', 'void', 'parent::each($callable)', true),
            $this->renderLazyCollectionMethod('sort', '\\Closure $comparator', 'void', 'parent::sort($comparator)', true),
            $this->renderLazyCollectionMethod('add', 'object $value', 'void', 'parent::add($value)', true),
            $this->renderLazyCollectionMethod('merge', 'array $values', 'void', 'parent::merge($values)', true),
            $this->renderLazyCollectionMethod('remove', 'int|string $index', '?object', 'parent::remove($index)'),
            $this->renderLazyCollectionMethod('removeIf', '\\Closure $predicate', 'void', 'parent::removeIf($predicate)', true),
            $this->renderLazyCollectionMethod('clear', '', 'void', 'parent::clear()', true),
            $this->renderLazyCollectionMethod('isEmpty', '', 'bool', 'parent::isEmpty()'),
            $this->renderLazyCollectionMethod('getGenerator', '\\Closure $predicate', '\\Generator', 'parent::getGenerator($predicate)'),
            $this->renderLazyCollectionMethod('getIterator', '', '\\Traversable', 'parent::getIterator()'),
            $this->renderLazyCollectionMethod('count', '', 'int', 'parent::count()'),
        ];
    }

    private function renderLazyCollectionMethod(
        string $name,
        string $signature,
        string $returnType,
        string $call,
        bool $isVoid = false
    ): string {
        $returnDecl = $returnType !== '' ? ': ' . $returnType : '';
        if ($isVoid) {
            return <<<PHP
    public function {$name}({$signature}){$returnDecl}
    {
        \$this->__lazyLoad();
        {$call};
        return;
    }
PHP;
        }

        return <<<PHP
    public function {$name}({$signature}){$returnDecl}
    {
        \$this->__lazyLoad();
        return {$call};
    }
PHP;
    }

    private function renderLazyCoreMethods(
        string $mapperFqcn,
        string $loaderMethod
    ): string {
        return <<<PHP
    private ?{$mapperFqcn} \$__lazyLoader = null;
    private mixed \$__lazyPredicate = null;
    private ?object \$__lazyParent = null;
    private static ?\\ReflectionClass \$__lazyRef = null;

    public static function __lazyCreate(): self
    {
        \$ref = self::\$__lazyRef ??= new \\ReflectionClass(self::class);
        return \$ref->newInstanceWithoutConstructor();
    }

    public function __lazyInit({$mapperFqcn} \$loader, mixed \$predicate, ?object \$parent = null): void
    {
        \$this->__lazyLoader = \$loader;
        \$this->__lazyPredicate = \$predicate;
        \$this->__lazyParent = \$parent;
    }

    private function __lazyLoad(): void
    {
        if (\$this->__lazyLoader === null) {
            return;
        }
        \$loader = \$this->__lazyLoader;
        \$predicate = \$this->__lazyPredicate;
        \$parent = \$this->__lazyParent;
        \$this->__lazyLoader = null;
        \$this->__lazyPredicate = null;
        \$this->__lazyParent = null;
        \$loader->{$loaderMethod}(\$this, \$predicate, \$parent);
    }
PHP;
    }
}
