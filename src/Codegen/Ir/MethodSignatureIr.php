<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class MethodSignatureIr
{
    /**
     * @param array<string, SignatureTypeIr> $parameters In declaration order.
     * @param array<string, true> $references Parameters requiring a variable at the call site.
     */
    public function __construct(
        public array $parameters,
        public SignatureTypeIr $returnType,
        public string $declaration,
        public bool $variadic = false,
        public array $references = [],
    ) {}

    public function parameterClass(string $name): ?string
    {
        return ($this->parameters[$name] ?? null)?->className();
    }

    public function firstParameterOfClass(string $class): ?string
    {
        $class = ltrim($class, '\\');
        foreach ($this->parameters as $name => $type) {
            if ($type->className() === $class) {
                return $name;
            }
        }
        return null;
    }

    /** @return array<string, string> Includes the built-in object type for property paths. */
    public function objectParameters(): array
    {
        $objects = [];
        foreach ($this->parameters as $name => $type) {
            if ($type->isObject()) {
                $objects[$name] = $type->name;
            }
        }
        return $objects;
    }
}
