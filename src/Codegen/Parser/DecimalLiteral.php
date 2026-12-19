<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\MappingException;

/** @internal Decimal syntax shared by test and bind. Offsets are byte positions in the XML attribute. */
final class DecimalLiteral
{
    public static function read(string $input, int &$offset, bool $bind): SqlExpression
    {
        $start = $offset;
        if ($bind && $input[$offset] === '-') {
            ++$offset;
        }
        $integer = $offset;
        $digits = strspn($input, '0123456789', $integer);
        $offset += $digits;
        $fraction = ($input[$offset] ?? '') === '.' && ctype_digit($input[$offset + 1] ?? '');
        if ($fraction) {
            ++$offset;
            $offset += strspn($input, '0123456789', $offset);
        }

        // In bind a second dot is the concatenation operator. In test it is always invalid.
        if (($input[$offset] ?? '') === '.' && (!$bind || trim(substr($input, $offset + 1)) === '')) {
            $offset += strspn($input, '.0123456789', $offset);
            throw self::invalid($input, $start, $offset, $bind, 'expected a decimal with digits after the point');
        }
        if ($digits === 0) {
            throw self::invalid($input, $start, $offset, $bind, 'expected digits');
        }
        if ($digits > 1 && $input[$integer] === '0') {
            throw self::invalid($input, $start, $offset, $bind, 'remove leading zeros or quote the value as a string');
        }

        $number = substr($input, $start, $offset - $start);
        if ($fraction) {
            try {
                return SqlExpression::decimal($start, $number);
            } catch (\OutOfRangeException $error) {
                throw self::invalid($input, $start, $offset, $bind, $error->getMessage());
            }
        }
        $value = (int)$number;
        if ((string)$value !== $number && $number !== '-0') {
            throw self::invalid($input, $start, $offset, $bind, 'integer out of range');
        }
        return SqlExpression::literal($start, $value);
    }

    private static function invalid(string $input, int $start, int $end, bool $bind, string $reason): MappingException
    {
        $literal = substr($input, $start, $end - $start);
        $kind = $bind ? 'bind' : 'test';
        return new MappingException("Invalid number '{$literal}' at offset {$start} in {$kind} expression '{$input}': {$reason}");
    }
}
