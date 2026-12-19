<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Generator\Planner\StatementPlanException;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Schema\Ir\MapperSchemaIr;

/** @internal A partial mapping can refer to statements in a source that has not been read yet. */
final class MapperDraft
{
    /**
     * @param list<array{StatementIr, string}> $lookups
     * @param array<string, array<string, int>> $lines Statement and profile in the source document.
     */
    public function __construct(
        public readonly MapperIr $mapper,
        private array $lookups = [],
        public readonly MapperSchemaIr $schema = new MapperSchemaIr(),
        private readonly array $lines = [],
        public readonly ?SqlTarget $dialect = null,
    ) {}

    public function addLookup(StatementIr $statement, string $lookup): void
    {
        $this->lookups[] = [$statement, $lookup];
    }

    public function compile(): CompiledMapping
    {
        try {
            return new CompiledMapping($this->mapper, $this->lookups, $this->dialect);
        } catch (StatementPlanException $error) {
            $id = $error->statement->getId();
            $profile = $error->statement->getProfile();
            $message = $error->getMessage() . ($profile === null ? '' : " (profile '{$profile}')");
            throw new MapperParseException(
                $message, previous: $error, statementId: $id, statementProfile: $profile,
                xmlLine: $this->lines[$id][$profile ?? ''] ?? null,
            );
        }
    }

    /** Low-level callers can still extend this mapping and validate it again. */
    public function validate(): MapperIr
    {
        (new MapperValidator($this->dialect?->syntax()))->validate($this->mapper, $this->lookups);
        return $this->mapper;
    }
}
