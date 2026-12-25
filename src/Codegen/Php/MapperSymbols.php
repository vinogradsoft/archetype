<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

use Archetype\Cache\L2CacheApi;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\AttachMergeMapper;
use Archetype\Mapper\ContextualWriteGraphMapper;
use Archetype\Mapper\ManagedMapper;
use Archetype\Mapper\WriteGraphMapper;

/** @internal Names and interfaces selected for a single mapper. */
final readonly class MapperSymbols
{
    public string $dataAccess;
    public string $objectConstructor;
    public string $mapper;
    public string $registry;
    public ?string $repository;
    /** @var array<string, ResultMapIr> Maps with typed attach and merge methods, in declaration order. */
    public array $identityMaps;
    public bool $attachMerge;
    public bool $transactionAccess;
    /** @var list<class-string> */
    public array $interfaces;
    /** @var array<string, ResultMapMethods> */
    private array $methods;

    public function __construct(MapperIr $mapper, WriteGraph $graph, MapperFeatures $features)
    {
        $this->transactionAccess = $features->transactionAccess;
        $namespace = $mapper->getNamespace();
        $base = $mapper->getClassPrefix() ?? GeneratedNames::shortClass($namespace);
        $prefix = $namespace . '\\' . $base;
        $this->dataAccess = $prefix . 'DataAccess';
        $this->objectConstructor = $prefix . 'ObjectConstructor';
        $this->mapper = $prefix . 'Mapper';
        $this->registry = $prefix . 'Registry';

        $interface = $mapper->getInterface();
        $suffix = $interface !== null && strcasecmp(GeneratedNames::shortClass($interface->name), $base . 'Repository') === 0
            ? 'RepositoryImpl' : 'Repository';
        $this->repository = $interface === null ? null : $prefix . $suffix;

        $methods = $identity = [];
        foreach ($mapper->getResultMaps() as $map) {
            $methods[$map->getId()] = new ResultMapMethods($map->getType());
            if ($map->getIdColumns() !== []) {
                $identity[$map->getId()] = $map;
            }
        }
        $this->methods = $methods;
        $this->identityMaps = $identity;
        $this->attachMerge = $identity !== [] && $mapper->getStatement('attach') === null && $mapper->getStatement('merge') === null;
        $interfaces = [$graph->contextual && $graph->enabled ? ContextualWriteGraphMapper::class : ManagedMapper::class];
        if ($this->attachMerge) {
            $interfaces[] = AttachMergeMapper::class;
        }
        if ($graph->enabled && !$graph->contextual) {
            $interfaces[] = WriteGraphMapper::class;
        }
        if ($features->queryRegions !== [] || $features->mappedCache) {
            $interfaces[] = L2CacheApi::class;
        }
        $this->interfaces = $interfaces;
    }

    public function methods(ResultMapIr $map): ResultMapMethods
    {
        return $this->methods[$map->getId()];
    }
}
