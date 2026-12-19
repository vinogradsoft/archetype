<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

use Archetype\Cache\L2CacheApi;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\AttachMergeMapper;
use Archetype\Mapper\IdentityMapAware;
use Archetype\Mapper\SnapshotAware;
use Archetype\Mapper\WriteGraphMapper;

/** @internal Names and interfaces selected for a single mapper. */
final readonly class MapperSymbols
{
    public string $dataAccess;
    public string $objectConstructor;
    public string $mapper;
    public string $registry;
    public ?string $repository;
    public bool $attachMerge;
    public bool $transactionAccess;
    /** @var list<class-string> */
    public array $interfaces;
    /** @var array<string, ResultMapMethods> */
    private array $methods;

    public function __construct(MapperIr $mapper, bool $writeGraph, MapperFeatures $features)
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

        $methods = [];
        $identity = false;
        foreach ($mapper->getResultMaps() as $map) {
            $methods[$map->getId()] = new ResultMapMethods($map->getType());
            $identity = $identity || $map->getIdColumns() !== [];
        }
        $this->methods = $methods;
        $this->attachMerge = $identity && $mapper->getStatement('attach') === null && $mapper->getStatement('merge') === null;
        $interfaces = [IdentityMapAware::class, SnapshotAware::class];
        if ($this->attachMerge) {
            $interfaces[] = AttachMergeMapper::class;
        }
        if ($writeGraph) {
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
