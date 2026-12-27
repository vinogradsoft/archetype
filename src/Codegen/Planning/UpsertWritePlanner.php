<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\UpsertIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Sql\SqlDml;
use Archetype\Sql\SqlIdentifiers;

/**
 * @internal A lookup by the proposed PK is not evidence of which unique row wins.
 * Use a bound key only when it covers both outcomes, otherwise evict the affected region.
 */
final readonly class UpsertWritePlanner
{
    private ?string $table;
    /** @var array<string, string> */
    private array $columns;

    public function __construct(
        private LinkedMapping $linked,
        private StatementIr $statement,
        private UpsertIr $upsert,
        SqlPlan $sql,
    ) {
        // A variadic signature has no slot for DataAccess to return the actual bindings.
        $insert = isset($linked->graph->upsertTargets[$statement->id]) && $linked->lookups !== []
            && $upsert->explicitTarget && $sql->alternatives === []
            && $sql->primary->isLiteral() && $statement->write->bulkParam === null && !$statement->signature?->variadic
            ? SqlDml::parse($sql->primary->sql, $linked->dialect?->lexerMode() ?? 'portable') : null;
        // The lookup and directive use unquoted names. PostgreSQL can have both id and "ID".
        if ($insert !== null && array_any(
            [$insert->schema, $insert->table, ...array_keys($insert->columns ?? [])],
            static fn(?string $name): bool => $name !== null && SqlIdentifiers::unquoteName($name) !== $name,
        )) {
            $insert = null;
        }
        $this->table = $insert?->simpleTable();
        $this->columns = array_filter($insert?->normalizedColumns() ?? [], static fn(string|false $key): bool =>
            $key !== false && isset($sql->primary->bindings[$key]));
    }

    public function plan(CollectionCachePlan $cache): DirectWritePlan
    {
        $id = $this->statement->id;
        $identities = $collections = [];
        foreach ($this->linked->graph->upsertTargets[$id] ?? [] as $map) {
            $type = ltrim($map->getIdentityType(), '\\');
            $key = $this->bindings($map, $map->getIdColumns());
            $key = $key === null ? null : array_values($key);
            $identities[$type] = array_key_exists($type, $identities) && $identities[$type] !== $key ? null : $key;
        }

        foreach (CrudSide::cases() as $side) {
            foreach ($cache->crudFor($id, $side) as ['relationId' => $relation, 'mapId' => $mapId]) {
                $config = $cache->relations[$relation];
                $owner = $side === CrudSide::OWNER;
                $lookup = $owner ? $config['ownerLookup'] : $config['targetLookup'];
                $aliases = $owner ? $config['paramColumns'] : $config['targetKeyAliases'];
                $key = $config['exactInteger'] && count($config['paramTypes']) === count($config['paramOrder'])
                    && $lookup?->mapId === $mapId && $aliases !== null
                    ? $this->bindings($this->linked->resultColumns[$mapId]->map, $aliases) : null;
                $collections[$relation] = array_key_exists($relation, $collections) && $collections[$relation] !== $key ? null : $key;
            }
        }
        foreach ($cache->mutationsByStatement[$id] ?? [] as $mutation) {
            // A link table need not have the same keys as either entity.
            $collections[$mutation['relationId']] = null;
        }
        if ($this->statement->write->bulkParam !== null && ($collections !== [] || $identities !== [])) {
            throw new StatementPlanException(
                $this->statement, "UPSERT '{$id}' with bulkParam cannot invalidate mapped identities or cached collections per item.",
            );
        }
        return new DirectWritePlan(entityKeys: $identities, collectionKeys: $collections);
    }

    /**
     * The lookup supplies verified physical names, never a pre-write SELECT.
     * A changed sort/filter field can affect a list even if its owner FK is stable.
     * @template K of array-key
     * @param array<K, string> $aliases
     * @return array<K, string>|null
     */
    private function bindings(ResultMapIr $map, array $aliases): ?array
    {
        $lookup = $this->linked->lookups[$map->getId()] ?? null;
        if ($lookup === null || $lookup->client !== $this->statement->client || $lookup->table !== $this->table) {
            return null;
        }
        $key = [];
        $properties = $this->linked->resultColumns[$map->getId()]->properties;
        foreach ($aliases as $name => $alias) {
            $field = isset($properties[$alias]) ? $map->findField($properties[$alias]) : null;
            if ($field === null || $field->getConverter() !== null || $field->getCast() !== null) {
                return null;
            }
            $column = $lookup->columns[$alias] ?? $alias;
            $binding = $this->columns[strtoupper($column)] ?? false;
            if ($binding === false || !$this->upsert->confinesWriteTo($column)) {
                return null;
            }
            $key[$name] = $binding;
        }
        return $key;
    }
}
