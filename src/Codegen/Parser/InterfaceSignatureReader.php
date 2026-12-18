<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\InterfaceIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\SignatureTypeIr;

final class InterfaceSignatureReader
{
    public function read(string $interface): InterfaceIr
    {
        try {
            $ref = new \ReflectionClass($interface);
        } catch (\ReflectionException) {
            throw new MapperParseException("Interface not found: {$interface}");
        }
        if (!$ref->isInterface()) {
            throw new MapperParseException("Not an interface: {$interface}");
        }

        $methods = [];
        foreach ($ref->getMethods() as $method) {
            $name = $method->getName();
            $target = "{$interface}::{$name}";
            if ($method->isStatic()) {
                throw new MapperParseException("Static mapper method in {$target}(). Declare an instance method.");
            }
            if ($method->returnsReference()) {
                throw new MapperParseException("Return by reference in {$target}(). Return the value directly.");
            }

            $parameters = [];
            foreach ($method->getParameters() as $param) {
                $parameters[$param->getName()] = $this->readType($method, $target, $param);
            }
            $methods[$name] = new MethodSignatureIr($parameters, $this->readType($method, $target));
        }

        return new InterfaceIr($interface, $methods);
    }

    private function readType(\ReflectionMethod $method, string $target, ?\ReflectionParameter $param = null): SignatureTypeIr
    {
        // Inherited internal methods such as Countable::count() can have a tentative return type.
        $type = $param !== null
            ? $param->getType()
            : ($method->getReturnType() ?? $method->getTentativeReturnType());

        // PHP exposes nullable named types as ReflectionNamedType. Never discard a branch of a compound type.
        if ($type !== null && !$type instanceof \ReflectionNamedType) {
            if ($param !== null) {
                throw new MapperParseException("Unsupported parameter type '{$type}' in {$target}(\${$param->getName()})");
            }
            throw new MapperParseException("Unsupported return type '{$type}' in {$target}()");
        }

        // The declaration describes one argument. The method receives all values in an array.
        if ($param?->isVariadic()) {
            return new SignatureTypeIr('array', false, true);
        }
        if ($type === null) {
            return new SignatureTypeIr(null, false, false);
        }

        // Reflection can expose self as either the keyword or the declaring interface name.
        $name = $type->getName();
        if ($name === 'self') {
            $name = $method->getDeclaringClass()->getName();
        }
        if ($param === null) {
            if (in_array($name, ['parent', 'static', 'never'], true)) {
                throw new MapperParseException("Unsupported return type '{$type}' in {$target}()");
            }
            if (!$type->isBuiltin() && strcasecmp($name, $method->getDeclaringClass()->getName()) === 0) {
                throw new MapperParseException("Cannot return the declaring interface '{$name}' in {$target}()");
            }
        }
        return new SignatureTypeIr($name, $type->allowsNull(), $type->isBuiltin());
    }
}
