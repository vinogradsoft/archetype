<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Planner\StatementPlanException;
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

    public function compile(): CompiledMapping
    {
        try {
            return new CompiledMapping($this->mapper, $this->lookups);
        } catch (StatementPlanException $error) {
            throw new MapperParseException(
                $error->getMessage(), previous: $error,
                statementId: $error->statement->getId(), statementProfile: $error->statement->getProfile(),
            );
        }
    }

    /** Low-level callers can still extend this mapping and validate it again. */
    public function validate(): MapperIr
    {
        (new MapperValidator())->validate($this->mapper, $this->lookups);
        return $this->mapper;
    }
}
