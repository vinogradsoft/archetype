<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\MappingException;

/** @internal One parameter and at most one mapped member. */
final class PropertyPath
{
    /**
     * @return array{0:string, 1:?string}
     */
    public static function split(string $raw, string $context): array
    {
        $raw = trim($raw);
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MappingException("Property path is too deep for {$context}: {$raw}");
        }
        foreach ($parts as $part) {
            if ($part === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $part)) {
                throw new MappingException("Invalid {$context} parameter '{$raw}'");
            }
        }
        return [$parts[0], $parts[1] ?? null];
    }
}
