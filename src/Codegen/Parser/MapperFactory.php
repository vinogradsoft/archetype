<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\MappingException;

/** @internal Both input formats name the same generated PHP classes. */
final class MapperFactory
{
    use PhpNames;

    /** A merge key can fall back to the interface or file before the mapper is complete. */
    public static function normalizeNamespace(string $raw): string
    {
        return trim(trim($raw), '\\');
    }

    public function validateNamespace(string $raw): string
    {
        $namespace = self::normalizeNamespace($raw);
        if (!$this->isValidClassName($namespace)) {
            throw new MappingException("Invalid namespace '{$raw}'");
        }
        return $namespace;
    }

    public function create(string $raw): MapperIr
    {
        return new MapperIr($this->validateNamespace($raw));
    }
}
