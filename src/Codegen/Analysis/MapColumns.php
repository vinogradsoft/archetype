<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\WriteEmbeddableIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Sql\SqlIdentifiers;

/**
 * @internal Local fields first, followed by the fields of each embedded value in declaration order.
 * @template T of ResultMapIr|WriteMapIr
 */
final readonly class MapColumns
{
    public string $type;
    /** @var array<string, string> Path to alias or physical name. Repeated names survive until validation. */
    public array $byPath;
    /** @var array<string, string> Column name to path for a validated map. */
    public array $properties;
    /** @var array<string, list<string>> Paths for configured policy columns, keyed by unqualified lowercase name. */
    public array $policyPaths;
    /** @var array<string, EmbeddedColumn> Only paths that cross an embedded reference. */
    public array $nested;
    /** @var array<string, WriteFieldIr|WriteEmbeddableIr> Declaration controlling the write mode for each path. */
    public array $writeDeclarations;

    /**
     * @param T $map
     * @param array<string, EmbeddedMapping> $embedded By property.
     * @param array<string, true> $policyColumns
     */
    public function __construct(public ResultMapIr|WriteMapIr $map, public array $embedded, array $policyColumns)
    {
        $this->type = ltrim($map->getType(), '\\');
        $columns = $nested = [];
        $writes = $map instanceof WriteMapIr ? $map->getFields() : [];
        foreach ($map->getFields() as $field) {
            $columns[$field->getProperty()] = $field->getColumn();
        }
        foreach ($embedded as $ref) {
            foreach ($ref->target->getFields() as $field) {
                $path = $ref->property . '.' . $field->getProperty();
                $columns[$path] = $ref->prefix . $field->getColumn();
                $nested[$path] = new EmbeddedColumn($ref, $field);
                if ($ref->reference instanceof WriteEmbeddableIr) {
                    $writes[$path] = $ref->reference;
                }
            }
        }
        $this->byPath = $columns;
        $this->properties = array_flip($columns);
        $paths = [];
        if ($policyColumns !== []) {
            foreach ($columns as $path => $name) {
                $key = strtolower($name);
                if (isset($policyColumns[$key])) {
                    $paths[$key][] = $path;
                }
            }
        }
        $this->policyPaths = $paths;
        $this->nested = $nested;
        $this->writeDeclarations = $writes;
    }

    /** Strip the qualifier only on the policy declaration. A dot in a result alias is literal. */
    public static function policyKey(string $column): string
    {
        return strtolower(SqlIdentifiers::unqualifiedColumn($column));
    }

    /** A direct property may be write-only. Nested reads require both mapped segments. */
    public function canReadPath(string $path): bool
    {
        return $path !== '' && (!str_contains($path, '.') || isset($this->nested[$path]));
    }

    public function root(string $path): string
    {
        return $this->nested[$path]->embedded->property ?? $path;
    }

    /**
     * A row restored from cache must support every discriminator case and secondary select.
     * @param array<string, self<ResultMapIr>> $results
     * @param array<string, RelationQuery> $queries
     * @return list<string>
     */
    public static function rowNames(ResultMapIr $map, ?Discriminator $discriminator, array $results, array $queries): array
    {
        $names = $discriminator === null ? [] : [$discriminator->column];
        foreach ($discriminator?->maps() ?? [$map] as $target) {
            array_push($names, ...$results[$target->getId()]->names());
            foreach ([...$target->getAssociations(), ...$target->getCollections()] as $relation) {
                if ($relation->getSelectId() !== null) {
                    $query = $queries[RelationQuery::key($target, $relation)];
                    array_push($names, ...array_values($query->columns));
                }
            }
        }
        return array_values(array_unique($names));
    }

    /** @return list<string> Including duplicates before validation. */
    public function names(): array
    {
        return array_values($this->byPath);
    }
}
