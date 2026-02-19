<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class WriteFieldIr
{
    public const string WRITE_INSERT = 'insert';
    public const string WRITE_UPDATE = 'update';
    public const string WRITE_BOTH = 'both';
    public const string WRITE_NEVER = 'never';

    public function __construct(
        private readonly string $property,
        private readonly string $column,
        private readonly string $write
    ) {}

    public function getProperty(): string
    {
        return $this->property;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getWrite(): string
    {
        return $this->write;
    }
}
