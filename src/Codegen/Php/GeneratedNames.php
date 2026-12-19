<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

use Archetype\Codegen\Ir\StatementIr;

/** @internal Spelling shared by collision checks, assignment plans and PHP generation. */
final class GeneratedNames
{
    public static function shortClass(string $type): string
    {
        $parts = explode('\\', trim($type, '\\'));
        return end($parts) ?: '';
    }

    public static function namespaceOf(string $fqcn): string
    {
        $fqcn = ltrim($fqcn, '\\');
        $pos = strrpos($fqcn, '\\');
        if ($pos === false) {
            return '';
        }
        return substr($fqcn, 0, $pos);
    }

    public static function psr0Path(string $fqcn): string
    {
        $fqcn = ltrim($fqcn, '\\');
        $parts = explode('\\', $fqcn);
        $class = array_pop($parts);
        $classPath = str_replace('_', '/', $class);
        $nsPath = $parts ? implode('/', $parts) : '';
        $path = $nsPath !== '' ? $nsPath . '/' . $classPath : $classPath;
        return $path . '.php';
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

    public static function relationHydrator(string $id): string
    {
        return 'hydrate' . ucfirst($id) . 'Result';
    }

    public static function embeddableBuilder(string $type): string
    {
        return 'buildEmbeddableFor' . self::shortClass($type);
    }

    public static function queryClass(string $namespace, string $id): string
    {
        return $namespace . '\\' . $id;
    }

    public static function criteria(string $field, string $op): string
    {
        return 'where' . self::studly($field) . self::studly($op);
    }

    public static function sort(string $name, string $direction): string
    {
        return 'orderBy' . self::studly($name) . ($direction === 'ASC' ? 'Asc' : 'Desc');
    }

    public static function projection(string $prefix, string $name): string
    {
        return $prefix . self::studly($name);
    }

    public static function cursor(string $name): string
    {
        return 'after' . self::studly($name);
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
