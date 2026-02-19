<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class PaginationFieldIr
{
    public const string DIR_ASC = 'ASC';
    public const string DIR_DESC = 'DESC';

    public function __construct(
        private readonly string $name,
        private readonly string $column,
        private readonly string $dir
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getDir(): string
    {
        return $this->dir;
    }
}
