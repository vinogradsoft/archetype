<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;

/** @internal Cache fills require the entire row. Mutation recovery checks only the ID and old owner. */
final class LookupRowRenderer
{
    /**
     * PDO and mapped int|string properties can supply different representations
     * of the same ID. A cast must round-trip before the typed DataAccess call.
     * @return list<string>
     */
    public static function argument(string $type, string $arg, string $invalid): array
    {
        $test = $type === 'int'
            ? "!is_string({$arg}) || (string)(int){$arg} !== {$arg}"
            : "!is_int({$arg})";
        return [
            "if (!is_{$type}({$arg})) {",
            "    if ({$test}) {",
            '        ' . $invalid,
            '    }',
            "    {$arg} = ({$type}){$arg};",
            '}',
        ];
    }

    /** @param list<string> $args Normalized arguments in method order. */
    public static function matchesId(PrimaryKeyLookup $lookup, string $row, array $args): string
    {
        $checks = [];
        foreach ($lookup->arguments as $index => $argument) {
            $value = '(' . $row . '[' . var_export($argument['column'], true) . '] ?? null)';
            $arg = $args[$index];
            $alternate = $argument['type'] === 'int'
                ? "{$value} === (string){$arg}"
                : "(is_int({$value}) && (string){$value} === {$arg})";
            $checks[] = "({$value} === {$arg} || {$alternate})";
        }
        return implode(' && ', $checks);
    }

    /** @param list<string> $args */
    public static function canHydrate(PrimaryKeyLookup $lookup, string $rows, string $row, array $args): string
    {
        $checks = ["is_array({$rows})", "count({$rows}) === 1", "is_array({$row})", self::matchesId($lookup, $row, $args)];
        foreach (array_diff($lookup->required, array_column($lookup->arguments, 'column')) as $name) {
            $checks[] = 'array_key_exists(' . var_export($name, true) . ", {$row})";
        }
        return implode(' && ', $checks);
    }
}
