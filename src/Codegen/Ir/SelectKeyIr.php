<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class SelectKeyIr
{
    public const string ORDER_AFTER = 'AFTER';

    /** @param list<string> $dialects Supported providers for a connection-local function under read policies. */
    public function __construct(
        public string $sql,
        public string $order = self::ORDER_AFTER,
        public ?string $resultType = null,
        public SqlInputsIr $inputs = new SqlInputsIr(),
        public ?string $keyProperty = null,
        public ?string $keyParam = null,
        public ?string $keyFromParam = null,
        public ?string $keyParamType = null,
        public ?SelectOptionsIr $scope = null,
        public array $dialects = [],
    ) {}

    /** @param list<string> $dialects */
    public function withRead(?SelectOptionsIr $scope, array $dialects): self
    {
        $inputs = $this->inputs;
        if (($scope->globalFilterParams ?? []) !== []) {
            // A scoped key is static and has only bound parameters.
            $inputs = new SqlInputsIr(
                params: array_values(array_unique([...$inputs->params, ...$scope->globalFilterParams])),
                repeated: $inputs->repeated,
            );
        }
        return new self(
            $this->sql, $this->order, $this->resultType, $inputs, $this->keyProperty, $this->keyParam,
            $this->keyFromParam, $this->keyParamType, $scope, $dialects,
        );
    }

    public function withRecipient(string $name, string $property, string $type): self
    {
        return new self(
            $this->sql, $this->order, $this->resultType, $this->inputs, $property, $name, $this->keyFromParam, $type,
            $this->scope, $this->dialects,
        );
    }
}
