<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\InterfaceIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\PhpMethodSignature;

final class InterfaceSignatureReader
{
    public function read(string $interface): InterfaceIr
    {
        if (!interface_exists($interface)) {
            if (class_exists($interface, false) || trait_exists($interface, false)) {
                throw new MappingException("Not an interface: {$interface}");
            }
            throw new MappingException("Interface not found: {$interface}");
        }

        $ref = new \ReflectionClass($interface);
        $methods = [];
        foreach ($ref->getMethods() as $method) {
            $name = $method->getName();
            $target = "{$interface}::{$name}";
            if ($method->isStatic()) {
                throw new MappingException("Static mapper method in {$target}(). Declare an instance method.");
            }
            if ($method->returnsReference()) {
                throw new MappingException("Return by reference in {$target}(). Return the value directly.");
            }

            $parameters = $references = [];
            foreach ($method->getParameters() as $param) {
                $parameters[$param->getName()] = $this->readType($method, $target, $param);
                if ($param->isPassedByReference()) {
                    $references[$param->getName()] = true;
                }
            }
            $return = $this->readType($method, $target);
            try {
                $declaration = PhpMethodSignature::declaration($method);
            } catch (\Throwable $error) {
                throw new MappingException("Invalid signature for {$target}(): " . $error->getMessage(), previous: $error);
            }
            $methods[$name] = new MethodSignatureIr($parameters, $return, $declaration, $method->isVariadic(), $references);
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
                throw new MappingException("Unsupported parameter type '{$type}' in {$target}(\${$param->getName()})");
            }
            throw new MappingException("Unsupported return type '{$type}' in {$target}()");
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
                throw new MappingException("Unsupported return type '{$type}' in {$target}()");
            }
            if (!$type->isBuiltin() && strcasecmp($name, $method->getDeclaringClass()->getName()) === 0) {
                throw new MappingException("Cannot return the declaring interface '{$name}' in {$target}()");
            }
        }
        return new SignatureTypeIr($name, $type->allowsNull(), $type->isBuiltin());
    }
}
