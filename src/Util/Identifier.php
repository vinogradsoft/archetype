<?php
declare(strict_types=1);

namespace Archetype\Util;

/** @internal A single mapper name. Callers that accept paths validate each component. */
final class Identifier
{
    public static function isValid(string $value): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $value) === 1;
    }
}
