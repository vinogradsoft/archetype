<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Database\SqlDialect;
use Archetype\Schema\Ir\MapperSchemaIr;

/** @internal A partial mapping can refer to statements in a source that has not been read yet. */
final class MapperDraft
{
    /**
     * @param list<array{StatementIr, string}> $lookups
     * @param array<string, array<string, int>> $definitions Map kind and ID in the source document.
     * @param array<string, array<string, array<string, int>>> $propertyLines Kind, map ID and property.
     * @param array<string, array<string, int>> $lines Statement and profile in the source document.
     */
    public function __construct(
        public readonly MapperIr $mapper,
        private array $lookups = [],
        public readonly MapperSchemaIr $schema = new MapperSchemaIr(),
        private readonly array $lines = [],
        public readonly ?SqlDialect $dialect = null,
        private readonly array $definitions = [],
        private readonly array $propertyLines = [],
    ) {}

    public function addLookup(StatementIr $statement, string $lookup): void
    {
        $this->lookups[] = [$statement, $lookup];
    }

    /** @return list<array{StatementIr, string}> */
    public function lookups(): array
    {
        return $this->lookups;
    }

    public function definitionLine(string $kind, string $id): ?int
    {
        return $this->definitions[$kind][$id] ?? null;
    }

    public function propertyLine(string $kind, string $id, string $property): ?int
    {
        return $this->propertyLines[$kind][$id][$property] ?? null;
    }

    public function lineOf(StatementIr $statement): ?int
    {
        return $this->lines[$statement->getId()][$statement->getProfile() ?? ''] ?? null;
    }
}
