<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\ParameterTypeIr;

final class InterfaceSignatureReader
{
    /** @return array<string, MethodSignatureIr> */
    public function read(string $interfaceFqcn): array
    {
        if (!interface_exists($interfaceFqcn)) {
            throw new MapperParseException("Interface not found: {$interfaceFqcn}");
        }

        $ref = new \ReflectionClass($interfaceFqcn);
        if (!$ref->isInterface()) {
            throw new MapperParseException("Not an interface: {$interfaceFqcn}");
        }

        $map = [];
        foreach ($ref->getMethods() as $method) {
            $paramTypes = [];
            foreach ($method->getParameters() as $param) {
                $paramTypes[$param->getName()] = $this->readParamType($method, $param);
            }
            [$returnType, $returnAllowsNull] = $this->readReturnType($method);
            $map[$method->getName()] = new MethodSignatureIr($paramTypes, $returnType, $returnAllowsNull);
        }

        return $map;
    }

    /**
     * @return array{0:?string, 1:bool}
     */
    private function readReturnType(\ReflectionMethod $method): array
    {
        $type = $method->getReturnType();
        if ($type === null) {
            return [null, false];
        }

        if ($type instanceof \ReflectionNamedType) {
            return [$type->getName(), $type->allowsNull()];
        }

        if ($type instanceof \ReflectionUnionType) {
            $names = [];
            $allowsNull = false;
            foreach ($type->getTypes() as $t) {
                if (!$t instanceof \ReflectionNamedType) {
                    continue;
                }
                if ($t->getName() === 'null') {
                    $allowsNull = true;
                    continue;
                }
                $names[] = $t->getName();
            }
            $names = array_values(array_unique($names));
            if (count($names) === 1) {
                return [$names[0], $allowsNull];
            }
            throw new MapperParseException(
                'Unsupported union return type in ' . $method->getName()
            );
        }

        throw new MapperParseException(
            'Unsupported return type in ' . $method->getName()
        );
    }

    private function readParamType(\ReflectionMethod $method, \ReflectionParameter $param): ParameterTypeIr
    {
        $type = $param->getType();
        if ($type === null) {
            return new ParameterTypeIr(null, false, false);
        }

        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if (in_array($name, ['void', 'never'], true)) {
                throw new MapperParseException(
                    "Unsupported parameter type '{$name}' in " . $this->formatParamRef($method, $param)
                );
            }
            return new ParameterTypeIr(ltrim($name, '\\'), $type->allowsNull(), $type->isBuiltin());
        }

        if ($type instanceof \ReflectionUnionType) {
            $names = [];
            $allowsNull = false;
            $builtin = false;
            foreach ($type->getTypes() as $t) {
                if (!$t instanceof \ReflectionNamedType) {
                    continue;
                }
                $name = $t->getName();
                if ($name === 'null') {
                    $allowsNull = true;
                    continue;
                }
                if (in_array($name, ['void', 'never'], true)) {
                    throw new MapperParseException(
                        "Unsupported parameter type '{$name}' in " . $this->formatParamRef($method, $param)
                    );
                }
                $names[] = $name;
                $builtin = $t->isBuiltin();
            }
            $names = array_values(array_unique($names));
            if (count($names) !== 1) {
                throw new MapperParseException(
                    'Unsupported union parameter type in ' . $this->formatParamRef($method, $param)
                );
            }
            return new ParameterTypeIr(ltrim($names[0], '\\'), $allowsNull, $builtin);
        }

        throw new MapperParseException(
            'Unsupported parameter type in ' . $this->formatParamRef($method, $param)
        );
    }

    private function formatParamRef(\ReflectionMethod $method, \ReflectionParameter $param): string
    {
        return $method->getDeclaringClass()->getName()
            . '::'
            . $method->getName()
            . '($'
            . $param->getName()
            . ')';
    }
}
