<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Cache\L2CacheApi;
use Archetype\Cache\L2CacheDiagnostics;
use Archetype\Cache\L2CacheRuntime;

final class L2CacheTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(L2CacheOptions $options): L2CacheResult
    {
        if ($options->bootstrapPath === '') {
            $this->fail('Missing required bootstrap path');
        }

        $bootstrapPolicy = $this->normalizeBootstrapPolicy($options->bootstrapPolicy);
        $bootstrapPath = $this->requireBootstrap($options->bootstrapPath, $bootstrapPolicy);
        $runtime = $this->loadRuntime($bootstrapPath);

        $availableCaches = $runtime->names();
        $selectedRuntime = $runtime->subset($options->mappers);
        $actions = $this->applyActions($selectedRuntime, $options);
        $summary = (new L2CacheDiagnostics(
            $selectedRuntime,
            $selectedRuntime->cacheFactory(),
            $selectedRuntime->statisticsLogger()
        ))->summary();

        return new L2CacheResult(
            bootstrapPath: $bootstrapPath,
            availableCaches: $availableCaches,
            selectedCaches: $selectedRuntime->names(),
            actions: $actions,
            summary: $summary,
        );
    }

    /**
     * @return list<array{kind:string,target:string}>
     */
    private function applyActions(L2CacheRuntime $runtime, L2CacheOptions $options): array
    {
        $actions = [];

        if ($options->evictAll) {
            $runtime->evictAllRegions();
            $actions[] = ['kind' => 'all', 'target' => '*'];
        }

        foreach ($this->normalizeNames($options->evictEntityRegions) as $type) {
            $runtime->evictEntityRegion($type);
            $actions[] = ['kind' => 'entity-region', 'target' => $type];
        }

        foreach ($this->normalizeNames($options->evictCollectionRegions) as $relationId) {
            $runtime->evictCollectionRegion($relationId);
            $actions[] = ['kind' => 'collection-region', 'target' => $relationId];
        }

        $queryRegions = $this->normalizeNames($options->evictQueryRegions);
        if ($queryRegions !== []) {
            $runtime->evictQueryRegions($queryRegions);
            foreach ($queryRegions as $region) {
                $actions[] = ['kind' => 'query-region', 'target' => $region];
            }
        }

        return $actions;
    }

    /**
     * @param list<mixed> $values
     * @return list<string>
     */
    private function normalizeNames(array $values): array
    {
        $normalized = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                continue;
            }
            $name = trim($value);
            if ($name === '') {
                continue;
            }
            $normalized[$name] = true;
        }

        return array_keys($normalized);
    }

    private function loadRuntime(string $bootstrapPath): L2CacheRuntime
    {
        /** @var mixed $loaded */
        $loaded = require $bootstrapPath;

        if ($loaded instanceof L2CacheRuntime) {
            return $loaded;
        }

        if ($loaded instanceof L2CacheApi) {
            return new L2CacheRuntime(['default' => $loaded]);
        }

        $this->fail(
            'L2 cache bootstrap must return ' . L2CacheRuntime::class . ' or ' . L2CacheApi::class,
            ToolException::EXIT_INVALID_INPUT
        );
    }

    private function normalizeBootstrapPolicy(string $raw): string
    {
        $policy = strtolower(trim($raw));
        if ($policy === 'repo' || $policy === 'any') {
            return $policy;
        }

        $this->fail("Invalid --bootstrap-policy, expected repo|any (got '{$raw}')", ToolException::EXIT_INVALID_INPUT);
    }

    private function requireBootstrap(string $path, string $policy): string
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            $this->fail('Failed to resolve bootstrap file: ' . $path, ToolException::EXIT_INVALID_INPUT);
        }
        if ($policy === 'repo' && !$this->isPathInsideRepoRoot($real)) {
            $this->fail("Bootstrap file escapes repoRoot: {$path}", ToolException::EXIT_INVALID_INPUT);
        }

        return $real;
    }

    private function isPathInsideRepoRoot(string $path): bool
    {
        $root = realpath($this->repoRoot);
        if ($root === false || !is_dir($root)) {
            $this->fail('Repository root could not be resolved: ' . $this->repoRoot, ToolException::EXIT_IO);
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        return $path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR);
    }

    private function fail(string $message, int $code = ToolException::EXIT_GENERIC): never
    {
        throw new ToolException($message, $code);
    }
}
