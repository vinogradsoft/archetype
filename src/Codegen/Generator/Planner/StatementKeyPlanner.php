<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/**
 * @internal Resolve key arguments against one statement signature and mapped type.
 * @phpstan-import-type Source from StatementKeyPlan
 */
final readonly class StatementKeyPlanner
{
    private ?string $entity;
    /** @var array<string, string> */
    private array $writeColumns;

    public function __construct(private MapperIr $mapper, private StatementIr $statement, private ResultMapIr $map)
    {
        $type = ltrim($map->getType(), '\\');
        $this->entity = $statement->getMethodSignature()?->firstParameterOfClass($type);
        $id = $statement->getWriteMapId();
        $write = $id !== null ? $mapper->getWriteMap($id) : null;
        $this->writeColumns = $write !== null && ltrim($write->getType(), '\\') === $type
            ? WriteMapColumnPlanner::properties($mapper, $write) : [];
    }

    /**
     * Prefer the declared parameter, then its property name and then the entity.
     * Target CRUD alone may fall back to physical columns from the write map.
     *
     * @param string[] $order
     * @param array<string,string>|null $properties
     * @param array<string,string>|null $targetColumns
     */
    public function current(array $order, ?array $properties, ?array $targetColumns = null): ?StatementKeyPlan
    {
        $sources = [];
        foreach ($order as $name) {
            $property = $properties[$name] ?? '';
            $column = $targetColumns[$name] ?? '';
            if ($targetColumns === null ? $property === '' : $column === '') {
                return null;
            }
            $source = $this->direct($name, $property);
            if ($property !== '') {
                $source ??= $this->direct($property, $property) ?? $this->entityRead($property);
            }
            if ($source === null && $column !== '') {
                $source = $this->direct($column, '');
                $write = $property !== '' ? $property : WriteMapPropertyMatcher::propertyForToken($this->writeColumns, $column);
                if ($source === null && $write !== null) {
                    $source = $this->direct($write, '');
                    if ($source === null && $this->entity !== null) {
                        $source = $this->source(KeySourceKind::WRITE_MAP_OBJECT_READ, $this->entity, $write);
                    }
                }
            }
            if ($source === null) {
                return null;
            }
            $sources[] = ['paramName' => $name] + $source;
        }
        return new StatementKeyPlan($sources);
    }

    public function lookup(LookupOldKeyPlan $lookup): ?StatementKeyPlan
    {
        return $this->current(
            array_column($lookup->lookupArgs, 'paramName'),
            array_column($lookup->lookupArgs, 'property', 'paramName'),
        );
    }

    /** An explicit entity owns its identity even if a scalar argument has the same name. */
    public function identity(): ?StatementKeyPlan
    {
        $columns = $this->map->getIdColumns();
        $properties = $this->map->getIdProperties();
        if ($columns === [] || count($columns) !== count($properties)) {
            return null;
        }
        $sources = [];
        foreach ($columns as $index => $column) {
            $property = $properties[$index];
            $source = $this->entityRead($property)
                ?? $this->direct($property, $property)
                ?? $this->direct($column, $property);
            if ($source === null) {
                return null;
            }
            $sources[] = ['paramName' => $column] + $source;
        }
        return new StatementKeyPlan($sources);
    }

    /** Every component needs a resolvable token from this statement's WHERE. */
    public function previous(WhereOldKeyPlan $where): ?StatementKeyPlan
    {
        $sources = [];
        foreach ($where->inputs as $name => $input) {
            $property = $input->property();
            if ($property === null) {
                $source = $this->direct($input->root, '');
            } elseif ($input->type?->className() === ltrim($this->map->getType(), '\\')
                && ($this->map->findField($property) !== null || str_contains($property, '.'))) {
                $source = $this->direct($input->root, $property);
            } else {
                $source = $this->source(KeySourceKind::WRITE_MAP_OBJECT_READ, $input->root, $property);
            }
            if ($source === null) {
                return null;
            }
            $sources[] = ['paramName' => $name] + $source;
        }
        return new StatementKeyPlan($sources);
    }

    /** @return Source|null An empty property only permits a scalar. */
    private function direct(string $param, string $property): ?array
    {
        if (str_contains($param, '.') || !in_array($param, $this->statement->getParamOrder(), true)) {
            return null;
        }
        $class = $this->statement->getMethodSignature()?->parameterClass($param);
        if ($class === null) {
            return $this->source(KeySourceKind::SCALAR_PARAM, $param);
        }
        return $class === ltrim($this->map->getType(), '\\') && $this->readable($property)
            ? $this->source(KeySourceKind::RESULT_MAP_OBJECT_READ, $param, $property) : null;
    }

    /** @return Source|null */
    private function entityRead(string $property): ?array
    {
        return $this->entity !== null && $this->readable($property)
            ? $this->source(KeySourceKind::RESULT_MAP_OBJECT_READ, $this->entity, $property) : null;
    }

    private function readable(string $property): bool
    {
        if (!str_contains($property, '.')) {
            return $property !== '';
        }
        $ref = $this->map->findEmbeddable(explode('.', $property, 2)[0]);
        return $ref !== null && $this->mapper->getEmbeddableMap($ref->getMapId()) !== null;
    }

    /** @return Source */
    private function source(KeySourceKind $kind, string $param, ?string $property = null): array
    {
        return ['sourceKind' => $kind, 'sourceParam' => $param, 'property' => $property];
    }
}
