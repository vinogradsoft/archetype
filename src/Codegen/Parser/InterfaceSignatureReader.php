<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

/**
 * @phpstan-type ParameterType array{type: ?string, allowsNull: bool, builtin: bool}
 * @phpstan-type ParameterTypes array<string, ParameterType>
 * @phpstan-type MethodSignatures array<string, array{
 *     params: list<string>, paramTypes: ParameterTypes, returnType: ?string, returnAllowsNull: bool
 * }>
 */
final class InterfaceSignatureReader
{
    /** @return MethodSignatures */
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
            $params = [];
            $paramTypes = [];
            foreach ($method->getParameters() as $param) {
                $params[] = $param->getName();
                $paramTypes[$param->getName()] = $this->readParamType($method, $param);
            }
            [$returnType, $returnAllowsNull] = $this->readReturnType($method);
            $map[$method->getName()] = [
                'params' => $params,
                'paramTypes' => $paramTypes,
                'returnType' => $returnType,
                'returnAllowsNull' => $returnAllowsNull,
            ];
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

    /** @return ParameterType */
    private function readParamType(\ReflectionMethod $method, \ReflectionParameter $param): array
    {
        $type = $param->getType();
        if ($type === null) {
            return ['type' => null, 'allowsNull' => false, 'builtin' => false];
        }

        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if (in_array($name, ['void', 'never'], true)) {
                throw new MapperParseException(
                    "Unsupported parameter type '{$name}' in " . $this->formatParamRef($method, $param)
                );
            }
            return [
                'type' => $name,
                'allowsNull' => $type->allowsNull(),
                'builtin' => $type->isBuiltin(),
            ];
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
            return [
                'type' => $names[0],
                'allowsNull' => $allowsNull,
                'builtin' => $builtin,
            ];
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
