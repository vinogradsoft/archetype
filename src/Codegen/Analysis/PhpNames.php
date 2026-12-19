<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

/** @internal PHP naming rules shared by input and contract checks. */
trait PhpNames
{
    private function isValidIdentifier(string $value): bool
    {
        return (bool)preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value);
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
