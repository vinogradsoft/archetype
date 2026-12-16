<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class PaginationIr
{
    public const string MODE_OFFSET = 'offset';
    public const string MODE_KEYSET = 'keyset';

    /** @param list<PaginationFieldIr> $fields */
    public function __construct(
        private string $id,
        private string $mode,
        private array $fields,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    /** @return list<PaginationFieldIr> */
    public function getFields(): array
    {
        return $this->fields;
    }
}
