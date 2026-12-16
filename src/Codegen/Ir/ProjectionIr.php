<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class ProjectionIr
{
    /**
     * @param array<string, ProjectionFieldIr> $fields
     * @param array<string, ProjectionAggregateIr> $aggregates
     */
    public function __construct(
        private string $id,
        private ?string $resultMapId,
        private array $fields,
        private array $aggregates,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getResultMapId(): ?string
    {
        return $this->resultMapId;
    }

    /** @return list<ProjectionFieldIr> */
    public function getFields(): array
    {
        return array_values($this->fields);
    }

    /** @return list<ProjectionAggregateIr> */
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
