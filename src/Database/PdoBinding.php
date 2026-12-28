<?php
declare(strict_types=1);

namespace Archetype\Database;

use PDO;

/** @internal Classify a binding without consuming it or converting a Stringable. */
final class PdoBinding
{
    /** @var array<string,int> */
    private const array PARAM_TYPE_MAP = [
        'null'   => PDO::PARAM_NULL,
        'int'    => PDO::PARAM_INT,
        'string' => PDO::PARAM_STR,
        'stream' => PDO::PARAM_LOB,
        'bool'   => PDO::PARAM_BOOL,
    ];

    public static function type(mixed $v): int
    {
        if (is_int($v)) {
            return PDO::PARAM_INT;
        }
        if (is_string($v) || is_float($v)) {
            return PDO::PARAM_STR;
        }
        if ($v === null) {
            return PDO::PARAM_NULL;
        }
        if (is_bool($v)) {
            return PDO::PARAM_BOOL;
        }

        if (is_array($v)) {
            if (count($v) !== 2 || !array_is_list($v)) {
                throw new \InvalidArgumentException('Expected a PDO binding pair [value, type].');
            }
            [$v, $type] = $v;
            if (is_string($type)) {
                $type = self::PARAM_TYPE_MAP[$type] ?? null;
            }
            if (!is_int($type) || (!in_array($type, self::PARAM_TYPE_MAP, true)
                && $type !== (PDO::PARAM_STR | PDO::PARAM_STR_NATL)
                && $type !== (PDO::PARAM_STR | PDO::PARAM_STR_CHAR))) {
                throw new \InvalidArgumentException('Unknown PDO parameter type.');
            }
        } else {
            $type = is_resource($v) ? PDO::PARAM_LOB : PDO::PARAM_STR;
        }

        if (is_resource($v)) {
            if ($type !== PDO::PARAM_LOB || get_resource_type($v) !== 'stream') {
                throw new \InvalidArgumentException('PDO stream parameters require PDO::PARAM_LOB.');
            }
        } elseif ($v !== null && !is_scalar($v) && !$v instanceof \Stringable) {
            throw new \InvalidArgumentException('Invalid PDO parameter value.');
        }
        return $type;
    }
}
