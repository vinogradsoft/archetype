<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Output\GenerationPublisher;

final class StubGenerator
{
    public function __construct(
        private readonly GeneratorContext $context = new GeneratorContext(),
        private readonly PhpClassWriter $classes = new PhpClassWriter(),
        private readonly CollectionCacheRenderer $collections = new CollectionCacheRenderer(),
    ) {}

    /**
     * @return array<string, string> path => contents
     */
    public function generate(CompiledMapping $mapping): array
    {
        $mapper = $mapping->mapper;
        $namespace = $mapper->getNamespace();
        $baseName = $mapper->getClassPrefix() ?? $this->context->baseNameFromNamespace($namespace);

        $dataAccessClass = $namespace . '\\' . $baseName . 'DataAccess';
        $objectConstructorClass = $namespace . '\\' . $baseName . 'ObjectConstructor';
        $mapperClass = $namespace . '\\' . $baseName . 'Mapper';
        $registryClass = $namespace . '\\' . $baseName . 'Registry';
        $repositoryClass = $this->context->repositoryClassName($mapper, $baseName);

        $dataAccessGenerator = new DataAccessGenerator($this->context, $this->classes, $mapping);
        $criteriaGenerator = new CriteriaGenerator($this->context, $this->classes);
        $projectionGenerator = new ProjectionGenerator($this->context, $this->classes);
        $paginationGenerator = new PaginationGenerator($this->context, $this->classes);
        $objectConstructorGenerator = new ObjectConstructorGenerator($this->context, $this->classes);
        $mapperGenerator = new MapperGenerator($this->context, $this->classes, $this->collections, $mapping);
        $registryGenerator = new RegistryGenerator($this->context, $this->classes);
        $repositoryGenerator = new RepositoryGenerator($this->context, $this->classes);
        $lazyClassGenerator = new LazyClassGenerator($this->context, $this->classes);

        $files = new GeneratedFiles();
        $files->add('mapper ' . $mapperClass, [
            $this->context->psr0Path($dataAccessClass) => $dataAccessGenerator->render($dataAccessClass),
            $this->context->psr0Path($objectConstructorClass) => $objectConstructorGenerator->render($mapper, $objectConstructorClass),
            $this->context->psr0Path($mapperClass) => $mapperGenerator->render($mapperClass, $dataAccessClass, $objectConstructorClass),
            $this->context->psr0Path($registryClass) => $registryGenerator->render(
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
                $this->context->psr0Path($repositoryClass) => $repositoryGenerator->render($mapper, $repositoryClass, $mapperClass),
            ]);
        }

        $files->checkMappedTypes($this->context, [$mapperClass => $mapper]);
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
