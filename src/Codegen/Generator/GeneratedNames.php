<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\StatementIr;

/** @internal Spelling shared by collision checks, assignment plans and PHP generation. */
final class GeneratedNames
{
    public static function shortClass(string $type): string
    {
        $parts = explode('\\', trim($type, '\\'));
        return end($parts) ?: '';
    }

    public static function studly(string $value): string
    {
        $words = str_replace(['-', '_'], ' ', $value);
        return str_replace(' ', '', ucwords($words));
    }

    public static function getter(string $property, ?string $override = null): string
    {
        return $override ?? 'get' . self::studly($property);
    }

    public static function setter(string $property, ?string $override = null): string
    {
        return $override ?? 'set' . self::studly($property);
    }

    public static function lazyClass(string $parentType, string $property): string
    {
        $parentType = ltrim($parentType, '\\');
        $at = strrpos($parentType, '\\');
        $prefix = $at === false ? '' : substr($parentType, 0, $at + 1);
        return $prefix . self::studly($property) . 'Lazy';
    }

    public static function lazyLoader(string $property): string
    {
        return 'load' . self::studly($property);
    }

    public static function selectKey(string $statementId): string
    {
        return '__selectKeyFor' . ucfirst($statementId);
    }

    public static function orphanRemoval(string $owner, string $property, bool $byOwner = false): string
    {
        return 'delete' . self::shortClass($owner) . self::studly($property) . ($byOwner ? 'OrphansByOwner' : 'Orphans');
    }

    public static function localVariable(StatementIr $statement, string $name): string
    {
        $parameters = $statement->getParamOrder();
        while (in_array($name, $parameters, true)) {
            $name = '_' . $name;
        }
        return '$' . $name;
    }
}
