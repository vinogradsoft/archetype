<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\Renderer\MappedStateRenderer;
use Archetype\Codegen\Php\GeneratedNames;

final class StubGenerator
{
    public function __construct(
        private readonly PhpClassWriter $classes = new PhpClassWriter(),
        private readonly CollectionCacheRenderer $collections = new CollectionCacheRenderer(),
    ) {}

    /** Render one compiled mapping in memory. */
    public function generate(CompiledMapping $mapping): GeneratedFiles
    {
        $mapper = $mapping->mapper;
        $symbols = $mapping->symbols;
        $context = new GeneratorContext($mapping);
        $dataAccessClass = $symbols->dataAccess;
        $objectConstructorClass = $symbols->objectConstructor;
        $mapperClass = $symbols->mapper;
        $registryClass = $symbols->registry;
        $repositoryClass = $symbols->repository;

        $dataAccessGenerator = new DataAccessGenerator($context, $this->classes);
        $criteriaGenerator = new CriteriaGenerator($this->classes);
        $projectionGenerator = new ProjectionGenerator($this->classes);
        $paginationGenerator = new PaginationGenerator($this->classes);
        $access = new MappedStateRenderer($context, $mapping->objects);
        $objectConstructorGenerator = new ObjectConstructorGenerator($context, $this->classes, $access);
        $mapperGenerator = new MapperGenerator($context, $this->classes, $this->collections, $access);
        $registryGenerator = new RegistryGenerator($this->classes);
        $repositoryGenerator = new RepositoryGenerator($context, $this->classes);
        $lazyClassGenerator = new LazyClassGenerator($this->classes);

        $files = new GeneratedFiles();
        $files->add('mapper ' . $mapperClass, [
            GeneratedNames::psr0Path($dataAccessClass) => $dataAccessGenerator->render($dataAccessClass),
            GeneratedNames::psr0Path($objectConstructorClass) => $objectConstructorGenerator->render($mapper, $mapping->objects, $objectConstructorClass),
            GeneratedNames::psr0Path($mapperClass) => $mapperGenerator->render($mapperClass, $dataAccessClass, $objectConstructorClass),
            GeneratedNames::psr0Path($registryClass) => $registryGenerator->render(
                $registryClass,
                $dataAccessClass,
                $objectConstructorClass,
                $mapperClass,
                $mapping->cache,
            ),
        ]);
        $files->add('criteria', $criteriaGenerator->render($mapping));
        $files->add('projection', $projectionGenerator->render($mapper));
        $files->add('pagination', $paginationGenerator->render($mapper));
        $files->add('lazy relation', $lazyClassGenerator->render($mapping->lazy, $mapperClass));

        if ($repositoryClass !== null) {
            $files->add('repository', [
                GeneratedNames::psr0Path($repositoryClass) => $repositoryGenerator->render($repositoryClass, $mapperClass),
            ]);
        }

        return $files;
    }
}
