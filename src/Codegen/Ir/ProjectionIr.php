<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class ProjectionIr
{
    /** @var array<string, ProjectionFieldIr> */
    private array $fields = [];
    /** @var array<string, ProjectionAggregateIr> */
    private array $aggregates = [];

    public function __construct(
        private readonly string $id,
        private readonly ?string $resultMapId
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getResultMapId(): ?string
    {
        return $this->resultMapId;
    }

    public function addField(ProjectionFieldIr $field): void
    {
        $name = $field->getName();
        if (isset($this->fields[$name]) || isset($this->aggregates[$name])) {
            throw new \RuntimeException("Duplicate projection name: {$name}");
        }
        $this->fields[$name] = $field;
    }

    public function addAggregate(ProjectionAggregateIr $aggregate): void
    {
        $name = $aggregate->getName();
        if (isset($this->fields[$name]) || isset($this->aggregates[$name])) {
            throw new \RuntimeException("Duplicate projection name: {$name}");
        }
        $this->aggregates[$name] = $aggregate;
    }

    /** @return ProjectionFieldIr[] */
    public function getFields(): array
    {
        return array_values($this->fields);
    }

    /** @return ProjectionAggregateIr[] */
    public function getAggregates(): array
    {
        return array_values($this->aggregates);
    }

    public function getField(string $name): ?ProjectionFieldIr
    {
        return $this->fields[$name] ?? null;
    }

    public function getAggregate(string $name): ?ProjectionAggregateIr
    {
        return $this->aggregates[$name] ?? null;
    }
}
