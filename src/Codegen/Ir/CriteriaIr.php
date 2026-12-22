<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class CriteriaIr
{
    use SealableIr;

    /** @var array<string, CriteriaFieldIr> */
    private array $fields = [];
    /** @var array<string, CriteriaSortIr> */
    private array $sorts = [];

    public function __construct(
        private readonly string $id,
        private readonly string $resultMapId
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getResultMapId(): string
    {
        return $this->resultMapId;
    }

    public function addField(CriteriaFieldIr $field): void
    {
        $this->assertMutable();
        $name = $field->getName();
        if (isset($this->fields[$name])) {
            throw new DuplicateDeclarationException('criteria', 'field', $name);
        }
        $this->fields[$name] = $field;
    }

    public function addSort(CriteriaSortIr $sort): void
    {
        $this->assertMutable();
        $name = $sort->getName();
        if (isset($this->sorts[$name])) {
            throw new DuplicateDeclarationException('criteria', 'sort', $name);
        }
        $this->sorts[$name] = $sort;
    }

    /** @return CriteriaFieldIr[] */
    public function getFields(): array
    {
        return array_values($this->fields);
    }

    /** @return CriteriaSortIr[] */
    public function getSorts(): array
    {
        return array_values($this->sorts);
    }

    public function getField(string $name): ?CriteriaFieldIr
    {
        return $this->fields[$name] ?? null;
    }

    public function getSort(string $name): ?CriteriaSortIr
    {
        return $this->sorts[$name] ?? null;
    }
}
