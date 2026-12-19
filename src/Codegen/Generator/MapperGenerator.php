<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Renderer\CacheApiRenderer;
use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Codegen\Generator\Renderer\CacheRegionRenderer;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\Renderer\EntityCacheRenderer;
use Archetype\Codegen\Generator\Renderer\IdentityMapRenderer;
use Archetype\Codegen\Generator\Renderer\LazyLoaderRenderer;
use Archetype\Codegen\Generator\Renderer\MappedStateRenderer;
use Archetype\Codegen\Generator\Renderer\MapperMethodRenderer;
use Archetype\Codegen\Generator\Renderer\RelationCodeRenderer;
use Archetype\Codegen\Generator\Renderer\WriteGraphRenderer;
use Archetype\Codegen\Php\GeneratedNames;

final class MapperGenerator
{
    private RelationCodeRenderer $relationRenderer;
    private MapperMethodRenderer $methodRenderer;
    private LazyLoaderRenderer $lazyLoaderRenderer;
    private WriteGraphRenderer $writeGraphRenderer;
    private IdentityMapRenderer $identityMapRenderer;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
        private readonly CollectionCacheRenderer $collections,
        private readonly CompiledMapping $mapping,
        MappedStateRenderer $access,
    ) {
        $reads = $mapping->reads;
        $writes = $mapping->writes;
        $this->identityMapRenderer = new IdentityMapRenderer($this->context, $access);
        $this->relationRenderer = new RelationCodeRenderer($this->context, $reads, $this->identityMapRenderer);
        $l2CacheSyncRenderer = new \Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer();
        $this->methodRenderer = new MapperMethodRenderer(
            $this->context, $access, $this->relationRenderer, $writes,
            $l2CacheSyncRenderer, $this->identityMapRenderer,
        );
        $this->lazyLoaderRenderer = new LazyLoaderRenderer($this->context, $this->relationRenderer, $this->identityMapRenderer);
        $this->writeGraphRenderer = new WriteGraphRenderer($this->context, $access, $l2CacheSyncRenderer, $writes, $reads);
    }

    public function render(
        string $mapperClass,
        string $dataAccessClass,
        string $objectConstructorClass,
    ): string {
        $mapper = $this->mapping->mapper;
        $cache = $this->mapping->cache;
        $namespace = GeneratedNames::namespaceOf($mapperClass);
        $class = GeneratedNames::shortClass($mapperClass);
        $dataAccessShort = GeneratedNames::shortClass($dataAccessClass);
        $objectConstructorShort = GeneratedNames::shortClass($objectConstructorClass);
        $graph = $this->mapping->writes->graph;
        $methods = [];
        foreach ($mapper->getStatements() as $statement) {
            $methods[] = $this->methodRenderer->render(
                $statement,
                $mapper,
                $this->mapping->reads->statements[$statement->getId()] ?? null,
                $objectConstructorShort,
                $graph,
            );
        }
        $lazyMethods = $this->lazyLoaderRenderer->render($this->mapping->reads->lazy);
        foreach ($lazyMethods as $method) {
            $methods[] = $method;
        }
        $identityMethods = $this->identityMapRenderer->render($mapper, $graph->lookupWriteTargets);
        foreach ($identityMethods as $method) {
            $methods[] = $method;
        }
        $identityInterfaceMethods = $this->identityMapRenderer->renderInterfaceMethods($mapper);
        foreach ($identityInterfaceMethods as $method) {
            $methods[] = $method;
        }
        foreach ($this->writeGraphRenderer->render($mapper) as $method) {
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
    private \\Archetype\\Mapper\\SharedIdentityMap \$identityStore;
    private \\Archetype\\Mapper\\SharedSnapshotMap \$snapshotStore;{$mapperL2Properties}

    public function __construct(
        private readonly {$dataAccessShort} \$dataAccess,
        private readonly {$objectConstructorShort} \$objectConstructor{$cacheParameters}
    ) {
        \$this->identityStore = new \\Archetype\\Mapper\\SharedIdentityMap();
        \$this->snapshotStore = new \\Archetype\\Mapper\\SharedSnapshotMap();
    }

    public function setIdentityMap(\\Archetype\\Mapper\\SharedIdentityMap \$identityMap): void
    {
        \$this->identityStore = \$identityMap;
    }

    public function setSnapshotMap(\\Archetype\\Mapper\\SharedSnapshotMap \$snapshotMap): void
    {
        \$this->snapshotStore = \$snapshotMap;
    }{$l2Support}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body, interfaces: $interfaces);
    }
}
