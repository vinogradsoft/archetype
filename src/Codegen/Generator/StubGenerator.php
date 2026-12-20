<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\Renderer\MappedStateRenderer;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Php\GeneratedNames;

final class StubGenerator
{
    public function __construct(
        private readonly PhpClassWriter $classes = new PhpClassWriter(),
        private readonly CollectionCacheRenderer $collections = new CollectionCacheRenderer(),
    ) {}

    /**
     * @return array<string, string> path => contents
     */
    public function generate(CompiledMapping $mapping): array
    {
        $mapper = $mapping->mapper;
        $symbols = $mapping->symbols;
        $context = new GeneratorContext($mapping);
        $dataAccessClass = $symbols->dataAccess;
        $objectConstructorClass = $symbols->objectConstructor;
        $mapperClass = $symbols->mapper;
        $registryClass = $symbols->registry;
        $repositoryClass = $symbols->repository;

        $dataAccessGenerator = new DataAccessGenerator($context, $this->classes, $mapping);
        $criteriaGenerator = new CriteriaGenerator($this->classes);
        $projectionGenerator = new ProjectionGenerator($this->classes);
        $paginationGenerator = new PaginationGenerator($this->classes);
        $access = new MappedStateRenderer($context, $mapping->objects);
        $objectConstructorGenerator = new ObjectConstructorGenerator($context, $this->classes, $access);
        $mapperGenerator = new MapperGenerator($context, $this->classes, $this->collections, $mapping, $access);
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
        $files->add('criteria', $criteriaGenerator->render($mapper));
        $files->add('projection', $projectionGenerator->render($mapper));
        $files->add('pagination', $paginationGenerator->render($mapper));
        $files->add('lazy relation', $lazyClassGenerator->render($mapping->reads->lazy, $mapperClass));

        if ($repositoryClass !== null) {
            $files->add('repository', [
                GeneratedNames::psr0Path($repositoryClass) => $repositoryGenerator->render($mapper, $repositoryClass, $mapperClass),
            ]);
        }

        return $files->all();
    }

    /**
     * @return string[] written file paths
     */
    public function write(CompiledMapping $mapping, string $baseDir): array
    {
        $files = $this->generate($mapping);
        return $this->writeFiles($files, $baseDir);
    }

    /**
     * @param array<string, string> $files path => contents
     * @return list<string> Output file paths
     */
    public function writeFiles(array $files, string $baseDir, bool $dryRun = false): array
    {
        $output = new GeneratedFiles();
        $output->add('output', $files);
        return GenerationPublisher::publish($output, $baseDir, $dryRun)->paths;
    }
}
