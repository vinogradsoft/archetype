<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

final class EntityCacheRenderer
{
    public function render(string $configLiteral): string
    {
        return implode("\n\n", [
            $this->configuration($configLiteral),
            CacheRegionRenderer::Entity->persister(),
            $this->entries(),
            $this->read(),
            $this->store(),
            CacheRegionRenderer::Entity->eviction(),
        ]);
    }

    private function configuration(string $configLiteral): string
    {
        return <<<PHP
    /** @var array<string, array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   discriminatorColumn:?string,
     *   versionColumn:?string
     * }>
     */
    private const L2_ENTITY_CACHE_CONFIG = {$configLiteral};
PHP;
    }

    private function entries(): string
    {
        return <<<'PHP'
    /**
     * @param array<string, mixed> $row
     * @return array{row:array<string, mixed>, meta:array<string, mixed>}
     */
    private function l2EntityCacheBuildEntry(string $type, string $key, array $row): array
    {
        $config = self::L2_ENTITY_CACHE_CONFIG[$type];
        $id = [];
        foreach ($config['idColumns'] as $column) {
            $id[$column] = $row[$column] ?? null;
        }

        return [
            'row' => $row,
            'meta' => [
                'type' => $type,
                'key' => $key,
                'id' => $id,
                'disc' => $config['discriminatorColumn'] === null ? null : ($row[$config['discriminatorColumn']] ?? null),
                'ver' => $config['versionColumn'] === null ? null : ($row[$config['versionColumn']] ?? null),
            ],
        ];
    }

    private function l2EntityCacheReadEntryRow(string $type, string $key, mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }
        $row = $entry['row'] ?? null;
        $meta = $entry['meta'] ?? null;
        if (!is_array($row) || !is_array($meta) || ($meta['type'] ?? null) !== $type || ($meta['key'] ?? null) !== $key) {
            return null;
        }

        $config = self::L2_ENTITY_CACHE_CONFIG[$type];
        $id = $meta['id'] ?? null;
        if (!is_array($id) || count($id) !== count($config['idColumns'])) {
            return null;
        }
        foreach ($config['idColumns'] as $column) {
            if (\Archetype\Mapper\IdentityKey::column($row[$column] ?? null, strict: false) === null || ($id[$column] ?? null) !== $row[$column]) {
                return null;
            }
        }
        if (\Archetype\Codegen\Runtime\MapperHelper::buildKey($row, $config['idColumns'], '') !== $key) {
            return null;
        }

        $disc = $config['discriminatorColumn'];
        $version = $config['versionColumn'];
        if ($disc !== null && (!array_key_exists($disc, $row) || !array_key_exists('disc', $meta) || $meta['disc'] !== $row[$disc])) {
            return null;
        }
        if ($version !== null && (!array_key_exists($version, $row) || !array_key_exists('ver', $meta) || $meta['ver'] !== $row[$version])) {
            return null;
        }
        return $row;
    }
PHP;
    }

    private function read(): string
    {
        return <<<'PHP'
    private function l2EntityCacheLoadRow(string $type, string $key): ?array
    {
        $persister = $this->l2EntityCachePersister($type);
        if ($persister === null) {
            return null;
        }

PHP
            . "\n" . CacheRegionRenderer::load() . "\n"
            . <<<'PHP'
        $row = $this->l2EntityCacheReadEntryRow($type, $key, $entry);
        if ($row !== null) {
            return $row;
        }
PHP
            . "\n" . CacheRegionRenderer::discardInvalidEntry() . "\n    }";
    }

    private function store(): string
    {
        return <<<'PHP'
    private function l2EntityCacheStoreRow(string $type, string $key, array $row): void
    {
        $persister = $this->l2EntityCachePersister($type);
        if ($persister === null) {
            return;
        }

PHP
            . "\n" . CacheRegionRenderer::store('$this->l2EntityCacheBuildEntry($type, $key, $row)') . "\n    }";
    }
}
