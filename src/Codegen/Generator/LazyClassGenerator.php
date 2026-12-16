<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;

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
            $code = $this->renderLazyClass(
                $namespace,
                $class,
                $relation['base'],
                $mapperFqcn,
                $relation['loader'],
                $relation['kind'] === RelationMapIr::KIND_COLLECTION,
            );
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

    private function renderLazyClass(
        string $namespace,
        string $class,
        string $baseClass,
        string $mapperFqcn,
        string $loaderMethod,
        bool $collection,
    ): string {
        if (!class_exists($baseClass)) {
            throw new \RuntimeException("Lazy target class not found: {$baseClass}");
        }
        $ref = new \ReflectionClass($baseClass);
        if ($ref->isFinal() || $ref->isAbstract() || $ref->isReadOnly()) {
            throw new \RuntimeException("Lazy target must be an extensible, concrete, non-readonly class: {$baseClass}");
        }
        if ($collection && (!$ref->isInstantiable() || $ref->getConstructor()?->getNumberOfRequiredParameters() > 0)) {
            throw new \RuntimeException("Lazy collection must be constructible without arguments: {$baseClass}");
        }
        foreach (['__lazyCreate', '__lazyInit', '__lazyLoad'] as $name) {
            if ($ref->hasMethod($name)) {
                throw new \RuntimeException("Lazy target declares reserved method {$baseClass}::{$name}()");
            }
        }
        $state = ['__lazyLoader', '__lazyParams', '__lazyParent', $collection ? '__lazyStarted' : '__lazyRef'];
        foreach ($state as $name) {
            if ($ref->hasProperty($name)) {
                throw new \RuntimeException("Lazy target declares reserved property {$baseClass}::\${$name}");
            }
        }
        $writer = new CodeWriter();
        $reset = $collection ? $this->collectionReset($ref) : null;
        $writer->addBlock($this->renderLazyCoreMethods($mapperFqcn, $loaderMethod, $reset));
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || str_starts_with($method->getName(), '__')) {
                continue;
            }
            if ($method->isFinal()) {
                throw new \RuntimeException("Cannot intercept final lazy method {$baseClass}::{$method->name}()");
            }
            $writer->addBlock($this->renderLazyMethod($method), 2);
        }

        return $this->templates->render('lazy.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'baseClass' => '\\' . ltrim($baseClass, '\\'),
            'body' => $writer->toString(),
        ]);
    }

    private function renderLazyMethod(\ReflectionMethod $method): string
    {
        $name = $method->getName();
        $signature = $this->context->renderReflectionSignature($method);
        $returnDecl = $this->context->renderReflectionReturnDecl($method);
        $args = $this->context->renderArgsListFromReflection($method);
        $byRef = $method->returnsReference() ? '&' : '';
        $return = in_array($returnDecl, [': void', ': never'], true) ? '' : 'return ';

        return <<<PHP
    public function {$byRef}{$name}({$signature}){$returnDecl}
    {
        \$this->__lazyLoad();
        {$return}parent::{$name}({$args});
    }
PHP;
    }

    /** @param \ReflectionClass<object> $class */
    private function collectionReset(\ReflectionClass $class): string
    {
        if (is_a($class->getName(), \ArrayObject::class, true)) {
            return 'parent::exchangeArray([]);';
        }
        $clear = $class->hasMethod('clear') ? $class->getMethod('clear') : null;
        if ($clear === null || !$clear->isPublic() || $clear->isStatic() || $clear->getNumberOfRequiredParameters() !== 0) {
            throw new \RuntimeException("Lazy collection {$class->getName()} must extend ArrayObject or provide public clear() for reloads");
        }
        return 'parent::clear();';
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
