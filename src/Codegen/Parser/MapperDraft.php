<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Schema\Ir\MapperSchemaIr;

/** @internal A partial mapping can refer to statements in a source that has not been read yet. */
final class MapperDraft
{
    /** @param list<array{StatementIr, string}> $lookups */
    public function __construct(
        public readonly MapperIr $mapper,
        private array $lookups = [],
        public readonly MapperSchemaIr $schema = new MapperSchemaIr(),
    ) {}

    public function addLookup(StatementIr $statement, string $lookup): void
    {
        $this->lookups[] = [$statement, $lookup];
    }

    public function validate(): MapperIr
    {
        (new MapperValidator())->validate($this->mapper, $this->lookups);
        return $this->mapper;
    }
}
