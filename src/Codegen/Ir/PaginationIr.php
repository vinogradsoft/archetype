<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class PaginationIr
{
    public const string MODE_OFFSET = 'offset';
    public const string MODE_KEYSET = 'keyset';

    /** @var array<string, PaginationFieldIr> */
    private array $fields = [];

    public function __construct(
        private readonly string $id,
        private readonly string $mode = self::MODE_OFFSET
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function addField(PaginationFieldIr $field): void
    {
        $name = $field->getName();
        if (isset($this->fields[$name])) {
            throw new \RuntimeException("Duplicate pagination field: {$name}");
        }
        $this->fields[$name] = $field;
    }

    /** @return PaginationFieldIr[] */
    public function getFields(): array
    {
        return array_values($this->fields);
    }

    public function getField(string $name): ?PaginationFieldIr
    {
        return $this->fields[$name] ?? null;
    }
}
