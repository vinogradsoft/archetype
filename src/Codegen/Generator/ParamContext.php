<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class ParamContext
{
    /**
     * @param string[] $paramNames
     * @param array<string, bool> $paramNameSet
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     * @param string[] $objectParams
     * @param array<string, ?string> $mapIdByParam
     * @param array<string, bool> $bindNameSet
     * @param array<string, string> $paramKeyMap
     */
    public function __construct(
        public readonly array $paramNames,
        public readonly array $paramNameSet,
        public readonly array $paramTypes,
        public readonly array $objectParams,
        public readonly ?string $singleObjectParam,
        public readonly array $mapIdByParam,
        public readonly array $bindNameSet,
        public readonly array $paramKeyMap = []
    ) {}

    /**
     * @param array<string, string> $paramKeyMap
     */
    public function withParamKeyMap(array $paramKeyMap): self
    {
        return new self(
            $this->paramNames,
            $this->paramNameSet,
            $this->paramTypes,
            $this->objectParams,
            $this->singleObjectParam,
            $this->mapIdByParam,
            $this->bindNameSet,
            $paramKeyMap
        );
    }
}
