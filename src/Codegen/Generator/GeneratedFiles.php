<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Php\ClassPaths;

/** Add each source separately so colliding paths are detected before one file can replace another. */
final class GeneratedFiles
{
    /** @var array<string, string> */
    private array $files = [];

    private readonly ClassPaths $paths;

    public function __construct()
    {
        $this->paths = new ClassPaths();
    }

    /** @param array<string, string> $files */
    public function add(string $source, array $files): void
    {
        foreach ($files as $relative => $contents) {
            $path = $this->paths->claim($relative, $source);
            $this->files[$path] = $contents;
        }
    }

    /** @param array<string, MapperIr> $mappers keyed by input source */
    public function checkMappedTypes(array $mappers): void
    {
        $this->paths->checkMappedTypes($mappers);
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->files;
    }
}
