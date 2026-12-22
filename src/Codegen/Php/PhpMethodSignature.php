<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

/** @internal Checked PHP declarations, without retaining reflection objects in a compiled plan. */
final readonly class PhpMethodSignature
{
    public string $name;
    public string $parameters;
    public string $arguments;
    public string $returnDeclaration;
    public bool $byReference;
    public bool $returnsValue;

    public function __construct(\ReflectionMethod $method)
    {
        $this->name = $method->getName();
        [$this->parameters, $this->arguments] = self::parameters($method);
        $this->returnDeclaration = self::returnType($method);
        $this->byReference = $method->returnsReference();
        $this->returnsValue = !in_array($this->returnDeclaration, [': void', ': never'], true);
    }

    /** @return array{string, string} */
    public static function parameters(\ReflectionMethod $method): array
    {
        $names = array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $method->getParameters());
        return [self::declaration($method), self::arguments($names, $method->isVariadic())];
    }

    public static function declaration(\ReflectionMethod $method): string
    {
        return implode(', ', array_map(self::renderReflectionParam(...), $method->getParameters()));
    }

    /**
     * @param string[] $names In declaration order.
     * @param array<string, string> $variables Local variables to forward in place of particular inputs.
     */
    public static function arguments(array $names, bool $variadic, array $variables = []): string
    {
        $arguments = [];
        $last = $variadic ? array_key_last($names) : null;
        foreach ($names as $index => $name) {
            $arguments[] = ($index === $last ? '...' : '') . ($variables[$name] ?? '$' . $name);
        }
        return implode(', ', $arguments);
    }

    private static function returnType(\ReflectionMethod $method): string
    {
        $type = $method->getReturnType() ?? $method->getTentativeReturnType();
        if ($type === null) {
            return '';
        }
        return ': ' . self::formatReflectionType($type, $method->getDeclaringClass());
    }

    private static function renderReflectionParam(\ReflectionParameter $param): string
    {
        $parts = [];
        $type = $param->getType();
        if ($type !== null) {
            $parts[] = self::formatReflectionType($type, $param->getDeclaringClass());
        }
        $byRef = $param->isPassedByReference() ? '&' : '';
        $variadic = $param->isVariadic() ? '...' : '';
        $code = implode(' ', $parts);
        if ($code !== '') {
            $code .= ' ';
        }
        $code .= $byRef . $variadic . '$' . $param->getName();

        if (!$param->isVariadic() && $param->isDefaultValueAvailable()) {
            $code .= ' = ' . self::formatDefaultValue($param);
        }

        return $code;
    }

    private static function formatDefaultValue(\ReflectionParameter $param): string
    {
        $scope = $param->getDeclaringClass();
        $constant = $param->getDefaultValueConstantName();
        if ($constant !== null) {
            if (str_contains($constant, '::')) {
                [$class, $member] = explode('::', $constant, 2);
                $class = self::resolveClassName($class, $scope);
                if (!class_exists($class) && !interface_exists($class, false)) {
                    throw new \RuntimeException("Unknown class or interface for default constant {$class}::{$member}");
                }
                $ref = new \ReflectionClassConstant($class, $member);
                if ($ref->isPrivate()) {
                    throw new \RuntimeException("Cannot reference private default constant {$class}::{$member} in generated code");
                }
                return '\\' . $class . '::' . $member;
            }
            if (defined($constant)) {
                return '\\' . $constant;
            }
        }

        $value = $param->getDefaultValue();
        if ($constant !== null) {
            // PHP resolved the default from the global namespace, e.g. PHP_INT_MAX.
            return '\\' . GeneratedNames::shortClass($constant);
        }
        self::validateDefaultValue($value, $param);
        return var_export($value, true);
    }

    private static function validateDefaultValue(mixed $value, \ReflectionParameter $param): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::validateDefaultValue($item, $param);
            }
        } elseif (is_object($value) && !$value instanceof \UnitEnum) {
            $owner = $param->getDeclaringClass()?->getName() ?? '';
            $method = $param->getDeclaringFunction()->getName();
            throw new \RuntimeException("Unsupported object default for {$owner}::{$method}(\${$param->getName()})");
        }
    }

    /** @param \ReflectionClass<object>|null $scope */
    private static function resolveClassName(string $name, ?\ReflectionClass $scope): string
    {
        if ($scope !== null && strtolower($name) === 'self') {
            return $scope->getName();
        }
        if ($scope !== null && strtolower($name) === 'parent' && ($parent = $scope->getParentClass()) !== false) {
            return $parent->getName();
        }
        return ltrim($name, '\\');
    }

    /** @param \ReflectionClass<object>|null $scope */
    private static function formatReflectionType(\ReflectionType $type, ?\ReflectionClass $scope): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = self::resolveClassName($type->getName(), $scope);
            $base = $type->isBuiltin() || $name === 'static' ? $name : '\\' . $name;
            return $type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? '?' . $base : $base;
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            $parts = [];
            foreach ($type->getTypes() as $member) {
                $part = self::formatReflectionType($member, $scope);
                $parts[] = $member instanceof \ReflectionIntersectionType ? "({$part})" : $part;
            }
            return implode($type instanceof \ReflectionUnionType ? '|' : '&', $parts);
        }

        throw new \RuntimeException('Unsupported reflection type');
    }
}
