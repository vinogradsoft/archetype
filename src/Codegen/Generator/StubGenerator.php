<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;

final class StubGenerator
{
    private GeneratorContext $context;
    private TemplateRenderer $templates;
    private L2CollectionCachePlanner $collectionCachePlanner;
    private L2CollectionCacheContractValidator $collectionCacheContractValidator;

    public function __construct(?GeneratorContext $context = null, ?TemplateRenderer $templates = null)
    {
        $this->context = $context ?? new GeneratorContext();
        $this->templates = $templates ?? new TemplateRenderer(__DIR__ . '/templates');
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
        $this->collectionCacheContractValidator = new L2CollectionCacheContractValidator(
            $this->context,
            $this->collectionCachePlanner
        );
    }

    /**
     * @return array<string, string> path => contents
     */
    public function generate(MapperIr $mapper): array
    {
        $this->collectionCacheContractValidator->assertDeterministicMutationContracts($mapper);

        $namespace = $mapper->getNamespace();
        $baseName = $mapper->getClassPrefix() ?? $this->context->baseNameFromNamespace($namespace);

        $dataAccessClass = $namespace . '\\' . $baseName . 'DataAccess';
        $objectConstructorClass = $namespace . '\\' . $baseName . 'ObjectConstructor';
        $mapperClass = $namespace . '\\' . $baseName . 'Mapper';
        $registryClass = $namespace . '\\' . $baseName . 'Registry';
        $repositoryClass = $this->context->repositoryClassName($mapper, $baseName);

        $dataAccessGenerator = new DataAccessGenerator($this->context, $this->templates);
        $criteriaGenerator = new CriteriaGenerator($this->context);
        $projectionGenerator = new ProjectionGenerator($this->context);
        $paginationGenerator = new PaginationGenerator($this->context);
        $objectConstructorGenerator = new ObjectConstructorGenerator($this->context, $this->templates);
        $mapperGenerator = new MapperGenerator($this->context, $this->templates);
        $registryGenerator = new RegistryGenerator($this->context, $this->templates);
        $repositoryGenerator = new RepositoryGenerator($this->context, $this->templates);
        $lazyClassGenerator = new LazyClassGenerator($this->context, $this->templates);
        $mapperNeedsL2 = $this->mapperNeedsL2($mapper);

        $files = [
            $this->context->psr0Path($dataAccessClass) => $dataAccessGenerator->render($mapper, $dataAccessClass),
            $this->context->psr0Path($objectConstructorClass) => $objectConstructorGenerator->render($mapper, $objectConstructorClass),
            $this->context->psr0Path($mapperClass) => $mapperGenerator->render($mapper, $mapperClass, $dataAccessClass, $objectConstructorClass),
            $this->context->psr0Path($registryClass) => $registryGenerator->render(
                $registryClass,
                $dataAccessClass,
                $objectConstructorClass,
                $mapperClass,
                $mapperNeedsL2
            ),
        ];
        $files = array_merge($files, $criteriaGenerator->render($mapper));
        $files = array_merge($files, $projectionGenerator->render($mapper));
        $files = array_merge($files, $paginationGenerator->render($mapper));
        $files = array_merge($files, $lazyClassGenerator->render($mapper, $mapperClass));

        if ($repositoryClass !== null) {
            $files[$this->context->psr0Path($repositoryClass)] = $repositoryGenerator->render(
                $mapper,
                $repositoryClass,
                $mapperClass
            );
        }

        return $files;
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
     * @return string[] written file paths
     */
    public function writeFiles(array $files, string $baseDir): array
    {
        $written = [];
        $baseDir = $this->normalizeBaseDir($baseDir);

        foreach ($files as $rel => $contents) {
            $relativePath = $this->normalizeRelativePath($rel);
            $path = $baseDir . DIRECTORY_SEPARATOR . $relativePath;
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Failed to create directory: {$dir}");
            }
            if (file_put_contents($path, $contents) === false) {
                throw new \RuntimeException("Failed to write file: {$path}");
            }
            $written[] = $path;
        }

        return $written;
    }

    private function normalizeBaseDir(string $baseDir): string
    {
        $trimmed = rtrim($baseDir, DIRECTORY_SEPARATOR);
        if ($trimmed === '') {
            return DIRECTORY_SEPARATOR;
        }
        return $trimmed;
    }

    private function normalizeRelativePath(string $relativePath): string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }
        if (
            $relativePath[0] === '/'
            || $relativePath[0] === '\\'
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $relativePath) === 1
        ) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }

        $segments = preg_split('/[\\\\\\/]+/', $relativePath);
        if (!is_array($segments)) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }

        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new \RuntimeException("Unsafe output path: {$relativePath}");
            }
            $normalized[] = $segment;
        }

        if ($normalized === []) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }

        return implode(DIRECTORY_SEPARATOR, $normalized);
    }

    private function mapperNeedsL2(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->hasCache()) {
                return true;
            }
        }

        return $this->collectionCachePlanner->usesCollectionCache($mapper);
    }
}
