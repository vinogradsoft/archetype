<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class SelectKeyIr
{
    public const string ORDER_BEFORE = 'BEFORE';
    public const string ORDER_AFTER = 'AFTER';

    public function __construct(
        private readonly string $sql,
        private readonly string $order = self::ORDER_AFTER,
        private readonly ?string $resultType = null,
        /** @var string[] */
        private readonly array $params = [],
        /** @var string[] */
        private readonly array $textParams = [],
        private readonly ?string $keyProperty = null,
        private readonly ?string $keyParam = null,
        private readonly ?string $keyFromParam = null,
        private readonly ?string $keyParamType = null
    ) {}

    public function getSql(): string
    {
        return $this->sql;
    }

    public function getOrder(): string
    {
        return $this->order;
    }

    public function getResultType(): ?string
    {
        return $this->resultType;
    }

    /** @return string[] */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * @return string[]
     */
    public function getTextParams(): array
    {
        return $this->textParams;
    }

    public function getKeyProperty(): ?string
    {
        return $this->keyProperty;
    }

    public function getKeyParam(): ?string
    {
        return $this->keyParam;
    }

    public function getKeyParamType(): ?string
    {
        return $this->keyParamType;
    }

    public function getKeyFromParam(): ?string
    {
        return $this->keyFromParam;
    }
}
