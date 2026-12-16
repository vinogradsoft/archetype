<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\EmbeddableMapIr;

final class ParamContext
{
    /** @var array<string, string> */
    private readonly array $aliases;

    /**
     * @param string[] $paramNames
     * @param array<string, bool> $paramNameSet
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     * @param string[] $objectParams
     * @param array<string, ?string> $mapIdByParam
     * @param array<string, bool> $bindNameSet
     * @param array<string, array<string, array{property:string, write:string, embeddable?:EmbeddableMapIr}>> $writeColumnsByParam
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
        public readonly array $writeColumnsByParam,
        public readonly array $paramKeyMap = []
    ) {
        // Keep the public signature intact, including named arguments. Only
        // inputs that overlap SQL renderer temporaries need a local copy.
        $declared = $paramNameSet + $bindNameSet;
        $aliases = [];
        $index = 0;
        foreach ($declared as $name => $_) {
            if (!str_starts_with($name, '__')
                && !preg_match('/^(?:client|sql|bind|parts|k|v|criteriaResult|paginationResult|(?:bindItems|items|joined|empty|key|sql|parts|bind)\d+)$/D', $name)) {
                continue;
            }
            do {
                $alias = '__arg' . ++$index;
            } while (isset($declared[$alias]));
            $aliases[$name] = '$' . $alias;
        }
        $this->aliases = $aliases;
    }

    public function variable(string $name): string
    {
        return $this->aliases[$name] ?? '$' . $name;
    }

    /** @return list<string> */
    public function captureParameters(): array
    {
        $lines = [];
        foreach ($this->aliases as $name => $alias) {
            if (isset($this->paramNameSet[$name])) {
                $lines[] = $alias . ' = $' . $name . ';';
            }
        }
        return $lines;
    }

    public function isArrayParam(string $name): bool
    {
        $type = $this->paramTypes[$name] ?? null;
        return $type !== null && $type['builtin'] && $type['type'] === 'array';
    }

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
            $this->writeColumnsByParam,
            $paramKeyMap
        );
    }
}
