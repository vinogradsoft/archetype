<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

/** @internal PHP naming rules shared by input and contract checks. */
trait PhpNames
{
    private function isValidIdentifier(string $value): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $value) === 1;
    }

    private function isValidClassName(string $class): bool
    {
        foreach (explode('\\', $this->normalizeClassName($class)) as $part) {
            if (!$this->isValidIdentifier($part)) {
                return false;
            }
        }
        return true;
    }

    private function isBuiltinType(string $type): bool
    {
        return in_array($type, [
            'int',
            'float',
            'string',
            'bool',
            'array',
            'iterable',
            'mixed',
            'void',
            'object',
            'callable',
            'null',
        ], true);
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }
}
