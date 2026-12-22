<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Planning\CompiledStatement;
use Archetype\XmlMerge\XmlMergeResult;

/** @internal Keep input provenance out of the compiler and generated classes. */
final readonly class LoadedMappings
{
    /**
     * @param array<string,CompiledMapping> $mappings Keyed by source for collision diagnostics.
     * @param array<string,string> $xmlKeys Mapper namespace => merged XML key.
     */
    public function __construct(
        public array $mappings,
        private ?XmlMergeResult $xml,
        private array $xmlKeys,
    ) {}

    /** @return array{type:string,file:?string} */
    public function sourceOf(CompiledMapping $mapping, CompiledStatement $statement): array
    {
        $namespace = $mapping->mapper->getNamespace();
        $key = $this->xmlKeys[$namespace] ?? null;
        if ($key !== null) {
            $path = $this->xml?->sourceOf($key, 'statement', $statement->id, $statement->profile);
            if ($path !== null) {
                return ['type' => 'xml', 'file' => $path];
            }
        }
        $interface = $mapping->mapper->getInterface()?->name;
        $file = $interface === null ? null : (new \ReflectionMethod($interface, $statement->id))->getFileName();
        return ['type' => 'attribute', 'file' => $file === false ? null : $file];
    }
}
