<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Renderer\CacheApiRenderer;
use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Codegen\Generator\Renderer\CacheRegionRenderer;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\Renderer\EntityCacheRenderer;
use Archetype\Codegen\Generator\Renderer\IdentityMapRenderer;
use Archetype\Codegen\Generator\Renderer\LazyLoaderRenderer;
use Archetype\Codegen\Generator\Renderer\MappedStateRenderer;
use Archetype\Codegen\Generator\Renderer\MapperMethodRenderer;
use Archetype\Codegen\Generator\Renderer\WriteGraphRenderer;
use Archetype\Codegen\Generator\Renderer\WriteStateRenderer;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\CompiledSelect;

final class MapperGenerator
{
    private MapperMethodRenderer $methodRenderer;
    private LazyLoaderRenderer $lazyLoaderRenderer;
    private WriteGraphRenderer $writeGraphRenderer;
    private IdentityMapRenderer $identityMapRenderer;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
        private readonly CollectionCacheRenderer $collections,
        MappedStateRenderer $access,
    ) {
        $this->identityMapRenderer = new IdentityMapRenderer($this->context, $access);
        $l2CacheSyncRenderer = new \Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer(
            $context->mapping->cache->evictCollectionRegions,
        );
        $this->methodRenderer = new MapperMethodRenderer(
            $this->context, $access,
            $l2CacheSyncRenderer, $this->identityMapRenderer,
        );
        $this->lazyLoaderRenderer = new LazyLoaderRenderer($this->context, $this->identityMapRenderer);
        $this->writeGraphRenderer = new WriteGraphRenderer($this->context, $access, $l2CacheSyncRenderer, $context->mapping->writes);
    }

    public function render(
        string $mapperClass,
        string $dataAccessClass,
        string $objectConstructorClass,
    ): string {
        $mapping = $this->context->mapping;
        $cache = $mapping->cache;
        $namespace = GeneratedNames::namespaceOf($mapperClass);
        $class = GeneratedNames::shortClass($mapperClass);
        $dataAccessShort = GeneratedNames::shortClass($dataAccessClass);
        $objectConstructorShort = GeneratedNames::shortClass($objectConstructorClass);
        $lookups = [];
        $methods = [];
        foreach ($mapping->statements as $statement) {
            $methods[] = $this->methodRenderer->render($statement, $objectConstructorShort);
            if ($statement instanceof CompiledSelect && $statement->reuseIdentity && $statement->map !== null) {
                $type = $this->context->identityTypeLiteral($statement->map);
                $lookups[$type] = "\n        \$context->registerLookup({$type});";
            }
        }
        $registrations = implode('', $lookups);
        foreach ($mapping->writes->updateFields as $className => $fields) {
            $mask = WriteStateRenderer::renderFieldMask($fields);
            $registrations .= "\n        \$this->snapshotStore->registerUpdateFields(\\{$className}::class, {$mask});";
        }
        foreach (array_keys($cache->entities) as $name) {
            $type = var_export($name, true);
            $registrations .= "\n        \$context->registerEntityCache({$type}, \$this, \$this->l2EntityCacheEvict(...));";
        }
        $lazyMethods = $this->lazyLoaderRenderer->render($mapping->lazy);
        foreach ($lazyMethods as $method) {
            $methods[] = $method;
        }
        foreach ($this->identityMapRenderer->render() as $method) {
            $methods[] = $method;
        }
        foreach ($this->writeGraphRenderer->render() as $method) {
            $methods[] = $method;
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        $interfaces = array_map(static fn(string $name): string => '\\' . $name, $this->context->symbols->interfaces);
        $cacheParameters = CacheDependencies::parameters($cache->needsMapperCache(), promote: true);
        $mapperL2Properties = '';
        $l2Support = '';
        if ($cache->entities !== []) {
            $mapperL2Properties .= "\n\n" . CacheRegionRenderer::Entity->property();
            $l2Support .= "\n\n" . (new EntityCacheRenderer())->render(
                PhpLiteral::renderArrayLiteral($cache->entities, 4),
            );
        }
        if ($cache->collectionRegions !== []) {
            $mapperL2Properties .= "\n\n" . CacheRegionRenderer::Collection->property();
            $l2Support .= "\n\n" . $this->collections->render($cache->collectionReads);
        }
        if ($cache->enabled()) {
            $l2Support .= "\n\n" . (new CacheApiRenderer())->render($cache);
        }

        $body = <<<PHP
    private readonly \\Archetype\\Mapper\\SharedIdentityMap \$identityStore;
    private readonly \\Archetype\\Mapper\\SharedSnapshotMap \$snapshotStore;{$mapperL2Properties}

    public function __construct(
        private readonly {$dataAccessShort} \$dataAccess,
        private readonly {$objectConstructorShort} \$objectConstructor,
        private readonly \\Archetype\\Mapper\\SessionContext \$context{$cacheParameters}
    ) {
        \$this->identityStore = \$context->identityMap;
        \$this->snapshotStore = \$context->snapshotMap;{$registrations}
    }

    public function sessionContext(): \\Archetype\\Mapper\\SessionContext
    {
        return \$this->context;
    }{$l2Support}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body, interfaces: $interfaces);
    }
}
