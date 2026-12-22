<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Cache\L2CacheApi;
use Archetype\Cache\L2CacheDiagnostics;
use Archetype\Cache\L2CacheRuntime;
use Archetype\Util\LocalPath;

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

        // An absent selector targets every mapper. A blank selector must never do that.
        $mappers = $this->normalizeNames($options->mappers, '--mapper');
        $bootstrapPolicy = PhpFilePolicy::parse($options->bootstrapPolicy, '--bootstrap-policy', ToolException::EXIT_INVALID_INPUT);
        $bootstrapPath = $this->requireBootstrap($options->bootstrapPath, $bootstrapPolicy);
        $runtime = $this->loadRuntime($bootstrapPath);

        $availableCaches = $runtime->names();
        $selectedRuntime = $runtime->subset($mappers);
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
        $entities = $this->normalizeNames($options->evictEntityRegions, '--evict-entity-region');
        $collections = $this->normalizeNames($options->evictCollectionRegions, '--evict-collection-region');
        $queryRegions = $this->normalizeNames($options->evictQueryRegions, '--evict-query-region');
        $actions = [];

        if ($options->evictAll) {
            $runtime->evictAllRegions();
            $actions[] = ['kind' => 'all', 'target' => '*'];
        }

        foreach ($entities as $type) {
            $runtime->evictEntityRegion($type);
            $actions[] = ['kind' => 'entity-region', 'target' => $type];
        }

        foreach ($collections as $relationId) {
            $runtime->evictCollectionRegion($relationId);
            $actions[] = ['kind' => 'collection-region', 'target' => $relationId];
        }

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
    private function normalizeNames(array $values, string $option): array
    {
        $normalized = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                $this->fail("Expected a non-empty name for {$option}", ToolException::EXIT_INVALID_INPUT);
            }
            $name = trim($value);
            $normalized[$name] = $name;
        }

        return array_values($normalized);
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

    private function requireBootstrap(string $path, PhpFilePolicy $policy): string
    {
        $real = LocalPath::resolve($path);
        if ($real === false || !is_file($real)) {
            $this->fail('Failed to resolve bootstrap file: ' . $path, ToolException::EXIT_INVALID_INPUT);
        }
        if (!$policy->allows($real, $this->repoRoot, ToolException::EXIT_IO)) {
            $this->fail("Bootstrap file escapes repoRoot: {$path}", ToolException::EXIT_INVALID_INPUT);
        }

        return $real;
    }

    private function fail(string $message, int $code = ToolException::EXIT_GENERIC): never
    {
        throw new ToolException($message, $code);
    }
}
