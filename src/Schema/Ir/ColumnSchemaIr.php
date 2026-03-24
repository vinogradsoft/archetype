<?php
declare(strict_types=1);

namespace Archetype\Schema\Ir;

final class ColumnSchemaIr
{
    public function __construct(
        private readonly string $name,
        private readonly string $dbType,
        private readonly ?bool $nullable = null,
        private readonly ?string $default = null,
        private readonly bool $generated = false,
        private readonly bool $primaryKey = false,
    ) {
        if ($name === '') {
            throw new \RuntimeException('Column name must be non-empty');
        }
        if ($dbType === '') {
            throw new \RuntimeException("Column '{$name}' dbType must be non-empty");
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDbType(): string
    {
        return $this->dbType;
    }

    public function getNullable(): ?bool
    {
        return $this->nullable;
    }

    public function getDefault(): ?string
    {
        return $this->default;
    }

    public function isGenerated(): bool
    {
        return $this->generated;
    }

    public function isPrimaryKey(): bool
    {
        return $this->primaryKey;
    }
}
