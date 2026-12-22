<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Linking\LinkedMapping;

/**
 * @internal Resolve key arguments against one statement signature and mapped type.
 * @phpstan-import-type Source from StatementKeyPlan
 */
final readonly class StatementKeyPlanner
{
    private ?string $entity;
    /** @var MapColumns<ResultMapIr> */
    private MapColumns $read;
    /** @var MapColumns<WriteMapIr>|null */
    private ?MapColumns $write;

    public function __construct(LinkedMapping $linked, private StatementIr $statement, ResultMapIr $map)
    {
        $this->read = $linked->resultColumns[$map->getId()];
        $this->write = $linked->writeFor($statement->id, $map);
        $this->entity = $statement->signature?->firstParameterOfClass($this->read->type);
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
                $write = $property !== '' ? $property : WriteMapPropertyMatcher::propertyForToken($this->write->properties ?? [], $column);
                if ($source === null && $write !== null) {
                    $source = $this->direct($write, '');
                    if ($source === null && $this->entity !== null) {
                        $source = $this->writeRead($this->entity, $write);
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

    /** An explicit entity owns its identity even if a scalar argument has the same name. */
    public function identity(): ?StatementKeyPlan
    {
        $columns = $this->read->map->getIdColumns();
        $properties = $this->read->map->getIdProperties();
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
            } elseif ($input->type?->className() === $this->read->type
                && isset($this->read->byPath[$property])) {
                $source = $this->direct($input->root, $property);
            } else {
                $source = $this->writeRead($input->root, $property);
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
        $class = $this->statement->signature?->parameterClass($param);
        if ($class === null) {
            return $this->source(KeySourceKind::SCALAR_PARAM, $param);
        }
        return $class === $this->read->type && $this->read->canReadPath($property)
            ? $this->source(KeySourceKind::RESULT_MAP_OBJECT_READ, $param, $property) : null;
    }

    /** @return Source|null */
    private function entityRead(string $property): ?array
    {
        return $this->entity !== null && $this->read->canReadPath($property)
            ? $this->source(KeySourceKind::RESULT_MAP_OBJECT_READ, $this->entity, $property) : null;
    }

    /** @return Source|null Write-only keys read raw state, independently of SQL converters and inferred getters. */
    private function writeRead(string $param, string $property): ?array
    {
        $nested = $this->write->nested[$property] ?? null;
        if ($nested !== null) {
            $field = $nested->field;
            $leaf = new MappedPath($nested->embedded->target, $field, $field->getProperty());
            $path = new MappedPath($this->write->map, $field, $nested->embedded->property, leaf: $leaf);
        } elseif (str_contains($property, '.')) {
            return null;
        } else {
            $field = $this->write?->map->getFields()[$property] ?? null;
            $path = new MappedPath($field === null ? null : $this->write->map, $field, $property);
        }
        return $this->source(KeySourceKind::WRITE_MAP_OBJECT_READ, $param, $property) + ['writePath' => $path];
    }

    /** @return Source */
    private function source(KeySourceKind $kind, string $param, ?string $property = null): array
    {
        return ['sourceKind' => $kind, 'sourceParam' => $param, 'property' => $property];
    }
}
