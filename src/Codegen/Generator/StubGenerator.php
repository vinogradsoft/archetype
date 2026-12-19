<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Planner\RelationPlanner;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Ir\MapperIr;

final class StubGenerator
{
    private GeneratorContext $context;
    private TemplateRenderer $templates;
    private L2CollectionCachePlanner $collectionCachePlanner;

    public function __construct(?GeneratorContext $context = null, ?TemplateRenderer $templates = null)
    {
        $this->context = $context ?? new GeneratorContext();
        $this->templates = $templates ?? new TemplateRenderer(__DIR__ . '/templates');
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
    }

    /**
     * @return array<string, string> path => contents
     */
    public function generate(MapperIr|CompiledMapping $mapper): array
    {
        if ($mapper instanceof CompiledMapping) {
            $graph = $mapper->writeGraph;
            $mapper = $mapper->mapper;
        } else {
            // A partial mapper can have changed since parsing. Never reuse a stale graph.
            $graph = new WriteGraphPlan($mapper);
        }
        $collectionCache = $this->collectionCachePlanner->plan($mapper);
        $keys = new CollectionKeyResolver();
        $direct = (new L2CollectionCacheContractValidator($this->context, $keys))->assertStatementContracts($mapper, $collectionCache);

        $namespace = $mapper->getNamespace();
        $baseName = $mapper->getClassPrefix() ?? $this->context->baseNameFromNamespace($namespace);

        $dataAccessClass = $namespace . '\\' . $baseName . 'DataAccess';
        $objectConstructorClass = $namespace . '\\' . $baseName . 'ObjectConstructor';
        $mapperClass = $namespace . '\\' . $baseName . 'Mapper';
        $registryClass = $namespace . '\\' . $baseName . 'Registry';
        $repositoryClass = $this->context->repositoryClassName($mapper, $baseName);

        $relations = new RelationPlanner($this->context, $mapper);
        $dataAccessGenerator = new DataAccessGenerator($this->context, $this->templates, $relations);
        $criteriaGenerator = new CriteriaGenerator($this->context);
        $projectionGenerator = new ProjectionGenerator($this->context);
        $paginationGenerator = new PaginationGenerator($this->context);
        $objectConstructorGenerator = new ObjectConstructorGenerator($this->context, $this->templates);
        $mapperGenerator = new MapperGenerator($this->context, $this->templates, $relations, $collectionCache, $direct, $keys);
        $registryGenerator = new RegistryGenerator($this->context, $this->templates);
        $repositoryGenerator = new RepositoryGenerator($this->context, $this->templates);
        $lazyClassGenerator = new LazyClassGenerator($this->context, $this->templates);

        $files = new GeneratedFiles();
        $files->add('mapper ' . $mapperClass, [
            $this->context->psr0Path($dataAccessClass) => $dataAccessGenerator->render($mapper, $dataAccessClass),
            $this->context->psr0Path($objectConstructorClass) => $objectConstructorGenerator->render($mapper, $objectConstructorClass),
            $this->context->psr0Path($mapperClass) => $mapperGenerator->render($mapper, $mapperClass, $dataAccessClass, $objectConstructorClass, $graph),
            $this->context->psr0Path($registryClass) => $registryGenerator->render(
                $registryClass,
                $dataAccessClass,
                $objectConstructorClass,
                $mapperClass,
                $mapper->hasMappedCache()
            ),
        ]);
        $files->add('criteria', $criteriaGenerator->render($mapper));
        $files->add('projection', $projectionGenerator->render($mapper));
        $files->add('pagination', $paginationGenerator->render($mapper));
        $files->add('lazy relation', $lazyClassGenerator->render($mapper, $mapperClass));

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
    public function write(MapperIr $mapper, string $baseDir): array
    {
        $files = $this->generate($mapper);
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
        $written = [];
        $baseDir = rtrim($baseDir, DIRECTORY_SEPARATOR);

        foreach ($output->all() as $rel => $contents) {
            $path = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $written[] = $path;
            if ($dryRun) {
                continue;
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Failed to create directory: {$dir}");
            }
            if (file_put_contents($path, $contents) === false) {
                throw new \RuntimeException("Failed to write file: {$path}");
            }
        }

        return $written;
    }
}
