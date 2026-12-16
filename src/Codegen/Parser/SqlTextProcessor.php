<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Runtime\SqlHelper;

final class SqlTextProcessor
{
    public static function parse(string $sql): SqlTextNode
    {
        $sql = SqlHelper::stripLineComments($sql);
        if (!str_contains($sql, '#{') && !str_contains($sql, '${')) {
            return new SqlTextNode($sql, []);
        }

        $params = [];
        $textParams = [];
        $placeholder = static function (array $match) use (&$params, &$textParams): string {
            if (!isset($match[2])) {
                throw new MapperParseException('Malformed ' . $match[1] . '{...} placeholder, expected name or name.property');
            }
            $name = $match[2];
            if ($match[1] === '$') {
                self::validatePropertyPath($name, 'text placeholder');
                $textParams[] = $name;
                return $match[0];
            }
            self::validatePropertyPath($name, 'SQL placeholder');
            $params[] = $name;
            return ':' . $name;
        };
        $sql = SqlHelper::mapSqlCode($sql, static fn(string $part): string =>
            preg_replace_callback('/([#$])\{(?:([a-zA-Z_][a-zA-Z0-9_.]*)\})?/', $placeholder, $part)
                ?? throw new MapperParseException('Cannot parse SQL placeholders: ' . preg_last_error_msg())
        );
        return new SqlTextNode($sql, $params, $textParams);
    }

    /**
     * @return array{0:string, 1:?string}
     */
    public static function validatePropertyPath(string $raw, string $context): array
    {
        $raw = trim($raw);
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Property path is too deep for {$context}: {$raw}");
        }
        foreach ($parts as $part) {
            if ($part === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $part)) {
                throw new MapperParseException("Invalid {$context} parameter '{$raw}'");
            }
        }
        return [$parts[0], $parts[1] ?? null];
    }
}
