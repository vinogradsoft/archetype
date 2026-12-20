<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class SelectKeyIr
{
    public const string ORDER_AFTER = 'AFTER';

    public function __construct(
        public string $sql,
        public string $order = self::ORDER_AFTER,
        public ?string $resultType = null,
        public SqlInputsIr $inputs = new SqlInputsIr(),
        public ?string $keyProperty = null,
        public ?string $keyParam = null,
        public ?string $keyFromParam = null,
        public ?string $keyParamType = null,
    ) {}

    public function withRecipient(string $name, string $property, string $type): self
    {
        return new self($this->sql, $this->order, $this->resultType, $this->inputs, $property, $name, $this->keyFromParam, $type);
    }
}
